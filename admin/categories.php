<?php
/**
 * 分类管理：列表 / 新建 / 编辑 / 删除 / 排序
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/media.php';

require_admin_login();

$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);

/* ================= POST 处理 ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';

    if ($op === 'save') {
        $editId    = (int)($_POST['id'] ?? 0);
        $name      = trim((string)($_POST['name'] ?? ''));
        $slug      = sanitize_slug((string)($_POST['slug'] ?? ''));
        $desc      = trim((string)($_POST['description'] ?? ''));
        $sort      = (int)($_POST['sort'] ?? 0);
        $status    = (int)($_POST['status'] ?? 1) ? 1 : 0;
        $storage   = setting('default_storage', DEFAULT_STORAGE_TYPE);
        $coverPath = trim((string)($_POST['cover_path'] ?? ''));
        $iconPath  = trim((string)($_POST['icon_path'] ?? ''));
        // 封面 + 图标统一存本地，不走 R2
        $coverStorage = 'local';
        $iconStorage  = 'local';

        if ($name === '') { admin_flash('err','分类名称不能为空'); header('Location:'.$_SERVER['REQUEST_URI']); exit; }
        if ($slug === '') {
            $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
            if ($slug === '') $slug = 'cat-' . ($editId ?: time());
        }
        $slugOk = $slug; $suf = 1;
        while (true) {
            $stmt = db()->prepare('SELECT id FROM categories WHERE slug = ?'.($editId ? ' AND id != ?' : '').' LIMIT 1');
            $editId ? $stmt->execute([$slugOk,$editId]) : $stmt->execute([$slugOk]);
            if (!$stmt->fetch()) break;
            $suf++; $slugOk = $slug . '-' . $suf;
        }
        $slug = $slugOk;

        // 封面上传（存本地 + 等比缩放不裁剪，1280px 宽，适合 16:9 头图）
        if (!empty($_FILES['cover']) && is_array($_FILES['cover']) && !empty($_FILES['cover']['name'])) {
            $up = admin_handle_upload($_FILES['cover'], 'local', 1280, false);
            if (!$up['ok']) { admin_flash('err',$up['msg']); header('Location:'.$_SERVER['REQUEST_URI']); exit; }
            $coverPath = $up['data']['thumb_path'];
        }

        // 图标上传（存本地 + 1:1 正方形裁剪，256px，适合做小图标）
        if (!empty($_FILES['icon']) && is_array($_FILES['icon']) && !empty($_FILES['icon']['name'])) {
            $up = admin_handle_upload($_FILES['icon'], 'local', 256, true);
            if (!$up['ok']) { admin_flash('err',$up['msg']); header('Location:'.$_SERVER['REQUEST_URI']); exit; }
            $iconPath = $up['data']['thumb_path'];
        }

        $delCover = !empty($_POST['delete_cover']);
        $delIcon  = !empty($_POST['delete_icon']);

        if ($editId > 0) {
            $old = get_category($editId);
            if (!$old) { admin_flash('err','分类不存在'); header('Location:?'); exit; }
            // 封面：勾选了删除 → 清空；有新上传 → 覆盖；否则 → 沿用旧值
            if ($delCover) {
                if (!empty($old['cover_path'])) {
                    try {
                        $drv = storage($old['cover_storage'] ?? 'local');
                        if ($drv) { @$drv->delete($old['cover_path']); }
                    } catch (\Throwable $_) {}
                }
                $coverPath = ''; $coverStorage = 'local';
            } elseif ($coverPath === '') {
                $coverPath = $old['cover_path']; $coverStorage = $old['cover_storage'] ?? 'local';
            }
            // 图标：勾选了删除 → 清空；有新上传 → 覆盖；否则 → 沿用旧值
            if ($delIcon) {
                if (!empty($old['icon_path'])) {
                    try {
                        $drv = storage($old['icon_storage'] ?? 'local');
                        if ($drv) { @$drv->delete($old['icon_path']); }
                    } catch (\Throwable $_) {}
                }
                $iconPath = ''; $iconStorage = 'local';
            } elseif ($iconPath === '') {
                $iconPath = $old['icon_path'] ?? ''; $iconStorage = $old['icon_storage'] ?? 'local';
            }
            db()->prepare('UPDATE categories SET name=?,slug=?,description=?,cover_path=?,cover_storage=?,icon_path=?,icon_storage=?,sort=?,status=?,updated_at=NOW() WHERE id=? LIMIT 1')
                ->execute([$name,$slug,$desc,$coverPath,$coverStorage,$iconPath,$iconStorage,$sort,$status,$editId]);
            admin_log('category','update',$editId,$name,$old,['name'=>$name,'slug'=>$slug,'status'=>$status,'delCover'=>$delCover?'1':'0','delIcon'=>$delIcon?'1':'0']);
            admin_flash('ok',"分类 #{$editId} 已更新");
        } else {
            $pdo = db();
            $pdo->prepare('INSERT INTO categories (name,slug,description,cover_path,cover_storage,icon_path,icon_storage,sort,wallpaper_count,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,0,?,NOW(),NOW())')
                ->execute([$name,$slug,$desc,$coverPath,$coverStorage,$iconPath,$iconStorage,$sort,$status]);
            $newId = (int)$pdo->lastInsertId();
            admin_log('category','create',$newId,$name,[],['id'=>$newId,'name'=>$name,'slug'=>$slug]);
            admin_flash('ok',"分类已创建 #{$newId}");
        }
        header('Location: ' . SITE_URL . '/admin/categories.php');
        exit;
    }

    if ($op === 'delete') {
        admin_require_role('admin');
        $delId = (int)($_POST['id'] ?? 0);
        $old = get_category($delId);
        if (!$old) { admin_flash('err','分类不存在'); }
        else {
            $used = 0;
            $stmt = db()->prepare('SELECT COUNT(*) FROM wallpapers WHERE category_id=?');
            $stmt->execute([$delId]);
            $used = (int)$stmt->fetchColumn();
            if ($used > 0) {
                admin_flash('err', "该分类下还有 {$used} 张壁纸，不能删除。请先把壁纸迁移到其他分类。");
            } else {
                // 顺手删除封面/图标文件，避免残留垃圾
                try {
                    $drv = storage('local');
                    if (!empty($old['cover_path']) && $drv)  { @$drv->delete($old['cover_path']); }
                    if (!empty($old['icon_path'])  && $drv)  { @$drv->delete($old['icon_path']);  }
                } catch (\Throwable $_) {}
                db()->prepare('DELETE FROM categories WHERE id=? LIMIT 1')->execute([$delId]);
                admin_log('category','delete',$delId,$old['name'],$old,[]);
                admin_flash('ok', "分类 #{$delId} 已删除");
            }
        }
        header('Location: ' . SITE_URL . '/admin/categories.php');
        exit;
    }

    // ---------- 批量删除 ----------
    if ($op === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $okCount = 0; $failCount = 0;
        $drv = storage('local');
        foreach ($ids as $delId) {
            $old = get_category($delId);
            if (!$old) { $failCount++; continue; }
            $stmt = db()->prepare('SELECT COUNT(*) FROM wallpapers WHERE category_id=?');
            $stmt->execute([$delId]);
            $used = (int)$stmt->fetchColumn();
            if ($used > 0) { $failCount++; continue; }
            try {
                if (!empty($old['cover_path']) && $drv)  { @$drv->delete($old['cover_path']); }
                if (!empty($old['icon_path'])  && $drv)  { @$drv->delete($old['icon_path']);  }
            } catch (\Throwable $_) {}
            db()->prepare('DELETE FROM categories WHERE id=? LIMIT 1')->execute([$delId]);
            admin_log('category','delete',$delId,$old['name'],$old,['bulk'=>true]);
            $okCount++;
        }
        if ($failCount > 0) {
            admin_flash('ok', "成功删除 {$okCount} 个分类，{$failCount} 个跳过（有壁纸使用或不存在）");
        } else {
            admin_flash('ok', "已删除 {$okCount} 个分类");
        }
        header('Location: ' . SITE_URL . '/admin/categories.php');
        exit;
    }

    if ($op === 'delete_cover') {
        $delId = (int)($_POST['id'] ?? 0);
        $old = get_category($delId);
        if (!$old) { admin_flash('err','分类不存在'); }
        else {
            $deleted = false;
            try {
                if (!empty($old['cover_path'])) {
                    $drv = storage($old['cover_storage'] ?? 'local');
                    if ($drv) { $deleted = @$drv->delete($old['cover_path']); }
                }
            } catch (\Throwable $_) { $deleted = false; }
            db()->prepare('UPDATE categories SET cover_path=?, cover_storage=?, updated_at=NOW() WHERE id=? LIMIT 1')
                ->execute(['', 'local', $delId]);
            admin_log('category','delete_cover',$delId,$old['name'],['cover_path'=>$old['cover_path']],[]);
            admin_flash('ok', "封面已删除");
        }
        header('Location: ' . SITE_URL . '/admin/categories.php');
        exit;
    }

    if ($op === 'delete_icon') {
        $delId = (int)($_POST['id'] ?? 0);
        $old = get_category($delId);
        if (!$old) { admin_flash('err','分类不存在'); }
        else {
            try {
                if (!empty($old['icon_path'])) {
                    $drv = storage($old['icon_storage'] ?? 'local');
                    if ($drv) { @$drv->delete($old['icon_path']); }
                }
            } catch (\Throwable $_) {}
            db()->prepare('UPDATE categories SET icon_path=?, icon_storage=?, updated_at=NOW() WHERE id=? LIMIT 1')
                ->execute(['', 'local', $delId]);
            admin_log('category','delete_icon',$delId,$old['name'],['icon_path'=>$old['icon_path']],[]);
            admin_flash('ok', "图标已删除");
        }
        header('Location: ' . SITE_URL . '/admin/categories.php');
        exit;
    }
}

/* ================= 新建 / 编辑表单 ================= */
if ($action === 'create' || $action === 'edit') {
    admin_render_head($action === 'create' ? '新建分类' : '编辑分类', 'categories');
    $cat = null;
    if ($action === 'edit') {
        $cat = get_category($id);
        if (!$cat) { admin_flash('err','分类不存在'); header('Location:?'); exit; }
    }
    $d = $cat ? array_replace(['icon_path'=>'','icon_storage'=>'local'], $cat) : [
        'id' => 0, 'name' => '', 'slug' => '', 'description' => '',
        'cover_path' => '', 'cover_storage' => 'local',
        'icon_path'  => '', 'icon_storage'  => 'local',
        'sort' => 50, 'status' => 1,
    ];
    $r2enabled = (storage('r2') instanceof R2Storage) && storage('r2')->isEnabled();

    admin_render_topbar($action === 'create' ? '新建分类' : '编辑分类 #'.$id,
        '<a class="text-muted" href="'.e(SITE_URL).'/admin/categories.php">分类管理</a> › '.($action==='create'?'新建':'编辑'),
        ['<a class="btn" href="'.e(SITE_URL).'/admin/categories.php">返回列表</a>']
    );
    admin_render_alerts();
    ?>
<div class="panel">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="save">
    <input type="hidden" name="id" value="<?= (int)$d['id'] ?>">
    <input type="hidden" name="cover_path" value="<?= e($d['cover_path']) ?>">
    <input type="hidden" name="icon_path"  value="<?= e($d['icon_path']) ?>">

    <div class="bd">
      <!-- ===== 必填区 ===== -->
      <div class="form-grid">
        <div class="field">
          <label>分类名称 <span style="color:#F04844">*</span></label>
          <input class="input" name="name" value="<?= e($d['name']) ?>" maxlength="64" required placeholder="例如：风景" autofocus>
        </div>
        <div class="field">
          <label>别名 slug（留空自动生成）</label>
          <input class="input" name="slug" value="<?= e($d['slug']) ?>" maxlength="64" placeholder="自动从名称生成">
        </div>
      </div>

      <!-- ===== 更多设置（可折叠） ===== -->
      <details class="form-details" <?= (!empty($d['cover_path']) || !empty($d['icon_path']) || !empty($d['description']) || (int)$d['sort'] !== 50 || (int)$d['status'] === 0) ? 'open' : '' ?>>
        <summary>更多设置（封面、图标、描述、状态、排序）</summary>
        <div class="form-grid" style="margin-top:14px;">
          <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
            <div class="field">
              <label>封面图（建议 16:9 横幅，等比缩放；存本地；支持 JPG/PNG/WEBP/GIF/BMP/SVG）<?= $action === 'edit' ? '（不上传沿用原封面）' : '' ?></label>
              <label class="upload-drop" id="drop-cover" style="padding:14px;">
                <input type="file" name="cover" id="file-cover" accept="image/jpeg,image/png,image/webp,image/gif,image/bmp,image/svg+xml" style="display:none;" onchange="onCover(this.files[0])">
                <div class="ico" style="font-size:20px;">🖼</div>
                <div style="font-weight:600;font-size:13px;">点击或拖拽上传封面横幅</div>
                <div style="font-size:11px;color:#999;margin-top:2px;">SVG 原尺寸保存，不上传则用分类第 1 张壁纸作头图</div>
              </label>
              <?php if (!empty($d['cover_path'])): ?>
                <div style="margin-top:10px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                  <img class="thumb-preview" id="cur-cover" src="<?= e(category_cover_url($d)) ?>" alt="">
                  <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;color:#F04844;font-weight:600;">
                    <input type="checkbox" name="delete_cover" value="1">
                    删除现有封面
                  </label>
                </div>
              <?php endif; ?>
              <img class="thumb-preview" id="pv-cover" style="display:none;" alt="">
            </div>

            <div class="field">
              <label>分类图标（建议正方形 1:1，自动居中裁剪 256×256；存本地；支持 JPG/PNG/WEBP/GIF/BMP/SVG）<?= $action === 'edit' ? '（不上传沿用原图标）' : '' ?></label>
              <label class="upload-drop" id="drop-icon" style="padding:14px;">
                <input type="file" name="icon" id="file-icon" accept="image/jpeg,image/png,image/webp,image/gif,image/bmp,image/svg+xml" style="display:none;" onchange="onIcon(this.files[0])">
                <div class="ico" style="font-size:20px;">⚑</div>
                <div style="font-weight:600;font-size:13px;">点击或拖拽上传分类图标</div>
                <div style="font-size:11px;color:#999;margin-top:2px;">SVG 原尺寸保存，显示在「选择分类」面板里</div>
              </label>
              <?php if (!empty($d['icon_path'])): ?>
                <div style="margin-top:10px;display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
                  <img class="thumb-preview" id="cur-icon" src="<?= e(category_icon_url($d)) ?>" style="width:80px;height:80px;object-fit:cover;border-radius:50%;" alt="">
                  <label style="display:inline-flex;align-items:center;gap:6px;cursor:pointer;font-size:12px;color:#F04844;font-weight:600;">
                    <input type="checkbox" name="delete_icon" value="1">
                    删除现有图标
                  </label>
                </div>
              <?php endif; ?>
              <img class="thumb-preview" id="pv-icon" style="display:none;width:80px;height:80px;object-fit:cover;border-radius:50%;" alt="">
            </div>
          </div>

          <div class="field full">
            <label>描述（留空自动生成）</label>
            <textarea class="textarea" name="description" maxlength="255" placeholder="未填写时自动生成：分类名 + 壁纸精选"><?= e($d['description']) ?></textarea>
          </div>

          <div class="field">
            <label>排序（越大越靠前）</label>
            <input class="input" type="number" name="sort" value="<?= (int)$d['sort'] ?>">
          </div>
          <div class="field">
            <label>状态</label>
            <select class="select" name="status">
              <option value="1" <?= (int)$d['status']===1?'selected':'' ?>>启用</option>
              <option value="0" <?= (int)$d['status']===0?'selected':'' ?>>禁用</option>
            </select>
          </div>
        </div>
      </details>
    </div>
    <div class="form-footer">
      <a class="btn" href="<?= e(SITE_URL) ?>/admin/categories.php">取消</a>
      <button class="btn btn-primary" type="submit"><?= $action==='create'?'创建分类':'保存修改' ?></button>
    </div>
  </form>
</div>
<script>
(function(){
  // Cover uploader
  var dc=document.getElementById('drop-cover'),fc=document.getElementById('file-cover');
  if(dc){
    dc.addEventListener('click',function(){fc.click();});
    ;['dragenter','dragover'].forEach(function(ev){dc.addEventListener(ev,function(e){e.preventDefault();dc.classList.add('drag');});});
    ;['dragleave','drop'].forEach(function(ev){dc.addEventListener(ev,function(e){e.preventDefault();dc.classList.remove('drag');});});
    dc.addEventListener('drop',function(e){if(e.dataTransfer&&e.dataTransfer.files&&e.dataTransfer.files.length){var x=e.dataTransfer.files[0];fc.files=e.dataTransfer.files;onCover(x);}});
  }
  // Icon uploader
  var di=document.getElementById('drop-icon'),fi=document.getElementById('file-icon');
  if(di){
    di.addEventListener('click',function(){fi.click();});
    ;['dragenter','dragover'].forEach(function(ev){di.addEventListener(ev,function(e){e.preventDefault();di.classList.add('drag');});});
    ;['dragleave','drop'].forEach(function(ev){di.addEventListener(ev,function(e){e.preventDefault();di.classList.remove('drag');});});
    di.addEventListener('drop',function(e){if(e.dataTransfer&&e.dataTransfer.files&&e.dataTransfer.files.length){var x=e.dataTransfer.files[0];fi.files=e.dataTransfer.files;onIcon(x);}});
  }
})();
function onCover(fl){if(!fl)return;var r=new FileReader();r.onload=function(e){var p=document.getElementById('pv-cover'),c=document.getElementById('cur-cover');if(p){p.src=e.target.result;p.style.display='block';}if(c)c.style.display='none';};r.readAsDataURL(fl);}
function onIcon(fl){if(!fl)return;var r=new FileReader();r.onload=function(e){var p=document.getElementById('pv-icon'),c=document.getElementById('cur-icon');if(p){p.src=e.target.result;p.style.display='block';}if(c)c.style.display='none';};r.readAsDataURL(fl);}
</script>
    <?php
    admin_render_foot();
    exit;
}

/* ================= 默认：列表 ================= */
admin_render_head('分类管理', 'categories');
admin_render_topbar('分类管理', '', [
    '<a class="btn btn-primary" href="'.e(SITE_URL).'/admin/categories.php?action=create">＋ 新建分类</a>',
]);
admin_render_alerts();

$stmt = db()->query('SELECT c.*,
  (SELECT COUNT(*) FROM wallpapers w WHERE w.category_id=c.id) AS total_count
  FROM categories c ORDER BY c.sort DESC, c.id ASC');
$rows = $stmt->fetchAll();
?>

<form method="post" id="catBulkForm">
<?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
<div class="panel">
  <?php admin_render_bulk_bar('cat', '确定删除选中的分类？有壁纸使用的分类会自动跳过。'); ?>
  <table class="tbl compact">
    <thead>
      <tr>
        <th style="width:40px;"></th>
        <th style="width:60px;">ID</th>
        <th style="width:56px;">图标</th>
        <th style="width:90px;">封面</th>
        <th>名称</th>
        <th style="width:140px;">别名 slug</th>
        <th style="width:86px;">存储</th>
        <th style="width:100px;">排序</th>
        <th style="width:100px;">壁纸数</th>
        <th style="width:90px;">状态</th>
        <th style="width:140px;">更新时间</th>
        <th style="width:220px;">操作</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $c): ?>
      <tr>
        <td><input type="checkbox" name="ids[]" value="<?= (int)$c['id'] ?>" class="catCheck" onchange="adminUpdateCount('cat')"></td>
        <td>#<?= (int)$c['id'] ?></td>
        <td>
          <?php if (!empty($c['icon_path'])): ?>
            <img class="mini-img" style="width:40px;height:40px;border-radius:50%;object-fit:cover;" src="<?= e(category_icon_url($c)) ?>" alt="">
          <?php else: ?>
            <div class="mini-img" style="display:flex;align-items:center;justify-content:center;color:#AAA;font-size:11px;width:40px;height:40px;border-radius:50%;">🖼</div>
          <?php endif; ?>
        </td>
        <td>
          <?php if (!empty($c['cover_path'])): ?>
            <img class="mini-img" src="<?= e(category_cover_url($c)) ?>" alt="">
          <?php else: ?>
            <div class="mini-img empty-state" style="display:flex;align-items:center;justify-content:center;">无封面</div>
          <?php endif; ?>
        </td>
        <td>
          <div class="cell-title"><?= e($c['name']) ?></div>
          <div class="cell-sub"><?= e(excerpt($c['description'], 60)) ?></div>
        </td>
        <td><code class="code-tag"><?= e($c['slug']) ?></code></td>
        <td>
          <?php if ($c['cover_storage']==='r2'): ?>
            <span class="tag tag-info">☁ R2</span>
          <?php else: ?>
            <span class="tag tag-mute">💾 本地</span>
          <?php endif; ?>
        </td>
        <td><?= (int)$c['sort'] ?></td>
        <td>
          已发布 <?= (int)$c['wallpaper_count'] ?><br>
          <span style="color:#999;font-size:11px;">合计 <?= (int)$c['total_count'] ?></span>
        </td>
        <td>
          <?php if ((int)$c['status'] === 1): ?>
            <span class="tag tag-ok">启用</span>
          <?php else: ?>
            <span class="tag tag-danger">禁用</span>
          <?php endif; ?>
        </td>
        <td class="text-muted text-sm"><?= e($c['updated_at']) ?></td>
        <td>
          <div class="row-act">
            <a class="btn btn-sm" target="_blank" href="<?= e(SITE_URL) ?>/category/<?= e($c['slug']) ?>">前台</a>
            <a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/categories.php?action=edit&id=<?= (int)$c['id'] ?>">编辑</a>
            <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('delete',{id:<?= (int)$c['id'] ?>},'确定删除该分类？必须没有壁纸使用该分类才可删除。')">删除</button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
      <tr><td colspan="12" class="empty-state">还没有分类，点击右上角"新建分类"开始</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
</div>
</form>
<?php
admin_render_bulk_js();
admin_render_foot(); ?>
