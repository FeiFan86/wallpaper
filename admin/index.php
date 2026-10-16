<?php
/**
 * 后台仪表盘（概览）
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';

require_admin_login();
admin_render_head('仪表盘', 'index');

// 统计数据
$statWalls  = (int)db()->query("SELECT COUNT(*) FROM wallpapers WHERE status='published'")->fetchColumn();
$statDrafts = (int)db()->query("SELECT COUNT(*) FROM wallpapers WHERE status='draft'")->fetchColumn();
$statCats   = (int)db()->query("SELECT COUNT(*) FROM categories WHERE status=1")->fetchColumn();
$statTags   = (int)db()->query("SELECT COUNT(*) FROM tags")->fetchColumn();
$statViews  = (int)db()->query("SELECT COALESCE(SUM(view_count),0) FROM wallpapers")->fetchColumn();
$statDowns  = (int)db()->query("SELECT COALESCE(SUM(download_count),0) FROM wallpapers")->fetchColumn();

$stmt = db()->prepare("SELECT COUNT(*) FROM download_logs WHERE created_at >= ?");
$stmt->execute([date('Y-m-d 00:00:00')]);
$statDownsToday = (int)$stmt->fetchColumn();

$stmt = db()->prepare("SELECT COUNT(*) FROM admin_logs WHERE created_at >= ?");
$stmt->execute([date('Y-m-d 00:00:00')]);
$statOpsToday = (int)$stmt->fetchColumn();

// R2 存储用量统计（数据库估算）
$r2Stats = [
    'r2_count'  => (int)db()->query("SELECT COUNT(*) FROM wallpapers WHERE storage_type='r2'")->fetchColumn(),
    'r2_size'   => (int)db()->query("SELECT COALESCE(SUM(file_size),0) FROM wallpapers WHERE storage_type='r2'")->fetchColumn(),
    'local_count' => (int)db()->query("SELECT COUNT(*) FROM wallpapers WHERE storage_type='local'")->fetchColumn(),
    'local_size'  => (int)db()->query("SELECT COALESCE(SUM(file_size),0) FROM wallpapers WHERE storage_type='local'")->fetchColumn(),
];
$r2FreeLimit = 10 * 1024 * 1024 * 1024; // R2 免费额度 10GB
// 直接用数据库估算（不走 Cloudflare API，避免每次进入仪表盘同步等待远程请求导致卡顿）
$r2TotalSize  = $r2Stats['r2_size'];
$r2TotalFiles = $r2Stats['r2_count'];
$r2UsagePct   = $r2FreeLimit > 0 ? round($r2TotalSize / $r2FreeLimit * 100, 1) : 0;
$r2UsageSource = 'DB';

// 最近 7 天下载数
$days = []; $labels = [];
for ($i = 6; $i >= 0; $i--) {
    $d = date('Y-m-d', strtotime("-$i days"));
    $labels[] = date('m/d', strtotime($d));
    $stmt = db()->prepare("SELECT COUNT(*) FROM download_logs WHERE created_at BETWEEN ? AND ?");
    $stmt->execute([$d . ' 00:00:00', $d . ' 23:59:59']);
    $days[] = (int)$stmt->fetchColumn();
}
$chartMax = max(1, max($days));

// 最近上传壁纸
$stmt = db()->query("SELECT w.*,c.name AS cat_name FROM wallpapers w LEFT JOIN categories c ON c.id=w.category_id ORDER BY w.id DESC LIMIT 6");
$recent = $stmt->fetchAll();

// 热门排行榜
$stmt = db()->query("SELECT id,title,thumb_path,storage_type,download_count,view_count FROM wallpapers WHERE status='published' ORDER BY download_count DESC, view_count DESC LIMIT 5");
$top = $stmt->fetchAll();

admin_render_topbar('仪表盘', '<a href="' . e(SITE_URL) . '/" target="_blank" style="color:var(--muted);">首页</a> › 后台', [
    '<a class="btn btn-primary" href="' . e(SITE_URL) . '/admin/wallpapers.php?action=create">+ 上传壁纸</a>',
    '<a class="btn" href="' . e(SITE_URL) . '/admin/api-sources.php">API 抓取</a>',
]);

admin_render_alerts();
?>

<div class="stats">
  <div class="stat-card">
    <div class="label">已发布壁纸</div>
    <div class="value"><?= number_format($statWalls) ?></div>
    <div class="delta">草稿 <?= $statDrafts ?> 张</div>
  </div>
  <div class="stat-card">
    <div class="label">累计下载</div>
    <div class="value"><?= number_format($statDowns) ?></div>
    <div class="delta up">今日 +<?= $statDownsToday ?></div>
  </div>
  <div class="stat-card">
    <div class="label">累计浏览</div>
    <div class="value"><?= number_format($statViews) ?></div>
    <div class="delta"><?= $statCats ?> 分类 · <?= $statTags ?> 标签</div>
  </div>
  <div class="stat-card">
    <div class="label">今日操作</div>
    <div class="value"><?= number_format($statOpsToday) ?></div>
    <div class="delta">管理员操作次数</div>
  </div>
</div>

<div class="panel" style="margin-top:12px;">
  <div class="hd"><h2>R2 存储用量</h2>
    <span class="tag tag-mute">DB 估算</span>
  </div>
  <div class="bd" style="padding:16px;">
    <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;margin-bottom:16px;">
      <div>
        <div class="text-muted text-sm">R2 已用</div>
        <div style="font-size:22px;font-weight:700;margin-top:4px;"><?= e(format_size($r2TotalSize)) ?></div>
        <div class="text-muted text-sm" style="margin-top:2px;"><?= number_format($r2TotalFiles) ?> 个文件</div>
      </div>
      <div>
        <div class="text-muted text-sm">免费额度</div>
        <div style="font-size:22px;font-weight:700;margin-top:4px;">10 GB</div>
        <div class="text-muted text-sm" style="margin-top:2px;">已用 <?= $r2UsagePct ?>%</div>
      </div>
      <div>
        <div class="text-muted text-sm">本地存储</div>
        <div style="font-size:22px;font-weight:700;margin-top:4px;"><?= e(format_size($r2Stats['local_size'])) ?></div>
        <div class="text-muted text-sm" style="margin-top:2px;"><?= number_format($r2Stats['local_count']) ?> 个文件</div>
      </div>
    </div>
    <div style="background:var(--bg,#f0f0f0);border-radius:8px;height:24px;overflow:hidden;">
      <div style="height:100%;border-radius:8px;width:<?= min(100,$r2UsagePct) ?>%;background:<?= $r2UsagePct>80?'#F04844':($r2UsagePct>50?'#FF9800':'#4CAF50') ?>;transition:width .3s;"></div>
    </div>
    <div class="hint" style="margin-top:8px;">数据库估算值（仅统计壁纸表中 R2 存储的文件）。若 R2 bucket 还存了其他文件会稍有偏差，Cloudflare 控制台可查看精确用量。</div>
    <div class="hint" style="margin-top:6px;">
      R2 免费额度：10 GB 存储/月 · 100 万 Class A 操作/月 · 1000 万 Class B 操作/月。超出后按 Cloudflare 官方定价计费。
    </div>
  </div>
</div>

<div class="dash-row">
  <div class="panel">
    <div class="hd"><h2>近 7 天下载趋势</h2></div>
    <div class="bd">
      <div class="dash-chart">
        <?php foreach ($days as $k => $v):
          $h = round(($v / $chartMax) * 100, 1);
        ?>
        <div class="dash-chart-bar">
          <div class="num"><?= $v ?></div>
          <div class="bar-wrap"><div class="bar" style="height:<?= $h ?>%"></div></div>
          <div class="label"><?= e($labels[$k]) ?></div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>

  <div class="panel">
    <div class="hd"><h2>下载 TOP 5</h2><a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/wallpapers.php?order=download">全部</a></div>
    <div class="bd" style="padding:4px 0;">
      <table class="tbl">
        <tbody>
          <?php foreach ($top as $k => $t): $rank = $k + 1; ?>
          <tr>
            <td style="width:40px;"><span class="tag <?= $rank<=3?'tag-info':'tag-mute' ?>"><?= $rank ?></span></td>
            <td style="width:52px;"><img class="mini-img" src="<?= e(wallpaper_image_url($t)) ?>" alt=""></td>
            <td>
              <div style="font-weight:600;"><?= e(excerpt($t['title'], 20)) ?></div>
              <div class="delta" style="font-size:11px;color:var(--muted);">下载 <?= number_format((int)$t['download_count']) ?> · 浏览 <?= number_format((int)$t['view_count']) ?></div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (!$top): ?>
          <tr><td colspan="3" style="padding:24px;text-align:center;color:var(--muted);">暂无数据</td></tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<div class="panel" style="margin-top:12px;">
  <div class="hd"><h2>最近上传</h2><a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/wallpapers.php">管理全部</a></div>
  <div class="bd" style="padding:0;">
    <table class="tbl">
      <thead>
        <tr>
          <th style="width:60px;">封面</th>
          <th>标题</th>
          <th style="width:100px;">分类</th>
          <th style="width:100px;">分辨率</th>
          <th style="width:70px;">下载</th>
          <th style="width:70px;">浏览</th>
          <th style="width:80px;">状态</th>
          <th style="width:140px;">上传时间</th>
          <th style="width:120px;">操作</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($recent as $w): ?>
        <tr>
          <td><img class="mini-img" src="<?= e(wallpaper_image_url($w)) ?>" alt=""></td>
          <td>
            <div style="font-weight:600;"><?= e($w['title']) ?></div>
            <div style="font-size:11px;color:var(--muted);">#<?= (int)$w['id'] ?> · <?= e($w['storage_type']) ?></div>
          </td>
          <td><?= e($w['cat_name'] ?: '-') ?></td>
          <td><?= e($w['resolution'] ?: '-') ?></td>
          <td><?= number_format((int)$w['download_count']) ?></td>
          <td><?= number_format((int)$w['view_count']) ?></td>
          <td>
            <?php
              $stMap = ['published'=>['tag-ok','已发布'],'draft'=>['tag-warn','草稿'],'pending'=>['tag-info','待审'],'trash'=>['tag-danger','回收站']];
              $st = $stMap[$w['status']] ?? ['tag-mute',$w['status']];
              echo '<span class="tag ',$st[0],'">',$st[1],'</span>';
            ?>
          </td>
          <td style="color:var(--muted);"><?= e($w['created_at']) ?></td>
          <td>
            <div class="row-act">
              <a class="btn btn-sm" target="_blank" href="<?= e(SITE_URL) ?>/detail/<?= (int)$w['id'] ?>">预览</a>
              <a class="btn btn-sm" href="<?= e(SITE_URL) ?>/admin/wallpapers.php?action=edit&id=<?= (int)$w['id'] ?>">编辑</a>
            </div>
          </td>
        </tr>
        <?php endforeach; ?>
        <?php if (!$recent): ?>
        <tr><td colspan="9" style="padding:28px;text-align:center;color:var(--muted);">还没有上传任何壁纸</td></tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<?php admin_render_foot(); ?>
