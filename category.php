<?php
require __DIR__ . '/includes/functions.php';

$slug = $_GET['slug'] ?? '';
$cat  = $slug !== '' ? get_category_by_slug($slug) : null;

if (!$cat) {
    require __DIR__ . '/includes/header.php';
    not_found('分类不存在');
    require __DIR__ . '/includes/footer.php';
    exit;
}

$page_id    = 'category';
$active_slug = $cat['slug'];
$page_title = $cat['name'];
// 分类页描述：优先分类自身描述，兜底生成一句话
$page_desc  = trim((string)($cat['description'] ?? ''));
if ($page_desc === '') {
    $page_desc = sprintf('精选%s壁纸，高清无水印%s图片免费下载大全。每日更新，支持手机竖屏、4K超清、宽屏带鱼屏多尺寸。',
        $cat['name'], $cat['name']);
}
// 关键词：分类名 + 壁纸通用词（header 里会再合并全局 keywords）
$page_keywords = $cat['name'] . '壁纸,' . $cat['name'] . '高清壁纸,' . $cat['name'] . '4K壁纸,' . $cat['name'] . '手机壁纸';

$order  = $_GET['order'] ?? 'new';
$allow  = ['new', 'hot', 'download'];
if (!in_array($order, $allow, true)) $order = 'new';

$page = current_page();
$list = get_wallpapers($page, PER_PAGE, ['category_id' => $cat['id'], 'order' => $order]);

// 瀑布流广告注入（列表页位置）
$list['items'] = ad_inject_into_list($list['items'], 'category_list')['items'];

require __DIR__ . '/includes/header.php';
?>

<!-- 分类头部 -->
<?php
// 优先使用分类上传的封面（16:9），没有则降级用分类下第 1 张壁纸
$cover = !empty($cat['cover_path']) ? category_cover_url($cat) : (!empty($list['items']) ? wallpaper_image_url($list['items'][0]) : '');
?>
<section class="wp-cat-header animate-fade-in<?= $cover !== '' ? ' has-cover' : '' ?>">
    <?php if ($cover !== ''): ?>
    <div class="cat-bg" style="background-image:url('<?= e($cover) ?>')"></div>
    <?php endif; ?>
    <div class="cat-inner">
        <h1 data-cat-zh="<?= e($cat['name']) ?>" data-cat-en="<?= e($cat['slug']) ?>"><?= e($cat['name']) ?></h1>
        <?php if (!empty($cat['description'])): ?>
            <p><?= e($cat['description']) ?></p>
        <?php else: ?>
            <p data-i18n="cat.default_desc">精选高清壁纸，免费下载</p>
        <?php endif; ?>
        <span class="wp-cat-badge">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg>
            <span data-i18n-count="cat.wallpapers" data-i18n-n="<?= (int)$cat['wallpaper_count'] ?>"><?= (int)$cat['wallpaper_count'] ?> 张壁纸</span>
        </span>
    </div>
</section>

<!-- 排序工具条 -->
<div class="wp-toolbar">
    <div class="wp-sort">
        <?php
        $orders = ['new' => 'sort.new', 'hot' => 'sort.hot', 'download' => 'sort.download'];
        foreach ($orders as $k => $i18nKey):
            $qs = http_build_query(array_filter(['order' => $k, 'page' => 1]));
        ?>
            <a class="<?= $order === $k ? 'active' : '' ?>" href="<?= SITE_URL ?>/category/<?= e($slug) ?><?= $qs ? '?' . $qs : '' ?>" data-i18n="<?= $i18nKey ?>"><?= $k === 'new' ? '最新' : ($k === 'hot' ? '最热' : '下载最多') ?></a>
        <?php endforeach; ?>
    </div>
    <span class="wp-result-count" data-i18n-count="cat.total" data-i18n-n="<?= (int)$list['total'] ?>">共 <?= (int)$list['total'] ?> 张</span>
</div>

<!-- 瀑布流 -->
<?php render_masonry($list['items']); ?>
<?= paginate($list['page'], $list['totalPages'], ['order' => $order]); ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
