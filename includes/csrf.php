<?php
/**
 * 轻量 CSRF 保护（基于 session）
 * 所有 POST/PUT/DELETE 表单都应带 csrf_token 字段
 */
if (session_status() === PHP_SESSION_NONE) {
    session_name(ADMIN_SESSION_NAME);
    session_start();
}

/** 生成/获取当前 token（每个请求保持不变） */
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/** 输出 <input type=hidden name=csrf_token> */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

/**
 * 校验 token（POST / Header X-CSRF-Token）
 * 校验失败直接返回 400 + 中止
 */
function csrf_verify(bool $exitOnFail = true): bool
{
    $header = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    $post   = $_POST['csrf_token'] ?? '';
    $token  = $post !== '' ? $post : $header;
    $ok = is_string($token) && $token !== ''
        && !empty($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
    if (!$ok && $exitOnFail) {
        http_response_code(400);
        exit('CSRF 校验失败，请刷新页面重试。');
    }
    // 一次性：验证后换新 token（但考虑到多标签体验，这里不强制刷新，失败才刷新）
    return $ok;
}
