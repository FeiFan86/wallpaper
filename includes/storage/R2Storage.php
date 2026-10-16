<?php
/**
 * Cloudflare R2 存储（S3 兼容协议）
 * 用官方 AWS SDK PHP；config 里 3 项全填才启用：R2_ACCOUNT_ID + R2_ACCESS_KEY + R2_SECRET_KEY
 */
class R2Storage implements StorageInterface
{
    private ?Aws\S3\S3Client $s3 = null;
    private string $bucket;
    private string $baseUrl; // 公开访问域名
    private string $accountId = '';
    private string $apiToken = '';

    private bool $enabled = false;
    private string $lastError = '';

    public function __construct(array $cfg)
    {
        $this->bucket = (string)($cfg['bucket'] ?? '');
        $this->baseUrl = rtrim((string)($cfg['public_url'] ?? ''), '/');
        $accountId = (string)($cfg['account_id'] ?? '');
        $accessKey = (string)($cfg['access_key'] ?? '');
        $secretKey = (string)($cfg['secret_key'] ?? '');
        $endpoint  = (string)($cfg['endpoint'] ?? '');
        $this->accountId = $accountId;
        $this->apiToken  = (string)($cfg['api_token'] ?? '');

        if ($accountId !== '' && $accessKey !== '' && $secretKey !== '' && $this->bucket !== '' && class_exists('Aws\S3\S3Client')) {
            $this->enabled = true;
            // 防御：endpoint 与 public_url 相同 = 配置混淆（公开域名不接受 S3 API 写入），忽略走自动拼接
            if ($endpoint !== '' && rtrim($endpoint, '/') === $this->baseUrl) {
                $endpoint = '';
            }
            if ($endpoint === '') {
                $endpoint = 'https://' . $accountId . '.r2.cloudflarestorage.com';
            }
            $this->s3 = new Aws\S3\S3Client([
                'version'      => 'latest',
                'region'       => 'auto',
                'endpoint'     => $endpoint,
                'use_path_style_endpoint' => true,
                'credentials'  => [
                    'key'    => $accessKey,
                    'secret' => $secretKey,
                ],
                // 禁用默认配置文件加载，避免宝塔 open_basedir 限制读取 ~/.aws/config 时报 warning
                'use_aws_shared_config_files' => false,
                'suppress_php_deprecation'   => true,
            ]);
        }
    }

    public function isEnabled(): bool { return $this->enabled; }
    public function getLastError(): string { return $this->lastError; }

    private function checkOrFail(): bool
    {
        if (!$this->enabled || $this->s3 === null) {
            $this->lastError = 'R2Storage 未启用：请检查 config 中 R2_ACCOUNT_ID/R2_ACCESS_KEY/R2_SECRET_KEY/R2_BUCKET 是否已填，以及 vendor/autoload.php 是否已加载 AWS SDK';
            if (function_exists('wp_debug_log')) wp_debug_log('[R2] ' . $this->lastError);
            return false;
        }
        return true;
    }

    public function put(string $relPath, string $localTmp, string $mimeType = ''): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !is_file($localTmp) || !$this->checkOrFail()) return false;
        $mime = $mimeType !== '' ? $mimeType : storage_guess_mime($relPath);
        try {
            $this->s3->putObject([
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
                'SourceFile' => $localTmp,
                'ContentType' => $mime,
                'CacheControl' => 'public, max-age=31536000, immutable',
                // 不设置 ACL：R2 不支持 ACL，带 x-amz-acl 头会被拒返回 403 AccessDenied
            ]);
            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            if (function_exists('wp_debug_log')) wp_debug_log('[R2][put] ' . $e->getMessage());
            return false;
        }
    }

    public function putFromString(string $relPath, string $content, string $mimeType = ''): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return false;
        $mime = $mimeType !== '' ? $mimeType : storage_guess_mime($relPath);
        try {
            $this->s3->putObject([
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
                'Body'   => $content,
                'ContentType' => $mime,
                'CacheControl' => 'public, max-age=31536000, immutable',
            ]);
            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            if (function_exists('wp_debug_log')) wp_debug_log('[R2][putFromString] ' . $e->getMessage());
            return false;
        }
    }

    public function delete(string $relPath): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return false;
        try {
            $this->s3->deleteObject([
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
            ]);
            return true;
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            if (function_exists('wp_debug_log')) wp_debug_log('[R2][delete] ' . $e->getMessage());
            return false;
        }
    }

    public function exists(string $relPath): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return false;
        try {
            return $this->s3->doesObjectExist($this->bucket, $relPath);
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return false;
        }
    }

    public function publicUrl(string $relPath): string
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || $this->baseUrl === '') return '';
        return $this->baseUrl . '/' . rawurlencode_path($relPath);
    }

    /**
     * 生成预签名下载 URL（带 Content-Disposition: attachment 强制浏览器下载）
     * 避免跨域公开 URL 被浏览器内联显示（download 属性对跨域 URL 无效）
     * @param string $relPath  相对路径
     * @param string $filename  下载文件名（中文安全）
     * @return string  预签名 URL；失败返回空串
     */
    public function presignedUrl(string $relPath, string $filename = ''): string
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return '';
        try {
            $params = [
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
            ];
            if ($filename !== '') {
                // RFC 5987 编码，支持中文文件名
                $params['ResponseContentDisposition'] = 'attachment; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
            }
            $cmd = $this->s3->getCommand('GetObject', $params);
            $request = $this->s3->createPresignedRequest($cmd, '+10 minutes');
            return (string)$request->getUri();
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            if (function_exists('wp_debug_log')) wp_debug_log('[R2][presignedUrl] ' . $e->getMessage());
            return '';
        }
    }

    public function size(string $relPath): int
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return 0;
        try {
            $r = $this->s3->headObject([
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
            ]);
            return (int)($r['ContentLength'] ?? 0);
        } catch (Throwable $e) {
            return 0;
        }
    }

    public function stream(string $relPath): ?callable
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !$this->checkOrFail()) return null;
        try {
            $cmd = $this->s3->getCommand('GetObject', [
                'Bucket' => $this->bucket,
                'Key'    => $relPath,
            ]);
            // 以流的方式获取 body，不用下完整文件到内存
            $result = $this->s3->execute($cmd);
            $body = $result['Body'];
            return function () use ($body) {
                $body->rewind();
                while (!$body->eof()) {
                    echo $body->read(65536);
                    if (connection_status() !== CONNECTION_NORMAL) break;
                    @flush();
                }
            };
        } catch (Throwable $e) {
            $this->lastError = $e->getMessage();
            return null;
        }
    }

    public function name(): string { return 'r2'; }

    /**
     * 获取 R2 Bucket 用量（通过 Cloudflare API）
     * 需要 r2_api_token（Cloudflare API Token，权限：Account → R2 → Read）
     * API 返回字段：payloadSize（文件总字节）、objectCount（文件数）
     * @return array{fileCount?:int, totalSizeBytes?:int, error?:string}|null
     */
    public function getUsage(): ?array
    {
        if ($this->accountId === '' || $this->apiToken === '' || $this->bucket === '') {
            return null;
        }
        $url = sprintf(
            'https://api.cloudflare.com/client/v4/accounts/%s/r2/buckets/%s/usage',
            $this->accountId,
            rawurlencode($this->bucket)
        );
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $this->apiToken,
                'Content-Type: application/json',
            ],
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $resp = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($resp === false) {
            return ['error' => '请求失败：' . $err];
        }
        $data = json_decode($resp, true);
        if (!$data || empty($data['success'])) {
            $msg = $data['errors'][0]['message'] ?? "HTTP {$code}";
            return ['error' => 'API 返回错误：' . $msg];
        }
        $result = $data['result'] ?? [];
        // Cloudflare R2 API 实际返回字段：payloadSize（文件总字节）、objectCount（文件数）
        // 兼容旧字段名 totalSizeBytes / fileCount（防止未来 API 变动）
        return [
            'fileCount'      => (int)($result['objectCount'] ?? $result['fileCount'] ?? 0),
            'totalSizeBytes' => (int)($result['payloadSize'] ?? $result['totalSizeBytes'] ?? 0),
        ];
    }
}
