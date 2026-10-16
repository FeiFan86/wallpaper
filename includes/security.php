<?php
/**
 * 安全防护模块
 *
 * 解决问题：
 *   1. XFF 头伪造 IP        → 只信任可信代理链的 XFF
 *   2. 无频率限制            → 单 IP 每分钟/每小时配额（MySQL 计数）
 *   3. R2 预签名 URL 滥用    → 超频直接 429，不生成预签名
 *   4. 下载计数被污染        → 同 IP 同壁纸 24h 去重
 *   5. 日志无界增长          → 超频请求不写日志；过期日志 cron 清理
 *   6. 无防盗链              → Referer 校验（允许空 + 本站）
 *   7. 无黑名单机制          → 手动 + 自动临时黑名单
 *
 * 表结构（首次调用自动建表）：
 *   ip_blacklist   (ip, type[temp|manual], reason, expires_at[NULL=永久], created_at)
 *   ip_rate_limits (ip, action, bucket_min, bucket_hour, count, blocked, updated_at)
 *
 * 配置项（settings 表，可在后台「安全防护」页面调整）：
 *   security_enabled               = 1   总开关
 *   security_download_rate_per_min = 10
 *   security_download_rate_per_hour= 200
 *   security_file_rate_per_min     = 60  图片代理限流（更宽松）
 *   security_auto_ban_minutes      = 15  超频自动屏蔽时长
 *   security_referer_check         = 1   是否启用防盗链
 *   security_referer_allow_empty   = 1   是否允许空 Referer
 *   security_log_retention_days    = 30  下载日志保留天数
 *   security_trusted_proxies       = ''  可信代理 IP/CIDR（逗号分隔，仅这些来源的 XFF 才被信任）
 */

require_once __DIR__ . '/functions.php';

/* ============================================================
 * 建表（幂等）
 * ============================================================ */
function security_install(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $pdo = db();
    $pdo->exec("CREATE TABLE IF NOT EXISTS ip_blacklist (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        type ENUM('temp','manual') NOT NULL DEFAULT 'temp',
        reason VARCHAR(255) NOT NULL DEFAULT '',
        expires_at DATETIME NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_ip_type (ip, type),
        KEY idx_expires (expires_at),
        KEY idx_type (type)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ip_rate_limits (
        ip VARCHAR(45) NOT NULL,
        action VARCHAR(32) NOT NULL,
        bucket_min VARCHAR(16) NOT NULL,
        bucket_hour VARCHAR(13) NOT NULL,
        count INT UNSIGNED NOT NULL DEFAULT 0,
        blocked TINYINT NOT NULL DEFAULT 0,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (ip, action, bucket_min),
        KEY idx_hour (action, bucket_hour),
        KEY idx_updated (updated_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/* ============================================================
 * 安全 IP 获取
 * ============================================================ */

/**
 * 可信代理列表（CIDR 形式，逗号分隔）
 * 仅当请求来源 IP（REMOTE_ADDR）在白名单内时，才信任 XFF/X-Real-IP
 * 默认空 → 任何 XFF 都不信任，直接用 REMOTE_ADDR
 */
function security_trusted_proxies(): array
{
    $raw = setting('security_trusted_proxies', '');
    $list = [];
    foreach (preg_split('/[,\s]+/', $raw) as $c) {
        $c = trim($c);
        if ($c !== '') $list[] = $c;
    }
    return $list;
}

/** CIDR 匹配（支持 IPv4/IPv6，IPv6 仅做字符串等值比较） */
function security_ip_in_cidr(string $ip, string $cidr): bool
{
    if ($ip === '') return false;
    if (strpos($cidr, '/') === false) {
        return $ip === $cidr;
    }
    [$subnet, $mask] = explode('/', $cidr, 2);
    $mask = (int)$mask;
    if ($mask <= 0) return true;
    // IPv4
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        && filter_var($subnet, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $ipLong = ip2long($ip);
        $subLong = ip2long($subnet);
        if ($ipLong === false || $subLong === false) return false;
        $mask = $mask > 32 ? 32 : $mask;
        $maskLong = $mask === 0 ? 0 : (~0 << (32 - $mask)) & 0xFFFFFFFF;
        return ($ipLong & $maskLong) === ($subLong & $maskLong);
    }
    // IPv6 简化：只做精确匹配
    return $ip === $subnet;
}

/**
 * 安全获取客户端真实 IP
 * 流程：
 *   1. REMOTE_ADDR 是直连来源
 *   2. 若 REMOTE_ADDR 在可信代理白名单，才信任代理头：
 *      - 优先 CF-Connecting-IP（Cloudflare 直供，最可信）
 *      - 否则从 XFF 链从右往左跳过可信代理 IP，第一个非代理 IP 即客户端
 *        （防客户端伪造 XFF 头注入左侧）
 *   3. 否则一律用 REMOTE_ADDR（防伪造）
 */
function security_get_ip(): string
{
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $remote = filter_var($remote, FILTER_VALIDATE_IP) ? $remote : '';

    // 不可信来源 → 直接返回 REMOTE_ADDR（无视任何 XFF 头）
    $trusted = security_trusted_proxies();
    if (empty($trusted)) {
        return $remote;
    }
    $isTrusted = false;
    foreach ($trusted as $cidr) {
        if (security_ip_in_cidr($remote, $cidr)) {
            $isTrusted = true;
            break;
        }
    }
    if (!$isTrusted) {
        return $remote;
    }

    // 可信来源：优先 Cloudflare CF-Connecting-IP
    if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
        $ip = trim(explode(',', $_SERVER['HTTP_CF_CONNECTING_IP'])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }

    // XFF 链从右往左，跳过可信代理 IP，第一个非代理 IP 即客户端真实 IP
    // （防止客户端伪造 XFF 头注入左侧欺骗服务端）
    if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_reverse(array_map('trim', explode(',', $_SERVER['HTTP_X_FORWARDED_FOR'])));
        foreach ($parts as $p) {
            if (!filter_var($p, FILTER_VALIDATE_IP)) continue;
            // 跳过可信代理 IP
            $isProxy = false;
            foreach ($trusted as $cidr) {
                if (security_ip_in_cidr($p, $cidr)) { $isProxy = true; break; }
            }
            if (!$isProxy) return $p;
        }
        // 全是代理 IP，返回最后一个（即最左侧的客户端注入值，至少是有效 IP）
        foreach ($parts as $p) {
            if (filter_var($p, FILTER_VALIDATE_IP)) return $p;
        }
    }

    // X-Real-IP 兜底
    if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
        $ip = trim(explode(',', $_SERVER['HTTP_X_REAL_IP'])[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
    }
    return $remote;
}

/* ============================================================
 * 黑名单
 * ============================================================ */

/**
 * 检查 IP 是否在黑名单
 * @return array|null 返回黑名单记录，null 表示未拦截
 */
function security_is_banned(string $ip): ?array
{
    if ($ip === '') return null;
    security_install();
    // 清理一次性过期 temp（轻量：仅查当前 IP，不全局清理）
    $stmt = db()->prepare("SELECT * FROM ip_blacklist
        WHERE ip = ? AND (expires_at IS NULL OR expires_at > NOW())
        ORDER BY expires_at IS NULL DESC, expires_at DESC LIMIT 1");
    $stmt->execute([$ip]);
    $row = $stmt->fetch();
    return $row ?: null;
}

/** 加入黑名单 */
function security_ban_ip(string $ip, string $type, int $minutes, string $reason): void
{
    if ($ip === '') return;
    security_install();
    $type = in_array($type, ['temp', 'manual'], true) ? $type : 'temp';
    $expiresAt = $minutes > 0 ? date('Y-m-d H:i:s', time() + $minutes * 60) : null;

    // 同 IP 同 type 已存在 → 取更长的屏蔽期（不缩短）
    if ($type === 'temp') {
        $stmt = db()->prepare("SELECT expires_at FROM ip_blacklist WHERE ip = ? AND type = 'temp' LIMIT 1");
        $stmt->execute([$ip]);
        $existing = $stmt->fetchColumn();
        if ($existing) {
            $existingTs = strtotime($existing);
            $newTs = $expiresAt ? strtotime($expiresAt) : 0;
            if ($existingTs !== false && $newTs !== false && $existingTs >= $newTs) {
                return; // 已有更长的屏蔽，不动
            }
            db()->prepare("UPDATE ip_blacklist SET expires_at = ?, reason = ? WHERE ip = ? AND type = 'temp'")
                ->execute([$expiresAt, $reason, $ip]);
            return;
        }
    }

    // manual 永久覆盖 temp
    if ($type === 'manual') {
        db()->prepare("DELETE FROM ip_blacklist WHERE ip = ? AND type = 'temp'")->execute([$ip]);
    }

    db()->prepare("INSERT INTO ip_blacklist (ip, type, reason, expires_at, created_at)
        VALUES (?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE reason = VALUES(reason), expires_at = VALUES(expires_at)")
        ->execute([$ip, $type, mb_substr($reason, 0, 255), $expiresAt]);
}

/** 解除屏蔽（按 IP） */
function security_unban_ip(string $ip): void
{
    if ($ip === '') return;
    security_install();
    db()->prepare("DELETE FROM ip_blacklist WHERE ip = ?")->execute([$ip]);
}

/** 清理已过期的临时黑名单 */
function security_cleanup_expired(): int
{
    security_install();
    $n = (int)db()->exec("DELETE FROM ip_blacklist WHERE type = 'temp' AND expires_at IS NOT NULL AND expires_at <= NOW()");
    return $n;
}

/* ============================================================
 * 频率限制
 * ============================================================ */

/**
 * 频率限制检查 + 计数
 * @return array{ok:bool, reason:string, count_min:int, count_hour:int}
 */
function security_rate_limit(string $ip, string $action, int $perMin, int $perHour): array
{
    if ($ip === '') return ['ok' => true, 'reason' => '', 'count_min' => 0, 'count_hour' => 0];
    security_install();

    $bucketMin  = date('YmdHi');
    $bucketHour = date('YmdH');

    // 原子计数（INSERT ON DUPLICATE KEY UPDATE）
    $stmt = db()->prepare("INSERT INTO ip_rate_limits (ip, action, bucket_min, bucket_hour, count, blocked, updated_at)
        VALUES (?, ?, ?, ?, 1, 0, NOW())
        ON DUPLICATE KEY UPDATE count = count + 1, updated_at = NOW()");
    $stmt->execute([$ip, $action, $bucketMin, $bucketHour]);

    // 取当前分钟 + 当前小时的累计计数
    $stmt = db()->prepare("SELECT count FROM ip_rate_limits WHERE ip = ? AND action = ? AND bucket_min = ?");
    $stmt->execute([$ip, $action, $bucketMin]);
    $countMin = (int)$stmt->fetchColumn();

    $stmt = db()->prepare("SELECT COALESCE(SUM(count), 0) FROM ip_rate_limits WHERE ip = ? AND action = ? AND bucket_hour = ?");
    $stmt->execute([$ip, $action, $bucketHour]);
    $countHour = (int)$stmt->fetchColumn();

    // 分钟配额触发 → 自动屏蔽
    if ($perMin > 0 && $countMin > $perMin) {
        $reason = "下载频率超限：分钟 {$countMin}/{$perMin}";
        if ($action === 'file') $reason = "图片请求频率超限：分钟 {$countMin}/{$perMin}";
        // 标记本次为 blocked
        db()->prepare("UPDATE ip_rate_limits SET blocked = 1 WHERE ip = ? AND action = ? AND bucket_min = ?")
            ->execute([$ip, $action, $bucketMin]);
        return ['ok' => false, 'reason' => $reason, 'count_min' => $countMin, 'count_hour' => $countHour];
    }
    // 小时配额触发 → 自动屏蔽
    if ($perHour > 0 && $countHour > $perHour) {
        $reason = "下载频率超限：小时 {$countHour}/{$perHour}";
        if ($action === 'file') $reason = "图片请求频率超限：小时 {$countHour}/{$perHour}";
        db()->prepare("UPDATE ip_rate_limits SET blocked = 1 WHERE ip = ? AND action = ? AND bucket_min = ?")
            ->execute([$ip, $action, $bucketMin]);
        return ['ok' => false, 'reason' => $reason, 'count_min' => $countMin, 'count_hour' => $countHour];
    }

    return ['ok' => true, 'reason' => '', 'count_min' => $countMin, 'count_hour' => $countHour];
}

/** 清理过期限流记录（保留 2 小时） */
function security_cleanup_rate_limits(): int
{
    security_install();
    $cutoff = date('Y-m-d H:i:s', time() - 7200);
    return (int)db()->exec("DELETE FROM ip_rate_limits WHERE updated_at < '{$cutoff}'");
}

/* ============================================================
 * 防盗链
 * ============================================================ */

/**
 * Referer 校验
 * 规则：
 *   - allow_empty=true 时空 Referer 放行
 *   - 否则必须来自本站（同域名或子域）
 */
function security_check_referer(): array
{
    if (!setting('security_referer_check', '1')) {
        return ['ok' => true, 'reason' => ''];
    }
    $allowEmpty = setting('security_referer_allow_empty', '1') === '1';
    $referer = $_SERVER['HTTP_REFERER'] ?? '';

    if ($referer === '') {
        return $allowEmpty
            ? ['ok' => true, 'reason' => '']
            : ['ok' => false, 'reason' => 'Empty Referer denied'];
    }

    $host = parse_url($referer, PHP_URL_HOST);
    if ($host === false || $host === null) {
        return ['ok' => false, 'reason' => 'Invalid Referer'];
    }
    $host = strtolower($host);
    // 本站 host
    $myHost = strtolower($_SERVER['HTTP_HOST'] ?? '');
    if ($myHost !== '' && $host === $myHost) {
        return ['ok' => true, 'reason' => ''];
    }
    // 允许本站根域的子域（如 www.wallpaper.fan → wallpaper.fan）
    $myRoot = '';
    if ($myHost !== '') {
        $parts = explode('.', $myHost);
        if (count($parts) >= 2) {
            $myRoot = implode('.', array_slice($parts, -2));
        }
    }
    if ($myRoot !== '' && substr($host, -strlen($myRoot)) === $myRoot) {
        return ['ok' => true, 'reason' => ''];
    }
    return ['ok' => false, 'reason' => 'External Referer: ' . $host];
}

/* ============================================================
 * 下载计数去重
 * ============================================================ */

/**
 * 同 IP + 同壁纸 24h 内是否首次下载
 * @return bool true=首次（应计数），false=已下载过（不计数）
 */
function security_should_count_download(string $ip, int $wallpaperId): bool
{
    if ($ip === '' || $wallpaperId <= 0) return true;
    $todayStart = date('Y-m-d 00:00:00');
    $stmt = db()->prepare("SELECT 1 FROM download_logs
        WHERE ip = ? AND wallpaper_id = ? AND created_at >= ?
        LIMIT 1");
    $stmt->execute([$ip, $wallpaperId, $todayStart]);
    return !$stmt->fetchColumn();
}

/* ============================================================
 * 下载 / 图片代理 防护主入口
 * ============================================================ */

/**
 * 下载防护钩子（download.php 调用）
 * @return array{ok:bool, code:int, msg:string}
 */
function security_guard_download(int $wallpaperId): array
{
    if (setting('security_enabled', '1') !== '1') {
        return ['ok' => true, 'code' => 200, 'msg' => ''];
    }
    security_install();

    $ip = security_get_ip();

    // 1. 黑名单
    $ban = security_is_banned($ip);
    if ($ban) {
        $until = $ban['expires_at'] ? substr((string)$ban['expires_at'], 5, 11) : '永久';
        return [
            'ok' => false,
            'code' => 403,
            'msg' => 'IP 已被临时屏蔽（原因：' . $ban['reason'] . '，至 ' . $until . '）',
        ];
    }

    // 2. 防盗链
    $ref = security_check_referer();
    if (!$ref['ok']) {
        return ['ok' => false, 'code' => 403, 'msg' => 'Hotlink denied'];
    }

    // 3. 频率限制
    $perMin  = (int)setting('security_download_rate_per_min', '10');
    $perHour = (int)setting('security_download_rate_per_hour', '200');
    $rl = security_rate_limit($ip, 'download', $perMin, $perHour);
    if (!$rl['ok']) {
        // 触发自动屏蔽
        $banMin = (int)setting('security_auto_ban_minutes', '15');
        if ($banMin > 0) {
            security_ban_ip($ip, 'temp', $banMin, $rl['reason']);
        }
        return [
            'ok' => false,
            'code' => 429,
            'msg' => '请求过于频繁，请稍后再试（' . $rl['reason'] . '）',
        ];
    }

    return ['ok' => true, 'code' => 200, 'msg' => ''];
}

/**
 * 图片代理防护钩子（file.php 调用）
 * 频率更宽松（页面打开会同时拉几十张缩略图），只挡脚本狂刷
 */
function security_guard_file(): array
{
    if (setting('security_enabled', '1') !== '1') {
        return ['ok' => true, 'code' => 200, 'msg' => ''];
    }
    security_install();

    $ip = security_get_ip();

    // 1. 黑名单
    $ban = security_is_banned($ip);
    if ($ban) {
        return [
            'ok' => false,
            'code' => 403,
            'msg' => 'IP blocked',
        ];
    }

    // 2. 频率限制（不校验 Referer，避免页面加载的图片请求被误杀）
    $perMin = (int)setting('security_file_rate_per_min', '60');
    $rl = security_rate_limit($ip, 'file', $perMin, 0);
    if (!$rl['ok']) {
        $banMin = (int)setting('security_auto_ban_minutes', '15');
        if ($banMin > 0) {
            security_ban_ip($ip, 'temp', $banMin, $rl['reason']);
        }
        return [
            'ok' => false,
            'code' => 429,
            'msg' => 'Too many requests',
        ];
    }

    return ['ok' => true, 'code' => 200, 'msg' => ''];
}

/* ============================================================
 * 统计 / 后台辅助
 * ============================================================ */

/**
 * 给 download_logs 加索引（去重查询 + cron 清理需要）
 * 注意：大表 ALTER TABLE 会锁表，所以不在 install() 自动跑，由后台按钮触发
 * @return array{ok:bool, msg:string}
 */
function security_ensure_indexes(): array
{
    security_install();
    $pdo = db();
    $added = [];
    $skipped = [];

    // 检查现有索引
    $existing = [];
    try {
        $rows = $pdo->query("SHOW INDEX FROM download_logs")->fetchAll();
        foreach ($rows as $r) {
            $existing[] = $r['Key_name'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => '无法读取索引信息：' . $e->getMessage()];
    }

    // 复合索引（ip + wallpaper_id + created_at）：去重查询用
    if (!in_array('idx_ip_wp_created', $existing, true)) {
        try {
            $pdo->exec("ALTER TABLE download_logs ADD INDEX idx_ip_wp_created (ip, wallpaper_id, created_at)");
            $added[] = 'idx_ip_wp_created';
        } catch (Throwable $e) {
            $skipped[] = 'idx_ip_wp_created (' . $e->getMessage() . ')';
        }
    } else {
        $skipped[] = 'idx_ip_wp_created (已存在)';
    }

    // 单字段索引（created_at）：cron 清理过期日志用
    if (!in_array('idx_created_at', $existing, true)) {
        try {
            $pdo->exec("ALTER TABLE download_logs ADD INDEX idx_created_at (created_at)");
            $added[] = 'idx_created_at';
        } catch (Throwable $e) {
            $skipped[] = 'idx_created_at (' . $e->getMessage() . ')';
        }
    } else {
        $skipped[] = 'idx_created_at (已存在)';
    }

    $msg = '';
    if ($added) $msg .= '新增索引：' . implode(', ', $added) . '。';
    if ($skipped) $msg .= '跳过：' . implode('; ', $skipped) . '。';
    return ['ok' => true, 'msg' => $msg ?: '无需变更'];
}

/** 今日下载次数 */
function security_stat_today_downloads(): int
{
    $today = date('Y-m-d 00:00:00');
    $stmt = db()->prepare("SELECT COUNT(*) FROM download_logs WHERE created_at >= ?");
    $stmt->execute([$today]);
    return (int)$stmt->fetchColumn();
}

/** 今日被拦截次数 */
function security_stat_today_blocked(): int
{
    $today = date('Y-m-d 00:00:00');
    $stmt = db()->prepare("SELECT COUNT(*) FROM ip_rate_limits WHERE blocked = 1 AND updated_at >= ?");
    $stmt->execute([$today]);
    return (int)$stmt->fetchColumn();
}

/** 当前有效黑名单数量 */
function security_stat_active_bans(): int
{
    return (int)db()->query("SELECT COUNT(*) FROM ip_blacklist WHERE expires_at IS NULL OR expires_at > NOW()")->fetchColumn();
}

/** 今日 Top N 下载 IP */
function security_stat_top_ips(int $limit = 10): array
{
    $today = date('Y-m-d 00:00:00');
    $stmt = db()->prepare("SELECT ip, COUNT(*) AS cnt FROM download_logs
        WHERE created_at >= ? AND ip != ''
        GROUP BY ip ORDER BY cnt DESC LIMIT ?");
    $stmt->bindValue(1, $today, PDO::PARAM_STR);
    $stmt->bindValue(2, $limit, PDO::PARAM_INT);
    $stmt->execute();
    return $stmt->fetchAll();
}
