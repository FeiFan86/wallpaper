</main><!-- /.wp-container -->

<!-- ========== 页脚 ========== -->
<footer class="wp-footer">
    <div class="wp-container">
        <div class="ft-name"><img class="ft-logo-mark" src="<?= SITE_URL ?>/assets/img/wallpaper.svg" alt=""><?= e(setting('site_name', SITE_NAME)) ?></div>
        <p><?= e(setting('site_slogan', SITE_SLOGAN)) ?></p>
        <?php $customCode = setting('icp',''); if ($customCode !== ''): ?>
            <?= $customCode ?>

        <?php endif; ?>
    </div>
</footer>

<!-- ========== 移动底部导航 ========== -->
<nav class="wp-bottom-nav">
    <div class="wp-bottom-nav-inner">
        <a href="<?= SITE_URL ?>/" data-nav="home">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9.5 12 3l9 6.5"/><path d="M5 10v10h14V10"/></svg>
            <span data-i18n="nav.home">首页</span>
        </a>
        <a href="#" id="openCategory" data-nav="category">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
            <span data-i18n="nav.category">分类</span>
        </a>
        <a href="#" id="openSearch" data-nav="search">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
            <span data-i18n="nav.search">搜索</span>
        </a>
        <a href="#" id="openAbout" data-nav="about">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8h.01"/><path d="M11 12h1v5h1"/></svg>
            <span data-i18n="nav.about">关于</span>
        </a>
    </div>
</nav>

<!-- 底部弹出遮罩（共用） -->
<div class="wp-sheet-mask" id="sheetMask"></div>

<!-- ========== 分类选择面板 ========== -->
<div class="wp-sheet wp-cat-sheet" id="categorySheet" role="dialog" aria-modal="true" aria-label="选择分类">
    <div class="sheet-handle" aria-hidden="true"></div>
    <h3 class="sheet-title" data-i18n="cat.title">选择分类</h3>
    <div class="cat-list">
        <?php
        // 为每个分类取代表图：优先图标，无图标用封面，无封面用分类下第 1 张壁纸
        $sheet_categories = [];
        foreach (get_categories() as $c) {
            $thumb = category_icon_url($c);
            if ($thumb === '') {
                $thumb = !empty($c['cover_path']) ? category_cover_url($c) : '';
            }
            if ($thumb === '') {
                $tmp = get_wallpapers(1, 1, ['category_id' => $c['id'], 'order' => 'new']);
                if (!empty($tmp['items'])) {
                    $thumb = wallpaper_image_url($tmp['items'][0]);
                }
            }
            $c['_thumb'] = $thumb;
            $sheet_categories[] = $c;
        }
        $allCount = 0;
        try {
            $allCount = (int)db()->query("SELECT COUNT(*) FROM wallpapers WHERE status='published'")->fetchColumn();
        } catch (Throwable $e) { $allCount = 0; }
        ?>
        <a class="cat-row cat-row-all <?= $active_slug==='' ?'active':'' ?>" href="<?= SITE_URL ?>/">
            <span class="cat-row-img cat-row-logo"><img src="<?= SITE_URL ?>/assets/img/wallpaper.svg" alt="MF"></span>
            <span class="cat-row-info">
                <span class="cat-row-name" data-i18n="cat.all">全部</span>
                <span class="cat-row-count" data-i18n-count="cat.wallpapers" data-i18n-n="<?= (int)$allCount ?>"><?= (int)$allCount ?> 张壁纸</span>
            </span>
        </a>
        <?php foreach ($sheet_categories as $c): ?>
        <a class="cat-row <?= $active_slug===$c['slug'] ?'active':'' ?>" href="<?= SITE_URL ?>/category/<?= e($c['slug']) ?>">
            <?php if ($c['_thumb'] !== ''): ?>
                <span class="cat-row-img has-img" style="background-image:url('<?= e($c['_thumb']) ?>')"></span>
            <?php else: ?>
                <span class="cat-row-img">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="3"/><circle cx="9" cy="9" r="2"/><path d="m21 15-5-5L5 21"/></svg>
                </span>
            <?php endif; ?>
            <span class="cat-row-info">
                <span class="cat-row-name" data-cat-zh="<?= e($c['name']) ?>" data-cat-en="<?= e($c['slug']) ?>"><?= e($c['name']) ?></span>
                <span class="cat-row-count" data-i18n-count="cat.wallpapers" data-i18n-n="<?= (int)$c['wallpaper_count'] ?>"><?= (int)$c['wallpaper_count'] ?> 张壁纸</span>
            </span>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<!-- ========== 快速搜索面板 ========== -->
<div class="wp-sheet wp-search-modal" id="searchSheet" role="dialog" aria-modal="true" aria-label="快速搜索">
    <div class="sheet-handle" aria-hidden="true"></div>
    <h3 class="sheet-title" data-i18n="search.title">快速搜索</h3>
    <form class="wp-search quick-search" action="<?= SITE_URL ?>/search" method="get" id="quickSearchForm">
        <input type="text" name="q" id="quickSearchInput" data-i18n-ph="search.placeholder" placeholder="搜索壁纸标题、标签、风格…" autocomplete="off">
        <button type="submit" aria-label="搜索">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m21 21-4.3-4.3"/></svg>
        </button>
    </form>

    <!-- 搜索历史 -->
    <div class="search-block" id="searchHistoryWrap">
        <div class="search-block-head">
            <span class="search-block-title" data-i18n="search.history">搜索历史</span>
            <button type="button" class="search-clear" id="clearSearchHistory" aria-label="清除历史">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h18"/><path d="M8 6V4h8v2"/><path d="m7 6 1 14h8l1-14"/></svg>
                <span data-i18n="search.clear">清空</span>
            </button>
        </div>
        <div class="search-tags" id="searchHistoryTags">
            <span class="search-empty-tip" data-i18n="search.empty">暂无搜索历史</span>
        </div>
    </div>

    <!-- 热门搜索 -->
    <div class="search-block">
        <div class="search-block-head">
            <span class="search-block-title">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="width:14px;height:14px;color:#FF9A2E;"><path d="M12 2s4 4 4 8a4 4 0 1 1-8 0c0-1 .5-2 1-3 0 2 1 3 2 3V8c0-2-1-4 1-6z"/></svg>
                <span data-i18n="search.hot">热门搜索</span>
            </span>
        </div>
        <div class="search-tags hot-tags">
            <?php
                $hotTags = ['4K超清','风景','动漫','极简','宇宙星空','城市夜景','美女','抽象艺术','汽车','游戏','动物萌宠','赛博朋克','古风','日系','治愈','手绘插画','大海山川','紫色系','iPhone壁纸','带鱼屏'];
                foreach ($hotTags as $t):
            ?>
            <a class="tag-pill" href="<?= SITE_URL ?>/search?q=<?= urlencode($t) ?>" data-tag="<?= e($t) ?>"><?= e($t) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<!-- ========== 关于面板 ========== -->
<div class="wp-sheet wp-about-sheet" id="aboutSheet" role="dialog" aria-modal="true" aria-label="关于">
    <div class="sheet-handle" aria-hidden="true"></div>
    <div class="about-hero">
        <img class="about-logo" src="<?= SITE_URL ?>/assets/img/wallpaper.svg" alt="MF">
        <div class="about-info">
            <div class="about-site"><?= e(setting('site_name', SITE_NAME)) ?></div>
            <div class="about-slogan"><?= e(setting('site_slogan', SITE_SLOGAN)) ?></div>
        </div>
    </div>

    <div class="about-section">
        <h4 data-i18n="about.about_site">关于本站</h4>
        <p><?= e(setting('site_slogan', SITE_SLOGAN)) ?></p>
    </div>

    <div class="about-section">
        <h4 data-i18n="about.stats">数据统计</h4>
        <div class="about-stats">
            <?php
                try {
                    $stats_wp_total = (int)db()->query("SELECT COUNT(*) AS c FROM wallpapers")->fetch()['c'];
                } catch (Throwable $e) { $stats_wp_total = 0; }
                $stats_cat_total = count(get_categories());
                try {
                    $stats_daily = (int)db()->query("SELECT COUNT(*) AS c FROM wallpapers WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)")->fetch()['c'];
                } catch (Throwable $e) { $stats_daily = 0; }
            ?>
            <div class="stat-item">
                <span class="stat-num"><?= (int)$stats_wp_total ?></span>
                <span class="stat-label" data-i18n="about.wp_total">壁纸总数</span>
            </div>
            <div class="stat-item">
                <span class="stat-num"><?= (int)$stats_cat_total ?></span>
                <span class="stat-label" data-i18n="about.cat_total">分类数量</span>
            </div>
            <div class="stat-item">
                <span class="stat-num"><?= (int)$stats_daily ?></span>
                <span class="stat-label" data-i18n="about.weekly">近7日更新</span>
            </div>
        </div>
    </div>

    <p class="about-copy">&copy; <?= date('Y') ?> <?= e(setting('site_name', SITE_NAME)) ?></p>
</div>

<script src="<?= SITE_URL ?>/assets/js/i18n.js<?= asset_version('assets/js/i18n.js') ?>"></script>
<script src="<?= SITE_URL ?>/assets/js/main.js<?= asset_version('assets/js/main.js') ?>"></script>
<script>
/* 访问触发定时任务检查（每 5 分钟最多 1 次，零配置无需宝塔 Cron） */
(function(){
    try {
        var key='wp_cron_heartbeat';
        var now=Date.now();
        var last=parseInt(localStorage.getItem(key)||'0',10);
        if(now-last<300000) return;
        localStorage.setItem(key,String(now));
        var img=new Image();
        img.src='<?= SITE_URL ?>/cron_tick.php?_t='+now;
    } catch(e){}
})();

/* 广告曝光/点击追踪：扫描带 data-ad-id 的元素，进入视口上报曝光，点击上报点击 */
(function(){
    if (!('IntersectionObserver' in window)) return;
    var tracked = new Set();
    var io = new IntersectionObserver(function(entries){
        entries.forEach(function(en){
            if (!en.isIntersecting) return;
            var el = en.target;
            var adId = el.getAttribute('data-ad-id');
            if (!adId || tracked.has(adId)) return;
            tracked.add(adId);
            // 用 1x1 图片上报，兼容性最好
            var img = new Image();
            img.src = '<?= SITE_URL ?>/ad_track.php?action=impression&id=' + adId + '&_t=' + Date.now();
        });
    }, { rootMargin: '50px', threshold: 0.1 });
    // 扫描所有广告卡片
    document.querySelectorAll('[data-ad-id]').forEach(function(el){ io.observe(el); });
    // 点击追踪：事件委托
    document.addEventListener('click', function(e){
        var link = e.target.closest('[data-ad-track="click"]');
        if (!link) {
            // HTML 广告也可能有内部点击：找最近的广告卡片
            var card = e.target.closest('[data-ad-id]');
            if (!card) return;
            var adId = card.getAttribute('data-ad-id');
            if (adId) {
                var img = new Image();
                img.src = '<?= SITE_URL ?>/ad_track.php?action=click&id=' + adId + '&_t=' + Date.now();
            }
            return;
        }
        var card = link.closest('[data-ad-id]');
        if (!card) return;
        var adId = card.getAttribute('data-ad-id');
        if (adId) {
            var img = new Image();
            img.src = '<?= SITE_URL ?>/ad_track.php?action=click&id=' + adId + '&_t=' + Date.now();
        }
    }, true);
})();
</script>
</body>
</html>
