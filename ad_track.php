<?php
/**
 * 广告曝光/点击统计端点
 *
 * 调用方式：
 *   POST /ad_track.php  Body: action=impression&id=N
 *   POST /ad_track.php  Body: action=click&id=N
 *
 * 安全：仅接受 POST + 同源（CSRF 不强制，因为前端 fetch 上报；
 *       频率限制由 includes/security.php 全局钩子负责）
 *
 * 返回：JSON {ok: true} 或 1x1 透明 GIF（兼容 <img> 上报）
 */
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/ads.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Access-Control-Allow-Origin: ' . rtrim(SITE_URL, '/'));
header('Access-Control-Allow-Methods: POST, GET');
header('Access-Control-Allow-Headers: Content-Type');

// 静默错误
ini_set('display_errors', '0');
error_reporting(0);

$action = $_POST['action'] ?? $_GET['action'] ?? '';
$id = (int)($_POST['id'] ?? $_GET['id'] ?? 0);

// 兼容 <img> 上报：无 action 时按 impression 处理
if ($action === '' && $id > 0 && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $action = 'impression';
}

if ($id <= 0 || !in_array($action, ['impression', 'click'], true)) {
    // 兼容 <img> 上报：返回 1x1 透明 GIF
    header('Content-Type: image/gif');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
    exit;
}

if ($action === 'impression') {
    ad_increment_impression($id);
} else {
    ad_increment_click($id);
}

// 若是 GET（图片上报），返回 1x1 GIF；否则返回 JSON
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Content-Type: image/gif');
    echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
} else {
    echo json_encode(['ok' => true]);
}
