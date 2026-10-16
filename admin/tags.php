<?php
/**
 * 标签管理：列表 / 新建 / 编辑 / 删除 / 批量清理空标签
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';

require_admin_login();

$action = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';

    if ($op === 'save') {
        $editId = (int)($_POST['id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $slug = sanitize_slug((string)($_POST['slug'] ?? ''));
        if ($name === '') { admin_flash('err','标签名不能为空'); header('Location:?'); exit; }
        if ($slug === '') { $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/','-',$name),'-')); if ($slug==='') $slug='t'.substr(md5($name),0,8); }
        $slugOk = $slug; $suf = 1;
        while (true) {
            $stmt = db()->prepare('SELECT id FROM tags WHERE slug = ?'.($editId?' AND id != ?':'').' LIMIT 1');
            $editId ? $stmt->execute([$slugOk,$editId]) : $stmt->execute([$slugOk]);
            if (!$stmt->fetch()) break;
            $suf++; $slugOk = $slug . '-' . $suf;
        }
        // name 唯一
        $stmt = db()->prepare('SELECT id FROM tags WHERE name = ?'.($editId?' AND id != ?':'').' LIMIT 1');
        $editId ? $stmt->execute([$name,$editId]) : $stmt->execute([$name]);
        if ($stmt->fetch()) { admin_flash('err','已存在同名标签'); header('Location:?'); exit; }

        if ($editId > 0) {
            $old = db()->prepare('SELECT * FROM tags WHERE id=? LIMIT 1'); $old->execute([$editId]); $old = $old->fetch();
            db()->prepare('UPDATE tags SET name=?,slug=?,updated_at=NOW() WHERE id=? LIMIT 1')->execute([$name,$slugOk,$editId]);
            admin_log('tag','update',$editId,$name,$old,['name'=>$name,'slug'=>$slugOk]);
            admin_flash('ok',"标签 #{$editId} 已更新");
        } else {
            $pdo = db();
            $pdo->prepare('INSERT INTO tags (name,slug,wallpaper_count,created_at) VALUES (?,?,0,NOW())')->execute([$name,$slugOk]);
            $nid = (int)$pdo->lastInsertId();
            admin_log('tag','create',$nid,$name,[],['id'=>$nid,'name'=>$name,'slug'=>$slugOk]);
            admin_flash('ok',"标签已创建 #{$nid}");
        }
        header('Location:?'); exit;
    }
    if ($op === 'delete') {
        admin_require_role('admin');
        $did = (int)($_POST['id'] ?? 0);
        $old = db()->prepare('SELECT * FROM tags WHERE id=? LIMIT 1'); $old->execute([$did]); $old = $old->fetch();
        if ($old) {
            if ((int)$old['wallpaper_count'] > 0) {
                admin_flash('err','该标签下还有壁纸，不可删除');
            } else {
                db()->prepare('DELETE FROM tags WHERE id=? LIMIT 1')->execute([$did]);
                db()->prepare('DELETE FROM wallpaper_tags WHERE tag_id=?')->execute([$did]);
                admin_log('tag','delete',$did,$old['name'],$old,[]);
                admin_flash('ok',"标签 #{$did} 已删除");
            }
        }
        header('Location:?'); exit;
    }
    if ($op === 'clean') {
        admin_require_role('admin');
        // 清理前先同步一次计数，确保 wallpaper_count 字段准确
        db()->exec('UPDATE tags t SET wallpaper_count = (SELECT COUNT(*) FROM wallpaper_tags wt WHERE wt.tag_id=t.id)');
        $n = (int)db()->exec('DELETE FROM tags WHERE wallpaper_count = 0');
        admin_log('tag','clean',0,"清理空标签 {$n} 个",[],['count'=>$n]);
        admin_flash('ok',"已清理 {$n} 个空标签");
        header('Location:?'); exit;
    }
    if ($op === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0; $fail = 0;
        foreach ($ids as $did) {
            $old = db()->prepare('SELECT * FROM tags WHERE id=? LIMIT 1');
            $old->execute([$did]); $old = $old->fetch();
            if (!$old) { $fail++; continue; }
            if ((int)$old['wallpaper_count'] > 0) { $fail++; continue; }
            db()->prepare('DELETE FROM tags WHERE id=? LIMIT 1')->execute([$did]);
            db()->prepare('DELETE FROM wallpaper_tags WHERE tag_id=?')->execute([$did]);
            admin_log('tag','delete',$did,$old['name'],$old,['bulk'=>true]);
            $count++;
        }
        admin_flash('ok', $fail > 0 ? "已删除 {$count} 个标签，{$fail} 个跳过（有壁纸使用）" : "已删除 {$count} 个标签");
        header('Location:?'); exit;
    }
}

if ($action === 'create' || $action === 'edit') {
    admin_render_head($action === 'create' ? '新建标签' : '编辑标签', 'tags');
    $t = null;
    if ($action === 'edit') {
        $s = db()->prepare('SELECT * FROM tags WHERE id=? LIMIT 1'); $s->execute([$id]); $t = $s->fetch();
        if (!$t) { admin_flash('err','标签不存在'); header('Location:?'); exit; }
    }
    $d = $t ? $t : ['id'=>0,'name'=>'','slug'=>''];
    admin_render_topbar($action === 'create' ? '新建标签' : '编辑标签 #'.$id,
        '<a class="text-muted" href="'.e(SITE_URL).'/admin/tags.php">标签管理</a> › '.($action==='create'?'新建':'编辑'),
        ['<a class="btn" href="'.e(SITE_URL).'/admin/tags.php">返回列表</a>']
    );
    admin_render_alerts();
    ?>
<div class="panel"><form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="save"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
  <div class="bd"><div class="form-grid">
    <div class="field"><label>标签名 <span style="color:#F04844">*</span></label>
      <input class="input" name="name" value="<?= e($d['name']) ?>" maxlength="32" required></div>
    <div class="field"><label>别名 slug（留空自动）</label>
      <input class="input" name="slug" value="<?= e($d['slug']) ?>" maxlength="32"></div>
  </div></div>
  <div class="form-footer">
    <a class="btn" href="?">取消</a><button class="btn btn-primary" type="submit"><?= $action==='create'?'创建':'保存' ?></button>
  </div>
</form></div>
<?php admin_render_foot(); exit;
}

admin_render_head('标签管理', 'tags');
$page = max(1,(int)($_GET['page']??1)); $perPage = 30;
$kw = trim((string)($_GET['kw']??''));
$where = []; $params = [];
if ($kw !== '') { $where[] = '(name LIKE ? OR slug LIKE ?)'; $params[] = "%{$kw}%"; $params[] = "%{$kw}%"; }
$whereSql = $where ? ('WHERE '.implode(' AND ',$where)) : '';
$stmt = db()->prepare("SELECT COUNT(*) FROM tags {$whereSql}"); $stmt->execute($params); $total = (int)$stmt->fetchColumn();
$offset = ($page-1)*$perPage;
$stmt = db()->prepare("SELECT t.*,(SELECT COUNT(*) FROM wallpaper_tags wt WHERE wt.tag_id=t.id) AS real_count FROM tags t {$whereSql} ORDER BY real_count DESC, t.id DESC LIMIT ?, ?");
$params[] = $offset; $params[] = $perPage;
$stmt->execute($params); $rows = $stmt->fetchAll();

admin_render_topbar('标签管理', '', [
    '<a class="btn btn-primary" href="?action=create">新建标签</a>',
]);
admin_render_alerts();
?>

<div class="panel"><form method="get" class="filter-bar">
  <div class="field" style="flex:1;"><label>搜索</label>
    <input class="input" name="kw" value="<?= e($kw) ?>" placeholder="按标签名 / slug 搜索"></div>
  <button class="btn btn-primary" type="submit">查询</button>
  <a class="btn" href="?">重置</a>
  <?php admin_render_clear_button('clean', '清理空标签', '确定清理所有壁纸数为 0 的标签？该操作不可恢复。'); ?>
</form></div>

<div class="panel">
  <form id="tagBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('tag', '确定删除选中的标签？有壁纸使用的标签会自动跳过。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th><th>名称</th><th style="width:180px;">别名 slug</th>
    <th style="width:120px;">壁纸数</th><th style="width:180px;">创建时间</th><th style="width:160px;">操作</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $t): ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int)$t['id'] ?>" class="tagCheck" onchange="adminUpdateCount('tag')"></td>
    <td>#<?= (int)$t['id'] ?></td>
    <td class="fw-700"><?= e($t['name']) ?></td>
    <td><code class="code-tag"><?= e($t['slug']) ?></code></td>
    <td><?= (int)$t['real_count'] ?></td>
    <td class="text-muted text-sm"><?= e($t['created_at']) ?></td>
    <td><div class="row-act">
      <a class="btn btn-sm" href="?action=edit&id=<?= (int)$t['id'] ?>">编辑</a>
      <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('delete',{id:<?= (int)$t['id'] ?>},'确定删除？仅空标签可删除。')"<?= (int)$t['real_count']>0?' disabled':'' ?>>删除</button>
    </div></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="7" class="empty-state">暂无标签数据</td></tr><?php endif; ?>
  </tbody></table>
  <?= admin_paginate($page, (int)ceil($total/$perPage), $total, $perPage, ['kw'=>$kw]) ?>
  </form>
</div>
<?php
admin_render_bulk_js();
admin_render_foot(); ?>
