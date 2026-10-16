<?php
/**
 * 管理员管理（仅 super_admin 可访问）：列表 / 新建 / 编辑 / 删除 / 重置密码
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';

require_admin_login();
admin_require_role('super_admin');

$action = $_GET['action'] ?? 'list';
$id = (int)($_GET['id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';

    if ($op === 'save') {
        $editId = (int)($_POST['id'] ?? 0);
        $username = trim((string)($_POST['username'] ?? ''));
        $display  = trim((string)($_POST['display_name'] ?? ''));
        $password = (string)($_POST['password'] ?? '');
        $password2= (string)($_POST['password2'] ?? '');
        $role     = in_array($_POST['role'] ?? 'admin', ['super_admin','admin','editor'], true) ? $_POST['role'] : 'admin';
        $status   = (int)($_POST['status'] ?? 1);
        if ($username === '' || !preg_match('/^[a-zA-Z0-9_\-]{3,32}$/', $username)) {
            admin_flash('err','用户名 3-32 位，仅允许字母数字和 - _'); header('Location:'.$_SERVER['REQUEST_URI']); exit;
        }
        $stmt = db()->prepare('SELECT id FROM admins WHERE username = ?'.($editId?' AND id != ?':'').' LIMIT 1');
        $editId ? $stmt->execute([$username,$editId]) : $stmt->execute([$username]);
        if ($stmt->fetch()) { admin_flash('err','已存在同名管理员'); header('Location:'.$_SERVER['REQUEST_URI']); exit; }
        if (!$editId) {
            if ($password === '' || $password !== $password2) {
                admin_flash('err','请填写一致的密码'); header('Location:'.$_SERVER['REQUEST_URI']); exit;
            }
            if (strlen($password) < 6) { admin_flash('err','密码至少 6 位'); header('Location:'.$_SERVER['REQUEST_URI']); exit; }
        }
        if ($password !== '' && $password !== $password2) {
            admin_flash('err','两次输入的密码不一致'); header('Location:'.$_SERVER['REQUEST_URI']); exit;
        }
        if ($password !== '' && strlen($password) < 6) {
            admin_flash('err','密码至少 6 位'); header('Location:'.$_SERVER['REQUEST_URI']); exit;
        }

        if ($editId > 0) {
            $old = db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1'); $old->execute([$editId]); $old=$old->fetch();
            if (!$old) { admin_flash('err','目标不存在'); header('Location:?'); exit; }
            if ($password !== '') {
                db()->prepare('UPDATE admins SET username=?,display_name=?,password_hash=?,role=?,status=?,updated_at=NOW() WHERE id=? LIMIT 1')
                    ->execute([$username,$display,admin_hash_password($password),$role,$status,$editId]);
            } else {
                db()->prepare('UPDATE admins SET username=?,display_name=?,role=?,status=?,updated_at=NOW() WHERE id=? LIMIT 1')
                    ->execute([$username,$display,$role,$status,$editId]);
            }
            admin_log('admin','update',$editId,$username,$old,['username'=>$username,'role'=>$role,'status'=>$status]);
            admin_flash('ok',"管理员 #{$editId} 已更新");
        } else {
            $pdo = db();
            $pdo->prepare('INSERT INTO admins (username,password_hash,display_name,role,status,created_at,updated_at) VALUES (?,?,?,?,?,NOW(),NOW())')
                ->execute([$username, admin_hash_password($password), $display, $role, $status]);
            $nid = (int)$pdo->lastInsertId();
            admin_log('admin','create',$nid,$username,[],['id'=>$nid,'username'=>$username,'role'=>$role]);
            admin_flash('ok',"管理员已创建 #{$nid}");
        }
        header('Location:?'); exit;
    }

    if ($op === 'reset_pwd') {
        $rid = (int)($_POST['id'] ?? 0);
        $pwd = (string)($_POST['password'] ?? '');
        $pwd2= (string)($_POST['password2'] ?? '');
        if ($pwd === '' || $pwd !== $pwd2 || strlen($pwd) < 6) { admin_flash('err','请填写一致的新密码（至少 6 位）'); header('Location:?'); exit; }
        db()->prepare('UPDATE admins SET password_hash=?,fail_count=0,lock_until=NULL,updated_at=NOW() WHERE id=? LIMIT 1')
            ->execute([admin_hash_password($pwd), $rid]);
        admin_log('admin','reset_pwd',$rid,'重置密码',[],['admin_id'=>$rid]);
        admin_flash('ok','密码已重置');
        header('Location:?'); exit;
    }

    if ($op === 'delete') {
        admin_require_role('super_admin');
        $did = (int)($_POST['id'] ?? 0);
        if ($did === (int)($_SESSION['admin_id'])) { admin_flash('err','不能删除自己'); header('Location:?'); exit; }
        $old = db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1'); $old->execute([$did]); $old = $old->fetch();
        if ($old) {
            db()->prepare('DELETE FROM admins WHERE id=? LIMIT 1')->execute([$did]);
            admin_log('admin','delete',$did,$old['username'],$old,[]);
            admin_flash('ok',"管理员 #{$did} 已删除");
        }
        header('Location:?'); exit;
    }

    if ($op === 'bulk_delete') {
        admin_require_role('super_admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0; $fail = 0;
        foreach ($ids as $did) {
            if ($did === (int)($_SESSION['admin_id'])) { $fail++; continue; }
            $old = db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1');
            $old->execute([$did]); $old = $old->fetch();
            if (!$old) { $fail++; continue; }
            db()->prepare('DELETE FROM admins WHERE id=? LIMIT 1')->execute([$did]);
            admin_log('admin','delete',$did,$old['username'],$old,['bulk'=>true]);
            $count++;
        }
        admin_flash('ok', $fail > 0 ? "已删除 {$count} 个管理员，{$fail} 个跳过（自己或不存在）" : "已删除 {$count} 个管理员");
        header('Location:?'); exit;
    }
}

if ($action === 'create' || $action === 'edit') {
    admin_render_head($action==='create'?'新建管理员':'编辑管理员', 'admins');
    $a = null;
    if ($action === 'edit') {
        $s = db()->prepare('SELECT * FROM admins WHERE id=? LIMIT 1'); $s->execute([$id]); $a=$s->fetch();
        if (!$a) { admin_flash('err','目标不存在'); header('Location:?'); exit; }
    }
    $d = $a ? $a : ['id'=>0,'username'=>'','display_name'=>'','role'=>'admin','status'=>1];
    admin_render_topbar($action==='create'?'新建管理员':'编辑管理员 #'.$id,
        '<a class="text-muted" href="'.e(SITE_URL).'/admin/admins.php">管理员</a> › '.($action==='create'?'新建':'编辑'),
        ['<a class="btn" href="?">返回列表</a>']);
    admin_render_alerts();
    ?>
<div class="panel"><form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="save"><input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
<div class="bd"><div class="form-grid">
  <div class="field"><label>登录名 <span style="color:#F04844">*</span></label>
    <input class="input" name="username" value="<?= e($d['username']) ?>" maxlength="32" required placeholder="3-32 位字母数字-_"></div>
  <div class="field"><label>显示名称</label>
    <input class="input" name="display_name" value="<?= e($d['display_name']) ?>" maxlength="32" placeholder="默认同登录名"></div>
  <div class="field">
    <label>密码 <?php if ($action==='create'): ?><span style="color:#F04844">*</span><?php else: ?>（留空不修改）<?php endif; ?></label>
    <input class="input" type="password" name="password" autocomplete="new-password">
  </div>
  <div class="field"><label>再次输入密码</label>
    <input class="input" type="password" name="password2" autocomplete="new-password"></div>
  <div class="field"><label>角色</label>
    <select class="select" name="role">
      <?php foreach (['super_admin'=>'超级管理员（全部权限）','admin'=>'管理员（不含管理员管理）','editor'=>'编辑（仅内容）'] as $k=>$v): ?>
        <option value="<?= e($k) ?>" <?= ($d['role']??'admin')===$k?'selected':'' ?>><?= e($v) ?></option>
      <?php endforeach; ?>
    </select></div>
  <div class="field"><label>状态</label>
    <select class="select" name="status">
      <option value="1" <?= (int)$d['status']===1?'selected':'' ?>>正常</option>
      <option value="0" <?= (int)$d['status']===0?'selected':'' ?>>禁用</option>
    </select></div>
</div></div>
<div style="padding:16px 22px;border-top:1px solid var(--line);background:#FAFAFB;display:flex;gap:10px;justify-content:flex-end;">
  <a class="btn" href="?">取消</a><button class="btn btn-primary" type="submit"><?= $action==='create'?'创建':'保存' ?></button>
</div>
</form></div>
<?php admin_render_foot(); exit;
}

admin_render_head('管理员', 'admins');
$stmt = db()->query('SELECT * FROM admins ORDER BY id ASC');
$rows = $stmt->fetchAll();
admin_render_topbar('管理员', '', [
    '<a class="btn btn-primary" href="?action=create">＋ 新建管理员</a>',
]);
admin_render_alerts();
?>
<div class="panel">
  <form id="admBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('adm', '确定删除选中的管理员？此操作不可恢复。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th><th>登录名</th><th style="width:140px;">显示名称</th>
    <th style="width:120px;">角色</th><th style="width:100px;">状态</th>
    <th style="width:120px;">失败/锁定</th><th style="width:160px;">最近登录</th>
    <th style="width:240px;">操作</th>
  </tr></thead><tbody>
  <?php $roleMap = ['super_admin'=>'超级管理员','admin'=>'管理员','editor'=>'编辑'];
        $roleColor=['super_admin'=>'tag-danger','admin'=>'tag-xy','editor'=>'tag-info']; ?>
  <?php foreach ($rows as $r): ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="admCheck" onchange="adminUpdateCount('adm')"<?= (int)$r['id']===(int)$_SESSION['admin_id']?' disabled':'' ?>></td>
    <td>#<?= (int)$r['id'] ?></td>
    <td><b><?= e($r['username']) ?></b></td>
    <td><?= e($r['display_name'] ?: '-') ?></td>
    <td><span class="tag <?= $roleColor[$r['role']] ?? 'tag-mute' ?>"><?= e($roleMap[$r['role']] ?? $r['role']) ?></span></td>
    <td><?= (int)$r['status']===1 ? '<span class="tag tag-ok">正常</span>' : '<span class="tag tag-danger">禁用</span>' ?></td>
    <td>
      失败 <?= (int)$r['fail_count'] ?>
      <?php if (!empty($r['lock_until']) && strtotime($r['lock_until'])>time()): ?>
        <div style="margin-top:2px;"><span class="tag tag-danger">已锁</span></div>
      <?php endif; ?>
    </td>
    <td class="cell-sub">
      <?= $r['last_login_at'] ? e($r['last_login_at']) : '<span class="cell-sub">从未</span>' ?>
      <?php if ($r['last_login_ip']): ?><div class="cell-sub">IP: <?= e($r['last_login_ip']) ?></div><?php endif; ?>
    </td>
    <td><div class="row-act">
      <a class="btn btn-sm" href="?action=edit&id=<?= (int)$r['id'] ?>">编辑</a>
      <!-- 重置密码（Modal 用 confirm+prompt 简单实现） -->
      <button class="btn btn-sm" type="button" onclick="resetPwd(<?= (int)$r['id'] ?>, '<?= e($r['username']) ?>')">重置密码</button>
      <?php if ((int)$r['id'] !== (int)$_SESSION['admin_id']): ?>
      <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('delete',{id:<?= (int)$r['id'] ?>},'确定删除该管理员？')">删除</button>
      <?php endif; ?>
    </div></td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?><tr><td colspan="9" class="empty-state">暂无管理员数据</td></tr><?php endif; ?>
  </tbody></table>
  </form>
</div>

<form id="resetForm" method="post" style="display:none;"><?= csrf_field() ?>
  <input type="hidden" name="_op" value="reset_pwd">
  <input type="hidden" name="id" id="rp_id">
  <input type="hidden" name="password" id="rp_pwd">
  <input type="hidden" name="password2" id="rp_pwd2">
</form>
<script>
function resetPwd(id, name) {
  var p = prompt('为管理员 ' + name + ' 设置新密码（至少 6 位）：', '');
  if (p === null) return;
  p = p || '';
  if (p.length < 6) { alert('密码至少 6 位'); return; }
  var p2 = prompt('再输入一次新密码：', '');
  if (p !== p2) { alert('两次输入不一致'); return; }
  document.getElementById('rp_id').value = id;
  document.getElementById('rp_pwd').value = p;
  document.getElementById('rp_pwd2').value = p2;
  document.getElementById('resetForm').submit();
}
</script>
<?php
admin_render_bulk_js();
admin_render_foot(); ?>
