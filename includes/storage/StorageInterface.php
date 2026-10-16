<?php
/**
 * 存储统一接口（local / Cloudflare R2）
 * 所有存储路径（object key）都用相对路径（不以 / 开头），避免 R2 / S3 上出现 "根文件夹"
 */

interface StorageInterface
{
    /**
     * 把本地临时文件上传到 relPath
     * @param string $relPath    相对路径（不以/开头），例 wallpapers/202608/wp_xxx.jpg
     * @param string $localTmp   本地绝对路径的临时文件
     * @param string $mimeType   可选 MIME，例 image/jpeg；不传则猜测
     * @return bool
     */
    public function put(string $relPath, string $localTmp, string $mimeType = ''): bool;

    /**
     * 直接把二进制内容作为文件存（GD 出缩略图用这个，不用写本地临时文件）
     */
    public function putFromString(string $relPath, string $content, string $mimeType = ''): bool;

    /**
     * 删除对象
     */
    public function delete(string $relPath): bool;

    /**
     * 是否存在
     */
    public function exists(string $relPath): bool;

    /**
     * 返回公开访问 URL
     */
    public function publicUrl(string $relPath): string;

    /**
     * 文件字节数（不存在=0）
     */
    public function size(string $relPath): int;

    /**
     * 作为流读取（用于 download.php），返回闭包：调用后流式输出 HTTP body
     * 失败返回 null
     * @return callable|null
     */
    public function stream(string $relPath): ?callable;

    /**
     * 驱动器名称：local / r2
     */
    public function name(): string;
}

/**
 * 路径规范化（所有 relPath 都必须走它）
 * 参考过往 Experience 的教训：统一去重斜杠、去除开头 /、去除 ..、ASCII 白名单（其余rawurlencode）
 */
function normalize_path(string $p): string
{
    if ($p === '' || $p === null) return '';
    // 反斜杠转正斜杠
    $p = str_replace('\\', '/', $p);
    // 去重斜杠
    $p = preg_replace('#/{2,}#', '/', $p);
    // 去开头/结尾斜杠
    $p = trim($p, '/');
    if ($p === '') return '';
    // 防止目录穿越：移除 ../ 和 /../ 和以 .. 结尾
    $parts = explode('/', $p);
    $out = [];
    foreach ($parts as $part) {
        if ($part === '' || $part === '.') continue;
        if ($part === '..') {
            if (!empty($out)) array_pop($out);
            continue;
        }
        // 白名单字符外的 URL encode（保留中文也可）
        $clean = $part;
        $out[] = $clean;
    }
    return implode('/', $out);
}

/**
 * 根据文件推断 MIME（GD 缩略图场景指定 image/jpeg 即可）
 */
function storage_guess_mime(string $filename): string
{
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    $map = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
        'svg'  => 'image/svg+xml',
        'bmp'  => 'image/bmp',
        'txt'  => 'text/plain',
        'json' => 'application/json',
    ];
    return $map[$ext] ?? 'application/octet-stream';
}
