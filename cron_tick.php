<?php
/**
 * 定时任务 - 访问触发入口（无需宝塔 Cron / 系统 crontab）
 *
 * 原理：用户访问前端页面时，footer 心跳会请求本文件。
 *   1. 先检查"距上次执行是否 ≥ 5 分钟"，未到则直接 204 返回（防频繁触发）
 *   2. 再查"是否有到期任务"，无则直接 204 返回
 *   3. 有到期任务 → 先 204 结束响应，再通过 fastcgi_finish_request() 后台执行 cron_scan_and_run()
 *
 * 优点：零配置，不需要宝塔/crontab，有人访问就自动跑
 * 缺点：需要有人访问网站才会触发；任务到期时若无人访问会延迟到下次有人访问时
 */

require __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/cron_lib.php';

// 防爬虫/防恶意频繁触发
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

$now = time();

/* ---------- 辅助：读/写 settings 表（字段名 key/value/encrypted） ---------- */
function _cron_get_setting(string $key): string {
    try {
        $stmt = db()->prepare("SELECT `value` FROM settings WHERE `key`=? LIMIT 1");
        $stmt->execute([$key]);
        return (string)$stmt->fetchColumn();
    } catch (Throwable) {
        return '';
    }
}
function _cron_set_setting(string $key, string $value): void {
    try {
        // REPLACE INTO：存在则更新，不存在则插入
        $stmt = db()->prepare("REPLACE INTO settings (`key`,`value`,`encrypted`,`updated_at`) VALUES(?,?,0,NOW())");
        $stmt->execute([$key, $value]);
    } catch (Throwable) {
        // 静默失败，不影响响应
    }
}

/* ---------- 1. 节流：距上次执行是否 ≥ 5 分钟 ---------- */
$lastTickStr = _cron_get_setting('cron_last_tick');
$lastTick = $lastTickStr !== '' ? (int)$lastTickStr : 0;

if ($now - $lastTick < 300) {
    // 5 分钟内已触发过，直接返回
    http_response_code(204);
    exit;
}

/* ---------- 2. 检查是否有到期任务 ---------- */
$nowStr = date('Y-m-d H:i:s', $now);
try {
    $stmt = db()->prepare("SELECT COUNT(*) FROM api_schedules WHERE enabled=1 AND (next_run_at IS NULL OR next_run_at <= ?)");
    $stmt->execute([$nowStr]);
    $count = (int)$stmt->fetchColumn();
} catch (Throwable $e) {
    http_response_code(204);
    exit;
}

if ($count === 0) {
    // 无到期任务，更新 tick 时间后返回
    _cron_set_setting('cron_last_tick', (string)$now);
    http_response_code(204);
    exit;
}

/* ---------- 3. 有到期任务：先返回 204，再后台执行 ---------- */
// 更新 tick 时间
_cron_set_setting('cron_last_tick', (string)$now);

// 提前设置：确保客户端断开后脚本仍能继续执行
@ignore_user_abort(true);
@set_time_limit(0);

// 输出空响应并结束前端连接
http_response_code(204);
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
} else {
    // 兜底：刷新输出缓冲，让客户端先收到 204
    @ob_end_clean();
    header('Connection: close');
    header('Content-Length: 0');
    @ob_start();
    echo '';
    @ob_end_flush();
    @flush();
}

// 后台执行到期任务（此时客户端已收到 204 断开连接）
try {
    cron_scan_and_run(0);
} catch (Throwable) {
    // 静默失败，不影响后续访问
}

/* ---------- 4. 顺手清理安全防护相关过期数据（轻量，每次 tick 都跑） ---------- */
try {
    if (!function_exists('security_cleanup_expired')) {
        require_once __DIR__ . '/includes/security.php';
    }
    // 4.1 过期临时黑名单
    security_cleanup_expired();
    // 4.2 过期限流计数（保留 2 小时）
    security_cleanup_rate_limits();
    // 4.3 超期下载日志（默认 30 天）
    $retentionDays = (int)(_cron_get_setting('security_log_retention_days') ?: '30');
    if ($retentionDays > 0) {
        $cutoff = date('Y-m-d H:i:s', $now - $retentionDays * 86400);
        db()->prepare("DELETE FROM download_logs WHERE created_at < ?")->execute([$cutoff]);
    }
} catch (Throwable) {
    // 静默
}
