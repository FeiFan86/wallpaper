<?php
/**
 * 壁纸管理：列表 / 搜索 / 新建 / 编辑 / 删除 / 批量操作
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/media.php';

require_admin_login();

$action = $_GET['action'] ?? 'list';
$id     = (int)($_GET['id'] ?? 0);

/* ============================================================
 * POST：保存（新建/编辑） / 删除 / 批量
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $op = $_POST['_op'] ?? '';

    // ---------- 新建 / 编辑 ----------
    if ($op === 'save') {
        $editId   = (int)($_POST['id'] ?? 0);
        $title    = trim((string)($_POST['title'] ?? ''));
        $slug     = sanitize_slug((string)($_POST['slug'] ?? ''));
        $desc     = trim((string)($_POST['description'] ?? ''));
        $catId    = (int)($_POST['category_id'] ?? 0);
        $storage  = setting('default_storage', DEFAULT_STORAGE_TYPE);
        $format   = trim((string)($_POST['file_format'] ?? 'jpg'));
        $width    = (int)($_POST['width'] ?? 0);
        $height   = (int)($_POST['height'] ?? 0);
        $resol    = trim((string)($_POST['resolution'] ?? ''));
        $fsize    = (int)($_POST['file_size'] ?? 0);
        $md5      = trim((string)($_POST['md5_hash'] ?? ''));
        $filePath = trim((string)($_POST['file_path'] ?? ''));
        $thumbPath= trim((string)($_POST['thumb_path'] ?? ''));
        $source   = trim((string)($_POST['source'] ?? ''));
        $sort     = (int)($_POST['sort'] ?? 0);
        $viewCount  = max(0, (int)($_POST['view_count'] ?? 0));
        $downCount  = max(0, (int)($_POST['download_count'] ?? 0));
        $hot      = (int)($_POST['is_hot'] ?? 0);
        $feat     = (int)($_POST['is_featured'] ?? 0);
        $status   = in_array($_POST['status'] ?? 'published', ['published','draft','pending','trash'], true) ? $_POST['status'] : 'published';
        $tagsStr  = trim((string)($_POST['tags'] ?? ''));

        $formAction = $editId > 0 ? "?action=edit&id={$editId}" : '?action=create';
        if ($catId <= 0) { admin_flash('err', '请选择分类'); header('Location: ' . $formAction); exit; }

        // 处理上传（如果有）
        $uploaded = null;
        if (!empty($_FILES['upload']) && is_array($_FILES['upload']) && !empty($_FILES['upload']['name'])) {
            $uploaded = admin_handle_upload($_FILES['upload'], $storage, 480);
            if (!$uploaded['ok']) { admin_flash('err', $uploaded['msg']); header('Location: ' . $formAction); exit; }
            $d = $uploaded['data'];
            $filePath  = $d['file_path'];
            $thumbPath = $d['thumb_path'];
            $width     = $d['width'];
            $height    = $d['height'];
            $resol     = $d['resolution'];
            $fsize     = $d['file_size'];
            $md5       = $d['md5'];
            $format    = $d['file_format'];

            // 智能提取：标题为空时从文件名提取
            if ($title === '') {
                $fname = pathinfo($_FILES['upload']['name'], PATHINFO_FILENAME);
                $title = trim(preg_replace('/[-_]+/', ' ', $fname));
            }
        }

        // 智能填充：标题仍然为空则报错
        if ($title === '') { admin_flash('err', '标题不能为空（可从文件名自动提取）'); header('Location: ' . $formAction); exit; }

        // 智能填充：标签为空时用分类名
        $cat = get_category($catId);
        $catName = $cat ? $cat['name'] : '';
        if ($tagsStr === '' && $catName !== '') $tagsStr = $catName;

        // 来源为空时默认 Wallpaper.Fan
        if ($source === '') $source = 'Wallpaper.Fan';

        // 智能填充：描述为空时自动生成
        if ($desc === '') {
            $desc = $catName ? $catName . '高清壁纸' : '高清壁纸';
            if ($resol !== '') $desc .= '，分辨率 ' . $resol;
        }

        // 自动补 slug
        if ($slug === '') {
            // 保留英文/数字，其余替换为 -
            $slug = preg_replace('/[^a-zA-Z0-9]+/', '-', $title);
            $slug = strtolower(trim($slug, '-'));
            if ($slug === '') $slug = 'wp-' . ($editId ?: time());
        }
        if ($resol === '' && $width > 0 && $height > 0) $resol = "{$width}x{$height}";
        if ($resol !== '' && ($width <= 0 || $height <= 0)) {
            $parts = explode('x', strtolower(str_replace(['X','*'], 'x', $resol)));
            if (count($parts) >= 2) { $width = (int)$parts[0]; $height = (int)$parts[1]; }
        }

        // slug 唯一性
        $slugTest = $slug; $suffix = 1;
        while (true) {
            $stmt = db()->prepare('SELECT id FROM wallpapers WHERE slug = ?' . ($editId ? ' AND id != ?' : '') . ' LIMIT 1');
            $editId ? $stmt->execute([$slugTest, $editId]) : $stmt->execute([$slugTest]);
            if (!$stmt->fetch()) break;
            $suffix++;
            $slugTest = $slug . '-' . $suffix;
        }
        $slug = $slugTest;

        if ($editId > 0) {
            // 编辑：保留旧的文件/缩略图，除非上传了新图
            $old = get_wallpaper($editId);
            if (!$old) { admin_flash('err', '目标不存在'); header('Location:?'); exit; }

            // 若换了存储类型/传了新图，删除旧文件（保留策略：保留旧图防历史链接失效，这里注释；要删可打开）
            // if ($uploaded && $old['file_path'] && $old['file_path'] !== $filePath) {
            //     @storage($old['storage_type'])->delete($old['file_path']);
            //     if ($old['thumb_path'] && $old['thumb_path'] !== $thumbPath) @storage($old['storage_type'])->delete($old['thumb_path']);
            // }
            if (!$uploaded) {
                // 沿用旧值
                $storage   = $old['storage_type'];
                $filePath  = $old['file_path'];
                $thumbPath = $old['thumb_path'];
                $md5       = $old['md5_hash'] ?: $md5;
                $format    = $old['file_format'];
                $width     = $old['width']  ?: $width;
                $height    = $old['height'] ?: $height;
                $resol     = $old['resolution'] ?: $resol;
                $fsize     = $old['file_size'] ?: $fsize;
            }
            $stmt = db()->prepare('UPDATE wallpapers SET
                category_id=?,title=?,slug=?,description=?,tags_cache=?,storage_type=?,file_path=?,thumb_path=?,file_format=?,width=?,height=?,resolution=?,file_size=?,md5_hash=?,source=?,sort=?,is_hot=?,is_featured=?,status=?,view_count=?,download_count=?,created_by=?,updated_at=NOW()
                WHERE id=? LIMIT 1');
            $stmt->execute([$catId,$title,$slug,$desc,$tagsStr,$storage,$filePath,$thumbPath,$format,$width,$height,$resol,$fsize,$md5,$source,$sort,$hot,$feat,$status,$viewCount,$downCount,(int)$_SESSION['admin_id'],$editId]);
            admin_sync_wallpaper_tags($editId, $tagsStr);
            admin_log('wallpaper', 'update', $editId, $title, ['id'=>$editId] + ($old ?: []), ['title'=>$title,'category_id'=>$catId,'status'=>$status]);
            admin_flash('ok', "壁纸 #{$editId} 已更新");
        } else {
            if ($filePath === '') { admin_flash('err', '新建壁纸必须上传图片'); header('Location:?action=create'); exit; }
            $pdo = db();
            $stmt = $pdo->prepare('INSERT INTO wallpapers
                (category_id,title,slug,description,tags_cache,storage_type,file_path,thumb_path,file_format,width,height,resolution,file_size,md5_hash,source,sort,is_hot,is_featured,status,view_count,download_count,created_by,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())');
            $stmt->execute([$catId,$title,$slug,$desc,$tagsStr,$storage,$filePath,$thumbPath,$format,$width,$height,$resol,$fsize,$md5,$source,$sort,$hot,$feat,$status,$viewCount,$downCount,(int)$_SESSION['admin_id']]);
            $newId = (int)$pdo->lastInsertId();
            admin_sync_wallpaper_tags($newId, $tagsStr);
            admin_log('wallpaper', 'create', $newId, $title, [], ['id'=>$newId,'title'=>$title,'category_id'=>$catId,'file_path'=>$filePath]);
            admin_flash('ok', "壁纸已创建 #{$newId}");
        }
        // 刷新分类计数
        admin_refresh_category_counts();
        header('Location: ' . SITE_URL . '/admin/wallpapers.php');
        exit;
    }

    // ---------- 删除 ----------
    if ($op === 'delete') {
        admin_require_role('admin');
        $delId = (int)($_POST['id'] ?? 0);
        $w = get_wallpaper($delId);
        if ($w) {
            db()->prepare('DELETE FROM wallpapers WHERE id = ? LIMIT 1')->execute([$delId]);
            // 文件不删，避免误删。需要时可打开：
            // @storage($w['storage_type'])->delete($w['file_path']);
            // if ($w['thumb_path'] && $w['thumb_path'] !== $w['file_path']) @storage($w['storage_type'])->delete($w['thumb_path']);
            admin_log('wallpaper', 'delete', $delId, $w['title'], ['id'=>$delId] + $w, []);
            admin_flash('ok', "壁纸 #{$delId} 已删除");
        } else {
            admin_flash('err', '目标不存在');
        }
        admin_refresh_category_counts();
        header('Location: ' . SITE_URL . '/admin/wallpapers.php');
        exit;
    }

    // ---------- 批量删除 ----------
    if ($op === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $did) {
            $w = get_wallpaper($did);
            if ($w) {
                db()->prepare('DELETE FROM wallpapers WHERE id = ? LIMIT 1')->execute([$did]);
                admin_log('wallpaper', 'delete', $did, $w['title'], ['id'=>$did] + $w, ['bulk'=>true]);
                $count++;
            }
        }
        admin_refresh_category_counts();
        admin_flash('ok', "已删除 {$count} 张壁纸");
        header('Location: ' . SITE_URL . '/admin/wallpapers.php');
        exit;
    }
}

/* ============================================================
 * 路由：创建/编辑 表单
 * ============================================================ */
if ($action === 'create' || $action === 'edit') {
    admin_render_head($action === 'create' ? '上传壁纸' : '编辑壁纸', 'wallpapers');
    $categories = get_categories();
    $wall = null;
    if ($action === 'edit') {
        $wall = get_wallpaper($id);
        if (!$wall) { admin_flash('err','目标不存在'); header('Location:?'); exit; }
        $tags = [];
        foreach (get_tags_by_wallpaper($id) as $t) $tags[] = $t['name'];
        $wall['tags_inline'] = implode(',', $tags);
    }
    admin_render_topbar($action === 'create' ? '上传新壁纸' : '编辑壁纸 #' . $id,
        '<a class="text-muted" href="'.e(SITE_URL).'/admin/wallpapers.php">壁纸管理</a> › ' . ($action === 'create' ? '新建' : '编辑'),
        [
            '<a class="btn" href="'.e(SITE_URL).'/admin/wallpapers.php">返回列表</a>',
        ]
    );
    admin_render_alerts();

    $defaults = [
        'id'              => $wall ? (int)$wall['id'] : 0,
        'category_id'     => $wall ? (int)$wall['category_id'] : ($categories[0]['id'] ?? 0),
        'title'           => $wall ? $wall['title'] : '',
        'slug'            => $wall ? $wall['slug'] : '',
        'description'     => $wall ? ($wall['description'] ?? '') : '',
        'storage_type'    => $wall ? $wall['storage_type'] : (setting('default_storage') ?: DEFAULT_STORAGE_TYPE),
        'file_path'       => $wall ? $wall['file_path'] : '',
        'thumb_path'      => $wall ? $wall['thumb_path'] : '',
        'file_format'     => $wall ? $wall['file_format'] : 'jpg',
        'width'           => $wall ? (int)$wall['width'] : 0,
        'height'          => $wall ? (int)$wall['height'] : 0,
        'resolution'      => $wall ? $wall['resolution'] : '',
        'file_size'       => $wall ? (int)$wall['file_size'] : 0,
        'md5_hash'        => $wall ? ($wall['md5_hash'] ?? '') : '',
        'source'          => $wall ? ($wall['source'] ?? '') : 'Wallpaper.Fan',
        'sort'            => $wall ? (int)($wall['sort'] ?? 0) : 0,
        'view_count'      => $wall ? (int)($wall['view_count'] ?? 0) : 0,
        'download_count'  => $wall ? (int)($wall['download_count'] ?? 0) : 0,
        'is_hot'          => $wall ? (int)($wall['is_hot'] ?? 0) : 0,
        'is_featured'     => $wall ? (int)($wall['is_featured'] ?? 0) : 0,
        'status'          => $wall ? $wall['status'] : 'published',
        'tags_inline'     => $wall['tags_inline'] ?? '',
    ];

    $r2enabled = (storage('r2') instanceof R2Storage) && storage('r2')->isEnabled();
    ?>
<div class="panel">
  <form method="post" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="save">
    <input type="hidden" name="id" value="<?= (int)$defaults['id'] ?>">
    <input type="hidden" name="file_path" value="<?= e($defaults['file_path']) ?>">
    <input type="hidden" name="thumb_path" value="<?= e($defaults['thumb_path']) ?>">
    <input type="hidden" name="file_format" value="<?= e($defaults['file_format']) ?>">
    <input type="hidden" name="width" value="<?= (int)$defaults['width'] ?>">
    <input type="hidden" name="height" value="<?= (int)$defaults['height'] ?>">
    <input type="hidden" name="resolution" value="<?= e($defaults['resolution']) ?>">
    <input type="hidden" name="file_size" value="<?= (int)$defaults['file_size'] ?>">
    <input type="hidden" name="md5_hash" value="<?= e($defaults['md5_hash']) ?>">

    <div class="bd">
      <!-- ===== 必填区 ===== -->
      <div class="form-grid">
        <div class="field full">
          <label>上传壁纸 <?= $action === 'edit' ? '（不上传则沿用原图）' : '<span style="color:#F04844">*</span>' ?></label>
          <label class="upload-drop" id="drop">
            <input type="file" name="upload" id="file" accept="image/jpeg,image/png,image/gif,image/webp,image/bmp" style="display:none;" onchange="onFile(this.files[0])">
            <div class="ico">🖼</div>
            <div style="font-weight:600;">拖拽图片到此处，或 <span style="color:var(--accent);">点击选择文件</span></div>
            <div style="font-size:12px;color:#999;margin-top:4px;">支持 JPG / PNG / GIF / WEBP / BMP，单张最大 30MB；尺寸/MD5/缩略图自动提取。</div>
          </label>
          <?php if ($action === 'edit' && $defaults['file_path']): ?>
            <div style="margin-top:14px;padding:12px;background:#FAFAFB;border:1px solid var(--line);border-radius:12px;">
              <div style="font-size:12px;color:#707070;margin-bottom:8px;">当前图片：
                <?= e($defaults['file_path']) ?> · <?= e($defaults['resolution']) ?> · <?= format_size((int)$defaults['file_size']) ?>
                <a class="btn btn-sm" target="_blank" href="<?= e(asset_url($defaults['file_path'],$defaults['storage_type'])) ?>">原图</a>
                <a class="btn btn-sm" target="_blank" href="<?= e(SITE_URL) ?>/detail/<?=(int)$wall['id']?>">预览</a>
              </div>
              <img class="thumb-preview" id="curthumb" src="<?= e(asset_url($defaults['thumb_path'],$defaults['storage_type'])) ?>" alt="">
            </div>
          <?php endif; ?>
          <img class="thumb-preview" id="preview" style="display:none;" alt="">
        </div>

        <div class="field">
          <label>标题 <span style="color:#F04844">*</span></label>
          <input class="input" name="title" id="titleInput" value="<?= e($defaults['title']) ?>" placeholder="留空则从文件名自动提取" maxlength="128">
          <div class="hint">未填写时自动从文件名提取</div>
        </div>
        <div class="field">
          <label>分类 <span style="color:#F04844">*</span></label>
          <select class="select" name="category_id" id="catSelect" required>
            <option value="">-- 请选择分类 --</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= (int)$c['id'] ?>" <?= $c['id']==$defaults['category_id'] ? 'selected' : '' ?>>
                <?= e($c['name']) ?> (<?= (int)$c['wallpaper_count'] ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
      </div>

      <!-- ===== 更多设置（可折叠） ===== -->
      <details class="form-details" <?= ($defaults['tags_inline'] || $defaults['description'] || $defaults['status'] !== 'published' || $defaults['is_hot'] || $defaults['is_featured']) ? 'open' : '' ?>>
        <summary>更多设置（标签、描述、状态、推荐）</summary>
        <div class="form-grid" style="margin-top:14px;">
          <div class="field">
            <label>标签（逗号分隔，留空自动填分类名）</label>
            <input class="input" name="tags" value="<?= e($defaults['tags_inline']) ?>" placeholder="4K,风景,日系">
          </div>
          <div class="field">
            <label>发布状态</label>
            <select class="select" name="status">
              <option value="published" <?= $defaults['status']==='published' ? 'selected' : '' ?>>已发布</option>
              <option value="draft"     <?= $defaults['status']==='draft'     ? 'selected' : '' ?>>草稿</option>
              <option value="pending"   <?= $defaults['status']==='pending'   ? 'selected' : '' ?>>待审核</option>
            </select>
          </div>
          <div class="field full">
            <label>描述（留空自动生成）</label>
            <textarea class="textarea" name="description" maxlength="500" placeholder="未填写时自动生成：分类名 + 分辨率"><?= e($defaults['description']) ?></textarea>
          </div>
          <div class="field" style="display:flex;gap:22px;align-items:flex-start;">
            <div class="checkbox-row">
              <input id="hot" type="checkbox" name="is_hot" value="1" <?= $defaults['is_hot'] ? 'checked' : '' ?>>
              <label for="hot" style="margin:0;font-weight:600;">标记热门</label>
            </div>
            <div class="checkbox-row">
              <input id="feat" type="checkbox" name="is_featured" value="1" <?= $defaults['is_featured'] ? 'checked' : '' ?>>
              <label for="feat" style="margin:0;font-weight:600;">标记精选</label>
            </div>
          </div>
        </div>
      </details>

      <!-- ===== 高级选项（默认折叠） ===== -->
      <details class="form-details" <?= ($defaults['slug'] || $defaults['source'] || $defaults['sort'] || $defaults['view_count'] || $defaults['download_count']) ? 'open' : '' ?>>
        <summary>高级选项（别名、来源、排序、虚拟数据）</summary>
        <div class="form-grid" style="margin-top:14px;">
          <input type="hidden" name="slug" value="<?= e($defaults['slug']) ?>">
          <div class="field">
            <label>来源（可选）</label>
            <input class="input" name="source" value="<?= e($defaults['source']) ?>" placeholder="留空自动填 Wallpaper.Fan">
          </div>
          <div class="field">
            <label>排序（越大越靠前）</label>
            <input class="input" type="number" name="sort" value="<?= (int)$defaults['sort'] ?>">
          </div>
          <div class="field">
            <label>虚拟浏览量</label>
            <input class="input" type="number" name="view_count" value="<?= (int)$defaults['view_count'] ?>" min="0" placeholder="0">
            <div class="hint">用于前端展示，实际访问会累加</div>
          </div>
          <div class="field">
            <label>虚拟下载量</label>
            <input class="input" type="number" name="download_count" value="<?= (int)$defaults['download_count'] ?>" min="0" placeholder="0">
            <div class="hint">用于前端展示，实际下载会累加</div>
          </div>
        </div>
      </details>
    </div>
    <div class="form-footer">
      <a class="btn" href="<?= e(SITE_URL) ?>/admin/wallpapers.php">取消</a>
      <button class="btn btn-primary" type="submit"><?= $action==='create' ? '创建壁纸' : '保存修改' ?></button>
    </div>
  </form>
</div>

<script>
  (function(){
    var drop = document.getElementById('drop');
    var file = document.getElementById('file');
    if (!drop) return;
    drop.addEventListener('click', function(){ file.click(); });
    ;['dragenter','dragover'].forEach(function(ev){
      drop.addEventListener(ev, function(e){ e.preventDefault(); drop.classList.add('drag'); });
    });
    ;['dragleave','drop'].forEach(function(ev){
      drop.addEventListener(ev, function(e){ e.preventDefault(); drop.classList.remove('drag'); });
    });
    drop.addEventListener('drop', function(e){
      if (e.dataTransfer && e.dataTransfer.files && e.dataTransfer.files.length) {
        var f = e.dataTransfer.files[0];
        file.files = e.dataTransfer.files;
        onFile(f);
      }
    });
  })();
  function onFile(f) {
    if (!f) return;
    var ok = ['image/jpeg','image/jpg','image/png','image/gif','image/webp','image/bmp'];
    if (ok.indexOf(f.type) === -1) { alert('仅支持 JPG / PNG / GIF / WEBP / BMP'); return; }
    if (f.size > 30 * 1024 * 1024) { alert('单张图片不能超过 30MB'); return; }

    // 智能提取：标题为空时从文件名提取
    var titleInput = document.getElementById('titleInput');
    if (titleInput && !titleInput.value.trim()) {
      var name = f.name.replace(/\.[^.]+$/, '');
      name = name.replace(/[-_]+/g, ' ').replace(/\s+/g, ' ').trim();
      if (name) {
        titleInput.value = name;
        titleInput.focus();
        titleInput.select();
      }
    }

    var r = new FileReader();
    r.onload = function(e) {
      var p = document.getElementById('preview');
      if (p) { p.src = e.target.result; p.style.display = 'block'; }
      var c = document.getElementById('curthumb'); if (c) c.style.display = 'none';
    };
    r.readAsDataURL(f);
  }
</script>
    <?php
    admin_render_foot();
    exit;
}

/* ============================================================
 * 默认：列表
 * ============================================================ */
admin_render_head('壁纸管理', 'wallpapers');

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = 20;
$kw      = trim((string)($_GET['kw'] ?? ''));
$catId   = (int)($_GET['category_id'] ?? 0);
$order   = $_GET['order'] ?? '';

$where  = [];
$params = [];
if ($kw !== '') {
    $where[] = '(w.title LIKE ? OR w.description LIKE ? OR w.md5_hash = ?)';
    $params[] = "%{$kw}%";
    $params[] = "%{$kw}%";
    $params[] = $kw;
}
if ($catId > 0)    { $where[] = 'w.category_id = ?'; $params[] = $catId; }
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$orderBy = 'w.id DESC';
if ($order === 'hot')      $orderBy = 'w.is_hot DESC, w.download_count DESC';
if ($order === 'download') $orderBy = 'w.download_count DESC, w.view_count DESC';
if ($order === 'view')     $orderBy = 'w.view_count DESC';
if ($order === 'new')      $orderBy = 'w.created_at DESC';
if ($order === 'old')      $orderBy = 'w.created_at ASC';

$countSql = "SELECT COUNT(*) FROM wallpapers w {$whereSql}";
$stmt = db()->prepare($countSql);
$stmt->execute($params);
$total = (int)$stmt->fetchColumn();
$offset = ($page - 1) * $perPage;

$sql = "SELECT w.*,c.name AS cat_name FROM wallpapers w LEFT JOIN categories c ON c.id=w.category_id
        {$whereSql} ORDER BY {$orderBy} LIMIT ?, ?";
$stmt = db()->prepare($sql);
$params[] = $offset;
$params[] = $perPage;
$stmt->execute($params);
$rows = $stmt->fetchAll();

$categories = get_categories();

admin_render_topbar('壁纸管理', '', [
    '<a class="btn btn-primary" href="'.e(SITE_URL).'/admin/wallpapers.php?action=create">＋ 上传新壁纸</a>',
]);
admin_render_alerts();
?>

<div class="panel">
  <form method="get" class="filter-bar">
    <div class="field" style="flex:1;">
      <label>关键词（标题/描述/MD5）</label>
      <input class="input" name="kw" value="<?= e($kw) ?>" placeholder="搜索壁纸...">
    </div>
    <div class="field">
      <label>分类</label>
      <select class="select" name="category_id">
        <option value="">全部</option>
        <?php foreach ($categories as $c): ?>
          <option value="<?= (int)$c['id'] ?>" <?= $c['id']===$catId ? 'selected' : '' ?>><?= e($c['name']) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="field">
      <label>排序</label>
      <select class="select" name="order">
        <option value="">默认（ID 倒序）</option>
        <option value="new"      <?= $order==='new'      ? 'selected' : '' ?>>最新上传</option>
        <option value="download" <?= $order==='download' ? 'selected' : '' ?>>下载最多</option>
        <option value="view"     <?= $order==='view'     ? 'selected' : '' ?>>浏览最多</option>
        <option value="hot"      <?= $order==='hot'      ? 'selected' : '' ?>>热门优先</option>
      </select>
    </div>
    <button class="btn btn-primary" type="submit">查询</button>
    <a class="btn" href="<?= e(SITE_URL) ?>/admin/wallpapers.php">重置</a>
  </form>
</div>

<form method="post" id="wpBulkForm">
<?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
<div class="panel" style="margin-top:16px;">
  <?php admin_render_bulk_bar('wp', '确定删除选中的壁纸？此操作不可恢复。'); ?>
  <table class="tbl compact">
    <thead>
      <tr>
        <th style="width:40px;"></th>
        <th style="width:72px;">ID</th>
        <th style="width:90px;">封面</th>
        <th>标题</th>
        <th style="width:120px;">分类</th>
        <th style="width:86px;">存储</th>
        <th style="width:110px;">分辨率</th>
        <th style="width:86px;">下载</th>
        <th style="width:86px;">浏览</th>
        <th style="width:160px;">状态</th>
        <th style="width:140px;">上传时间</th>
        <th style="width:200px;">操作</th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($rows as $w): ?>
      <tr>
        <td><input type="checkbox" name="ids[]" value="<?= (int)$w['id'] ?>" class="wpCheck" onchange="adminUpdateCount('wp')"></td>
        <td>#<?= (int)$w['id'] ?></td>
        <td><img class="mini-img" src="<?= e(wallpaper_image_url($w)) ?>" alt=""></td>
        <td>
          <div class="cell-title"><?= e($w['title']) ?></div>
          <?php if ($w['tags_cache']): ?>
            <div style="margin-top:4px;">
              <?php foreach (array_slice(array_filter(array_map('trim',explode(',',$w['tags_cache']))),0,5) as $tag): ?>
                <span class="tag tag-mute">#<?= e($tag) ?></span>
              <?php endforeach; ?>
            </div>
          <?php endif; ?>
          <div class="cell-sub">ID:<?= (int)$w['id'] ?> · MD5:<?= substr($w['md5_hash'],0,8) ?></div>
        </td>
        <td><?= e($w['cat_name'] ?: '-') ?></td>
        <td>
          <?php if ($w['storage_type'] === 'r2'): ?>
            <span class="tag tag-info">☁ R2</span>
          <?php else: ?>
            <span class="tag tag-mute">💾 本地</span>
          <?php endif; ?>
        </td>
        <td><?= e($w['resolution'] ?: '-') ?><div style="font-size:11px;color:#999;"><?= format_size((int)$w['file_size']) ?></div></td>
        <td><?= number_format((int)$w['download_count']) ?></td>
        <td><?= number_format((int)$w['view_count']) ?></td>
        <td>
          <?php
            $stMap = ['published'=>['tag-ok','已发布'],'draft'=>['tag-warn','草稿'],'pending'=>['tag-info','待审'],'trash'=>['tag-danger','回收站']];
            $st = $stMap[$w['status']] ?? ['tag-mute',$w['status']];
            echo '<span class="tag ',$st[0],'">',e($st[1]),'</span>';
            if (!empty($w['is_hot'])) echo ' <span class="tag tag-danger">热门</span>';
            if (!empty($w['is_featured'])) echo ' <span class="tag tag-xy">精选</span>';
          ?>
        </td>
        <td class="text-muted text-sm"><?= e($w['created_at']) ?></td>
        <td>
          <div class="row-act">
            <a class="btn btn-sm" target="_blank" href="<?= e(SITE_URL) ?>/detail/<?= (int)$w['id'] ?>">前台</a>
            <a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/wallpapers.php?action=edit&id=<?= (int)$w['id'] ?>">编辑</a>
            <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('delete',{id:<?= (int)$w['id'] ?>},'确定删除？此操作不可恢复。（图片文件仍会保留）')">删除</button>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?>
      <tr><td colspan="12" class="empty-state">暂无符合条件的壁纸</td></tr>
      <?php endif; ?>
    </tbody>
  </table>
  <?php
    $query = ['kw'=>$kw,'category_id'=>$catId,'order'=>$order];
    echo admin_paginate($page, (int)ceil($total/$perPage), $total, $perPage, $query);
  ?>
</div>
</form>

<?php
admin_render_bulk_js();
admin_render_foot();

/* ============================================================
 * 本地辅助：壁纸-标签同步 + 分类计数
 * ============================================================ */
function admin_sync_wallpaper_tags(int $wallId, string $tagsStr): void
{
    $tags = array_unique(array_filter(array_map('trim', preg_split('/[,，\s]+/u', $tagsStr))));
    db()->prepare('DELETE FROM wallpaper_tags WHERE wallpaper_id = ?')->execute([$wallId]);
    foreach ($tags as $name) {
        if ($name === '' || mb_strlen($name) > 32) continue;
        $slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '-', $name), '-'));
        if ($slug === '') $slug = 't' . substr(md5($name),0,8);
        // upsert tag
        $stmt = db()->prepare('SELECT id FROM tags WHERE name = ? LIMIT 1');
        $stmt->execute([$name]);
        $tagId = (int)($stmt->fetchColumn() ?: 0);
        if (!$tagId) {
            $pdo = db();
            $pdo->prepare('INSERT INTO tags (name, slug, wallpaper_count, created_at) VALUES (?,?,0,NOW())')->execute([$name, $slug]);
            $tagId = (int)$pdo->lastInsertId();
        }
        db()->prepare('INSERT IGNORE INTO wallpaper_tags (wallpaper_id, tag_id) VALUES (?,?)')->execute([$wallId, $tagId]);
    }
    // 刷新 tags 计数
    db()->exec('UPDATE tags t SET wallpaper_count = (SELECT COUNT(*) FROM wallpaper_tags wt WHERE wt.tag_id = t.id)');
}
function admin_refresh_category_counts(): void
{
    db()->exec("UPDATE categories c SET wallpaper_count = (SELECT COUNT(*) FROM wallpapers w WHERE w.category_id = c.id AND w.status = 'published')");
}
