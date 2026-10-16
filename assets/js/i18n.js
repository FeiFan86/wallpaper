/* ============================================================
 * Wallpaper.Fan — 前端中英文切换 (i18n)
 * 用法：给元素加 data-i18n="key" 标记文本，data-i18n-ph="key" 标记 placeholder
 * ============================================================ */
(function () {
    'use strict';

    var LS_KEY = 'wp_lang';
    var DEFAULT_LANG = 'zh';

    // 字典
    var DICT = {
        zh: {
            // 顶部导航
            'nav.search_ph': '搜索壁纸…',
            'nav.category': '分类',
            // 底部导航
            'nav.home': '首页',
            'nav.search': '搜索',
            'nav.about': '关于',
            // 首页
            'home.latest': '最新壁纸',
            'home.loading': '加载中…',
            'home.done': '— 已经到底啦 —',
            // 详情页
            'detail.resolution': '分辨率',
            'detail.size': '尺寸',
            'detail.format': '格式',
            'detail.category': '分类',
            'detail.source': '来源',
            'detail.uploaded': '上传时间',
            'detail.views': '浏览',
            'detail.downloads': '下载',
            'detail.quality': '画质',
            'detail.download_btn': '立即下载',
            'detail.dl_confirm_title': '确认下载',
            'detail.dl_confirm_desc': '点击下方按钮开始下载',
            'detail.dl_cancel': '取消',
            'detail.dl_confirm_btn': '确认下载',
            'detail.related': '相关壁纸',
            'detail.zoom_hint': '点击图片放大查看',
            'detail.breadcrumb_home': '首页',
            'detail.zoom_tip': '滚轮缩放 · 拖动平移 · 点击图片切换 · Esc 关闭',
            'detail.zoom_aria': '放大查看',
            'detail.close_aria': '关闭',
            'detail.zoom_out': '缩小',
            'detail.zoom_in': '放大',
            'detail.zoom_reset': '重置',
            // 分类弹窗
            'cat.title': '选择分类',
            'cat.all': '全部',
            'cat.wallpapers': '{n} 张壁纸',
            'cat.total': '共 {n} 张',
            'cat.default_desc': '精选高清壁纸，免费下载',
            // 排序
            'sort.new': '最新',
            'sort.hot': '最热',
            'sort.download': '下载最多',
            // 搜索弹窗
            'search.title': '快速搜索',
            'search.placeholder': '搜索壁纸标题、标签、风格…',
            'search.big_ph': '搜索壁纸标题或描述…',
            'search.history': '搜索历史',
            'search.clear': '清空',
            'search.empty': '暂无搜索历史',
            'search.hot': '热门搜索',
            'search.tip': '输入关键词，发现你喜欢的壁纸',
            'search.found': '找到 {n} 张与「{q}」相关的壁纸',
            'search.start': '开始搜索吧',
            'search.try': '试试搜索"风景"、"动漫"、"4K"等关键词',
            'search.no_result': '未找到相关壁纸',
            'search.try_other': '换个关键词试试，或浏览',
            'search.home_rec': '首页推荐',
            'search.downloading': '下载中…',
            'search.confirm_clear': '确定清空全部搜索历史吗？',
            // 分页
            'pager.prev': '上一页',
            'pager.next': '下一页',
            // 空状态
            'empty.title': '还没有壁纸',
            'empty.desc': '内容陆续添加中，敬请期待。',
            // 404
            'not_found.back_home': '返回首页',
            // 徽章
            'badge.hot': '热门',
            'badge.featured': '精选',
            // 关于弹窗
            'about.about_site': '关于本站',
            'about.stats': '数据统计',
            'about.wp_total': '壁纸总数',
            'about.cat_total': '分类数量',
            'about.weekly': '近7日更新',
            'about.about_h': '关于'
        },
        en: {
            'nav.search_ph': 'Search wallpapers…',
            'nav.category': 'Categories',
            'nav.home': 'Home',
            'nav.search': 'Search',
            'nav.about': 'About',
            'home.latest': 'Latest Wallpapers',
            'home.loading': 'Loading…',
            'home.done': '— End of content —',
            'detail.resolution': 'Resolution',
            'detail.size': 'Size',
            'detail.format': 'Format',
            'detail.category': 'Category',
            'detail.source': 'Source',
            'detail.uploaded': 'Uploaded',
            'detail.views': 'Views',
            'detail.downloads': 'Downloads',
            'detail.quality': 'Quality',
            'detail.download_btn': 'Download Now',
            'detail.dl_confirm_title': 'Confirm Download',
            'detail.dl_confirm_desc': 'Click the button below to start download',
            'detail.dl_cancel': 'Cancel',
            'detail.dl_confirm_btn': 'Confirm Download',
            'detail.related': 'Related Wallpapers',
            'detail.zoom_hint': 'Click image to zoom',
            'detail.breadcrumb_home': 'Home',
            'detail.zoom_tip': 'Scroll to zoom · Drag to pan · Click to toggle · Esc to close',
            'detail.zoom_aria': 'Zoom View',
            'detail.close_aria': 'Close',
            'detail.zoom_out': 'Zoom Out',
            'detail.zoom_in': 'Zoom In',
            'detail.zoom_reset': 'Reset',
            'cat.title': 'Select Category',
            'cat.all': 'All',
            'cat.wallpapers': '{n} wallpapers',
            'cat.total': '{n} total',
            'cat.default_desc': 'Curated HD wallpapers, free download',
            'sort.new': 'Latest',
            'sort.hot': 'Hot',
            'sort.download': 'Most Downloaded',
            'search.title': 'Quick Search',
            'search.placeholder': 'Search titles, tags, styles…',
            'search.big_ph': 'Search wallpaper titles or descriptions…',
            'search.history': 'Search History',
            'search.clear': 'Clear',
            'search.empty': 'No search history',
            'search.hot': 'Popular Searches',
            'search.tip': 'Enter keywords to discover wallpapers you like',
            'search.found': 'Found {n} wallpapers matching "{q}"',
            'search.start': 'Start Searching',
            'search.try': 'Try searching "landscape", "anime", "4K", etc.',
            'search.no_result': 'No wallpapers found',
            'search.try_other': 'Try a different keyword, or browse',
            'search.home_rec': 'Home Recommendations',
            'search.downloading': 'Downloading…',
            'search.confirm_clear': 'Clear all search history?',
            // 分页
            'pager.prev': 'Previous',
            'pager.next': 'Next',
            // 空状态
            'empty.title': 'No Wallpapers Yet',
            'empty.desc': 'Content is being added, stay tuned.',
            // 404
            'not_found.back_home': 'Back to Home',
            // 徽章
            'badge.hot': 'Hot',
            'badge.featured': 'Featured',
            // 关于弹窗
            'about.about_site': 'About This Site',
            'about.stats': 'Statistics',
            'about.wp_total': 'Total Wallpapers',
            'about.cat_total': 'Categories',
            'about.weekly': 'Updates (7d)',
            'about.about_h': 'About'
        }
    };

    function getLang() {
        try {
            var v = localStorage.getItem(LS_KEY);
            if (v === 'en' || v === 'zh') return v;
        } catch (_) {}
        return DEFAULT_LANG;
    }

    function setLang(lang) {
        try { localStorage.setItem(LS_KEY, lang); } catch (_) {}
    }

    // 应用翻译到页面
    function applyLang(lang) {
        var dict = DICT[lang] || DICT[DEFAULT_LANG];

        // 文本内容
        document.querySelectorAll('[data-i18n]').forEach(function (el) {
            var key = el.getAttribute('data-i18n');
            if (dict[key] !== undefined) el.textContent = dict[key];
        });
        // placeholder
        document.querySelectorAll('[data-i18n-ph]').forEach(function (el) {
            var key = el.getAttribute('data-i18n-ph');
            if (dict[key] !== undefined) el.setAttribute('placeholder', dict[key]);
        });
        // aria-label
        document.querySelectorAll('[data-i18n-aria]').forEach(function (el) {
            var key = el.getAttribute('data-i18n-aria');
            if (dict[key] !== undefined) el.setAttribute('aria-label', dict[key]);
        });
        // 带 {n} 的计数文本（特殊处理，支持可选 {q} 占位符）
        document.querySelectorAll('[data-i18n-count]').forEach(function (el) {
            var key = el.getAttribute('data-i18n-count');
            var n = el.getAttribute('data-i18n-n') || '';
            var q = el.getAttribute('data-i18n-q') || '';
            var tpl = dict[key] || '';
            el.textContent = tpl.replace('{n}', n).replace('{q}', q);
        });

        // 分类名：中文时显示 data-cat-zh，英文时显示 data-cat-en（slug）
        document.querySelectorAll('[data-cat-zh][data-cat-en]').forEach(function (el) {
            var zh = el.getAttribute('data-cat-zh') || '';
            var en = el.getAttribute('data-cat-en') || '';
            el.textContent = lang === 'en' ? en : zh;
        });

        // 更新 <html lang>
        document.documentElement.lang = lang === 'en' ? 'en' : 'zh-CN';

        // 更新切换按钮当前语言显示
        var curLabel = lang === 'zh' ? '中' : 'EN';
        document.querySelectorAll('.wp-lang-current').forEach(function (el) {
            el.textContent = curLabel;
        });
        // 更新菜单选中状态
        document.querySelectorAll('.wp-lang-menu button[data-lang]').forEach(function (btn) {
            btn.setAttribute('aria-selected', btn.getAttribute('data-lang') === lang ? 'true' : 'false');
        });
    }

    // 切换语言
    function selectLang(lang) {
        if (lang !== 'zh' && lang !== 'en') return;
        setLang(lang);
        applyLang(lang);
        closeDropdown();
    }

    // 下拉菜单控制
    function openDropdown() {
        document.querySelectorAll('.wp-lang-dropdown').forEach(function (dd) {
            dd.classList.add('open');
            var btn = dd.querySelector('.wp-lang-toggle');
            if (btn) btn.setAttribute('aria-expanded', 'true');
        });
    }
    function closeDropdown() {
        document.querySelectorAll('.wp-lang-dropdown').forEach(function (dd) {
            dd.classList.remove('open');
            var btn = dd.querySelector('.wp-lang-toggle');
            if (btn) btn.setAttribute('aria-expanded', 'false');
        });
    }
    function toggleDropdown() {
        var dd = document.querySelector('.wp-lang-dropdown');
        if (!dd) return;
        if (dd.classList.contains('open')) closeDropdown();
        else openDropdown();
    }

    // 初始化
    function init() {
        var lang = getLang();
        applyLang(lang);

        // 切换按钮点击 → 展开/收起下拉
        document.querySelectorAll('.wp-lang-toggle').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                toggleDropdown();
            });
        });
        // 菜单项点击 → 选择语言
        document.querySelectorAll('.wp-lang-menu button[data-lang]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                selectLang(btn.getAttribute('data-lang'));
            });
        });
        // 点外部关闭
        document.addEventListener('click', function (e) {
            if (!e.target.closest('.wp-lang-dropdown')) closeDropdown();
        });
        // Esc 关闭
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeDropdown();
        });
    }

    // DOMContentLoaded
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    // 暴露给无限滚动等动态内容用
    window.wp_i18n = { getLang: getLang, applyLang: applyLang, DICT: DICT };
})();
