<?php
/**
 * 公共页头
 * 使用前页面需先 require includes/functions.php 并设置：
 *   $page_title  页面标题（不含站点名，本页自动拼 " - 站点名"）
 *   $page_desc   页面描述（SEO meta description，不填则用全局 seo_description）
 *   $page_keywords 页面关键词（逗号分隔，不填则用全局 seo_keywords）
 *   $page_id     当前页标识 (home/category/hot/search/detail) 用于底部导航高亮
 *   $active_slug 当前分类 slug（分类页高亮 chips，可选）
 */
// 防御性：显式声明 HTML 文档类型，避免任何情况下被当作下载响应
header('Content-Type: text/html; charset=utf-8');

// --- SEO 全局兜底（来自后台 系统设置 → 站点信息/SEO）---
$globalSeoTitle = trim((string)setting('seo_title', ''));
$globalSeoDesc  = trim((string)setting('seo_description', ''));
$globalSeoKw    = trim((string)setting('seo_keywords', ''));
$siteName       = setting('site_name', SITE_NAME);
$siteSlogan     = setting('site_slogan', SITE_SLOGAN);

// 页面标题：未设置时 → 优先用全局 seo_title；再回退到站点名
if (!isset($page_title)) {
    $page_title = $globalSeoTitle !== '' ? $globalSeoTitle : $siteName;
}
// 页面描述：未设置时 → 优先用全局 seo_description；再回退 slogan
if (!isset($page_desc)) {
    $page_desc = $globalSeoDesc !== '' ? $globalSeoDesc : $siteSlogan;
}
// 页面关键词：合并当前页 + 全局（当前页在前，更具体）
if (!isset($page_keywords)) $page_keywords = '';
$kwParts = [];
foreach ([$page_keywords, $globalSeoKw] as $_k) {
    $_k = trim((string)$_k, " ,，\t\n\r");
    if ($_k !== '') $kwParts[] = $_k;
}
$keywordsOut = implode(',', array_unique($kwParts));

if (!isset($page_id))     $page_id    = 'home';
if (!isset($active_slug)) $active_slug = '';

$nav_categories = get_categories();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= e($page_title) ?><?= stripos($page_title, $siteName) === false ? ' - ' . e($siteName) : '' ?></title>
    <meta name="description" content="<?= e($page_desc) ?>">
    <?php if ($keywordsOut !== ''): ?><meta name="keywords" content="<?= e($keywordsOut) ?>"><?php endif; ?>
    <link rel="icon" type="image/svg+xml" href="<?= SITE_URL ?>/assets/img/wallpaper.svg">
    <link rel="apple-touch-icon" href="<?= SITE_URL ?>/assets/img/wallpaper.svg">
    <link rel="stylesheet" href="<?= SITE_URL ?>/assets/css/style.css<?= asset_version('assets/css/style.css') ?>">
</head>
<body data-page="<?= e($page_id) ?>">

<!-- ========== 顶部导航 ========== -->
<header class="wp-header">
    <div class="wp-header-inner">
        <a class="wp-logo" href="<?= SITE_URL ?>/">
            <img class="wp-logo-mark" src="<?= SITE_URL ?>/assets/img/wallpaper.svg" alt="<?= e($siteName) ?>">
            <span class="wp-logo-text"><?= e($siteName) ?></span>
        </a>

        <form class="wp-search" action="<?= SITE_URL ?>/search" method="get">
            <input type="text" name="q" data-i18n-ph="nav.search_ph" placeholder="搜索壁纸…" value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off">
            <button type="submit" aria-label="搜索">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
            </button>
        </form>

        <div class="wp-lang-dropdown">
            <button type="button" class="wp-lang-toggle" id="langToggle" aria-haspopup="listbox" aria-expanded="false">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M2 12h20"/><path d="M12 2a15.3 15.3 0 0 1 4 10 15.3 15.3 0 0 1-4 10 15.3 15.3 0 0 1-4-10 15.3 15.3 0 0 1 4-10z"/></svg>
                <span class="wp-lang-current">中</span>
                <svg class="wp-lang-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>
            </button>
            <ul class="wp-lang-menu" id="langMenu" role="listbox" aria-label="选择语言">
                <li><button type="button" role="option" data-lang="zh" aria-selected="true">中文</button></li>
                <li><button type="button" role="option" data-lang="en" aria-selected="false">English</button></li>
            </ul>
        </div>

        <button type="button" class="wp-cat-trigger" id="openCategoryDesktop" aria-label="分类" aria-haspopup="dialog">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
            <span data-i18n="nav.category">分类</span>
            <?php if ($active_slug !== '' && $active_slug !== 'home'): ?>
                <?php
                $cur = null;
                foreach ($nav_categories as $c) { if ($c['slug'] === $active_slug) { $cur = $c; break; } }
                if ($cur): ?>
                <span class="wp-cat-trigger-cur" data-cat-zh="<?= e($cur['name']) ?>" data-cat-en="<?= e($cur['slug']) ?>"><?= e($cur['name']) ?></span>
                <?php endif; ?>
            <?php endif; ?>
        </button>
    </div>
</header>

<main class="wp-container">
