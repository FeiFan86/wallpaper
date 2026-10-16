<?php
require __DIR__ . '/includes/functions.php';

$id = (int)($_GET['id'] ?? 0);
$w  = $id > 0 ? get_wallpaper($id) : null;

if (!$w) {
    require __DIR__ . '/includes/header.php';
    not_found('壁纸不存在或已下架');
    require __DIR__ . '/includes/footer.php';
    exit;
}

increment_view($id);
// 重新读取以拿到最新计数
$w = get_wallpaper($id);

$page_id    = 'detail';
$active_slug = $w['category_slug'] ?? '';
$page_title = $w['title'];
$page_desc  = excerpt($w['description'] ?? $w['title'], 80);

$tags    = get_tags_by_wallpaper($id);
// 详情页 keywords：壁纸标签（优先）+ 分类名 + 分辨率词
$_kw = [];
foreach ($tags as $_t) if (!empty($_t['name'])) $_kw[] = $_t['name'];
if (!empty($w['category_name'])) $_kw[] = $w['category_name'] . '壁纸';
if (!empty($w['resolution']))  $_kw[] = $w['resolution'] . '壁纸';
$_kw[] = $w['title'];
$page_keywords = implode(',', array_unique(array_filter($_kw)));

$related = get_related($id, (int)$w['category_id'], 5);

require __DIR__ . '/includes/header.php';
?>

<!-- 面包屑 -->
<nav class="wp-breadcrumb">
    <a href="<?= SITE_URL ?>/" data-i18n="detail.breadcrumb_home">首页</a>
    <span class="sep">/</span>
    <a href="<?= SITE_URL ?>/category/<?= e($w['category_slug']) ?>"><span data-cat-zh="<?= e($w['category_name']) ?>" data-cat-en="<?= e($w['category_slug']) ?>"><?= e($w['category_name']) ?></span></a>
    <span class="sep">/</span>
    <span class="current"><?= e($w['title']) ?></span>
</nav>

<!-- 详情主体 -->
<section class="wp-detail animate-fade-in">
    <!-- 左：大图预览 -->
    <div class="wp-preview">
        <span class="skeleton preview-skeleton"></span>
        <img class="lazy" data-src="<?= e(wallpaper_full_url($w)) ?>" alt="<?= e($w['title']) ?>" id="previewImg">
        <span class="zoom-hint" data-i18n="detail.zoom_hint">点击图片放大查看</span>
    </div>

    <!-- 右：信息卡 + 侧边栏广告 -->
    <div class="wp-detail-side">
    <div class="wp-info-card">
        <h1><?= e($w['title']) ?></h1>
        <?php if (!empty($w['description'])): ?>
            <p class="info-desc"><?= e($w['description']) ?></p>
        <?php endif; ?>

        <div class="wp-info-list">
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.resolution">分辨率</span>
                <span class="val"><?= e($w['resolution'] ?: ($w['width'] . '×' . $w['height'])) ?></span>
            </div>
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.size">尺寸</span>
                <span class="val"><?= e(format_size((int)$w['file_size'])) ?></span>
            </div>
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.format">格式</span>
                <span class="val"><?= e(strtoupper($w['file_format'])) ?></span>
            </div>
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.category">分类</span>
                <span class="val"><a href="<?= SITE_URL ?>/category/<?= e($w['category_slug']) ?>"><span data-cat-zh="<?= e($w['category_name']) ?>" data-cat-en="<?= e($w['category_slug']) ?>"><?= e($w['category_name']) ?></span></a></span>
            </div>
            <?php if (!empty($w['source'])): ?>
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.source">来源</span>
                <span class="val"><?= e($w['source']) ?></span>
            </div>
            <?php endif; ?>
            <div class="wp-info-row">
                <span class="label" data-i18n="detail.uploaded">上传时间</span>
                <span class="val"><?= e(date('Y-m-d', strtotime($w['created_at']))) ?></span>
            </div>
        </div>

        <?php if ($tags): ?>
        <div class="wp-tags">
            <?php foreach ($tags as $t): ?>
                <a class="tag" href="<?= SITE_URL ?>/search?q=<?= urlencode($t['name']) ?>">#<?= e($t['name']) ?></a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="wp-info-stats">
            <div class="stat"><span class="num"><?= e(format_count((int)$w['view_count'])) ?></span><span class="lbl" data-i18n="detail.views">浏览</span></div>
            <div class="stat"><span class="num"><?= e(format_count((int)$w['download_count'])) ?></span><span class="lbl" data-i18n="detail.downloads">下载</span></div>
            <div class="stat"><span class="num"><?= e($w['resolution'] ? 'HD' : '—') ?></span><span class="lbl" data-i18n="detail.quality">画质</span></div>
        </div>

        <div class="wp-info-actions">
            <button type="button" class="btn btn-primary btn-lg btn-block" id="btnDownload" data-download-url="<?= SITE_URL ?>/download/<?= (int)$w['id'] ?>" data-download-name="<?= e($w['title']) ?>">
                <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span data-i18n="detail.download_btn">立即下载</span>
            </button>
        </div>
    </div>
    <!-- 侧边栏广告位（信息卡下方，独立显示） -->
    <?php $sideAd = ad_render('detail_sidebar'); if ($sideAd !== ''): ?>
    <div class="wp-info-ad"><?= $sideAd ?></div>
    <?php endif; ?>
    </div>
</section>

<!-- 下载确认弹窗 -->
<div class="wp-dl-modal" id="dlModal" role="dialog" aria-modal="true" aria-label="确认下载">
    <div class="wp-dl-card">
        <button type="button" class="wp-dl-close" id="dlClose" aria-label="关闭">×</button>
        <div class="wp-dl-head">
            <h3 data-i18n="detail.dl_confirm_title">确认下载</h3>
            <p data-i18n="detail.dl_confirm_desc">点击下方按钮开始下载</p>
        </div>
        <div class="wp-dl-info">
            <div class="wp-dl-thumb" style="background-image:url('<?= e(wallpaper_image_url($w)) ?>')"></div>
            <div class="wp-dl-meta">
                <div class="wp-dl-title"><?= e($w['title']) ?></div>
                <div class="wp-dl-stats">
                    <?php if (!empty($w['resolution'])): ?><span><?= e($w['resolution']) ?></span><?php endif; ?>
                    <?php if (!empty($w['file_size'])): ?><span><?= e(format_size((int)$w['file_size'])) ?></span><?php elseif (!empty($w['format'])): ?><span><?= e(strtoupper($w['format'])) ?></span><?php endif; ?>
                </div>
            </div>
        </div>
        <!-- 广告位（由广告系统填充，无广告时隐藏） -->
        <div class="wp-dl-ad" id="dlAdSlot" data-slot="detail_download"><?= ad_render('detail_download') ?></div>
        <div class="wp-dl-actions">
            <button type="button" class="btn" id="dlCancel" data-i18n="detail.dl_cancel">取消</button>
            <a class="btn btn-primary" id="dlConfirm" href="<?= SITE_URL ?>/download/<?= (int)$w['id'] ?>" download="<?= e($w['title']) ?>">
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                <span data-i18n="detail.dl_confirm_btn">确认下载</span>
            </a>
        </div>
    </div>
</div>

<!-- 相关壁纸上方广告位 -->
<?php $relTopAd = ad_render('detail_related_top', ['extra_class' => 'wp-ad-rel-top']); if ($relTopAd !== ''): ?>
<section class="wp-section wp-ad-section"><?= $relTopAd ?></section>
<?php endif; ?>

<!-- 相关推荐 -->
<?php if ($related): ?>
<section class="wp-section wp-rel-section">
    <div class="wp-section-head">
        <h2 class="wp-section-title" data-i18n="detail.related">相关壁纸</h2>
        <a class="wp-section-more" href="<?= SITE_URL ?>/category/<?= e($w['category_slug']) ?>"><span data-cat-zh="<?= e($w['category_name']) ?>" data-cat-en="<?= e($w['category_slug']) ?>"><?= e($w['category_name']) ?></span> →</a>
    </div>
    <div class="wp-rel-grid">
        <?php foreach ($related as $r): ?>
        <a class="wp-rel-card" href="<?= SITE_URL ?>/detail/<?= (int)$r['id'] ?>">
            <div class="wp-rel-media">
                <img class="lazy" data-src="<?= e(wallpaper_image_url($r)) ?>" alt="<?= e($r['title']) ?>">
                <span class="skeleton"></span>
            </div>
            <div class="wp-rel-title"><?= e($r['title']) ?></div>
        </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<!-- 放大查看浮层 -->
<div class="wp-zoom-overlay" id="zoomOverlay" role="dialog" aria-modal="true" data-i18n-aria="detail.zoom_aria" aria-label="放大查看">
    <button type="button" class="wp-zoom-close" id="zoomClose" data-i18n-aria="detail.close_aria" aria-label="关闭">×</button>
    <div class="wp-zoom-stage" id="zoomStage">
        <img class="wp-zoom-img" id="zoomImg" alt="<?= e($w['title']) ?>">
    </div>
    <div class="wp-zoom-bar">
        <button type="button" class="wp-zoom-btn" id="zoomOut" data-i18n-aria="detail.zoom_out" aria-label="缩小">−</button>
        <span class="wp-zoom-level" id="zoomLevel">100%</span>
        <button type="button" class="wp-zoom-btn" id="zoomIn" data-i18n-aria="detail.zoom_in" aria-label="放大">+</button>
        <button type="button" class="wp-zoom-btn wp-zoom-reset" id="zoomReset" data-i18n-aria="detail.zoom_reset" aria-label="重置">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 12a9 9 0 1 0 3-6.7L3 8"/><path d="M3 3v5h5"/></svg>
        </button>
    </div>
    <p class="wp-zoom-tip" data-i18n="detail.zoom_tip">滚轮缩放 · 拖动平移 · 点击图片切换 · Esc 关闭</p>
</div>

<script>
(function(){
  var btn = document.getElementById('btnDownload');
  var modal = document.getElementById('dlModal');
  if (!btn || !modal) return;
  var closeBtn = document.getElementById('dlClose');
  var cancelBtn = document.getElementById('dlCancel');

  function open(){
    modal.classList.add('show');
    document.body.style.overflow = 'hidden';
  }
  function close(){
    modal.classList.remove('show');
    document.body.style.overflow = '';
  }
  btn.addEventListener('click', open);
  if (closeBtn) closeBtn.addEventListener('click', close);
  if (cancelBtn) cancelBtn.addEventListener('click', close);
  modal.addEventListener('click', function(e){ if (e.target === modal) close(); });
  document.addEventListener('keydown', function(e){
    if (e.key === 'Escape' && modal.classList.contains('show')) close();
  });
})();
</script>

<?php require __DIR__ . '/includes/footer.php'; ?>
