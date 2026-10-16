<?php
/**
 * 下载输出：统一通过 Storage 接口。
 * - 本地：PHP 流式读取（经 download_logs 记录）
 * - R2：   优先用预签名 URL（带 Content-Disposition: attachment）302 重定向，强制下载避免内联显示；
 *          预签名失败则 PHP 流代理（R2 SDK 流）
 *
 * 安全防护：黑名单 / 频率限制 / 防盗链 / 计数去重（见 includes/security.php）
 */
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/security.php';

$id = (int)($_GET['id'] ?? 0);
$w  = $id > 0 ? get_wallpaper($id) : null;

if (!$w) {
    http_response_code(404);
    echo '壁纸不存在';
    exit;
}

$storageType = $w['storage_type'] ?? 'local';
$filePath    = $w['file_path'] ?? '';
if ($filePath === '') {
    http_response_code(404);
    echo '文件路径为空';
    exit;
}

// 防护钩子：黑名单 / 防盗链 / 频率限制（超频直接 429，不生成预签名、不计数、不写日志）
$guard = security_guard_download((int)$w['id']);
if (!$guard['ok']) {
    http_response_code($guard['code']);
    header('Content-Type: text/plain; charset=utf-8');
    header('Retry-After: 60');
    echo $guard['msg'];
    exit;
}

// 获取真实 IP（防伪造，用于计数去重和日志记录）
$clientIp = security_get_ip();

// 下载计数去重：同 IP + 同壁纸 24h 内只 +1
if (security_should_count_download($clientIp, (int)$w['id'])) {
    increment_download((int)$w['id']);
}

// 记录下载日志（pending 状态，传输完成后置为 1）
$logId = null;
try {
    $pdo = db();
    $stmt = $pdo->prepare('INSERT INTO download_logs
        (wallpaper_id, storage_type, file_path, file_size, ip, user_agent, referer, status, created_at)
        VALUES (?,?,?,?,?,?,?,0,NOW())');
    $stmt->execute([
        (int)$w['id'],
        $storageType,
        $filePath,
        (int)($w['file_size'] ?? 0),
        $clientIp,
        mb_substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        mb_substr($_SERVER['HTTP_REFERER'] ?? '', 0, 255),
    ]);
    $logId = (int)$pdo->lastInsertId();
} catch (Throwable $e) {}

$drv = storage($storageType);

// 提前计算文件名（预签名 URL 也需要）
$filename = $w['title'] ? ($w['title'] . '.' . ($w['file_format'] ?: pathinfo($filePath, PATHINFO_EXTENSION))) : basename($filePath);
// 清洗文件名，只保留安全字符
$filename = preg_replace('/[\\\\\\/\?\%\*:\|"\'<>\s]+/u', '_', $filename);

// R2：优先用预签名 URL（带 Content-Disposition: attachment）强制浏览器下载
// 不能直接 302 到公开 URL —— 跨域时 <a download> 属性失效，浏览器会内联显示原图
if ($storageType === 'r2' && method_exists($drv, 'presignedUrl')) {
    $presigned = $drv->presignedUrl($filePath, $filename);
    if ($presigned !== '') {
        if ($logId) {
            db()->prepare('UPDATE download_logs SET status = 1 WHERE id = ? LIMIT 1')->execute([$logId]);
        }
        header('Location: ' . $presigned, true, 302);
        exit;
    }
    // 预签名失败，降级走 PHP 流式（下方已设 Content-Disposition: attachment）
}

// 流式输出（本地 / R2 预签名失败都走这里）
if (!$drv->exists($filePath)) {
    http_response_code(404);
    echo '存储端找不到该文件';
    exit;
}
$size = (int)$drv->size($filePath);
if ($size <= 0 && !empty($w['file_size'])) $size = (int)$w['file_size'];
$mime = storage_guess_mime($filePath);

header('Content-Description: File Transfer');
header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . rawurlencode($filename) . '"; filename*=UTF-8\'\'' . rawurlencode($filename));
header('Content-Transfer-Encoding: binary');
if ($size > 0) header('Content-Length: ' . $size);
header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

// 清理缓冲确保干净输出
while (ob_get_level() > 0) { @ob_end_clean(); }
@set_time_limit(0);

$stream = $drv->stream($filePath);
if ($stream && is_callable($stream)) {
    call_user_func($stream);
} else {
    // 兜底：直接读 public URL
    $fallback = $drv->publicUrl($filePath);
    if ($fallback !== '') {
        readfile($fallback);
    } else {
        echo '无法读取文件流';
        exit;
    }
}

if ($logId) {
    db()->prepare('UPDATE download_logs SET status = 1 WHERE id = ? LIMIT 1')->execute([$logId]);
}
exit;
