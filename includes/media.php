<?php
/**
 * 图片上传 / 缩略图生成 / 写入 wallpapers 的辅助函数
 */

/**
 * 判断上传文件是否是 SVG（按扩展名 + finfo + 内容嗅探，三重兜底）
 */
function _is_svg_upload(array $file, string $detectedMime = ''): bool
{
    // 1) 扩展名判断
    $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
    if ($ext === 'svg' || $ext === 'svgz') return true;
    // 2) MIME 判断
    if ($detectedMime === 'image/svg+xml') return true;
    // 3) 内容嗅探：打开前 4KB 看是否有 <svg 开头 / DOCTYPE svg 等
    $tmp = $file['tmp_name'] ?? '';
    if ($tmp !== '' && is_file($tmp) && is_readable($tmp)) {
        $head = @file_get_contents($tmp, false, null, 0, 4096);
        if (is_string($head) && $head !== '') {
            $head = strtolower($head);
            if (strpos($head, '<svg') !== false || strpos($head, '<!doctype svg') !== false || strpos($head, '<?xml') !== false) {
                return true;
            }
        }
    }
    return false;
}

/**
 * 生成缩略图（保留 PNG/GIF/WEBP 透明通道，PNG 输出 PNG，GIF/WEBP 输出 PNG，JPEG 仍输出 JPEG）。失败返回 false
 * @param string $srcPath  本地绝对路径原图
 * @param int    $maxW     最大宽
 * @param int    $maxH     最大高（0 则按宽比例）
 * @param bool   $crop     是否居中裁剪到 maxW × maxH
 * @return array{bin:string,mime:string,ext:string}|false  成功返回 二进制+mime+扩展名
 */
function make_thumb_binary(string $srcPath, int $maxW = 480, int $maxH = 0, bool $crop = false)
{
    [$sw, $sh, $type] = @getimagesize($srcPath);
    if (!$sw || !$sh) return false;
    switch ($type) {
        case IMAGETYPE_JPEG: $src = @imagecreatefromjpeg($srcPath); break;
        case IMAGETYPE_PNG:  $src = @imagecreatefrompng($srcPath);  break;
        case IMAGETYPE_GIF:  $src = @imagecreatefromgif($srcPath);  break;
        case IMAGETYPE_WEBP: $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($srcPath) : false; break;
        case IMAGETYPE_BMP:  $src = function_exists('imagecreatefrombmp')  ? @imagecreatefrombmp($srcPath)  : false; break;
        default: $src = false;
    }
    if (!$src) return false;

    // 对 PNG/GIF/WEBP：如果 src 带透明，保留下来
    $hasAlpha = in_array($type, [IMAGETYPE_PNG, IMAGETYPE_GIF, IMAGETYPE_WEBP], true);
    // GIF 透明按 1-bit 调色板处理，为了缩完不糊，也走真彩+alpha 输出 PNG
    $outPng = $hasAlpha;

    if ($maxH <= 0) $maxH = (int)round($sh * $maxW / max(1, $sw));

    if ($crop) {
        $ratioSrc = $sw / $sh;
        $ratioDst = $maxW / $maxH;
        if ($ratioSrc > $ratioDst) {
            $th = $sh; $tw = (int)round($sh * $ratioDst); $sx = (int)(($sw - $tw) / 2); $sy = 0;
        } else {
            $tw = $sw; $th = (int)round($sw / $ratioDst); $sx = 0; $sy = (int)(($sh - $th) / 2);
        }
        $dst = imagecreatetruecolor($maxW, $maxH);
        if ($outPng) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefill($dst, 0, 0, $transparent);
            imagealphablending($dst, true);
        }
        imagecopyresampled($dst, $src, 0, 0, $sx, $sy, $maxW, $maxH, $tw, $th);
    } else {
        $ratio = min($maxW / $sw, $maxH / $sh);
        if ($ratio >= 1) { $ratio = 1; }
        $dw = max(1, (int)round($sw * $ratio));
        $dh = max(1, (int)round($sh * $ratio));
        $dst = imagecreatetruecolor($dw, $dh);
        if ($outPng) {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefill($dst, 0, 0, $transparent);
            imagealphablending($dst, true);
        }
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $dw, $dh, $sw, $sh);
    }

    ob_start();
    if ($outPng) {
        imagepng($dst, null, 6);
        $mime = 'image/png';
        $ext  = 'png';
    } else {
        imagejpeg($dst, null, 82);
        $mime = 'image/jpeg';
        $ext  = 'jpg';
    }
    $bin = ob_get_clean();
    imagedestroy($src);
    imagedestroy($dst);
    if (!$bin) return false;
    return ['bin' => $bin, 'mime' => $mime, 'ext' => $ext];
}

/**
 * 把一份上传文件保存到指定存储（自动按 upload_subdir 分目录 + 生成缩略图）
 * @param array  $file          $_FILES['xxx'] 单文件条目
 * @param string $storageType local / r2
 * @param int    $thumbW      缩略图最大宽（<=0 不生成缩略图）
 * @return array{ok:bool,msg:string,data:?array} 成功时 data 含 file_path, thumb_path, width, height, resolution, file_size, md5, file_format
 */
function admin_handle_upload(array $file, string $storageType = 'local', int $thumbW = 480, bool $square = false): array
{
    if (empty($file) || !is_array($file)) return ['ok'=>false,'msg'=>'未接收到文件','data'=>null];
    if (!empty($file['error'])) {
        $errMap = [
            UPLOAD_ERR_INI_SIZE   => '文件超过 php.ini 限制',
            UPLOAD_ERR_FORM_SIZE  => '文件超过表单限制',
            UPLOAD_ERR_PARTIAL  => '文件仅部分上传',
            UPLOAD_ERR_NO_FILE  => '没有文件上传',
            UPLOAD_ERR_NO_TMP_DIR => '服务器临时目录不可用',
            UPLOAD_ERR_CANT_WRITE => '写入磁盘失败',
            UPLOAD_ERR_EXTENSION => 'PHP 扩展阻止上传',
        ];
        return ['ok'=>false,'msg'=>$errMap[$file['error']] ?? ('上传错误 #' . $file['error']),'data'=>null];
    }
    if (!is_uploaded_file($file['tmp_name'])) {
        return ['ok'=>false,'msg'=>'上传来源非法','data'=>null];
    }
    $allowMime = ['image/jpeg','image/jpg','image/png','image/gif','image/webp','image/bmp','image/svg+xml'];
    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = @$finfo->file($file['tmp_name']) ?: '';

    // ========= SVG 单独处理 =========
    $isSvg = _is_svg_upload($file, $mime);
    if ($isSvg) {
        // 强制 MIME 兜底为 svg+xml（finfo 常把 svg 识别成 text/plain 或 application/xml）
        $mime = 'image/svg+xml';
        $maxSize = 5 * 1024 * 1024; // SVG 限制 5MB
        if (($file['size'] ?? 0) > $maxSize) {
            return ['ok'=>false,'msg'=>'SVG 单张图片不能超过 5MB','data'=>null];
        }
        $drv = storage($storageType);
        if ($storageType === 'r2' && ($drv instanceof R2Storage) && !$drv->isEnabled()) {
            return ['ok'=>false,'msg'=>'R2 未配置：请在 config/config.php 填写 R2_ACCOUNT_ID / R2_ACCESS_KEY / R2_SECRET_KEY','data'=>null];
        }
        // 简单读取 SVG 宽高（从 viewBox 或 width/height 属性里尝试提取，否则用默认 512×512）
        [$w, $h] = [512, 512];
        $content = @file_get_contents($file['tmp_name']);
        if (is_string($content) && $content !== '' && preg_match('/<svg[^>]*>/i', $content, $m)) {
            $tag = $m[0];
            // 1) 先看 width/height 属性
            if (preg_match('/\swidth\s*=\s*["\']?\s*(\d+(?:\.\d+)?)/i', $tag, $wm)) $w = (int)$wm[1];
            if (preg_match('/\sheight\s*=\s*["\']?\s*(\d+(?:\.\d+)?)/i', $tag, $hm)) $h = (int)$hm[1];
            // 2) 否则用 viewBox="x y w h"
            if (($w === 0 || $h === 0) && preg_match('/\sviewBox\s*=\s*["\']\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*["\']/i', $tag, $vm)) {
                $w = (int)$vm[3]; $h = (int)$vm[4];
            }
            if ($w <= 0 || $h <= 0) { $w = 512; $h = 512; }
        }
        $md5 = md5_file($file['tmp_name']) ?: md5(uniqid((string)mt_rand(),true));
        $sub = upload_subdir();
        $safeName = 'wp_' . substr($md5, 0, 10) . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.svg';
        $fileRel = 'wallpapers/' . $sub . '/' . $safeName;
        $thumbRel = 'thumbs/' . $sub . '/' . $safeName;

        // SVG 不需要缩略图；thumb 直接 copy 原图即可（矢量任意缩放）
        if (!$drv->put($fileRel, $file['tmp_name'], $mime)) {
            $err = ($drv instanceof R2Storage) ? $drv->getLastError() : '写入失败';
            return ['ok'=>false,'msg'=>'保存 SVG 失败：' . $err,'data'=>null];
        }
        // LocalStorage 的 put() 用 move_uploaded_file 会消费掉 tmp_name，所以用 putFromString 从已存文件内容再写 thumb
        $storedSize = $drv->size($fileRel);
        $fileSize = $storedSize ?: (int)($file['size'] ?? 0);
        $thumbRel = $fileRel; // SVG 直接复用（同文件）

        return [
            'ok'  => true,
            'msg' => '上传成功',
            'data' => [
                'file_path'   => $fileRel,
                'thumb_path'  => $thumbRel,
                'width'       => (int)$w,
                'height'      => (int)$h,
                'resolution'  => $w . 'x' . $h,
                'file_size'   => $fileSize,
                'md5'         => $md5,
                'file_format' => 'svg',
                'mime_type'   => $mime,
            ],
        ];
    }

    // ========= 栅格图（JPG/PNG/GIF/WEBP/BMP）走原有逻辑 =========
    if (!in_array($mime, $allowMime, true)) {
        return ['ok'=>false,'msg'=>'仅支持 JPG/PNG/GIF/WEBP/BMP/SVG 图片，当前：' . $mime,'data'=>null];
    }
    $maxSize = 30 * 1024 * 1024; // 30 MB
    if (($file['size'] ?? 0) > $maxSize) {
        return ['ok'=>false,'msg'=>'单张图片不能超过 30MB','data'=>null];
    }

    $drv = storage($storageType);
    if ($storageType === 'r2' && ($drv instanceof R2Storage) && !$drv->isEnabled()) {
        return ['ok'=>false,'msg'=>'R2 未配置：请在 config/config.php 填写 R2_ACCOUNT_ID / R2_ACCESS_KEY / R2_SECRET_KEY','data'=>null];
    }

    [$w, $h, $type] = @getimagesize($file['tmp_name']);
    if (!$w || !$h) {
        return ['ok'=>false,'msg'=>'无法识别图片尺寸','data'=>null];
    }
    $md5 = md5_file($file['tmp_name']) ?: md5(uniqid((string)mt_rand(),true));
    $formatMap = [IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png',IMAGETYPE_GIF=>'gif',IMAGETYPE_WEBP=>'webp',IMAGETYPE_BMP=>'bmp'];
    $format = $formatMap[$type] ?? 'jpg';

    $sub = upload_subdir();
    $safeName = 'wp_' . substr($md5, 0, 10) . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $format;
    $fileRel = 'wallpapers/' . $sub . '/' . $safeName;
    $thumbRel = 'thumbs/' . $sub . '/' . $safeName;

    // 1) 先生成缩略图（必须在保存原图之前，因为 LocalStorage::put() 会 move_uploaded_file 消费掉 tmp_name）
    $thumbInfo = false; // [bin, mime, ext]
    if ($thumbW > 0) {
        $thumbInfo = $square
            ? make_thumb_binary($file['tmp_name'], $thumbW, $thumbW, true)   // 1:1 正方形居中裁剪
            : make_thumb_binary($file['tmp_name'], $thumbW, 0, false);       // 等比缩放不裁剪
    }

    // 2) 保存原图（LocalStorage 会 move_uploaded_file，之后 tmp_name 不再可用）
    if (!$drv->put($fileRel, $file['tmp_name'], $mime)) {
        $err = ($drv instanceof R2Storage) ? $drv->getLastError() : '写入失败';
        return ['ok'=>false,'msg'=>'保存原图失败：' . $err,'data'=>null];
    }
    $fs = $drv->size($fileRel);
    $fileSize = $fs ?: (int)($file['size'] ?? 0);

    // 3) 保存缩略图（thumbBin 已在步骤 1 从 tmp_name 生成，不依赖 tmp_name 是否存在）
    if ($thumbInfo !== false) {
        [$thumbBin, $thumbMime, $thumbExt] = [$thumbInfo['bin'], $thumbInfo['mime'], $thumbInfo['ext']];
        // 按缩略图真实扩展名修正 thumbRel（比如 PNG 透明缩略图输出 .png）
        $curExt = strtolower(pathinfo($thumbRel, PATHINFO_EXTENSION));
        if ($curExt !== $thumbExt) {
            $thumbRel = preg_replace('/\.[^.]+$/', '.' . $thumbExt, $thumbRel);
        }
        if (!$drv->putFromString($thumbRel, $thumbBin, $thumbMime)) {
            $thumbRel = $fileRel; // 失败回退用原图
        }
    } else {
        $thumbRel = $fileRel;
    }

    return [
        'ok'  => true,
        'msg' => '上传成功',
        'data' => [
            'file_path'   => $fileRel,
            'thumb_path'  => $thumbRel,
            'width'       => (int)$w,
            'height'      => (int)$h,
            'resolution'  => $w . 'x' . $h,
            'file_size'   => $fileSize,
            'md5'         => $md5,
            'file_format' => $format,
            'mime_type'   => $mime,
        ],
    ];
}

/**
 * 下载远程图片并保存到指定存储（自动提取尺寸 + 生成缩略图）
 * 与 admin_handle_upload 返回格式一致，供 API 抓取使用
 *
 * @param string $url          远程图片 URL
 * @param string $storageType  local | r2
 * @param int    $thumbW       缩略图最大宽
 * @return array{ok:bool,msg:string,data:?array}
 */
function admin_handle_remote_image(string $url, string $storageType = 'local', int $thumbW = 480): array
{
    if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
        return ['ok'=>false,'msg'=>'远程图片 URL 不合法','data'=>null];
    }

    $drv = storage($storageType);
    if ($storageType === 'r2' && ($drv instanceof R2Storage) && !$drv->isEnabled()) {
        return ['ok'=>false,'msg'=>'R2 未配置或不可用','data'=>null];
    }

    // 1) 下载远程图片到临时文件
    $tmpFile = tempnam(sys_get_temp_dir(), 'wpremote_');
    if (!$tmpFile) {
        return ['ok'=>false,'msg'=>'无法创建临时文件','data'=>null];
    }

    $fp = @fopen($tmpFile, 'wb');
    if (!$fp) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'无法打开临时文件写入','data'=>null];
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_FILE           => $fp,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_USERAGENT      => 'Wallpaper.Fan Importer/1.0',
    ]);
    $ok = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);
    fclose($fp);

    if (!$ok || $httpCode >= 400) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'下载失败：HTTP ' . $httpCode . ($curlErr ? ' (' . $curlErr . ')' : ''),'data'=>null];
    }

    // 2) 校验文件大小 & MIME
    $fileSize = (int)filesize($tmpFile);
    if ($fileSize <= 0) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'下载的文件为空','data'=>null];
    }
    if ($fileSize > 30 * 1024 * 1024) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'图片超过 30MB 限制','data'=>null];
    }

    $finfo = new finfo(FILEINFO_MIME_TYPE);
    $mime = @$finfo->file($tmpFile) ?: '';
    $allowMime = ['image/jpeg','image/jpg','image/png','image/gif','image/webp','image/bmp'];
    // 远程图片也接受 SVG（常见 MIME：image/svg+xml / application/xml）
    $ext = strtolower(pathinfo(parse_url($url, PHP_URL_PATH) ?? '', PATHINFO_EXTENSION));
    $isSvg = $ext === 'svg' || $ext === 'svgz' || $mime === 'image/svg+xml';
    if ($isSvg) {
        $mime = 'image/svg+xml';
        $maxSize = 5 * 1024 * 1024;
        if ($fileSize > $maxSize) {
            @unlink($tmpFile);
            return ['ok'=>false,'msg'=>'SVG 超过 5MB 限制','data'=>null];
        }
        $w = $h = 512;
        $content = @file_get_contents($tmpFile);
        if (is_string($content) && $content !== '' && preg_match('/<svg[^>]*>/i', $content, $m)) {
            $tag = $m[0];
            if (preg_match('/\swidth\s*=\s*["\']?\s*(\d+(?:\.\d+)?)/i', $tag, $wm)) $w = (int)$wm[1];
            if (preg_match('/\sheight\s*=\s*["\']?\s*(\d+(?:\.\d+)?)/i', $tag, $hm)) $h = (int)$hm[1];
            if (($w === 0 || $h === 0) && preg_match('/\sviewBox\s*=\s*["\']\s*([\d.]+)\s+([\d.]+)\s+([\d.]+)\s+([\d.]+)\s*["\']/i', $tag, $vm)) {
                $w = (int)$vm[3]; $h = (int)$vm[4];
            }
            if ($w <= 0 || $h <= 0) { $w = 512; $h = 512; }
        }
        $md5 = md5_file($tmpFile) ?: md5(uniqid((string)mt_rand(), true));
        $format = 'svg';
        $sub = upload_subdir();
        $safeName = 'wp_' . substr($md5, 0, 10) . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.svg';
        $fileRel = 'wallpapers/' . $sub . '/' . $safeName;
        $thumbRel = 'thumbs/' . $sub . '/' . $safeName;
        if (!$drv->put($fileRel, $tmpFile, $mime)) {
            $err = ($drv instanceof R2Storage) ? $drv->getLastError() : '写入失败';
            @unlink($tmpFile);
            return ['ok'=>false,'msg'=>'保存 SVG 原图失败：' . $err,'data'=>null];
        }
        $storedSize = $drv->size($fileRel);
        if ($storedSize > 0) $fileSize = $storedSize;
        $thumbRel = $fileRel; // SVG 直接复用（矢量任意缩放）
        @unlink($tmpFile);
        return [
            'ok'  => true,
            'msg' => '下载成功',
            'data' => [
                'file_path'   => $fileRel,
                'thumb_path'  => $thumbRel,
                'width'       => (int)$w,
                'height'      => (int)$h,
                'resolution'  => $w . 'x' . $h,
                'file_size'   => $fileSize,
                'md5'         => $md5,
                'file_format' => $format,
                'mime_type'   => $mime,
            ],
        ];
    }
    if (!in_array($mime, $allowMime, true)) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'非支持的图片格式：' . $mime,'data'=>null];
    }

    // 3) 提取尺寸 & MD5
    [$w, $h, $type] = @getimagesize($tmpFile);
    if (!$w || !$h) {
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'无法识别图片尺寸','data'=>null];
    }
    $md5 = md5_file($tmpFile) ?: md5(uniqid((string)mt_rand(), true));
    $formatMap = [IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png',IMAGETYPE_GIF=>'gif',IMAGETYPE_WEBP=>'webp',IMAGETYPE_BMP=>'bmp'];
    $format = $formatMap[$type] ?? 'jpg';

    // 4) 生成存储路径
    $sub = upload_subdir();
    $safeName = 'wp_' . substr($md5, 0, 10) . '_' . substr(bin2hex(random_bytes(4)), 0, 8) . '.' . $format;
    $fileRel = 'wallpapers/' . $sub . '/' . $safeName;
    $thumbRel = 'thumbs/' . $sub . '/' . $safeName;

    // 5) 保存原图
    if (!$drv->put($fileRel, $tmpFile, $mime)) {
        $err = ($drv instanceof R2Storage) ? $drv->getLastError() : '写入失败';
        @unlink($tmpFile);
        return ['ok'=>false,'msg'=>'保存原图失败：' . $err,'data'=>null];
    }
    $storedSize = $drv->size($fileRel);
    if ($storedSize > 0) $fileSize = $storedSize;

    // 6) 生成并保存缩略图
    $thumbInfo = make_thumb_binary($tmpFile, $thumbW, 0, false);
    if ($thumbInfo !== false) {
        [$thumbBin, $thumbMime, $thumbExt] = [$thumbInfo['bin'], $thumbInfo['mime'], $thumbInfo['ext']];
        if (strtolower(pathinfo($thumbRel, PATHINFO_EXTENSION)) !== $thumbExt) {
            $thumbRel = preg_replace('/\.[^.]+$/', '.' . $thumbExt, $thumbRel);
        }
        if (!$drv->putFromString($thumbRel, $thumbBin, $thumbMime)) {
            $thumbRel = $fileRel;
        }
    } else {
        $thumbRel = $fileRel;
    }

    @unlink($tmpFile);

    return [
        'ok'  => true,
        'msg' => '下载成功',
        'data' => [
            'file_path'   => $fileRel,
            'thumb_path'  => $thumbRel,
            'width'       => (int)$w,
            'height'      => (int)$h,
            'resolution'  => $w . 'x' . $h,
            'file_size'   => $fileSize,
            'md5'         => $md5,
            'file_format' => $format,
            'mime_type'   => $mime,
        ],
    ];
}
