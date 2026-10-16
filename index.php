<?php
require __DIR__ . '/includes/functions.php';

// 首页：不写死 $page_title / $page_desc，让 header.php 自动读取后台 SEO 设置的
// seo_title（优先）/ site_name（兜底） 作为标题，seo_description（优先）/ slogan（兜底） 作为描述
$page_id    = 'home';

$page     = current_page();
$latest   = get_wallpapers($page, PER_PAGE);

// 瀑布流广告注入（首页位置）
$latest['items'] = ad_inject_into_list($latest['items'], 'home_list')['items'];

require __DIR__ . '/includes/header.php';
?>

<!-- 分类导航条（横向滚动 chips） -->
<section class="wp-section wp-cat-bar" style="padding-top:18px;padding-bottom:0;">
    <div class="wp-chips-scroll">
        <a class="chip active" href="<?= SITE_URL ?>/"><span data-i18n="cat.all">全部</span></a>
        <?php foreach (get_categories() as $c): ?>
        <a class="chip" href="<?= SITE_URL ?>/category/<?= e($c['slug']) ?>"><span data-cat-zh="<?= e($c['name']) ?>" data-cat-en="<?= e($c['slug']) ?>"><?= e($c['name']) ?></span></a>
        <?php endforeach; ?>
    </div>
</section>

<!-- 最新壁纸瀑布流 -->
<section class="wp-section" style="padding-top:8px;">
    <div class="wp-section-head">
        <h2 class="wp-section-title" data-i18n="home.latest">最新壁纸</h2>
        <span class="wp-result-count" data-i18n-count="cat.wallpapers" data-i18n-n="<?= (int)$latest['total'] ?>"><?= (int)$latest['total'] ?> 张壁纸</span>
    </div>
    <?php render_masonry($latest['items']); ?>
    <?php if ($latest['totalPages'] > 1): ?>
    <div class="wp-infinite"
         data-page="<?= (int)$latest['page'] ?>"
         data-total-pages="<?= (int)$latest['totalPages'] ?>"
         data-path="<?= e(SITE_URL . '/') ?>">
        <div class="wp-infinite-sentinel"></div>
        <div class="wp-infinite-status">
            <span class="wp-infinite-loading">
                <span class="wp-infinite-spin"></span><span data-i18n="home.loading">加载中…</span>
            </span>
            <span class="wp-infinite-done" data-i18n="home.done">— 已经到底啦 —</span>
        </div>
    </div>
    <?php endif; ?>
</section>

<?php require __DIR__ . '/includes/footer.php'; ?>
