<?php
/**
 * libsodium 加密辅助：用于 settings 表中敏感字段（如 R2 Secret Key）的加密存储
 *
 * 依赖：PHP sodium 扩展（php.ini 取消 ;extension=sodium 注释）
 * 算法：crypto_secretbox（XSalsa20 + Poly1305），key=32B、nonce=24B
 * 存储格式：base64( nonce(24B) || ciphertext_with_mac )，可直存 TEXT 字段
 *
 * APP_KEY 来源：config/app_key.generated.php（首次调用自动生成 32 字节随机密钥）
 *              该文件已加入 .gitignore，丢失后已加密的字段无法解密，需重新填写
 */

/**
 * 获取 APP_KEY（32 字节二进制）。首次调用若 generated 文件不存在则自动生成。
 * 文件位置：config/app_key.generated.php（已加入 .gitignore）
 * @return string 32 字节二进制密钥；sodium 不可用或生成失败时返回空串（绝不抛异常）
 */
function app_key(): string
{
    static $key = null;
    if ($key !== null) return $key; // 注意：空串首次写入后也会命中此行，需用 sentinel

    // sodium 扩展未启用：直接返回空串，调用方据此走降级逻辑
    if (!function_exists('sodium_crypto_secretbox') || !defined('SODIUM_CRYPTO_SECRETBOX_KEYBYTES')) {
        return '';
    }

    $file = __DIR__ . '/../config/app_key.generated.php';
    if (is_file($file)) {
        $content = @file_get_contents($file);
        if ($content !== false && preg_match("/define\\(\\s*['\"]APP_KEY['\"]\\s*,\\s*['\"]([0-9a-fA-F]{64})['\"]\\s*\\)/", $content, $m)) {
            $bin = @hex2bin($m[1]);
            if ($bin !== false && strlen($bin) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
                $key = $bin;
                return $key;
            }
        }
    }

    // 生成新密钥（32 字节随机），写文件
    try {
        $newBin = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    } catch (Throwable $e) {
        return '';
    }
    $hex = bin2hex($newBin);
    $php = "<?php\n"
         . "// 自动生成于 " . date('Y-m-d H:i:s') . "\n"
         . "// libsodium APP_KEY（32 字节 hex），请勿提交到仓库\n"
         . "// 一旦丢失，已加密的 Secret Key 将无法解密，需重新填写\n"
         . "define('APP_KEY', '" . $hex . "');\n";
    // LOCK_EX 防并发截断；Windows 下 chmod 无效但不报错，Linux 下生效
    if (@file_put_contents($file, $php, LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
    $key = $newBin;
    return $key;
}

/**
 * 加密明文为可直存 TEXT 的字符串
 * 格式：base64( nonce(24B) || ciphertext_with_mac )
 * @param string $plaintext 明文
 * @return string 密文（base64）；失败返回空串（不抛异常）
 */
function setting_encrypt(string $plaintext): string
{
    if ($plaintext === '') return '';
    if (!function_exists('sodium_crypto_secretbox') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) return '';
    $key = app_key();
    if ($key === '') return '';
    try {
        $nonce  = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); // 24
        $cipher = sodium_crypto_secretbox($plaintext, $nonce, $key);
        return base64_encode($nonce . $cipher);
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * 解密 setting_encrypt() 输出的字符串
 * @param string $b64 密文（base64）
 * @return string 明文；失败（密钥丢失、密文损坏、sodium 未启用）一律返回空串
 */
function setting_decrypt(string $b64): string
{
    if ($b64 === '') return '';
    if (!function_exists('sodium_crypto_secretbox') || !defined('SODIUM_CRYPTO_SECRETBOX_NONCEBYTES')) return '';
    $key = app_key();
    if ($key === '') return '';
    try {
        $raw = base64_decode($b64, true);
        if ($raw === false) return '';
        if (strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) return '';
        $nonce  = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain  = sodium_crypto_secretbox_open($cipher, $nonce, $key);
        return $plain === false ? '' : $plain;
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * 读取 settings 表中加密字段并解密
 * @param string $key     settings 表的 key
 * @param string $default 解密失败时返回的默认值
 * @return string 明文
 */
function setting_get_secret(string $key, string $default = ''): string
{
    $cipher = setting($key, '');
    if ($cipher === '') return $default;
    $plain = setting_decrypt($cipher);
    return $plain !== '' ? $plain : $default;
}
