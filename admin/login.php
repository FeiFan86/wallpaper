<?php
/**
 * 后台登录页（仿闲鱼风格，简洁单表单）
 */
require_once __DIR__ . '/../includes/auth.php';

// 如果 admins 表为空，自动播种默认超级管理员（仅执行一次）
$stmt = db()->query('SELECT COUNT(*) AS c FROM admins');
if ((int)$stmt->fetch()['c'] === 0) {
    $hash = password_hash('admin123', PASSWORD_BCRYPT);
    db()->prepare('INSERT INTO admins (username, password_hash, display_name, role, status) VALUES (?, ?, ?, ?, 1)')
        ->execute(['admin', $hash, '超级管理员', 'super_admin']);
}

// 退出登录（必须放在"已登录就跳仪表盘"之前，否则永远到不了这里）
if (($_GET['action'] ?? '') === 'logout' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    admin_logout();
    header('Location: ' . SITE_URL . '/admin/login.php');
    exit;
}

// 已登录就去仪表盘
if (admin_is_logged() && admin_current()) {
    header('Location: ' . SITE_URL . '/admin/index.php');
    exit;
}

$error    = '';
$username = $_POST['username'] ?? '';
$redirect = $_GET['redirect'] ?? (SITE_URL . '/admin/index.php');
// redirect 只能是本站相对/绝对路径，禁止跳到外部
if (is_string($redirect) && $redirect !== '') {
    $host = parse_url($redirect, PHP_URL_HOST);
    if ($host !== null && $host !== parse_url(SITE_URL, PHP_URL_HOST)) {
        $redirect = SITE_URL . '/admin/index.php';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $res = admin_try_login((string)($_POST['username'] ?? ''), (string)($_POST['password'] ?? ''));
    if ($res['ok']) {
        header('Location: ' . $redirect);
        exit;
    }
    $error = $res['msg'];
    $username = (string)$_POST['username'];
}
?><!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>登录 · <?= e(SITE_NAME) ?> 后台</title>
<style>
:root{--accent:#2563EB;--ink:#1A1A1A;--muted:#888;--bg:#F8F9FA;--card:#fff;--line:#E5E7EB;--danger:#DC2626;}
*{box-sizing:border-box}
html,body{margin:0;padding:0;height:100%;background:var(--bg);
  font-family:-apple-system,BlinkMacSystemFont,"PingFang SC","Microsoft YaHei",sans-serif;color:var(--ink);}
.wrap{min-height:100%;display:flex;align-items:center;justify-content:center;padding:24px;}
.card{width:100%;max-width:380px;background:var(--card);border:1px solid var(--line);border-radius:8px;padding:32px 28px 28px;}
.brand{display:flex;align-items:center;gap:10px;margin-bottom:24px;}
.brand-logo{width:32px;height:32px;border-radius:6px;background:var(--accent);
  display:flex;align-items:center;justify-content:center;font-weight:800;color:#fff;font-size:15px;}
.brand h1{margin:0;font-size:18px;font-weight:700;}
.brand p{margin:2px 0 0;font-size:12px;color:var(--muted);}
label{display:block;font-size:12px;font-weight:600;margin:14px 0 4px;color:#333;}
.input{width:100%;height:38px;border:1px solid #D1D5DB;border-radius:6px;padding:0 10px;font-size:14px;outline:none;background:#fff;}
.input:focus{border-color:var(--accent);box-shadow:0 0 0 2px #EFF6FF;}
.btn{width:100%;height:40px;margin-top:20px;background:var(--accent);border:none;color:#fff;font-weight:600;font-size:14px;
  cursor:pointer;border-radius:6px;}
.btn:hover{background:#1D4ED8;}
.err{margin-top:12px;background:#FEF2F2;border:1px solid #FECACA;color:var(--danger);
  border-radius:6px;padding:10px 12px;font-size:13px;}
.foot{margin-top:20px;text-align:center;font-size:12px;color:var(--muted);}
.foot a{color:var(--muted);text-decoration:none;}
.foot a:hover{color:var(--accent);}
</style>
</head>
<body>
<div class="wrap">
  <form class="card" method="post" autocomplete="on" novalidate>
    <?= csrf_field() ?>
    <input type="hidden" name="redirect" value="<?= e($redirect) ?>">

    <div class="brand">
      <div class="brand-logo">W</div>
      <div>
        <h1>Wallpaper.Fan 后台</h1>
        <p>管理壁纸、分类、API 来源与站点设置</p>
      </div>
    </div>

    <?php if ($error !== ''): ?>
      <div class="err"><?= e($error) ?></div>
    <?php endif; ?>

    <label for="u">用户名</label>
    <input id="u" class="input" type="text" name="username" value="<?= e($username) ?>"
           placeholder="请输入用户名" required autofocus>

    <label for="p">密码</label>
    <input id="p" class="input" type="password" name="password"
           placeholder="请输入密码" required>

    <button class="btn" type="submit">登 录</button>

    <div class="foot">
      <a href="<?= e(SITE_URL) ?>/">← 返回网站首页</a>
    </div>
  </form>
</div>
</body>
</html>
