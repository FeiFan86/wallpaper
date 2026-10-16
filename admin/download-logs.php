<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_admin_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    if (($_POST['_op'] ?? '') === 'clear') {
        admin_require_role('admin');
        db()->exec('TRUNCATE TABLE download_logs');
        admin_log('system', 'clear_logs', 0, '清空下载记录');
        admin_flash('ok', '下载记录已清空');
        header('Location: ?'); exit;
    }
    if (($_POST['_op'] ?? '') === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $did) {
            db()->prepare('DELETE FROM download_logs WHERE id=? LIMIT 1')->execute([$did]);
            $count++;
        }
        admin_log('system','bulk_delete',0,"批量删除 {$count} 条下载记录");
        admin_flash('ok', "已删除 {$count} 条下载记录");
        header('Location:?'); exit;
    }
}

admin_render_head('下载记录', 'downloads');
$page = max(1,(int)($_GET['page']??1)); $perPage = max(10, min(100, (int)setting('log_per_page', 20)));
$kw = trim((string)($_GET['kw']??''));
$wid = (int)($_GET['wallpaper_id'] ?? 0);
$where = []; $params = [];
if ($kw !== '') { $where[] = '(ip LIKE ? OR user_agent LIKE ? OR referer LIKE ?)'; $params[]="%{$kw}%"; $params[]="%{$kw}%"; $params[]="%{$kw}%"; }
if ($wid > 0) { $where[] = 'wallpaper_id = ?'; $params[] = $wid; }
$whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$stmt = db()->prepare("SELECT COUNT(*) FROM download_logs {$whereSql}"); $stmt->execute($params); $total = (int)$stmt->fetchColumn();
$offset = ($page-1)*$perPage;
$stmt = db()->prepare("SELECT l.*,w.title AS wall_title FROM download_logs l LEFT JOIN wallpapers w ON w.id=l.wallpaper_id {$whereSql} ORDER BY l.id DESC LIMIT {$offset},{$perPage}");
$stmt->execute($params); $rows = $stmt->fetchAll();

admin_render_topbar('下载记录', '', [
    '<span class="tag tag-info">累计 '.number_format($total).' 次下载</span>',
]);
admin_render_alerts();
?>
<div class="panel"><form method="get" class="filter-bar">
  <div class="field" style="flex:1;"><label>关键字（IP/UA/来源）</label>
    <input class="input" name="kw" value="<?= e($kw) ?>"></div>
  <div class="field"><label>壁纸 ID</label>
    <input class="input" name="wallpaper_id" type="number" value="<?= $wid>0?$wid:'' ?>"></div>
  <button class="btn btn-primary" type="submit">查询</button>
  <a class="btn" href="?">重置</a>
  <?php admin_render_clear_button('clear', '清空记录', '确认清空全部下载记录？此操作不可恢复。'); ?>
</form></div>

<div class="panel">
  <form id="dlBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('dl', '确定删除选中的下载记录？此操作不可恢复。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th><th>壁纸</th><th style="width:140px;">IP</th><th style="width:86px;">存储</th>
    <th style="width:100px;">文件大小</th><th style="width:180px;">时间</th><th>UA / Referer</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="dlCheck" onchange="adminUpdateCount('dl')"></td>
    <td>#<?= (int)$r['id'] ?></td>
    <td><?php if ($r['wall_title']): ?>
      <a target="_blank" href="<?= e(SITE_URL) ?>/detail/<?= (int)$r['wallpaper_id'] ?>" class="cell-title"><?= e(excerpt($r['wall_title'],36)) ?></a>
      <div class="cell-sub">ID: #<?= (int)$r['wallpaper_id'] ?> · <?= e(excerpt($r['file_path'],36)) ?></div>
      <?php else: ?>
      <span style="color:var(--danger);">壁纸已删除</span>
      <div class="cell-sub"><?= e(excerpt($r['file_path'],48)) ?></div>
      <?php endif; ?>
    </td>
    <td><code class="code-tag"><?= e($r['ip']) ?></code></td>
    <td><?= $r['storage_type']==='r2' ? '<span class="tag tag-info">☁ R2</span>' : '<span class="tag tag-mute">💾 本地</span>' ?></td>
    <td><?= format_size((int)$r['file_size']) ?></td>
    <td class="text-muted text-sm"><?= e($r['created_at']) ?></td>
    <td style="max-width:400px;" class="text-sm">
      <div><b>UA：</b><?= e(excerpt($r['user_agent'],80)) ?></div>
      <?php if (!empty($r['referer'])): ?><div style="margin-top:3px;"><b>Ref：</b><?= e(excerpt($r['referer'],80)) ?></div><?php endif; ?>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="8" class="empty-state">暂无下载记录</td></tr><?php endif; ?>
  </tbody></table>
  <?= admin_paginate($page, (int)ceil($total/$perPage), $total, $perPage, ['kw'=>$kw,'wallpaper_id'=>$wid]) ?>
  </form>
</div>
<?php
admin_render_bulk_js();
admin_render_foot(); ?>
