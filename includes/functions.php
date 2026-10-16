<?php
/**
 * Wallpaper.Fan 核心函数库
 * 全部基于 PDO 预备语句，所有用户输入走 ? 占位。
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/crypto.php'; // libsodium 加密辅助（R2 Secret Key 等敏感字段）

/* ====================================================================
 * 存储抽象（切换 local / r2 的唯一出口）
 * ==================================================================== */
// 统一 require 存储层
require_once __DIR__ . '/storage/StorageInterface.php';
require_once __DIR__ . '/storage/LocalStorage.php';
require_once __DIR__ . '/storage/R2Storage.php';

// 广告系统
require_once __DIR__ . '/ads.php';

/**
 * Storage 工厂：按类型返回 StorageInterface 实例（静态缓存，同请求复用连接）
 * 优先从 settings 表读取配置；settings 表无值时用 config.php 常量兜底。
 * @param string $type local | r2
 * @return StorageInterface
 */
function storage(string $type = 'local'): StorageInterface
{
    static $pool = [];
    $type = strtolower($type);
    if (isset($pool[$type])) return $pool[$type];

    if ($type === 'r2') {
        // setting() 第三参数 = 兜底默认值（config.php 常量）；DB 中无值时回退常量
        // Secret Key 在 DB 中加密存储，用 setting_get_secret() 解密读取
        $pool[$type] = new R2Storage([
            'account_id' => setting('r2_account_id', R2_ACCOUNT_ID),
            'access_key' => setting('r2_access_key', R2_ACCESS_KEY),
            'secret_key' => setting_get_secret('r2_secret_key', R2_SECRET_KEY),
            'bucket'     => setting('r2_bucket',     R2_BUCKET),
            'endpoint'   => setting('r2_endpoint',   R2_ENDPOINT),
            'public_url' => setting('r2_public_url', STORAGE_R2_BASE_URL),
            'api_token'  => setting_get_secret('r2_api_token', ''),
        ]);
    } else {
        $pool[$type] = new LocalStorage(STORAGE_LOCAL_ROOT, STORAGE_LOCAL_BASE_URL);
    }
    return $pool[$type];
}

/**
 * 资源 URL：所有模板输出图片的唯一出口。
 * 【安全改造】统一生成带 HMAC 签名的代理 URL，不再暴露真实存储路径（防遍历/伪造）。
 * 真实文件由 file.php 代理脚本验证签名后流式输出。
 *
 * @param string $path         相对存储基址的路径（如 wallpapers/202608/foo.jpg）
 * @param string $storage_type local | r2
 */
function asset_url(string $path, string $storage_type = 'local'): string
{
    $path = ltrim($path, '/');
    if ($path === '') {
        return SITE_URL . '/assets/img/placeholder.svg';
    }
    // 全部走加密代理入口：签名 URL → file.php 验证 → 流式输出
    $proxy = proxy_url($path, $storage_type, 0); // ttl=0 永久有效（仅防遍历，图片本身是公开资源）
    if ($proxy !== '') return $proxy;
    // 代理失败兜底（几乎不会走到）：走旧格式，但仍通过 proxy_url 的 base64 层掩盖
    return SITE_URL . '/assets/img/placeholder.svg';
}

/** 卡片缩略图 URL（缩略图优先，无则回退原图） */
function wallpaper_image_url(array $w): string
{
    $path = !empty($w['thumb_path']) ? $w['thumb_path'] : ($w['file_path'] ?? '');
    return asset_url($path, $w['storage_type'] ?? 'local');
}

/** 壁纸原图 URL */
function wallpaper_full_url(array $w): string
{
    return asset_url($w['file_path'] ?? '', $w['storage_type'] ?? 'local');
}

/** 分类封面 URL */
function category_cover_url(array $c): string
{
    if (empty($c['cover_path'])) {
        return SITE_URL . '/assets/img/placeholder.svg';
    }
    return asset_url($c['cover_path'], $c['cover_storage'] ?? 'local');
}

/** 分类图标 URL */
function category_icon_url(array $c): string
{
    if (empty($c['icon_path'])) {
        return '';
    }
    return asset_url($c['icon_path'], $c['icon_storage'] ?? 'local');
}

/* ====================================================================
 * 文件代理：签名 URL（隐藏真实存储路径，防遍历/伪造）
 * ==================================================================== */

/**
 * 代理 URL 密钥（优先用 libsodium APP_KEY，不存在时用 hash 版本兜底）
 * 32 字节二进制，用于 HMAC-SHA256 签名
 */
function proxy_sign_key(): string
{
    static $key = null;
    if ($key !== null) return $key;
    $k = app_key(); // 32 字节二进制或空串
    if ($k === '' || strlen($k) !== 32) {
        // sodium 不可用时兜底：用 config.php 中的 SITE_NAME + 路径哈希
        $k = hash('sha256', (SITE_NAME ?? 'wallpaper') . '::proxy::' . __DIR__, true);
    }
    $key = $k;
    return $key;
}

/**
 * base64url 编码（URL 安全，无 = 填充）
 */
function b64url_encode(string $bin): string
{
    return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
}

/**
 * base64url 解码
 */
function b64url_decode(string $s): string
{
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $r = base64_decode($s, true);
    return $r === false ? '' : $r;
}

/**
 * 生成文件代理 URL 签名
 * @param string $storageType  local | r2
 * @param string $relPath      相对存储路径（normalize_path 后）
 * @param int    $expireAt     过期 Unix 时间戳；0=不过期（壁纸永久图用这个）
 * @return string 16 字节 hex 签名
 */
function proxy_sign(string $storageType, string $relPath, int $expireAt): string
{
    $msg = $storageType . '|' . $relPath . '|' . $expireAt;
    $mac = hash_hmac('sha256', $msg, proxy_sign_key(), true);
    return substr(bin2hex($mac), 0, 16); // 16 hex chars = 64 bit 安全强度，够防伪造
}

/**
 * 验证代理签名
 */
function proxy_verify(string $storageType, string $relPath, int $expireAt, string $sign): bool
{
    if ($sign === '' || strlen($sign) !== 16) return false;
    $expected = proxy_sign($storageType, $relPath, $expireAt);
    // 时序安全比较
    if (function_exists('hash_equals')) {
        return hash_equals($expected, $sign);
    }
    return $expected === $sign;
}

/**
 * 生成加密代理 URL（替换原 storage()->publicUrl() 的直接暴露）
 * 前端所有 <img src>、背景图、下载链接都走这个出口。
 *
 * @param string $relPath      相对存储路径
 * @param string $storageType  local | r2
 * @param int    $ttlSec       链接有效秒数；默认 0=永久有效（壁纸图片本就公开，主要防路径遍历）
 * @return string              /file.php?st=local&p=xxx&e=0&s=xxx （或伪静态 /file/...）
 */
function proxy_url(string $relPath, string $storageType = 'local', int $ttlSec = 0): string
{
    $relPath = normalize_path($relPath);
    if ($relPath === '') return '';
    $storageType = strtolower($storageType);
    $expireAt = $ttlSec > 0 ? (time() + $ttlSec) : 0;
    $p  = b64url_encode($relPath);
    $s  = proxy_sign($storageType, $relPath, $expireAt);
    $qs = http_build_query([
        'st' => $storageType,
        'p'  => $p,
        'e'  => $expireAt,
        's'  => $s,
    ]);
    return SITE_URL . '/file.php?' . $qs;
}

/**
 * 从代理 URL 的 query 参数解析并校验出真实 (storageType, relPath)
 * 校验失败返回 [null, null]
 * @return array{0:?string, 1:?string}
 */
function proxy_parse(array $get): array
{
    $st = isset($get['st']) ? strtolower((string)$get['st']) : '';
    $p  = isset($get['p'])  ? (string)$get['p']  : '';
    $e  = isset($get['e'])  ? (int)$get['e']     : 0;
    $s  = isset($get['s'])  ? (string)$get['s']  : '';
    if (!in_array($st, ['local', 'r2'], true)) return [null, null];
    if ($p === '' || $s === '') return [null, null];
    $relPath = b64url_decode($p);
    if ($relPath === '') return [null, null];
    $relPath = normalize_path($relPath);
    if ($relPath === '') return [null, null];
    if (!proxy_verify($st, $relPath, $e, $s)) return [null, null];
    if ($e > 0 && time() > $e) return [null, null]; // 过期
    return [$st, $relPath];
}

/* ====================================================================
 * 分类查询
 * ==================================================================== */

function get_categories(int $status = 1): array
{
    // 动态计算 wallpaper_count（status='published'），避免缓存值过期
    $sql = "SELECT c.*, COALESCE(w.cnt, 0) AS wallpaper_count
            FROM categories c
            LEFT JOIN (
                SELECT category_id, COUNT(*) AS cnt
                FROM wallpapers
                WHERE status = 'published'
                GROUP BY category_id
            ) w ON w.category_id = c.id
            WHERE c.status = ?
            ORDER BY c.sort DESC, c.id ASC";
    $stmt = db()->prepare($sql);
    $stmt->execute([$status]);
    return $stmt->fetchAll();
}

function get_category_by_slug(string $slug): ?array
{
    // 动态计算 wallpaper_count
    $sql = "SELECT c.*, COALESCE(w.cnt, 0) AS wallpaper_count
            FROM categories c
            LEFT JOIN (
                SELECT category_id, COUNT(*) AS cnt
                FROM wallpapers
                WHERE status = 'published'
                GROUP BY category_id
            ) w ON w.category_id = c.id
            WHERE c.slug = ?
            LIMIT 1";
    $stmt = db()->prepare($sql);
    $stmt->execute([$slug]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_category(int $id): ?array
{
    $stmt = db()->prepare('SELECT * FROM categories WHERE id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/* ====================================================================
 * 壁纸查询
 * ==================================================================== */

/**
 * 壁纸列表（带筛选/排序/分页）
 * @return array{items:array,total:int,page:int,perPage:int,totalPages:int}
 */
function get_wallpapers(int $page = 1, int $perPage = PER_PAGE, array $filters = []): array
{
    $page    = max(1, $page);
    $perPage = max(1, $perPage);

    $where  = ['w.status = ?'];
    $params = ['published'];

    if (!empty($filters['category_id'])) {
        $where[]  = 'w.category_id = ?';
        $params[] = (int)$filters['category_id'];
    }
    if (isset($filters['is_hot']) && $filters['is_hot']) {
        $where[]  = 'w.is_hot = 1';
    }
    if (isset($filters['is_featured']) && $filters['is_featured']) {
        $where[]  = 'w.is_featured = 1';
    }
    if (!empty($filters['tag_id'])) {
        $where[]  = 'w.id IN (SELECT wallpaper_id FROM wallpaper_tags WHERE tag_id = ?)';
        $params[] = (int)$filters['tag_id'];
    }

    $order = 'w.created_at DESC';
    if (($filters['order'] ?? '') === 'hot')        $order = 'w.view_count DESC, w.download_count DESC';
    if (($filters['order'] ?? '') === 'download')   $order = 'w.download_count DESC';
    if (($filters['order'] ?? '') === 'new')        $order = 'w.created_at DESC';

    $whereSql = implode(' AND ', $where);

    // 总数
    $countSql = "SELECT COUNT(*) FROM wallpapers w WHERE {$whereSql}";
    $stmt = db()->prepare($countSql);
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    // 分页数据
    $offset = ($page - 1) * $perPage;
    $dataSql = "SELECT w.*, c.name AS category_name, c.slug AS category_slug
                FROM wallpapers w
                LEFT JOIN categories c ON c.id = w.category_id
                WHERE {$whereSql}
                ORDER BY {$order}
                LIMIT {$offset}, {$perPage}";
    $stmt = db()->prepare($dataSql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    return [
        'items'      => $items,
        'total'      => $total,
        'page'       => $page,
        'perPage'    => $perPage,
        'totalPages' => $perPage > 0 ? (int)ceil($total / $perPage) : 1,
    ];
}

function get_wallpaper(int $id): ?array
{
    $stmt = db()->prepare('SELECT w.*, c.name AS category_name, c.slug AS category_slug
                           FROM wallpapers w
                           LEFT JOIN categories c ON c.id = w.category_id
                           WHERE w.id = ? LIMIT 1');
    $stmt->execute([$id]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function get_wallpaper_by_slug(string $slug): ?array
{
    $stmt = db()->prepare('SELECT w.*, c.name AS category_name, c.slug AS category_slug
                           FROM wallpapers w
                           LEFT JOIN categories c ON c.id = w.category_id
                           WHERE w.slug = ? AND w.status = ? LIMIT 1');
    $stmt->execute([$slug, 'published']);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** 相关推荐：同分类优先，不足补热门 */
function get_related(int $id, int $categoryId, int $limit = 8): array
{
    $stmt = db()->prepare('SELECT w.*, c.name AS category_name, c.slug AS category_slug
                           FROM wallpapers w
                           LEFT JOIN categories c ON c.id = w.category_id
                           WHERE w.category_id = ? AND w.id != ? AND w.status = ?
                           ORDER BY w.download_count DESC, w.view_count DESC
                           LIMIT ?');
    $stmt->bindValue(1, $categoryId, PDO::PARAM_INT);
    $stmt->bindValue(2, $id, PDO::PARAM_INT);
    $stmt->bindValue(3, 'published', PDO::PARAM_STR);
    $stmt->bindValue(4, $limit, PDO::PARAM_INT);
    $stmt->execute();
    $rows = $stmt->fetchAll();

    if (count($rows) < $limit) {
        $need = $limit - count($rows);
        $ids  = array_merge([$id], array_column($rows, 'id'));
        $in   = implode(',', array_fill(0, count($ids), '?'));
        $stmt = db()->prepare("SELECT w.*, c.name AS category_name, c.slug AS category_slug
                               FROM wallpapers w
                               LEFT JOIN categories c ON c.id = w.category_id
                               WHERE w.id NOT IN ($in) AND w.status = ?
                               ORDER BY w.download_count DESC LIMIT ?");
        foreach ($ids as $k => $v) $stmt->bindValue($k + 1, (int)$v, PDO::PARAM_INT);
        $stmt->bindValue(count($ids) + 1, 'published', PDO::PARAM_STR);
        $stmt->bindValue(count($ids) + 2, $need, PDO::PARAM_INT);
        $stmt->execute();
        $rows = array_merge($rows, $stmt->fetchAll());
    }
    return $rows;
}

function search_wallpapers(string $q, int $page = 1, int $perPage = PER_PAGE): array
{
    $page    = max(1, $page);
    $perPage = max(1, $perPage);

    // 空格分词：支持「风景 4K」这类多关键词（AND 关系）
    $words = array_values(array_filter(preg_split('/\s+/u', trim($q)), function ($s) { return $s !== ''; }));
    if (!$words) {
        return ['items' => [], 'total' => 0, 'page' => $page, 'perPage' => $perPage, 'totalPages' => 1];
    }

    // 每个词匹配：标题 / 描述 / 标签名 / 分类名
    $whereParts = [];
    $params = ['published'];
    foreach ($words as $w) {
        $like = '%' . $w . '%';
        $params[] = $like; $params[] = $like; $params[] = $like; $params[] = $like;
        $whereParts[] = '(w.title LIKE ? OR w.description LIKE ? OR c.name LIKE ? OR t.name LIKE ?)';
    }
    $where = 'w.status = ? AND (' . implode(' AND ', $whereParts) . ')';

    // 计数（DISTINCT 防止标签 join 产生重复行）
    $countSql = "SELECT COUNT(DISTINCT w.id) FROM wallpapers w
                 LEFT JOIN categories c ON c.id = w.category_id
                 LEFT JOIN wallpaper_tags wt ON wt.wallpaper_id = w.id
                 LEFT JOIN tags t ON t.id = wt.tag_id
                 WHERE {$where}";
    $stmt = db()->prepare($countSql);
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    // 查询（DISTINCT 防止标签 join 产生重复行）
    $offset = ($page - 1) * $perPage;
    $dataSql = "SELECT DISTINCT w.*, c.name AS category_name, c.slug AS category_slug
                FROM wallpapers w
                LEFT JOIN categories c ON c.id = w.category_id
                LEFT JOIN wallpaper_tags wt ON wt.wallpaper_id = w.id
                LEFT JOIN tags t ON t.id = wt.tag_id
                WHERE {$where}
                ORDER BY w.download_count DESC, w.created_at DESC
                LIMIT {$offset}, {$perPage}";
    $stmt = db()->prepare($dataSql);
    $stmt->execute($params);
    $items = $stmt->fetchAll();

    return [
        'items'      => $items,
        'total'      => $total,
        'page'       => $page,
        'perPage'    => $perPage,
        'totalPages' => $perPage > 0 ? (int)ceil($total / $perPage) : 1,
    ];
}

function get_hot_wallpapers(int $limit = 8): array
{
    $stmt = db()->prepare('SELECT w.*, c.name AS category_name, c.slug AS category_slug
                           FROM wallpapers w
                           LEFT JOIN categories c ON c.id = w.category_id
                           WHERE w.status = ? AND w.is_hot = 1
                           ORDER BY w.download_count DESC LIMIT ?');
    $stmt->bindValue(1, 'published', PDO::PARAM_STR);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

function get_featured_wallpapers(int $limit = 8): array
{
    $stmt = db()->prepare('SELECT w.*, c.name AS category_name, c.slug AS category_slug
                           FROM wallpapers w
                           LEFT JOIN categories c ON c.id = w.category_id
                           WHERE w.status = ? AND w.is_featured = 1
                           ORDER BY w.sort DESC, w.id DESC LIMIT ?');
    $stmt->bindValue(1, 'published', PDO::PARAM_STR);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}

/**
 * 用最新壁纸补足列表到指定数量（避免精选/热门数量不足时布局出现空位）
 */
function top_up(array $items, int $limit): array
{
    if (count($items) >= $limit) return array_slice($items, 0, $limit);
    $have = array_map('intval', array_column($items, 'id'));
    $pool = get_wallpapers(1, max($limit * 3, 24), ['order' => 'new'])['items'];
    foreach ($pool as $r) {
        if (in_array((int)$r['id'], $have, true)) continue;
        $items[] = $r;
        $have[] = (int)$r['id'];
        if (count($items) >= $limit) break;
    }
    return $items;
}

function get_tags_by_wallpaper(int $id): array
{
    $stmt = db()->prepare('SELECT t.* FROM tags t
                           INNER JOIN wallpaper_tags wt ON wt.tag_id = t.id
                           WHERE wt.wallpaper_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetchAll();
}

/* ====================================================================
 * 写入（计数）
 * ==================================================================== */

function increment_view(int $id): void
{
    $stmt = db()->prepare('UPDATE wallpapers SET view_count = view_count + 1 WHERE id = ?');
    $stmt->execute([$id]);
}

function increment_download(int $id): void
{
    $stmt = db()->prepare('UPDATE wallpapers SET download_count = download_count + 1 WHERE id = ?');
    $stmt->execute([$id]);
}

/* ====================================================================
 * 辅助函数
 * ==================================================================== */

/**
 * 清理 slug / 别名：去除零宽字符和其他不可见 Unicode 控制字符，再做字母数字标准化
 * 过滤：U+200B~U+200F（零宽系列）、U+FEFF（BOM）、U+00AD（软连字符）、U+202A~U+202E（双向控制）、
 *       以及所有 Cc/Cf 类控制字符（保留普通换行/制表符场景不用本函数）
 */
function sanitize_slug(string $slug): string
{
    $slug = (string)$slug;
    // 1. 去除常见零宽/不可见字符（明确列出，覆盖面大）
    $slug = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{200E}\x{200F}\x{FEFF}\x{00AD}\x{202A}\x{202B}\x{202C}\x{202D}\x{202E}\x{2060}\x{2061}\x{2062}\x{2063}\x{2064}]/u', '', $slug);
    // 2. 再去掉所有 Unicode Cf / Cc 类（通用兜底）
    $slug = preg_replace('/\p{Cc}+/u', '', $slug);
    $slug = preg_replace('/\p{Cf}+/u', '', $slug);
    // 3. 标准化：只保留字母、数字、中划线、下划线，其他替换成中划线
    $slug = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $slug);
    $slug = strtolower(trim($slug, '-'));
    return $slug;
}

/** HTML 转义输出 */
function e(?string $s): string
{
    return htmlspecialchars($s ?? '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/** 截断 + 省略号 */
function excerpt(?string $s, int $len = 80): string
{
    $s = trim((string)$s);
    if (mb_strlen($s, 'UTF-8') <= $len) return $s;
    return mb_substr($s, 0, $len, 'UTF-8') . '…';
}

/** 当前页码 */
function current_page(): int
{
    $p = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    return max(1, $p);
}

/** 文件大小格式化 */
function format_size(int $bytes): string
{
    if ($bytes <= 0) return '0 B';
    $units = ['B', 'KB', 'MB', 'GB'];
    $i = 0;
    $b = $bytes;
    while ($b >= 1024 && $i < count($units) - 1) { $b /= 1024; $i++; }
    return round($b, $b >= 100 ? 0 : 1) . ' ' . $units[$i];
}

/** 数量格式化（中文万） */
function format_count(int $n): string
{
    if ($n >= 10000) return round($n / 10000, 1) . 'w';
    if ($n >= 1000)  return round($n / 1000, 1) . 'k';
    return (string)$n;
}

/** settings 表读取（带静态缓存） */
function setting(string $key, string $default = ''): string
{
    static $cache = null;
    if ($cache === null) {
        try {
            $cache = [];
            foreach (db()->query('SELECT `key`, `value` FROM settings') as $r) {
                $cache[$r['key']] = (string)$r['value'];
            }
        } catch (Throwable $e) {
            $cache = [];
        }
    }
    return $cache[$key] ?? $default;
}

/** 静态资源版本号（强缓存破坏） */
function asset_version(string $file): string
{
    $abs = __DIR__ . '/../' . ltrim($file, '/');
    return is_file($abs) ? '?' . filemtime($abs) : '';
}

/**
 * 闲鱼风格分页 HTML
 * @param array $queryParams 额外保留的 query 参数
 */
function paginate(int $page, int $totalPages, array $queryParams = []): string
{
    if ($totalPages <= 1) return '';

    $buildUrl = function (int $p) use ($queryParams): string {
        $params = array_merge($queryParams, ['page' => $p]);
        $qs = http_build_query($params);
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $path . ($qs !== '' ? '?' . $qs : '');
    };

    $html = '<nav class="wp-pagination">';
    // 上一页
    if ($page > 1) {
        $html .= '<a class="pg-btn" href="' . e($buildUrl($page - 1)) . '" data-i18n="pager.prev">上一页</a>';
    } else {
        $html .= '<span class="pg-btn disabled" data-i18n="pager.prev">上一页</span>';
    }

    // 页码窗口
    $start = max(1, $page - 2);
    $end   = min($totalPages, $page + 2);
    if ($start > 1) {
        $html .= '<a class="pg-btn" href="' . e($buildUrl(1)) . '">1</a>';
        if ($start > 2) $html .= '<span class="pg-ellipsis">…</span>';
    }
    for ($i = $start; $i <= $end; $i++) {
        if ($i === $page) {
            $html .= '<span class="pg-btn active">' . $i . '</span>';
        } else {
            $html .= '<a class="pg-btn" href="' . e($buildUrl($i)) . '">' . $i . '</a>';
        }
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) $html .= '<span class="pg-ellipsis">…</span>';
        $html .= '<a class="pg-btn" href="' . e($buildUrl($totalPages)) . '">' . $totalPages . '</a>';
    }

    // 下一页
    if ($page < $totalPages) {
        $html .= '<a class="pg-btn" href="' . e($buildUrl($page + 1)) . '" data-i18n="pager.next">下一页</a>';
    } else {
        $html .= '<span class="pg-btn disabled" data-i18n="pager.next">下一页</span>';
    }
    $html .= '</nav>';
    return $html;
}

/** 404 输出（简单兜底） */
function not_found(string $msg = '页面不存在'): void
{
    http_response_code(404);
    echo '<div style="max-width:480px;margin:80px auto;text-align:center;font-family:ui-sans-serif,system-ui,-apple-system,PingFang SC,Microsoft YaHei,sans-serif;color:#09090B;">
            <div style="font-size:72px;font-weight:800;color:#18181B;letter-spacing:-.02em;">404</div>
            <p style="font-size:16px;margin:16px 0 24px;color:#71717A;">' . e($msg) . '</p>
            <a href="' . SITE_URL . '/" data-i18n="not_found.back_home" style="display:inline-block;padding:10px 24px;background:#18181B;color:#FAFAFA;font-weight:600;border-radius:8px;text-decoration:none;font-size:14px;">返回首页</a>
          </div>';
}

/**
 * 渲染单张壁纸卡片（瀑布流/网格通用）
 */
function render_card(array $w): void
{
    $url = wallpaper_image_url($w);
    $href = SITE_URL . '/detail/' . (int)$w['id'];
    echo '<a class="wp-card" href="' . e($href) . '">';
    echo '  <div class="wp-card-media">';
    echo '    <span class="skeleton"></span>';
    if (!empty($w['is_hot']))      echo '<span class="wp-badge wp-badge-hot" data-i18n="badge.hot">热门</span>';
    if (!empty($w['is_featured'])) echo '<span class="wp-badge wp-badge-feat" data-i18n="badge.featured">精选</span>';
    if (!empty($w['resolution']))  echo '<span class="wp-card-res">' . e($w['resolution']) . '</span>';
    $iw = (int)($w['width'] ?? 0);
    $ih = (int)($w['height'] ?? 0);
    $whAttr = ($iw > 0 && $ih > 0) ? ' width="' . $iw . '" height="' . $ih . '"' : '';
    echo '    <img class="lazy" data-src="' . e($url) . '" alt="' . e($w['title']) . '" loading="lazy"' . $whAttr . '>';
    echo '    <div class="wp-card-overlay"><span class="dl-btn"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg></span></div>';
    echo '  </div>';
    echo '  <div class="wp-card-body">';
    echo '    <h3 class="wp-card-title">' . e($w['title']) . '</h3>';
    echo '    <div class="wp-card-meta">';
    echo '      <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>' . format_count((int)$w['download_count']) . '</span>';
    echo '      <span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>' . format_count((int)$w['view_count']) . '</span>';
    echo '    </div>';
    echo '  </div>';
    echo '</a>';
}

/** 渲染卡片网格容器（用于热门/相关推荐等定高网格） */
function render_grid(array $items): void
{
    if (!$items) {
        echo '<p style="color:var(--text-muted);text-align:center;padding:30px;">暂无壁纸</p>';
        return;
    }
    echo '<div class="wp-grid">';
    foreach ($items as $w) render_card($w);
    echo '</div>';
}

/** 渲染瀑布流容器 */
function render_masonry(array $items): void
{
    if (!$items) {
        echo '<div class="wp-empty"><div class="empty-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg></div><h3 data-i18n="empty.title">还没有壁纸</h3><p data-i18n="empty.desc">内容陆续添加中，敬请期待。</p></div>';
        return;
    }
    echo '<div class="wp-masonry">';
    foreach ($items as $w) {
        // 广告占位项：['_ad' => true, 'ad' => 广告行]
        if (!empty($w['_ad']) && !empty($w['ad'])) {
            echo ad_render_card($w['ad'], ['extra_class' => 'wp-card-ad']);
        } else {
            render_card($w);
        }
    }
    echo '</div>';
}
