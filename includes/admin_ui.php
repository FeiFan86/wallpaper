<?php
/**
 * 后台 UI 辅助：输出侧边栏、顶栏、页头
 * 用法：在页面顶部 require_admin_login() 后调用 admin_render_head() / admin_render_sidebar() / admin_render_foot()
 */

/** 输出 <head> 和开场 <body> 容器，参数为当前页标题 */
function admin_render_head(string $pageTitle, string $activeNav = ''): void
{
    $title = $pageTitle . ' · ' . SITE_NAME . ' 后台';
    $admin = admin_current();
    $name = $admin ? ($admin['display_name'] ?: $admin['username']) : '';
    $roleMap = ['super_admin' => '超级管理员', 'admin' => '管理员', 'editor' => '编辑'];
    $role = $roleMap[$admin['role'] ?? 'editor'] ?? '编辑';
    $cssVer = asset_version('/assets/css/admin.css');
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="robots" content="noindex,nofollow">
<title><?= e($title) ?></title>
<link rel="stylesheet" href="<?= e(SITE_URL) ?>/assets/css/admin.css<?= e($cssVer) ?>">
</head>
<body>
<div class="app">
<?php admin_render_sidebar($activeNav, $name, $role); ?>
<div class="main">
  <?php
}

/** 输出侧边栏 */
function admin_render_sidebar(string $active, string $name = '', string $role = '编辑'): void
{
    $items = [
        'index'     => ['title' => '仪表盘', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="9"/><rect x="14" y="3" width="7" height="5"/><rect x="14" y="12" width="7" height="9"/><rect x="3" y="16" width="7" height="5"/></svg>'],
        'wallpapers'=> ['title' => '壁纸管理', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg>'],
        'categories'=> ['title' => '分类管理', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 7h18M3 12h18M3 17h18"/></svg>'],
        'tags'      => ['title' => '标签管理', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41 13.42 20.58a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><circle cx="7" cy="7" r="1.5"/></svg>'],
        'api'       => ['title' => 'API 抓取', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="16 18 22 12 16 6"/><polyline points="8 6 2 12 8 18"/></svg>'],
        'schedules' => ['title' => '定时任务', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>'],
        'downloads' => ['title' => '下载记录', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>'],
        'logs'      => ['title' => '操作日志', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>'],
        'security' => ['title' => '安全防护', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>'],
        'ads'       => ['title' => '广告管理', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 11l18-5v12L3 14v-3z"/><path d="M7 12v5a2 2 0 0 1-2 2H4a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1h3z"/></svg>'],
        'admins'    => ['title' => '管理员',   'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>'],
        'settings'  => ['title' => '系统设置', 'ico' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>'],
    ];
    $urlMap = [
        'index' => SITE_URL . '/admin/index.php',
        'wallpapers' => SITE_URL . '/admin/wallpapers.php',
        'categories' => SITE_URL . '/admin/categories.php',
        'tags' => SITE_URL . '/admin/tags.php',
        'api' => SITE_URL . '/admin/api-sources.php',
        'schedules' => SITE_URL . '/admin/api-schedules.php',
        'downloads' => SITE_URL . '/admin/download-logs.php',
        'logs' => SITE_URL . '/admin/admin-logs.php',
        'security' => SITE_URL . '/admin/security.php',
        'ads' => SITE_URL . '/admin/ads.php',
        'admins' => SITE_URL . '/admin/admins.php',
        'settings' => SITE_URL . '/admin/settings.php',
    ];
    ?>
<aside class="sidebar">
  <div class="brand">
    <div class="logo">W</div>
    <div>
      <b><?= e(SITE_NAME) ?></b>
      <span>管理后台</span>
    </div>
  </div>
  <?php foreach ($items as $k => $it):
        $cls = $k === $active ? 'nav-item active' : 'nav-item';
        $href = $urlMap[$k] ?? '#';
        echo "<a class=\"{$cls}\" href=\"",e($href),"\">",$it['ico'],"<span>",e($it['title']),"</span></a>";
  endforeach; ?>
  <div class="me">
    <div class="name"><?= e($name ?: '(未登录)') ?> · <?= e($role) ?></div>
    <form method="post" action="<?= e(SITE_URL) ?>/admin/login.php?action=logout" onsubmit="return confirm('确定退出？');">
      <?= csrf_field() ?>
      <button class="btn-logout" type="submit">退出登录</button>
    </form>
  </div>
</aside>
<?php
}

/** 顶栏 + 面包屑 */
function admin_render_topbar(string $title, string $crumbs = '', array $actions = []): void
{
    ?>
<div class="topbar">
  <div>
    <h1><?= e($title) ?></h1>
    <?php if ($crumbs !== ''): ?><div class="crumbs"><?= $crumbs ?></div><?php endif; ?>
  </div>
  <div class="actions">
    <a class="btn" href="<?= e(SITE_URL) ?>/" target="_blank" title="在新窗口打开首页">返回首页</a>
    <?php foreach ($actions as $a) echo $a, "\n"; ?>
  </div>
</div>
<?php
}

/** 告警消息输出（读取 session flash，一次性） */
function admin_render_alerts(): void
{
    if (empty($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) return;
    $flash = $_SESSION['_flash'];
    unset($_SESSION['_flash']);
    $icoMap = [
        'ok'   => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>',
        'err'  => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="15" y1="9" x2="9" y2="15"/><line x1="9" y1="9" x2="15" y2="15"/></svg>',
        'warn' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>',
        'info' => '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>',
    ];
    echo '<div class="alerts">';
    foreach ($flash as $f) {
        [$type, $msg] = $f;
        $type = in_array($type, ['ok','err','warn','info'], true) ? $type : 'info';
        $ico = $icoMap[$type];
        echo "<div class=\"alert {$type}\">{$ico}<span>",e($msg),"</span><button type=button class=close onclick=\"this.parentNode.style.display='none'\">×</button></div>";
    }
    echo '</div>';
}

/** 写一条 flash 消息（重定向前调用） */
function admin_flash(string $type, string $msg): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_name(ADMIN_SESSION_NAME); session_start();
    }
    if (!isset($_SESSION['_flash']) || !is_array($_SESSION['_flash'])) {
        $_SESSION['_flash'] = [];
    }
    $_SESSION['_flash'][] = [$type, $msg];
}

/** 关闭 .main 和 .app 容器 */
function admin_render_foot(): void
{
    ?>
</div>
</div>
</body>
</html>
<?php
}

/** 简单分页：返回 HTML（后台风格） */
function admin_paginate(int $page, int $totalPages, int $total, int $perPage, array $queryParams = []): string
{
    $buildUrl = function (int $p) use ($queryParams): string {
        $params = array_merge($queryParams, ['page' => $p]);
        $qs = http_build_query($params);
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        return $path . ($qs ? '?' . $qs : '');
    };
    if ($totalPages <= 1) $totalPages = 1;
    $from = ($page - 1) * $perPage + 1;
    if ($total === 0) $from = 0;
    $to = min($page * $perPage, $total);
    $html = '<div class="pg"><div class="info">共 <b>' . (int)$total . '</b> 条，显示 ' . (int)$from . '–' . (int)$to . '</div><div class="btns">';
    if ($page > 1) $html .= '<a class="pbtn" href="' . e($buildUrl($page - 1)) . '">‹ 上一页</a>';
    else            $html .= '<span class="pbtn disabled">‹ 上一页</span>';
    $start = max(1, $page - 2);
    $end   = min($totalPages, $page + 2);
    if ($start > 1) { $html .= '<a class="pbtn" href="' . e($buildUrl(1)) . '">1</a>'; if ($start > 2) $html .= '<span class="pbtn disabled">…</span>'; }
    for ($i = $start; $i <= $end; $i++) {
        if ($i === $page) $html .= '<span class="pbtn active">' . $i . '</span>';
        else              $html .= '<a class="pbtn" href="' . e($buildUrl($i)) . '">' . $i . '</a>';
    }
    if ($end < $totalPages) { if ($end < $totalPages - 1) $html .= '<span class="pbtn disabled">…</span>'; $html .= '<a class="pbtn" href="' . e($buildUrl($totalPages)) . '">' . $totalPages . '</a>'; }
    if ($page < $totalPages) $html .= '<a class="pbtn" href="' . e($buildUrl($page + 1)) . '">下一页 ›</a>';
    else                     $html .= '<span class="pbtn disabled">下一页 ›</span>';
    $html .= '</div></div>';
    return $html;
}

/**
 * 渲染批量操作栏（全选 + 已选计数 + 删除所选按钮）
 * 统一所有列表页的批量操作样式
 * @param string $prefix 前缀（如 wp/cat/sch/dl/al/tag/admin），用于区分不同页面的元素 ID
 * @param string $confirmMsg 删除确认提示文案
 */
function admin_render_bulk_bar(string $prefix, string $confirmMsg = '确定删除选中项？此操作不可恢复。'): void
{
    $p = $prefix;
    ?>
<div class="bulk-bar">
  <div class="bulk-left">
    <label class="bulk-check">
      <input type="checkbox" id="<?= $p ?>CheckAll" onchange="adminToggleAll('<?= $p ?>',this.checked)">
      <b>全选</b>
    </label>
    <span class="text-muted text-sm" id="<?= $p ?>CheckedCount">已选 0 项</span>
  </div>
  <button class="btn btn-danger btn-sm" type="submit" id="<?= $p ?>BulkDelBtn" disabled>删除所选</button>
</div>
<script>
(function(){
  var f=document.getElementById('<?= $p ?>BulkForm');
  if(f)f.onsubmit=function(){return confirm('<?= e($confirmMsg) ?>');};
})();
</script>
<?php
}

/**
 * 渲染清空按钮（放在筛选栏重置按钮旁边）
 * 用 <a> + onclick 触发隐藏 form 提交，避免嵌套 form
 * @param string $formId 隐藏 form 的 ID
 * @param string $op     _op 值（如 clear/clean）
 * @param string $text   按钮文案（如 清空记录/清空日志/清理空标签）
 * @param string $confirm 确认提示文案
 */
function admin_render_clear_button(string $op, string $text, string $confirm = '确认清空全部数据？此操作不可恢复。'): void
{
    $csrf = e(csrf_token());
    $op   = e($op);
    $msg  = e($confirm);
    $label = e($text);
    // 通过 JS 动态创建并提交 form，避免 HTML form 嵌套问题（按钮可放在任意位置，包括另一个 form 内部）
    ?>
<a class="btn btn-danger btn-sm" href="#" onclick="if(confirm('<?= $msg ?>')){var f=document.createElement('form');f.method='POST';f.action='';f.style.display='none';var i1=document.createElement('input');i1.type='hidden';i1.name='csrf_token';i1.value='<?= $csrf ?>';var i2=document.createElement('input');i2.type='hidden';i2.name='_op';i2.value='<?= $op ?>';f.appendChild(i1);f.appendChild(i2);document.body.appendChild(f);f.submit();}return false;"><?= $label ?></a>
<?php
}

/**
 * 输出批量操作的公共 JavaScript（每个页面只需调用一次）
 * 提供 adminToggleAll / adminUpdateCount / adminPost 全局函数
 */
function admin_render_bulk_js(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $csrfToken = e(csrf_token());
    ?>
<script>
var ADMIN_CSRF_TOKEN = '<?= $csrfToken ?>';
function adminToggleAll(prefix,checked){
  document.querySelectorAll('.'+prefix+'Check').forEach(function(c){c.checked=checked;});
  adminUpdateCount(prefix);
}
function adminUpdateCount(prefix){
  var cbs=document.querySelectorAll('.'+prefix+'Check');
  var n=0;
  cbs.forEach(function(c){if(c.checked)n++;});
  var el=document.getElementById(prefix+'CheckedCount');
  if(el) el.textContent='已选 '+n+' 项';
  var btn=document.getElementById(prefix+'BulkDelBtn');
  if(btn) btn.disabled=(n===0);
  var all=document.getElementById(prefix+'CheckAll');
  if(all) all.checked=n>0 && n===cbs.length;
}
/* 通用 POST 提交：动态创建 form 到 body，避免 HTML form 嵌套问题 */
function adminPost(op, params, confirmMsg){
  if(confirmMsg && !confirm(confirmMsg)) return false;
  var f=document.createElement('form');
  f.method='POST';f.action='';f.style.display='none';
  var i1=document.createElement('input');i1.type='hidden';i1.name='csrf_token';i1.value=ADMIN_CSRF_TOKEN;
  var i2=document.createElement('input');i2.type='hidden';i2.name='_op';i2.value=op;
  f.appendChild(i1);f.appendChild(i2);
  if(params && typeof params==='object'){
    for(var k in params){if(params.hasOwnProperty(k)){
      var inp=document.createElement('input');inp.type='hidden';inp.name=k;inp.value=params[k];
      f.appendChild(inp);
    }}
  }
  document.body.appendChild(f);f.submit();
}
</script>
<?php
}
