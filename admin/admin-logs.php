<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_admin_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['_op'] ?? '') === 'clear') {
        admin_require_role('admin');
        db()->exec('TRUNCATE TABLE admin_logs');
        admin_log('system', 'clear_logs', 0, '清空操作日志');
        admin_flash('ok', '操作日志已清空');
        header('Location: ?'); exit;
    }
    if (($_POST['_op'] ?? '') === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $did) {
            db()->prepare('DELETE FROM admin_logs WHERE id=? LIMIT 1')->execute([$did]);
            $count++;
        }
        admin_log('system','bulk_delete',0,"批量删除 {$count} 条操作日志");
        admin_flash('ok', "已删除 {$count} 条操作日志");
        header('Location:?'); exit;
    }
}

admin_render_head('操作日志', 'logs');
$page = max(1,(int)($_GET['page']??1)); $perPage = max(10, min(100, (int)setting('log_per_page', 20)));
$mod = trim((string)($_GET['module']??''));
$aid = (int)($_GET['admin_id'] ?? 0);
$where = []; $params = [];
if ($mod !== '') { $where[] = 'module = ?'; $params[] = $mod; }
if ($aid > 0) { $where[] = 'admin_id = ?'; $params[] = $aid; }
$whereSql = $where ? 'WHERE '.implode(' AND ',$where) : '';
$stmt = db()->prepare("SELECT COUNT(*) FROM admin_logs {$whereSql}"); $stmt->execute($params); $total = (int)$stmt->fetchColumn();
$offset = ($page-1)*$perPage;
$stmt = db()->prepare("SELECT * FROM admin_logs {$whereSql} ORDER BY id DESC LIMIT {$offset},{$perPage}");
$stmt->execute($params); $rows = $stmt->fetchAll();

admin_render_topbar('操作日志', '', [
    '<span class="tag tag-info">共 '.number_format($total).' 条记录</span>',
]);
admin_render_alerts();
?>
<div class="panel"><form method="get" class="filter-bar">
  <div class="field"><label>模块</label>
    <select class="select" name="module">
      <option value="">全部</option>
      <?php foreach (['auth'=>'登录鉴权','wallpaper'=>'壁纸','category'=>'分类','tag'=>'标签','api_source'=>'API来源','settings'=>'设置','admin'=>'管理员'] as $k=>$v): ?>
        <option value="<?= e($k) ?>" <?= $mod===$k?'selected':'' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select></div>
  <div class="field"><label>管理员 ID</label>
    <input class="input" type="number" name="admin_id" value="<?= $aid>0?$aid:'' ?>"></div>
  <button class="btn btn-primary" type="submit">查询</button>
  <a class="btn" href="?">重置</a>
  <?php admin_render_clear_button('clear', '清空日志', '确认清空全部操作日志？此操作不可恢复。'); ?>
</form></div>

<div class="panel">
  <form id="alBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('al', '确定删除选中的操作日志？此操作不可恢复。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th><th style="width:110px;">时间</th>
    <th style="width:100px;">管理员</th><th style="width:90px;">模块</th>
    <th style="width:90px;">操作</th><th style="width:90px;">目标</th>
    <th>详情</th><th style="width:160px;">IP</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="alCheck" onchange="adminUpdateCount('al')"></td>
    <td>#<?= (int)$r['id'] ?></td>
    <td class="text-muted text-sm"><?= e($r['created_at']) ?></td>
    <td><b><?= e($r['admin_name'] ?: '-') ?></b><div class="cell-sub">ID: <?= (int)$r['admin_id'] ?></div></td>
    <td>
      <?php $modM=['auth'=>'<span class="tag tag-info">登录鉴权</span>','wallpaper'=>'<span class="tag tag-xy">壁纸</span>','category'=>'<span class="tag tag-mute">分类</span>','tag'=>'<span class="tag tag-mute">标签</span>','api_source'=>'<span class="tag tag-warn">API来源</span>','settings'=>'<span class="tag tag-ok">设置</span>','admin'=>'<span class="tag tag-danger">管理员</span>'];
            echo $modM[$r['module']] ?? '<span class="tag tag-mute">'.e($r['module']).'</span>'; ?>
    </td>
    <td><?= e($r['action']) ?></td>
    <td><?= (int)$r['target_id']>0 ? '<div>ID: #'.(int)$r['target_id'].'</div>' : '' ?>
        <div class="cell-sub"><?= e(excerpt($r['target_info'],24)) ?></div></td>
    <td style="max-width:360px;line-height:1.5;" class="text-sm">
      <div><?= e(excerpt($r['target_info'],80)) ?></div>
      <?php if (!empty($r['old_data'])): ?><div style="margin-top:3px;color:#999;"><b>旧：</b><?= e(excerpt($r['old_data'],120)) ?></div><?php endif; ?>
      <?php if (!empty($r['new_data'])): ?><div style="margin-top:3px;color:#12863D;"><b>新：</b><?= e(excerpt($r['new_data'],120)) ?></div><?php endif; ?>
    </td>
    <td><code class="code-tag"><?= e($r['ip']) ?></code>
      <div class="cell-sub"><?= e(excerpt($r['user_agent'],28)) ?></div></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="9" class="empty-state">暂无操作日志</td></tr><?php endif; ?>
  </tbody></table>
  <?= admin_paginate($page, (int)ceil($total/$perPage), $total, $perPage, ['module'=>$mod,'admin_id'=>$aid]) ?>
  </form>
</div>
<?php
admin_render_bulk_js();
admin_render_foot(); ?>
