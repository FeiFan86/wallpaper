<?php
/**
 * 本地文件存储（uploads/，Nginx 直接静态）
 */
class LocalStorage implements StorageInterface
{
    private string $root;  // 本地根目录绝对路径，例 D:/GitCode/wallpaper/uploads
    private string $baseUrl; // 公开访问基址，例 http://localhost/uploads

    public function __construct(string $root, string $baseUrl)
    {
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    private function abs(string $rel): string
    {
        return $this->root . '/' . $rel;
    }

    private function ensureDir(string $absDir): void
    {
        if (is_dir($absDir)) return;
        @mkdir($absDir, 0777, true);
    }

    public function put(string $relPath, string $localTmp, string $mimeType = ''): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '' || !is_file($localTmp)) return false;
        $abs = $this->abs($relPath);
        $this->ensureDir(dirname($abs));
        // 保留临时文件来源时：若目标存在就覆盖
        return @move_uploaded_file($localTmp, $abs) || @copy($localTmp, $abs);
    }

    public function putFromString(string $relPath, string $content, string $mimeType = ''): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return false;
        $abs = $this->abs($relPath);
        $this->ensureDir(dirname($abs));
        // 先写临时文件再改名（避免写一半被 HTTP 并发读）
        $tmp = $abs . '.tmp.' . bin2hex(random_bytes(4));
        $written = @file_put_contents($tmp, $content, LOCK_EX);
        if ($written === false || $written !== strlen($content)) {
            @unlink($tmp);
            return false;
        }
        $ok = @rename($tmp, $abs);
        if (!$ok) {
            @unlink($tmp);
            return false;
        }
        @chmod($abs, 0644);
        return true;
    }

    public function delete(string $relPath): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return false;
        $abs = $this->abs($relPath);
        if (is_file($abs)) return @unlink($abs);
        return true;
    }

    public function exists(string $relPath): bool
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return false;
        return is_file($this->abs($relPath));
    }

    public function publicUrl(string $relPath): string
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return '';
        return $this->baseUrl . '/' . rawurlencode_path($relPath);
    }

    public function size(string $relPath): int
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return 0;
        $abs = $this->abs($relPath);
        if (!is_file($abs)) return 0;
        return (int)@filesize($abs);
    }

    public function stream(string $relPath): ?callable
    {
        $relPath = normalize_path($relPath);
        if ($relPath === '') return null;
        $abs = $this->abs($relPath);
        if (!is_file($abs)) return null;
        return function () use ($abs) {
            // 支持 range 读取，避免大文件爆内存
            $fp = @fopen($abs, 'rb');
            if (!$fp) return;
            while (!feof($fp)) {
                echo fread($fp, 65536);
                if (connection_status() !== CONNECTION_NORMAL) break;
                @flush();
            }
            fclose($fp);
        };
    }

    public function name(): string { return 'local'; }
}

/**
 * 对 path 的每一段做 rawurlencode，保留 / 分隔符（Nginx/浏览器都能识别）
 */
function rawurlencode_path(string $p): string
{
    $parts = explode('/', $p);
    return implode('/', array_map('rawurlencode', $parts));
}
