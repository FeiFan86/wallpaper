<?php
/**
 * API 抓取：多数据源统一管理
 *
 * 数据源以代码注册表方式接入（includes/import_runner.php 的 ImporterRegistry）。
 * 当前内置：UPX8 / IMGAPI / 必应每日壁纸。
 * 每个数据源提供自己的抓取参数表单，入库流程（下载/去重/入库/日志）走公共 admin_run_import()。
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/media.php';
require_once __DIR__ . '/../includes/import_runner.php';

require_admin_login();

$action = $_GET['action'] ?? 'list';
$srcKey = (string)($_GET['source'] ?? '');

/* ============================================================
 * POST：执行抓取
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';

    if ($op === 'crawl') {
        admin_require_role('admin');
        $key       = (string)($_POST['source'] ?? '');
        $targetCat = (int)($_POST['target_category'] ?? 0);   // 0 = 自动
        $storage   = setting('default_storage', DEFAULT_STORAGE_TYPE);

        $imp = ImporterRegistry::get($key);
        if (!$imp) { admin_flash('err', '未知数据源'); header('Location:?'); exit; }

        // 按导入器参数定义收集并校验
        $params = [];
        foreach ($imp->info()['params'] as $p) {
            $name = $p['name'];
            $val  = $_POST[$name] ?? ($p['default'] ?? '');
            if ($p['type'] === 'checkbox') {
                // 多选：POST 过来是数组
                if (!is_array($val)) $val = [];
                $val = array_values(array_filter($val, function ($v) use ($p) {
                    return !empty($p['options'][$v]);
                }));
                if (empty($val) && !empty($p['default'])) $val = $p['default'];
            } elseif ($p['type'] === 'number') {
                $val = (int)$val;
                if (isset($p['min'])) $val = max($p['min'], $val);
                if (isset($p['max'])) $val = min($p['max'], $val);
            } else {
                $val = trim((string)$val);
                if (!empty($p['options']) && !isset($p['options'][$val])) {
                    // 非法选项，回退默认
                    $val = (string)($p['default'] ?? '');
                }
            }
            $params[$name] = $val;
        }

        $r = admin_run_import($imp, $params, $targetCat, $storage, (int)$_SESSION['admin_id']);

        $msg = "抓取完成：共 {$r['total']} 张，成功 {$r['success']}，跳过(重复) {$r['skip']}，失败 {$r['fail']}";
        if ($r['fail'] > 0 && $r['errors']) $msg .= '。首批错误：' . implode('；', array_slice($r['errors'], 0, 3));
        admin_flash($r['fail'] === $r['total'] && $r['success'] === 0 && $r['total'] > 0 ? 'err' : 'ok', $msg);
        header('Location:?'); exit;
    }

    if ($op === 'clear') {
        admin_require_role('admin');
        db()->exec('TRUNCATE TABLE import_logs');
        admin_log('system', 'clear_logs', 0, '清空抓取记录');
        admin_flash('ok', '抓取记录已清空');
        header('Location:?'); exit;
    }

    if ($op === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $did) {
            db()->prepare('DELETE FROM import_logs WHERE id=? LIMIT 1')->execute([$did]);
            $count++;
        }
        admin_log('system','bulk_delete',0,"批量删除 {$count} 条抓取记录");
        admin_flash('ok', "已删除 {$count} 条抓取记录");
        header('Location:?'); exit;
    }
}

/* ============================================================
 * 抓取表单页（动态渲染参数）
 * ============================================================ */
if ($action === 'fetch' && $srcKey !== '') {
    $imp = ImporterRegistry::get($srcKey);
    if (!$imp) { admin_flash('err', '未知数据源'); header('Location:?'); exit; }
    $info = $imp->info();
    $categories = get_categories();
    $storageLabel = setting('default_storage', DEFAULT_STORAGE_TYPE) === 'r2' ? '☁ R2' : '💾 本地';

    admin_render_head('抓取：' . $info['name'], 'api');
    admin_render_topbar('抓取 · ' . $info['name'],
        '<a class="text-muted" href="' . e(SITE_URL) . '/admin/api-sources.php">API 抓取</a> › ' . e($info['name']),
        ['<a class="btn" href="' . e(SITE_URL) . '/admin/api-sources.php">返回列表</a>']
    );
    admin_render_alerts();
    ?>
<div class="panel">
  <div class="hd"><h2>抓取 <?= e($info['name']) ?></h2></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="crawl">
    <input type="hidden" name="source" value="<?= e($srcKey) ?>">
    <div class="bd">
      <div class="form-grid">
        <?php foreach ($info['params'] as $p): ?>
        <div class="field <?= $p['type'] === 'checkbox' ? 'full' : '' ?>">
          <label><?= e($p['label']) ?> <?= !empty($p['required']) ? '<span style="color:#F04844">*</span>' : '' ?></label>
          <?php if ($p['type'] === 'checkbox'): ?>
            <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;">
              <?php
                $def = $p['default'] ?? [];
                if (!is_array($def)) $def = [$def];
              ?>
              <?php foreach ($p['options'] as $v => $label): ?>
                <label style="display:flex;align-items:center;gap:8px;padding:8px 12px;border-radius:8px;border:1px solid var(--line);background:#fff;cursor:pointer;">
                  <input type="checkbox" name="<?= e($p['name']) ?>[]" value="<?= e($v) ?>" <?= in_array($v, $def, true) ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--accent);">
                  <span><?= e($label) ?></span>
                </label>
              <?php endforeach; ?>
            </div>
            <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
          <?php elseif ($p['type'] === 'select'): ?>
            <select class="select" name="<?= e($p['name']) ?>" required>
              <?php foreach ($p['options'] as $v => $label): ?>
                <option value="<?= e($v) ?>" <?= (string)($p['default'] ?? '') === (string)$v ? 'selected' : '' ?>><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
            <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
          <?php elseif ($p['type'] === 'number'): ?>
            <input class="input" type="number" name="<?= e($p['name']) ?>"
                   value="<?= e($p['default'] ?? 0) ?>"
                   <?= isset($p['min']) ? 'min="'.$p['min'].'"' : '' ?>
                   <?= isset($p['max']) ? 'max="'.$p['max'].'"' : '' ?>
                   required>
            <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
          <?php else: ?>
            <input class="input" type="text" name="<?= e($p['name']) ?>" value="<?= e($p['default'] ?? '') ?>">
            <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
          <?php endif; ?>
        </div>
        <?php endforeach; ?>

        <div class="field">
          <label>目标分类</label>
          <select class="select" name="target_category">
            <option value="0">自动匹配（按来源分类名）</option>
            <?php foreach ($categories as $c): ?>
              <option value="<?= (int)$c['id'] ?>"><?= e($c['name']) ?> (<?= (int)$c['wallpaper_count'] ?>)</option>
            <?php endforeach; ?>
          </select>
          <div class="hint">自动匹配时按数据源分类名匹配现有分类，找不到则自动创建</div>
        </div>
      </div>

      <div class="hint" style="margin-top:12px;">
        存储走系统默认配置（当前：<?= $storageLabel ?>）；重复图片按 MD5 自动跳过；图片自动下载、提取尺寸、生成缩略图
      </div>
    </div>
    <div class="form-footer">
      <a class="btn" href="<?= e(SITE_URL) ?>/admin/api-sources.php">取消</a>
      <button class="btn btn-primary" type="submit" onclick="this.textContent='抓取中…';this.disabled=true;this.form.submit();">开始抓取</button>
    </div>
  </form>
</div>
    <?php
    admin_render_foot();
    exit;
}

/* ============================================================
 * 默认：数据源列表
 * ============================================================ */
admin_render_head('API 抓取', 'api');

$importers = ImporterRegistry::all();
$storageLabel = setting('default_storage', DEFAULT_STORAGE_TYPE) === 'r2' ? 'R2' : '本地';

// 各源统计：已入库数 + 最近一次抓取
$stats = [];
foreach ($importers as $key => $imp) {
    $info = $imp->info();
    // 兼容 upx8 旧值 wp.upx8（已迁移，留兜底）
    $s = db()->prepare("SELECT COUNT(*) FROM wallpapers WHERE source = ? OR (?='upx8' AND source='wp.upx8')");
    $s->execute([$key, $key]);
    $count = (int)$s->fetchColumn();

    $ls = db()->prepare('SELECT * FROM import_logs WHERE source_name = ? ORDER BY started_at DESC LIMIT 1');
    $ls->execute([$info['name']]);
    $last = $ls->fetch();

    $stats[$key] = ['count' => $count, 'last' => $last];
}

// 抓取记录（分页）：合并原"导入日志"页功能
$logPage    = max(1, (int)($_GET['page'] ?? 1));
$logPerPage = max(10, min(100, (int)setting('log_per_page', 20)));
$cStmt = db()->query('SELECT COUNT(*) FROM import_logs');
$logTotal = (int)$cStmt->fetchColumn();
$logOffset = ($logPage - 1) * $logPerPage;
$stmt = db()->prepare("SELECT * FROM import_logs ORDER BY started_at DESC LIMIT ?, ?");
$stmt->execute([$logOffset, $logPerPage]);
$recentLogs = $stmt->fetchAll();

admin_render_topbar('API 抓取', '', [
    '<span class="tag tag-info">抓取记录共 '.number_format($logTotal).' 条</span>',
]);
admin_render_alerts();
?>

<div class="panel">
  <div class="hd"><h2>多数据源壁纸抓取</h2></div>
  <div class="bd">
    <p style="margin:0;font-size:13px;color:#555;">
      系统内置 <b><?= count($importers) ?></b> 个壁纸数据源，点击对应卡片的「抓取」按参数入库。存储走系统默认配置（当前：<?= $storageLabel ?>），重复图片按 MD5 自动去重。
    </p>
  </div>
</div>

<!-- 数据源卡片 -->
<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(340px,1fr));gap:16px;margin-bottom:16px;margin-top:16px;">
  <?php foreach ($importers as $key => $imp):
        $info = $imp->info();
        $st   = $stats[$key];
        $last = $st['last'];
  ?>
  <div class="panel" style="margin:0;display:flex;flex-direction:column;">
    <div class="hd">
      <h2><?= e($info['name']) ?></h2>
      <div class="op">
        <a href="<?= e($info['home']) ?>" target="_blank" rel="nofollow" class="text-muted text-sm">官网 ↗</a>
      </div>
    </div>
    <div class="bd" style="flex:1;display:flex;flex-direction:column;gap:10px;">
      <p style="margin:0;font-size:13px;color:#666;line-height:1.7;"><?= e($info['desc']) ?></p>
      <div class="text-muted text-sm" style="display:flex;gap:16px;">
        <span>已入库 <b style="color:#111;"><?= $st['count'] ?></b> 张</span>
        <span>最近：<?= $last ? e(substr((string)$last['started_at'],5,11)) : '<span class="text-muted">未抓取</span>' ?></span>
      </div>
      <?php if ($last): ?>
      <div class="text-muted text-sm">
        上次：成功 <b style="color:var(--ok);"><?= (int)$last['success_count'] ?></b> · 跳过 <?= (int)$last['skip_count'] ?> · 失败 <?= (int)$last['fail_count'] ?>
      </div>
      <?php endif; ?>
      <div style="margin-top:auto;display:flex;gap:8px;">
        <a class="btn btn-primary" href="<?= e(SITE_URL) ?>/admin/api-sources.php?action=fetch&source=<?= e($key) ?>" style="flex:1;">抓取</a>
        <?php if ($st['count'] > 0): ?>
        <a class="btn" target="_blank" href="<?= e(SITE_URL) ?>/admin/wallpapers.php?source=<?= e($key) ?>">查看</a>
        <?php endif; ?>
      </div>
    </div>
  </div>
  <?php endforeach; ?>
</div>

<div class="panel">
  <div class="hd">
    <h2>抓取记录</h2>
    <div class="op">
      <?php admin_render_clear_button('clear', '清空记录', '确认清空全部抓取记录？此操作不可恢复。'); ?>
    </div>
  </div>
  <form id="impBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
  <?php admin_render_bulk_bar('imp', '确定删除选中的抓取记录？此操作不可恢复。'); ?>
  <table class="tbl compact"><thead><tr>
    <th style="width:40px;"></th>
    <th style="width:60px;">ID</th><th>数据源</th><th>批次号</th>
    <th style="width:70px;">总数</th><th style="width:70px;">成功</th><th style="width:70px;">跳过</th><th style="width:70px;">失败</th>
    <th style="width:90px;">存储</th><th style="width:160px;">时间</th><th>错误信息</th>
  </tr></thead><tbody>
  <?php foreach ($recentLogs as $r): ?>
    <tr>
      <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="impCheck" onchange="adminUpdateCount('imp')"></td>
      <td>#<?= (int)$r['id'] ?></td>
      <td><b><?= e($r['source_name']) ?></b></td>
      <td><code class="code-tag"><?= e($r['batch_no']) ?></code></td>
      <td><?= (int)$r['total_items'] ?></td>
      <td><span class="tag tag-ok"><?= (int)$r['success_count'] ?></span></td>
      <td><?= (int)$r['skip_count'] ?></td>
      <td><?= (int)$r['fail_count']>0 ? '<span class="tag tag-danger">'.(int)$r['fail_count'].'</span>' : '0' ?></td>
      <td><?= $r['storage_type']==='r2'?'<span class="tag tag-info">R2</span>':'<span class="tag tag-mute">本地</span>' ?></td>
      <td class="cell-sub"><?= e($r['started_at']) ?></td>
      <td style="color:var(--danger);font-size:12px;max-width:280px;"><?= $r['error_msg'] ? e(excerpt($r['error_msg'],80)) : '<span class="text-muted">-</span>' ?></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$recentLogs): ?>
  <tr><td colspan="11" class="empty-state">还没有抓取记录，先在上方选择数据源抓取一次。</td></tr>
  <?php endif; ?>
  </tbody></table>
  <?= admin_paginate($logPage, (int)ceil($logTotal/$logPerPage), $logTotal, $logPerPage) ?>
  </form>
</div>

<?php
admin_render_bulk_js();
admin_render_foot();
