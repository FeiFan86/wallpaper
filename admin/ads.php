<?php
/**
 * 广告管理：列表 / 新建 / 编辑 / 删除 / 启停 / 清空统计
 *
 * 数据表：ads（首次访问自动建表，参见 includes/ads.php）
 * 位置：home_list / category_list / detail_sidebar / detail_related_top / detail_download
 * 类型：image（图片+链接）/ html（自定义 HTML/JS）/ text（文字链）
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/ads.php';

require_admin_login();
admin_require_role('admin');

// 首次访问自动建表
ads_ensure_table();

$action = $_GET['action'] ?? 'list';
$editId = (int)($_GET['id'] ?? 0);
$positions = ad_positions();
$types = ad_types();

/* ============================================================
 * POST 处理
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = (string)($_POST['_op'] ?? '');

    // ----- 保存（新建或编辑）-----
    if ($op === 'save') {
        $id        = (int)($_POST['id'] ?? 0);
        $title     = trim((string)($_POST['title'] ?? ''));
        $position  = trim((string)($_POST['position'] ?? ''));
        $adType    = trim((string)($_POST['ad_type'] ?? 'image'));
        $imageUrl  = trim((string)($_POST['image_url'] ?? ''));
        $linkUrl   = trim((string)($_POST['link_url'] ?? ''));
        $linkTarget= trim((string)($_POST['link_target'] ?? '_blank'));
        $htmlContent = (string)($_POST['html_content'] ?? '');
        $textContent = trim((string)($_POST['text_content'] ?? ''));
        $listPos   = (int)($_POST['list_position'] ?? 0);
        $enabled   = (int)(($_POST['enabled'] ?? 0) == 1 ? 1 : 0);

        if ($title === '') { admin_flash('err', '请填写广告标题'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit; }
        if (!isset($positions[$position])) { admin_flash('err', '广告位置无效'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit; }
        if (!isset($types[$adType])) $adType = 'image';
        if (!in_array($linkTarget, ['_blank', '_self'], true)) $linkTarget = '_blank';

        // 瀑布流位置校验 list_position
        if ($positions[$position]['type'] === 'list') {
            if ($listPos < 1) $listPos = 1;
            if ($listPos > 200) $listPos = 200;
        } else {
            $listPos = 0; // 非瀑布流位置强制 0
        }

        // ----- 广告图片本地上传（存到 uploads/ads/YYYYMM/） -----
        if ($adType === 'image' && !empty($_FILES['ad_image']) && is_array($_FILES['ad_image']) && !empty($_FILES['ad_image']['name'])) {
            $f = $_FILES['ad_image'];
            $allowMime = ['image/jpeg','image/jpg','image/png','image/gif','image/webp','image/bmp','image/svg+xml','image/avif'];
            $mime = '';
            if (class_exists('finfo')) {
                $fi = new finfo(FILEINFO_MIME_TYPE);
                $mime = @$fi->file($f['tmp_name']) ?: '';
            }
            $extRaw = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
            // SVG 兜底 MIME
            if ($extRaw === 'svg' && ($mime === 'text/plain' || $mime === 'application/xml' || $mime === '')) $mime = 'image/svg+xml';
            $extMap = ['image/jpeg'=>'jpg','image/jpg'=>'jpg','image/png'=>'png','image/gif'=>'gif','image/webp'=>'webp','image/bmp'=>'bmp','image/svg+xml'=>'svg','image/avif'=>'avif'];
            $maxSize = 8 * 1024 * 1024; // 8MB
            if (!empty($f['error'])) {
                admin_flash('err', '上传失败：错误码 #' . $f['error']); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
            }
            if (($f['size'] ?? 0) > $maxSize) { admin_flash('err', '广告图片不能超过 8MB'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit; }
            if (!is_uploaded_file($f['tmp_name'])) { admin_flash('err','上传来源非法'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit; }
            if (!isset($extMap[$mime])) {
                admin_flash('err', '不支持的图片格式：' . ($mime ?: '未知') . '；仅支持 JPG/PNG/GIF/WebP/AVIF/SVG/BMP'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
            }
            $ext = $extMap[$mime];
            $sub = date('Ym');
            $fn = 'ad_' . substr(bin2hex(random_bytes(8)), 0, 12) . '.' . $ext;
            $rel = "ads/{$sub}/{$fn}";
            $drv = storage('local');
            if (!$drv || !$drv->put($rel, $f['tmp_name'], $mime)) {
                admin_flash('err', '保存广告图片失败，请检查 uploads 目录权限'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
            }
            // 上传成功 → 用新路径覆盖表单里填的 image_url
            $imageUrl = $rel;
        }

        // 类型相关字段校验
        if ($adType === 'image' && $imageUrl === '') {
            admin_flash('err', '图片广告需上传或填写图片地址'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
        }
        if ($adType === 'html' && trim($htmlContent) === '') {
            admin_flash('err', '请填写自定义 HTML/JS 代码'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
        }
        if ($adType === 'text' && $textContent === '') {
            admin_flash('err', '请填写文字链内容'); header('Location:' . ($id ? "?action=edit&id=$id" : '?action=create')); exit;
        }

        if ($id > 0) {
            db()->prepare('UPDATE ads SET
                title=?,position=?,ad_type=?,image_url=?,link_url=?,link_target=?,html_content=?,text_content=?,list_position=?,enabled=?,updated_at=NOW()
                WHERE id=? LIMIT 1')->execute([
                    $title,$position,$adType,$imageUrl,$linkUrl,$linkTarget,$htmlContent,$textContent,$listPos,$enabled,$id
                ]);
            admin_log('ads','edit',$id,'编辑广告',[],['id'=>$id,'title'=>$title,'position'=>$position]);
            admin_flash('ok', '广告已保存');
        } else {
            $pdo = db();
            $pdo->prepare('INSERT INTO ads
                (title,position,ad_type,image_url,link_url,link_target,html_content,text_content,list_position,enabled,impressions,clicks,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,0,0,NOW(),NOW())')->execute([
                    $title,$position,$adType,$imageUrl,$linkUrl,$linkTarget,$htmlContent,$textContent,$listPos,$enabled
                ]);
            $newId = (int)$pdo->lastInsertId();
            admin_log('ads','create',$newId,'新建广告',[],['title'=>$title,'position'=>$position]);
            admin_flash('ok', '广告已创建');
        }
        header('Location:?'); exit;
    }

    // ----- 启用/停用切换 -----
    if ($op === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        db()->exec("UPDATE ads SET enabled = 1 - enabled, updated_at=NOW() WHERE id=$id LIMIT 1");
        admin_log('ads','toggle',$id,'切换广告状态');
        admin_flash('ok', '状态已切换');
        header('Location:?'); exit;
    }

    // ----- 删除 -----
    if ($op === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('DELETE FROM ads WHERE id=? LIMIT 1')->execute([$id]);
        admin_log('ads','delete',$id,'删除广告');
        admin_flash('ok', '已删除');
        header('Location:?'); exit;
    }

    // ----- 批量删除 -----
    if ($op === 'bulk_delete') {
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $id) {
            db()->prepare('DELETE FROM ads WHERE id=? LIMIT 1')->execute([$id]);
            $count++;
        }
        admin_log('ads','bulk_delete',0,"批量删除 {$count} 条广告");
        admin_flash('ok', "已删除 {$count} 条广告");
        header('Location:?'); exit;
    }

    // ----- 清空所有广告 -----
    if ($op === 'clear') {
        db()->exec('TRUNCATE TABLE ads');
        admin_log('ads','clear',0,'清空全部广告');
        admin_flash('ok', '已清空全部广告');
        header('Location:?'); exit;
    }

    // ----- 清空统计 -----
    if ($op === 'reset_stats') {
        db()->exec('UPDATE ads SET impressions=0, clicks=0, updated_at=NOW() WHERE impressions>0 OR clicks>0');
        admin_log('ads','reset_stats',0,'清空广告统计');
        admin_flash('ok', '统计数据已清零');
        header('Location:?'); exit;
    }

    // ----- 单条清空统计 -----
    if ($op === 'reset_one_stats') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('UPDATE ads SET impressions=0, clicks=0, updated_at=NOW() WHERE id=? LIMIT 1')->execute([$id]);
        admin_log('ads','reset_one_stats',$id,'清空单条广告统计');
        admin_flash('ok', '该广告统计已清零');
        header('Location:?'); exit;
    }
}

/* ============================================================
 * 创建/编辑表单页
 * ============================================================ */
if ($action === 'create' || $action === 'edit') {
    $isEdit = $action === 'edit';
    $row = null;
    if ($isEdit) {
        $s = db()->prepare('SELECT * FROM ads WHERE id=? LIMIT 1');
        $s->execute([$editId]); $row = $s->fetch();
        if (!$row) { admin_flash('err', '广告不存在'); header('Location:?'); exit; }
    }

    $old = [
        'id'            => $isEdit ? (int)$row['id'] : 0,
        'title'         => $isEdit ? (string)$row['title'] : '',
        'position'      => $isEdit ? (string)$row['position'] : 'home_list',
        'ad_type'       => $isEdit ? (string)$row['ad_type'] : 'image',
        'image_url'     => $isEdit ? (string)$row['image_url'] : '',
        'link_url'      => $isEdit ? (string)$row['link_url'] : '',
        'link_target'   => $isEdit ? (string)$row['link_target'] : '_blank',
        'html_content'  => $isEdit ? (string)$row['html_content'] : '',
        'text_content'  => $isEdit ? (string)$row['text_content'] : '',
        'list_position' => $isEdit ? (int)$row['list_position'] : 6,
        'enabled'       => $isEdit ? (int)$row['enabled'] : 1,
    ];

    admin_render_head($isEdit ? '编辑广告' : '新建广告', 'ads');
    admin_render_topbar(
        $isEdit ? '编辑广告' : '新建广告',
        '<a class="text-muted" href="' . e(SITE_URL) . '/admin/ads.php">广告管理</a> › ' . ($isEdit ? '编辑 #' . $editId : '新建'),
        ['<a class="btn" href="' . e(SITE_URL) . '/admin/ads.php">返回列表</a>']
    );
    admin_render_alerts();
    ?>

<div class="panel">
  <form method="post" id="f_ad" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="save">
    <input type="hidden" name="id" value="<?= (int)$old['id'] ?>">
    <div class="bd">

      <!-- 必填区 -->
      <div style="margin-bottom:18px;">
        <div class="form-grid">
          <div class="field">
            <label>广告标题 <span style="color:#F04844">*</span></label>
            <input class="input" name="title" value="<?= e($old['title']) ?>" placeholder="便于后台识别，例如：双十一活动横幅" required>
          </div>
          <div class="field">
            <label>广告位置 <span style="color:#F04844">*</span></label>
            <select class="select" name="position" id="f_position" required onchange="onPositionChange()">
              <?php foreach ($positions as $k => $p): ?>
                <option value="<?= e($k) ?>" <?= $old['position']===$k ? 'selected' : '' ?>><?= e($p['name']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="hint" id="f_position_hint"><?= e($positions[$old['position']]['desc'] ?? '') ?></div>
          </div>
          <div class="field">
            <label>广告类型 <span style="color:#F04844">*</span></label>
            <select class="select" name="ad_type" id="f_type" required onchange="onTypeChange()">
              <?php foreach ($types as $k => $t): ?>
                <option value="<?= e($k) ?>" <?= $old['ad_type']===$k ? 'selected' : '' ?>><?= e($t) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="field">
            <label>状态</label>
            <select class="select" name="enabled">
              <option value="1" <?= $old['enabled']==1 ? 'selected' : '' ?>>启用</option>
              <option value="0" <?= $old['enabled']==0 ? 'selected' : '' ?>>停用</option>
            </select>
          </div>
        </div>
      </div>

      <!-- 瀑布流位置参数（仅 list 类型位置显示） -->
      <details class="form-details" id="f_list_box" <?= $positions[$old['position']]['type']==='list' ? 'open' : '' ?>>
        <summary>瀑布流位置参数</summary>
        <div class="form-grid" style="margin-top:12px;">
          <div class="field">
            <label>第几张后插入</label>
            <input class="input" type="number" name="list_position" id="f_list_pos" value="<?= (int)$old['list_position'] ?>" min="0" max="200">
            <div class="hint">在该位置的第 N 张壁纸后插入广告卡片（1~200）；非瀑布流位置固定为 0</div>
          </div>
        </div>
      </details>

      <!-- 类型相关字段 -->
      <details class="form-details" open>
        <summary>广告内容</summary>
        <div class="form-grid" style="margin-top:12px;">

          <!-- 图片广告字段 -->
          <div id="f_image_fields" class="field full">
            <label>图片 <span style="color:#F04844">*</span></label>
            <div style="display:flex;gap:16px;align-items:flex-start;">
              <div id="ad_image_preview" style="flex:0 0 180px;max-width:180px;border:1px dashed var(--border);border-radius:8px;background:var(--surface-2);padding:8px;display:flex;align-items:center;justify-content:center;min-height:120px;overflow:hidden;">
                <?php
                  $previewUrl = '';
                  if ($old['image_url'] !== '') {
                      $raw = (string)$old['image_url'];
                      if (preg_match('#^https?://#i', $raw)) {
                          if (stripos($raw, SITE_URL) === 0) {
                              $rel = ltrim(substr($raw, strlen(SITE_URL)), '/');
                              $rel = preg_replace('#^uploads/#i', '', $rel);
                              $previewUrl = $rel !== '' ? asset_url($rel, 'local') : '';
                          } else {
                              $previewUrl = $raw;
                          }
                      } else {
                          $rel = ltrim($raw, '/');
                          $rel = preg_replace('#^uploads/#i', '', $rel);
                          $previewUrl = $rel !== '' ? asset_url($rel, 'local') : '';
                      }
                  }
                  if ($previewUrl !== ''):
                ?>
                <img id="ad_image_preview_img" src="<?= e($previewUrl) ?>" alt="preview" style="max-width:100%;max-height:140px;display:block;">
                <?php else: ?>
                <span id="ad_image_preview_empty" style="color:#888;font-size:12px;">未选择图片</span>
                <?php endif; ?>
              </div>
              <div style="flex:1;display:flex;flex-direction:column;gap:10px;">
                <div>
                  <div style="font-size:12px;color:#666;margin-bottom:4px;">① 上传本地图片（推荐）</div>
                  <input type="file" name="ad_image" id="ad_image_file" accept="image/png,image/jpeg,image/jpg,image/gif,image/webp,image/avif,image/svg+xml,image/bmp">
                </div>
                <div>
                  <div style="font-size:12px;color:#666;margin-bottom:4px;">② 或手动填写地址（外链 / 本地相对路径）</div>
                  <input class="input" name="image_url" id="ad_image_url" value="<?= e($old['image_url']) ?>" placeholder="https://example.com/banner.webp 或 ads/202608/abc.webp">
                </div>
                <div class="hint" style="margin:0;">
                  支持 JPG / PNG / GIF / WebP / AVIF / SVG / BMP，单张 ≤ 8MB，存到 <code>uploads/ads/YYYYMM/</code><br>
                  填法：① 外链 <code>https://cdn.example.com/banner.webp</code>　② 本地相对路径 <code>ads/202608/abc.webp</code><br>
                  建议宽度 300~710px，高度按位置自适应
                </div>
              </div>
            </div>
          </div>

          <!-- 文字链字段 -->
          <div id="f_text_fields" class="field full" style="display:none;">
            <label>文字内容 <span style="color:#F04844">*</span></label>
            <input class="input" name="text_content" value="<?= e($old['text_content']) ?>" placeholder="例如：限时优惠，立即查看">
          </div>

          <!-- 自定义 HTML 字段 -->
          <div id="f_html_fields" class="field full" style="display:none;">
            <label>HTML / JS 代码 <span style="color:#F04844">*</span></label>
            <textarea class="textarea" name="html_content" rows="8" placeholder="<script>...</script> 或 <ins class='adsbygoogle'>...</ins>"><?= e($old['html_content']) ?></textarea>
            <div class="hint">支持 AdSense / 联盟广告代码；请确保代码来源可信</div>
          </div>

          <!-- 链接（image / text 共用） -->
          <div id="f_link_fields" class="field full">
            <label>跳转链接</label>
            <input class="input" name="link_url" value="<?= e($old['link_url']) ?>" placeholder="https://example.com/landing">
          </div>
          <div id="f_target_fields" class="field">
            <label>链接打开方式</label>
            <select class="select" name="link_target">
              <option value="_blank" <?= $old['link_target']==='_blank' ? 'selected' : '' ?>>新窗口打开</option>
              <option value="_self"  <?= $old['link_target']==='_self'  ? 'selected' : '' ?>>当前窗口打开</option>
            </select>
          </div>
        </div>
      </details>

    </div>
    <div class="form-footer">
      <a class="btn" href="<?= e(SITE_URL) ?>/admin/ads.php">取消</a>
      <button class="btn btn-primary" type="submit">保存广告</button>
    </div>
  </form>
</div>

<script>
(function(){
  var positions = <?= json_encode($positions) ?>;
  var selPos = document.getElementById('f_position');
  var posHint = document.getElementById('f_position_hint');
  var listBox = document.getElementById('f_list_box');
  var selType = document.getElementById('f_type');
  var imgF = document.getElementById('f_image_fields');
  var txtF = document.getElementById('f_text_fields');
  var htmlF = document.getElementById('f_html_fields');
  var linkF = document.getElementById('f_link_fields');
  var tgtF = document.getElementById('f_target_fields');
  var listPosInput = document.getElementById('f_list_pos');

  window.onPositionChange = function(){
    var k = selPos.value;
    if (positions[k]) {
      posHint.textContent = positions[k].desc;
      var isList = positions[k].type === 'list';
      listBox.style.display = isList ? '' : 'none';
      listBox.open = isList;
      // 非瀑布流位置：禁用 input 并置 0，避免 min=1 校验拦截表单提交
      if (listPosInput) {
        if (isList) {
          listPosInput.disabled = false;
          listPosInput.min = 1;
          if (parseInt(listPosInput.value, 10) < 1) listPosInput.value = 1;
        } else {
          listPosInput.disabled = true;
          listPosInput.min = 0;
          listPosInput.value = 0;
        }
      }
    }
  };
  window.onTypeChange = function(){
    var t = selType.value;
    imgF.style.display  = t === 'image' ? '' : 'none';
    txtF.style.display  = t === 'text'  ? '' : 'none';
    htmlF.style.display = t === 'html'  ? '' : 'none';
    // html 类型不需要链接打开方式
    var showLink = t !== 'html';
    linkF.style.display = showLink ? '' : 'none';
    tgtF.style.display  = showLink ? '' : 'none';
  };
  // -------- 图片预览：选文件 / 填地址 后实时预览 --------
  var fileInput  = document.getElementById('ad_image_file');
  var urlInput   = document.getElementById('ad_image_url');
  var previewBox = document.getElementById('ad_image_preview');
  var previewImg = document.getElementById('ad_image_preview_img');
  var previewEmpty = document.getElementById('ad_image_preview_empty');

  function setPreview(src, fromLocalBlob){
    if (!src || src === '') {
      if (previewImg)   previewImg.style.display = 'none';
      if (previewEmpty) previewEmpty.style.display = '';
      return;
    }
    if (!previewImg) {
      // 之前是空态，动态创建 previewImg
      previewImg = document.createElement('img');
      previewImg.id = 'ad_image_preview_img';
      previewImg.style.cssText = 'max-width:100%;max-height:140px;display:block;';
      previewBox.textContent = '';
      previewBox.appendChild(previewImg);
    }
    previewImg.onerror = function(){
      this.style.display = 'none';
      if (!previewEmpty) {
        previewEmpty = document.createElement('span');
        previewEmpty.id = 'ad_image_preview_empty';
        previewEmpty.style.cssText = 'color:#E24C4A;font-size:12px;';
        previewEmpty.textContent = '图片加载失败，请检查地址';
        previewBox.appendChild(previewEmpty);
      } else {
        previewEmpty.style.display = '';
        previewEmpty.style.color = '#E24C4A';
        previewEmpty.textContent = '图片加载失败，请检查地址';
      }
    };
    previewImg.onload = function(){
      this.style.display = 'block';
      if (previewEmpty) previewEmpty.style.display = 'none';
    };
    previewImg.src = src;
  }

  if (fileInput) {
    fileInput.addEventListener('change', function(){
      var f = this.files && this.files[0];
      if (!f) return;
      var url = URL.createObjectURL(f);
      setPreview(url, true);
      // 选了本地文件 → 清空"手动地址"（保存时会用上传的文件覆盖 image_url）
      if (urlInput) urlInput.value = '';
    });
  }
  if (urlInput) {
    urlInput.addEventListener('change', function(){
      var v = (this.value || '').trim();
      if (v === '') { setPreview(''); return; }
      // 外链 直接预览；本站路径 前端无法解签名，就让它填完保存后再回来看
      if (/^https?:\/\//i.test(v)) {
        setPreview(v);
      } else {
        // 本地路径：做个提示
        setPreview('');
        if (previewEmpty) {
          previewEmpty.style.display = '';
          previewEmpty.style.color = '#888';
          previewEmpty.textContent = '本地路径保存后自动生效';
        }
      }
    });
  }

  window.onPositionChange();
  window.onTypeChange();
})();
</script>

    <?php
    admin_render_foot();
    exit;
}

/* ============================================================
 * 默认：广告列表
 * ============================================================ */
admin_render_head('广告管理', 'ads');

// 统计概览
$totalAds = (int)db()->query('SELECT COUNT(*) FROM ads')->fetchColumn();
$enabledAds = (int)db()->query("SELECT COUNT(*) FROM ads WHERE enabled=1")->fetchColumn();
$totalImp = (int)db()->query('SELECT COALESCE(SUM(impressions),0) FROM ads')->fetchColumn();
$totalClicks = (int)db()->query('SELECT COALESCE(SUM(clicks),0) FROM ads')->fetchColumn();

// 列表（分页）
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(10, min(100, (int)setting('log_per_page', 20)));
$total   = $totalAds;
$offset  = ($page - 1) * $perPage;
$stmt = db()->prepare("SELECT * FROM ads ORDER BY enabled DESC, id DESC LIMIT ?, ?");
$stmt->bindValue(1, $offset, PDO::PARAM_INT);
$stmt->bindValue(2, $perPage, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

admin_render_topbar('广告管理', '', [
    '<a class="btn btn-primary" href="' . e(SITE_URL) . '/admin/ads.php?action=create">+ 新建广告</a>',
]);
admin_render_alerts();
?>

<!-- 概览 -->
<div class="stats">
  <div class="stat-card">
    <div class="label">广告总数</div>
    <div class="value"><?= number_format($totalAds) ?></div>
    <div class="delta">启用 <?= number_format($enabledAds) ?> / 停用 <?= number_format($totalAds - $enabledAds) ?></div>
  </div>
  <div class="stat-card">
    <div class="label">累计曝光</div>
    <div class="value"><?= number_format($totalImp) ?></div>
    <div class="delta">所有广告位合计</div>
  </div>
  <div class="stat-card">
    <div class="label">累计点击</div>
    <div class="value"><?= number_format($totalClicks) ?></div>
    <div class="delta"><?= $totalImp > 0 ? '点击率 ' . number_format($totalClicks / $totalImp * 100, 2) . '%' : '—' ?></div>
  </div>
  <div class="stat-card">
    <div class="label">广告位</div>
    <div class="value" style="font-size:18px;"><?= count($positions) ?></div>
    <div class="delta"><?= implode(' · ', array_map(fn($p) => $p['name'], array_slice($positions, 0, 2))) ?> 等</div>
  </div>
</div>

<!-- 列表 -->
<div class="panel">
  <div class="hd">
    <h2>广告列表</h2>
    <div class="op">
      <?php admin_render_clear_button('reset_stats', '清空统计', '确认清空所有广告的曝光和点击统计数据？此操作不可恢复。'); ?>
      <?php admin_render_clear_button('clear', '清空广告', '确认清空全部广告？此操作不可恢复。'); ?>
    </div>
  </div>
  <form id="adBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('ad', '确定删除选中的广告？此操作不可恢复。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th>
    <th>标题</th>
    <th style="width:160px;">位置</th>
    <th style="width:100px;">类型</th>
    <th style="width:90px;">状态</th>
    <th style="width:80px;">曝光</th>
    <th style="width:80px;">点击</th>
    <th style="width:100px;">点击率</th>
    <th style="width:160px;">更新时间</th>
    <th style="width:240px;">操作</th>
  </tr></thead><tbody>
  <?php foreach ($rows as $r):
        $posName = $positions[$r['position']]['name'] ?? $r['position'];
        $typeName = $types[$r['ad_type']] ?? $r['ad_type'];
        $ctr = $r['impressions'] > 0 ? $r['clicks'] / $r['impressions'] * 100 : 0;
  ?>
  <tr>
    <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="adCheck" onchange="adminUpdateCount('ad')"></td>
    <td>#<?= (int)$r['id'] ?></td>
    <td><b><?= e($r['title']) ?></b>
        <?php if ($r['ad_type']==='image' && $r['image_url']): ?>
        <div class="text-muted text-sm" style="margin-top:2px;max-width:240px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= e($r['image_url']) ?></div>
        <?php elseif ($r['ad_type']==='text'): ?>
        <div class="text-muted text-sm" style="margin-top:2px;"><?= e(excerpt($r['text_content'], 40)) ?></div>
        <?php elseif ($r['ad_type']==='html'): ?>
        <div class="text-muted text-sm" style="margin-top:2px;">自定义代码 (<?= mb_strlen($r['html_content']) ?> 字符)</div>
        <?php endif; ?>
    </td>
    <td>
      <?= e($posName) ?>
      <?php if ((int)$r['list_position'] > 0): ?>
      <span class="tag tag-mute">第<?= (int)$r['list_position'] ?>张</span>
      <?php endif; ?>
    </td>
    <td><span class="tag tag-info"><?= e($typeName) ?></span></td>
    <td>
      <?php if ((int)$r['enabled'] === 1): ?>
      <span class="tag tag-ok">启用</span>
      <?php else: ?>
      <span class="tag tag-mute">停用</span>
      <?php endif; ?>
    </td>
    <td><?= number_format((int)$r['impressions']) ?></td>
    <td><?= number_format((int)$r['clicks']) ?></td>
    <td><?= $r['impressions'] > 0 ? number_format($ctr, 2) . '%' : '<span class="text-muted">—</span>' ?></td>
    <td class="cell-sub"><?= e($r['updated_at']) ?></td>
    <td>
      <a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/ads.php?action=edit&id=<?= (int)$r['id'] ?>">编辑</a>
      <button class="btn btn-sm" type="button" onclick="adminPost('toggle',{id:<?= (int)$r['id'] ?>})"><?= (int)$r['enabled']===1 ? '停用' : '启用' ?></button>
      <button class="btn btn-sm" type="button" onclick="if(confirm('确认删除该广告？')){adminPost('delete',{id:<?= (int)$r['id'] ?>});}">删除</button>
      <button class="btn btn-sm" type="button" onclick="if(confirm('确认清零该广告的统计数据？')){adminPost('reset_one_stats',{id:<?= (int)$r['id'] ?>});}">清零</button>
    </td>
  </tr>
  <?php endforeach; ?>
  <?php if (!$rows): ?>
  <tr><td colspan="11" class="empty-state">还没有广告，点击右上角「新建广告」开始创建。</td></tr>
  <?php endif; ?>
  </tbody></table>
  <?= admin_paginate($page, (int)ceil($total/$perPage), $total, $perPage) ?>
  </form>
</div>

<!-- 位置说明 -->
<div class="panel">
  <div class="hd"><h2>广告位说明</h2></div>
  <div class="bd" style="padding:0;">
    <table class="tbl compact"><thead><tr>
      <th style="width:200px;">位置标识</th>
      <th style="width:180px;">名称</th>
      <th>说明</th>
      <th style="width:100px;">类型</th>
    </tr></thead><tbody>
    <?php foreach ($positions as $k => $p): ?>
      <tr>
        <td><code class="code-tag"><?= e($k) ?></code></td>
        <td><?= e($p['name']) ?></td>
        <td class="text-muted"><?= e($p['desc']) ?></td>
        <td><?= $p['type']==='list' ? '<span class="tag tag-info">瀑布流</span>' : '<span class="tag tag-mute">区块</span>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
  </div>
</div>

<?php
admin_render_bulk_js();
admin_render_foot();
