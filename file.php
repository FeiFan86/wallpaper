<?php
/**
 * 文件代理入口（隐藏真实存储路径，防遍历/伪造）
 * 所有前端 <img src> 不再直接访问 /uploads/xxx.jpg 或 R2 公开 URL，
 * 而是通过本脚本验证 HMAC 签名后，从本地/R2 流式读取并输出。
 *
 * URL 格式：file.php?st=local&p=base64url(relPath)&e=0&s=16位hex签名
 * 签名算法：HMAC-SHA256(msg=st|relPath|e, key=APP_KEY) → 取前 16 hex
 *
 * 安全防护：黑名单 / 频率限制（见 includes/security.php）
 */
require __DIR__ . '/includes/functions.php';
require __DIR__ . '/includes/security.php';

// 1. 解析并校验签名（任何一步失败都直接 403，不给出错误细节，防枚举）
[$storageType, $relPath] = proxy_parse($_GET);
if ($storageType === null || $relPath === null) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Invalid request');
}

// 2. 扩展名白名单（只允许图片类，防止通过代理读取 PHP/配置等敏感文件）
$ext = strtolower(pathinfo($relPath, PATHINFO_EXTENSION));
$allowedExts = ['jpg','jpeg','png','gif','webp','bmp','svg','ico','avif'];
if (!in_array($ext, $allowedExts, true)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('File type not allowed');
}

// 3. 安全防护：黑名单 + 频率限制（图片代理不校验 Referer，避免页面加载图片被误杀）
$guard = security_guard_file();
if (!$guard['ok']) {
    http_response_code($guard['code']);
    header('Content-Type: text/plain; charset=utf-8');
    if ($guard['code'] === 429) header('Retry-After: 60');
    exit($guard['msg']);
}

// 4. 取得存储驱动器 & 检查文件是否存在
try {
    $drv = storage($storageType);
} catch (Throwable $e) {
    http_response_code(500);
    exit('Storage unavailable');
}
if (!$drv->exists($relPath)) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    exit('File not found');
}

// 5. 读取文件信息
$fileSize = (int)$drv->size($relPath);
if ($fileSize <= 0) {
    // size 接口拿不到（比如 R2 HeadObject 失败），就不发送 Content-Length，用 chunked
    $fileSize = 0;
}
$mime = storage_guess_mime($relPath);

// 6. 计算 ETag / Last-Modified（用于浏览器缓存协商，结合下方 Cache-Control 强缓存）
$etag = '"' . proxy_sign($storageType, $relPath, 0) . '"'; // 用签名值本身做 ETag
$lastModified = gmdate('D, d M Y H:i:s', time() - 86400) . ' GMT';

// 7. 缓存头：强缓存 1 年 + 不可变（签名 URL 永久有效且内容不变）
header('Cache-Control: public, max-age=31536000, immutable');
header('Pragma: cache');
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 31536000) . ' GMT');
header('ETag: ' . $etag);
header('Last-Modified: ' . $lastModified);
header('Accept-Ranges: bytes');
header('X-Content-Type-Options: nosniff');

// 8. 协商缓存：If-None-Match / If-Modified-Since → 304 Not Modified
if (
    isset($_SERVER['HTTP_IF_NONE_MATCH'])
    && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag
) {
    http_response_code(304);
    exit;
}
if (
    !isset($_SERVER['HTTP_IF_NONE_MATCH'])
    && isset($_SERVER['HTTP_IF_MODIFIED_SINCE'])
    && strtotime($_SERVER['HTTP_IF_MODIFIED_SINCE']) >= (time() - 86400)
) {
    http_response_code(304);
    exit;
}

// 9. HTTP Range 处理（断点续传 / 分段请求）
//    浏览器加载大图 / 视频时会发 Range: bytes=start-end 头
$isRange = false;
$rangeStart = 0;
$rangeEnd = $fileSize > 0 ? $fileSize - 1 : 0;
if ($fileSize > 0 && isset($_SERVER['HTTP_RANGE']) && is_string($_SERVER['HTTP_RANGE'])) {
    $range = $_SERVER['HTTP_RANGE'];
    if (preg_match('/^bytes=(\d*)-(\d*)$/', $range, $m)) {
        $start = $m[1] === '' ? null : (int)$m[1];
        $end   = $m[2] === '' ? null : (int)$m[2];
        $total = $fileSize;
        if ($start === null && $end !== null) {
            // bytes=-500 → 最后 500 字节
            $start = max(0, $total - $end);
            $end   = $total - 1;
        } elseif ($start !== null && $end === null) {
            // bytes=1000- → 从 1000 到末尾
            $end = $total - 1;
        }
        if ($start !== null && $end !== null && $start <= $end && $start < $total) {
            $end = min($end, $total - 1);
            $isRange = true;
            $rangeStart = $start;
            $rangeEnd = $end;
        }
    }
}

// 10. 发送响应头
header('Content-Type: ' . $mime);
if ($isRange) {
    http_response_code(206);
    header('Content-Range: bytes ' . $rangeStart . '-' . $rangeEnd . '/' . $fileSize);
    header('Content-Length: ' . ($rangeEnd - $rangeStart + 1));
} else {
    http_response_code(200);
    if ($fileSize > 0) header('Content-Length: ' . $fileSize);
}

// 11. 清理输出缓冲，确保 body 干净
while (ob_get_level() > 0) { @ob_end_clean(); }
@set_time_limit(0);
@ini_set('zlib.output_compression', '0'); // Range 响应不允许 gzip（长度会变）

// 12. 流式输出（Range 模式下需要跳过 rangeStart 字节）
$streamFn = $drv->stream($relPath);
if (!$streamFn || !is_callable($streamFn)) {
    http_response_code(500);
    exit('Stream unavailable');
}

// 本地文件存储：直接用 fopen + fseek 实现零拷贝 Range（更高效，内存≈0）
// R2 存储：通过 SDK 流代理（S3 流完整 body，PHP 端再按 Range 切片输出）
if ($storageType === 'local' && $drv instanceof LocalStorage) {
    // STORAGE_LOCAL_ROOT 是 LocalStorage 构造时传入的根目录，与 $drv->root 一致
    $absPath = rtrim(str_replace('\\', '/', STORAGE_LOCAL_ROOT), '/') . '/' . $relPath;
    $fp = @fopen($absPath, 'rb');
    if (!$fp) {
        http_response_code(500);
        exit('Open failed');
    }
    if ($isRange) fseek($fp, $rangeStart, SEEK_SET);
    $remaining = $isRange ? ($rangeEnd - $rangeStart + 1) : $fileSize;
    while ($remaining > 0 && !feof($fp)) {
        $chunk = $remaining > 65536 ? 65536 : $remaining;
        $data = fread($fp, $chunk);
        if ($data === false) break;
        echo $data;
        $remaining -= strlen($data);
        if (connection_status() !== CONNECTION_NORMAL) break;
        @flush();
    }
    fclose($fp);
} else {
    // R2 或其他：完整流已拿到 body（S3 SDK stream() 返回的是完整 body 闭包）
    // 对于 Range：我们先把需要跳过的字节读掉丢弃，再读指定长度输出
    // （注：更高效的做法是在 R2 GetObject 中加 Range header，但 stream() 接口没暴露；
    //   对图片展示影响不大，图片一般几十 KB~几 MB，整体读内存消耗可接受。）
    ob_start();
    call_user_func($streamFn);
    $body = ob_get_clean();
    if ($isRange) {
        $body = substr($body, $rangeStart, $rangeEnd - $rangeStart + 1);
    }
    echo $body;
    @flush();
}
exit;
