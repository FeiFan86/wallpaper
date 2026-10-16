<?php
require __DIR__ . '/includes/functions.php';

$q    = trim($_GET['q'] ?? '');
$page = current_page();

$page_title = $q !== '' ? ('搜索: ' . $q) : '搜索';
$page_id    = 'search';

$result = ['items' => [], 'total' => 0, 'page' => 1, 'totalPages' => 1];
if ($q !== '') {
    $result = search_wallpapers($q, $page, PER_PAGE);
}

// 瀑布流广告注入（列表页位置 - 与分类页共用）
$result['items'] = ad_inject_into_list($result['items'], 'category_list')['items'];

// 搜索页：根据真实结果数生成描述；keywords 使用搜索词 + 壁纸通用词
if ($q !== '') {
    $page_desc     = sprintf('免费%s壁纸下载，高清%s图片大全。共找到 %d 张与「%s」相关的优质壁纸，支持4K超清、手机竖屏、电脑宽屏。',
                        $q, $q, (int)$result['total'], $q);
    $page_keywords = $q . ',' . $q . '壁纸,' . $q . '高清壁纸,' . $q . '4K壁纸,' . $q . '手机壁纸';
} else {
    $page_desc     = ''; // 未搜索时，让 header.php 用全局 seo_description 兜底
    $page_keywords = ''; // 未搜索时，用全局 seo_keywords 兜底
}

require __DIR__ . '/includes/header.php';
?>

<!-- 搜索头部 -->
<section class="wp-search-hero animate-fade-in">
    <form class="big-search" action="<?= SITE_URL ?>/search" method="get">
        <input type="text" name="q" data-i18n-ph="search.big_ph" placeholder="搜索壁纸标题或描述…" value="<?= e($q) ?>" autocomplete="off" autofocus>
        <button type="submit" aria-label="搜索">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
        </button>
    </form>
    <p class="result-tip">
        <?php if ($q !== ''): ?>
            <span data-i18n-count="search.found" data-i18n-n="<?= (int)$result['total'] ?>" data-i18n-q="<?= e($q) ?>">找到 <?= (int)$result['total'] ?> 张与「<?= e($q) ?>」相关的壁纸</span>
        <?php else: ?>
            <span data-i18n="search.tip">输入关键词，发现你喜欢的壁纸</span>
        <?php endif; ?>
    </p>
</section>

<!-- 结果 -->
<?php if ($q === ''): ?>
    <div class="wp-empty">
        <div class="empty-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg></div>
        <h3 data-i18n="search.start">开始搜索吧</h3>
        <p data-i18n="search.try">试试搜索"风景"、"动漫"、"4K"等关键词</p>
    </div>
<?php elseif (!$result['items']): ?>
    <div class="wp-empty">
        <div class="empty-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/><path d="M8 11h6"/></svg></div>
        <h3 data-i18n="search.no_result">未找到相关壁纸</h3>
        <p><span data-i18n="search.try_other">换个关键词试试，或浏览</span><a href="<?= SITE_URL ?>/" style="color:var(--text);font-weight:600;" data-i18n="search.home_rec">首页推荐</a></p>
    </div>
<?php else: ?>
    <?php render_masonry($result['items']); ?>
    <?= paginate($result['page'], $result['totalPages'], ['q' => $q]); ?>
<?php endif; ?>

<?php require __DIR__ . '/includes/footer.php'; ?>
