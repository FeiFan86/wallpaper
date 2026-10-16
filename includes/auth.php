<?php
/**
 * 后台管理员鉴权
 * 用法：在需要登录的后台页面顶部 require_once，然后调用 require_admin_login()
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security.php';

// ---------- 后台秘密入口：不带 key 直接 404 ----------
if (defined('ADMIN_GATE_KEY') && ADMIN_GATE_KEY !== '') {
    $gateCookie = $_COOKIE['wp_gate'] ?? '';
    $gateParam  = $_GET['k'] ?? '';
    if ($gateParam === ADMIN_GATE_KEY) {
        // 带了正确 key，写 cookie（30天），后续访问自动放行
        setcookie('wp_gate', ADMIN_GATE_KEY, [
            'expires'  => time() + 30 * 86400,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    } elseif ($gateCookie !== ADMIN_GATE_KEY) {
        // 没带参数也没带 cookie → 404 伪装
        http_response_code(404);
        exit('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>404 Not Found</title></head><body><h1>404 Not Found</h1></body></html>');
    }
}

/** 启动 session（和 CSRF 共用 ADMIN_SESSION_NAME） */
if (session_status() === PHP_SESSION_NONE) {
    session_name(ADMIN_SESSION_NAME);
    session_start();
}

/* ============================================================
 * 登录 / 登出
 * ============================================================ */

/**
 * 尝试用用户名密码登录
 * @return array{ok:bool,msg:string,admin:?array}
 */
function admin_try_login(string $username, string $password): array
{
    $username = trim($username);
    if ($username === '' || $password === '') {
        return ['ok' => false, 'msg' => '请输入用户名和密码', 'admin' => null];
    }

    $stmt = db()->prepare('SELECT * FROM admins WHERE username = ? LIMIT 1');
    $stmt->execute([$username]);
    $admin = $stmt->fetch();
    if (!$admin) {
        return ['ok' => false, 'msg' => '用户名或密码错误', 'admin' => null];
    }

    // 锁定检查
    $now = new DateTimeImmutable();
    if (!empty($admin['lock_until'])) {
        $lockUntil = new DateTimeImmutable($admin['lock_until']);
        if ($lockUntil > $now) {
            $left = $lockUntil->getTimestamp() - $now->getTimestamp();
            return ['ok' => false, 'msg' => '登录失败次数过多，请 ' . (int)ceil($left / 60) . ' 分钟后再试', 'admin' => null];
        }
        // 锁定过期，清零
        db()->prepare('UPDATE admins SET fail_count = 0, lock_until = NULL WHERE id = ?')->execute([$admin['id']]);
        $admin['fail_count'] = 0;
    }

    if ((int)$admin['status'] !== 1) {
        return ['ok' => false, 'msg' => '该账号已被禁用', 'admin' => null];
    }

    if (!password_verify($password, $admin['password_hash'] ?? '')) {
        $newFail = (int)$admin['fail_count'] + 1;
        $lockUntil = null;
        if ($newFail >= ADMIN_LOGIN_ATTEMPTS) {
            $lockUntil = $now->modify('+' . (int)ADMIN_LOCK_TTL . ' seconds')->format('Y-m-d H:i:s');
        }
        db()->prepare('UPDATE admins SET fail_count = ?, lock_until = ? WHERE id = ?')
            ->execute([$newFail, $lockUntil, $admin['id']]);
        $left = ADMIN_LOGIN_ATTEMPTS - $newFail;
        return [
            'ok'  => false,
            'msg' => $left > 0 ? "用户名或密码错误，还剩 {$left} 次尝试机会"
                               : '登录失败次数过多，账号已临时锁定 15 分钟',
            'admin' => null,
        ];
    }

    // 登录成功：清零失败计数，记录登录信息
    $ip = admin_get_ip();
    $nowStr = $now->format('Y-m-d H:i:s');
    db()->prepare('UPDATE admins SET fail_count = 0, lock_until = NULL, last_login_ip = ?, last_login_at = ? WHERE id = ?')
        ->execute([$ip, $nowStr, $admin['id']]);

    // 写入 session（regenerate 防固定会话）
    session_regenerate_id(true);
    $_SESSION['admin_id']   = (int)$admin['id'];
    $_SESSION['admin_name'] = $admin['username'];
    $_SESSION['admin_role'] = $admin['role'];
    $_SESSION['admin_login_at'] = $nowStr;

    admin_log('auth', 'login', 0, $admin['username']);
    return ['ok' => true, 'msg' => '登录成功', 'admin' => $admin];
}

function admin_logout(): void
{
    if (!empty($_SESSION['admin_id'])) {
        admin_log('auth', 'logout', (int)$_SESSION['admin_id'], (string)($_SESSION['admin_name'] ?? ''));
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000,
            $params['path'], $params['domain'],
            $params['secure'], $params['httponly']
        );
    }
    session_destroy();
}

/** 当前是否已登录 */
function admin_is_logged(): bool
{
    return !empty($_SESSION['admin_id']) && (int)$_SESSION['admin_id'] > 0;
}

/** 获取当前登录管理员数组（未登录返回 null） */
function admin_current(): ?array
{
    if (!admin_is_logged()) return null;
    static $cache = null;
    if ($cache !== null) return $cache;
    $stmt = db()->prepare('SELECT * FROM admins WHERE id = ? LIMIT 1');
    $stmt->execute([(int)$_SESSION['admin_id']]);
    $r = $stmt->fetch();
    $cache = $r ?: null;
    // session 过期检查（TTL）
    if ($cache && !empty($_SESSION['admin_login_at'])) {
        $t = strtotime($_SESSION['admin_login_at']);
        if ($t !== false && (time() - $t) > ADMIN_SESSION_TTL) {
            admin_logout();
            return null;
        }
    }
    return $cache;
}

/** 后台登录守卫：未登录跳登录页 */
function require_admin_login(): void
{
    $cur = admin_current();
    if (!$cur) {
        $qs = http_build_query(['redirect' => $_SERVER['REQUEST_URI'] ?? '/admin/']);
        header('Location: ' . SITE_URL . '/admin/login.php?' . $qs);
        exit;
    }
    // 续期（滑动过期：每次访问刷新登录时间，避免编辑中途掉线）
    $_SESSION['admin_login_at'] = date('Y-m-d H:i:s');
}

/** 角色检查：super_admin > admin > editor；需要的最小角色级别 */
function admin_require_role(string $minRole = 'editor'): void
{
    $cur = admin_current();
    if (!$cur) { require_admin_login(); return; }
    $rank = ['editor' => 1, 'admin' => 2, 'super_admin' => 3];
    $need = $rank[$minRole] ?? 1;
    $have = $rank[$cur['role']] ?? 1;
    if ($have < $need) {
        http_response_code(403);
        exit('403 Forbidden：权限不足，需 ' . $minRole . ' 以上角色');
    }
}

/* ============================================================
 * 操作日志 & 辅助
 * ============================================================ */

function admin_get_ip(): string
{
    // 走安全模块：仅信任可信代理的 XFF，防伪造
    return security_get_ip();
}

/**
 * 记录管理员操作日志
 * @param string $module   模块：auth / wallpaper / category / settings / api_source
 * @param string $action   动作：login / create / update / delete / import / ...
 * @param int    $targetId 操作对象 ID
 * @param string $info     简述（标题/用户名/等）
 * @param array  $old      旧数据（可空）
 * @param array  $new      新数据（可空）
 */
function admin_log(string $module, string $action, int $targetId = 0, string $info = '',
                   array $old = [], array $new = []): void
{
    $cur = admin_current();
    $adminId   = $cur ? (int)$cur['id'] : (!empty($_SESSION['admin_id']) ? (int)$_SESSION['admin_id'] : 0);
    $adminName = $cur ? (string)$cur['username'] : (!empty($_SESSION['admin_name']) ? (string)$_SESSION['admin_name'] : '');
    if ($adminName === '' && in_array($action, ['login', 'logout'], true) && $info !== '') {
        $adminName = $info;
    }
    $ua = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $stmt = db()->prepare('INSERT INTO admin_logs
        (admin_id, admin_name, module, action, target_id, target_info, old_data, new_data, ip, user_agent, created_at)
        VALUES (?,?,?,?,?,?,?,?,?,?, NOW())');
    $stmt->execute([
        $adminId,
        $adminName,
        $module,
        $action,
        $targetId,
        $info,
        $old ? json_encode($old, JSON_UNESCAPED_UNICODE) : null,
        $new ? json_encode($new, JSON_UNESCAPED_UNICODE) : null,
        admin_get_ip(),
        mb_substr($ua, 0, 255),
    ]);
}

/* ============================================================
 * 密码 & 安全
 * ============================================================ */

/** 生成 bcrypt 密码哈希 */
function admin_hash_password(string $plain): string
{
    return password_hash($plain, PASSWORD_BCRYPT, ['cost' => 10]);
}
