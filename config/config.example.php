<?php
/**
 * Wallpaper.Fan 全局配置（模板）
 *
 * 使用方法：
 *   1. 复制本文件为 config/config.php （cp config/config.example.php config/config.php）
 *   2. 修改下方带【必改】标记的常量
 *   3. config.php 已加入 .gitignore，不会被提交，你的真实凭据永远留在本地
 *
 * 切换本地存储 / Cloudflare R2 只需修改本文件常量，模板零改动。
 */

// ===================== 站点 =====================
const SITE_NAME   = 'Wallpaper.Fan';
const SITE_SLOGAN = '高清壁纸，每日更新';
const PER_PAGE    = 24;                        // 列表每页数量（桌面）

// 多域名支持：列出所有允许的域名（第一个为默认域名，未匹配时回退到此）
// 会根据当前访问的域名自动切换 SITE_URL，确保链接始终指向当前域名
const SITE_URLS = [
    'http://localhost',            // 【必改】换成你的正式域名，如 https://example.com
    'http://localhost:8000',
    // 'https://www.example.com',   // 其他域名继续往下加
];

// 根据当前请求的协议+域名 动态生成 SITE_URL
$_scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'
    || ($_SERVER['SERVER_PORT'] ?? '') == '443'
    || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') ? 'https' : 'http';
$_host  = $_SERVER['HTTP_HOST'] ?? '';
$_current = $_scheme . '://' . $_host;
define('SITE_URL', in_array($_current, SITE_URLS, true) ? $_current : SITE_URLS[0]);

// ===================== 数据库 =====================
const DB_HOST    = '127.0.0.1';
const DB_PORT    = 3306;
const DB_NAME    = 'wallpaper_fan';            // 【必改】数据库名
const DB_USER    = 'wallpaper_fan';            // 【必改】数据库用户名
const DB_PASS    = '';                         // 【必改】数据库密码，切勿提交到仓库
const DB_CHARSET = 'utf8mb4';

// ===================== 存储（local / r2 按壁纸粒度各自配置，本文件是默认与凭据）=====================
// 本地存储：Nginx 直接静态服务 uploads 目录
// 自动跟随 SITE_URL，多域名时本地图片地址也用当前域名
const STORAGE_LOCAL_ROOT   = __DIR__ . '/../uploads';                     // 本地磁盘根（下载用）
define('STORAGE_LOCAL_BASE_URL', SITE_URL . '/uploads');                 // 本地静态访问基址

// Cloudflare R2 凭据
// 注意：以下常量仅作为【兜底默认值】。生产环境建议在 后台 → 系统设置 → ☁ Cloudflare R2 配置 面板填写。
// 后台填写的值会存入 settings 表并覆盖本文件常量；R2_SECRET_KEY 在数据库中用 libsodium 加密存储。
// 参考：Cloudflare Dashboard → R2 → Account ID；Manage R2 API Tokens → 创建（编辑权限）
const R2_ACCOUNT_ID = '';       // 兜底默认值，后台可覆盖
const R2_ACCESS_KEY = '';       // 兜底默认值，后台可覆盖
const R2_SECRET_KEY = '';       // 兜底默认值，后台可覆盖（数据库中加密存储）
const R2_BUCKET     = 'wallpaper-fan';  // 兜底默认值，后台可覆盖
const R2_ENDPOINT   = '';       // 兜底默认值，后台可覆盖
const STORAGE_R2_BASE_URL = ''; // 兜底默认值，后台可覆盖

// 上传子目录按年月分（避免单目录文件过多）
function upload_subdir(): string
{
    return date('Ym');
}

// 默认存储类型（后台上传/导入时的默认选项，可在设置页改）
const DEFAULT_STORAGE_TYPE = 'local';   // local | r2

// ===================== 后台 =====================
const ADMIN_SESSION_NAME  = 'wp_admin_session';  // session 名
const ADMIN_SESSION_TTL   = 7200;         // 登录有效秒（2h）
const ADMIN_LOGIN_ATTEMPTS = 5;           // 连续失败多少次后临时锁定
const ADMIN_LOCK_TTL      = 900;          // 锁定秒（15min）

// 后台秘密入口：访问 /admin/ 任何页面必须带 ?k=xxx 或携带对应的 cookie
// 留空则不启用（行为和普通一样）；填了之后不带 key 直接 404，别人猜不到后台
// 用法：第一次用 /admin/login.php?k=你的密码 访问，之后浏览器记住 cookie 自动放行
const ADMIN_GATE_KEY = '';  // 【建议修改】设置一个随机密钥，如 'm7k9x2ab'，启用后台隐藏入口

// ===================== 时区 / 调试 =====================
date_default_timezone_set('Asia/Shanghai');
if (!defined('DEBUG')) {
    define('DEBUG', false);                                                 // 生产环境关闭调试
}
if (DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(0);
    ini_set('display_errors', '0');
}

// ===================== Composer 自动加载（vendor 存在才启用）=====================
$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
    require_once $autoload;
}
