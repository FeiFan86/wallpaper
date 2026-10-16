/* ============================================================
 * Wallpaper.Fan — 前端交互
 * ============================================================ */
(function () {
    'use strict';

    /* ---------- 1. 图片懒加载 (IntersectionObserver) ---------- */
    function lazyLoad() {
        var imgs = document.querySelectorAll('img.lazy[data-src]');
        if (!imgs.length) return;

        if (!('IntersectionObserver' in window)) {
            // 降级：直接全量加载
            imgs.forEach(function (img) { setSrc(img); });
            return;
        }
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting) {
                    setSrc(entry.target);
                    io.unobserve(entry.target);
                }
            });
        }, { rootMargin: '200px 0px', threshold: 0.01 });

        imgs.forEach(function (img) { io.observe(img); });
    }

    function setSrc(img) {
        var src = img.getAttribute('data-src');
        if (!src) return;
        // 已经设置过 src 则跳过（避免重复加载）
        if (img.src && img.getAttribute('data-src-loaded') === '1') return;
        img.setAttribute('data-src-loaded', '1');
        img.addEventListener('load', function () {
            img.classList.add('loaded');
            // 用 closest 查找所属媒体容器里的骨架屏（卡片媒体 / 详情预览）
            var media = img.closest('.wp-card-media, .wp-preview, .wp-rel-media');
            if (media) {
                var sk = media.querySelector('.skeleton');
                if (sk) sk.style.display = 'none';
            }
        }, { once: true });
        img.addEventListener('error', function () {
            img.classList.add('loaded');
            img.src = img.baseURI.replace(/\/[^\/]*$/, '/') + 'assets/img/placeholder.svg';
        }, { once: true });
        img.src = src;
    }

    /* ---------- 2. chips 横向滚动（鼠标滚轮转横向） ---------- */
    function initChipsScroll() {
        var scroll = document.querySelector('.wp-chips-scroll');
        if (!scroll) return;
        scroll.addEventListener('wheel', function (e) {
            if (Math.abs(e.deltaY) > Math.abs(e.deltaX)) {
                scroll.scrollLeft += e.deltaY;
                e.preventDefault();
            }
        }, { passive: false });
    }

    /* ---------- 3. 底部弹出面板（分类 / 搜索 / 关于） ---------- */
    function initSheets() {
        var mask = document.getElementById('sheetMask');
        if (!mask) return;

        function closeSheets() {
            mask.classList.remove('show');
            document.querySelectorAll('.wp-sheet.show').forEach(function (s) {
                s.classList.remove('show');
            });
        }
        function openSheet(id, focusSelector) {
            var sheet = document.getElementById(id);
            if (!sheet) return;
            // 先关掉其它面板
            document.querySelectorAll('.wp-sheet.show').forEach(function (s) {
                if (s !== sheet) s.classList.remove('show');
            });
            mask.classList.add('show');
            sheet.classList.add('show');
            if (focusSelector) {
                var el = sheet.querySelector(focusSelector);
                if (el) setTimeout(function () { el.focus(); }, 60);
            }
        }

        // 分类按钮（移动底部 + 桌面顶部）
        var openCat = document.getElementById('openCategory');
        if (openCat) openCat.addEventListener('click', function (e) {
            e.preventDefault();
            openSheet('categorySheet');
        });
        var openCatDesktop = document.getElementById('openCategoryDesktop');
        if (openCatDesktop) openCatDesktop.addEventListener('click', function (e) {
            e.preventDefault();
            openSheet('categorySheet');
        });
        // 关于按钮
        var openAbout = document.getElementById('openAbout');
        if (openAbout) openAbout.addEventListener('click', function (e) {
            e.preventDefault();
            openSheet('aboutSheet');
        });
        // 快速搜索按钮
        var openSearch = document.getElementById('openSearch');
        if (openSearch) openSearch.addEventListener('click', function (e) {
            e.preventDefault();
            openSheet('searchSheet', '#quickSearchInput');
        });
        // 点遮罩关闭
        mask.addEventListener('click', closeSheets);
        // Esc 关闭
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') closeSheets();
        });
    }

    /* ---------- 3-1. 快速搜索历史记录 ---------- */
    function initQuickSearch() {
        var LS_KEY = 'wp_search_history';
        var MAX = 10;
        var wrap = document.getElementById('searchHistoryWrap');
        if (!wrap) return;
        var tagsEl = document.getElementById('searchHistoryTags');
        var clearBtn = document.getElementById('clearSearchHistory');
        var form = document.getElementById('quickSearchForm');
        var input = document.getElementById('quickSearchInput');

        // 从 i18n 字典取文本（兜底中文）
        function t(key, fallback) {
            if (window.wp_i18n) {
                var lang = window.wp_i18n.getLang();
                var dict = window.wp_i18n.DICT[lang] || {};
                if (dict[key] !== undefined) return dict[key];
            }
            return fallback;
        }

        function read() {
            try {
                var v = JSON.parse(localStorage.getItem(LS_KEY) || '[]');
                return Array.isArray(v) ? v : [];
            } catch (_) { return []; }
        }
        function write(list) {
            try { localStorage.setItem(LS_KEY, JSON.stringify(list.slice(0, MAX))); } catch (_) {}
        }
        function render() {
            var list = read();
            if (!list.length) {
                tagsEl.innerHTML = '<span class="search-empty-tip">' + t('search.empty', '暂无搜索历史') + '</span>';
                if (clearBtn) clearBtn.style.display = 'none';
                return;
            }
            if (clearBtn) clearBtn.style.display = '';
            tagsEl.innerHTML = list.map(function (kw) {
                var safe = String(kw).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;');
                return '<a class="tag-pill history-tag" href="'
                    + (form ? form.getAttribute('action') + '?q=' + encodeURIComponent(kw) : 'javascript:;')
                    + '" data-kw="' + safe + '">' + safe + '</a>';
            }).join('');
        }
        function push(kw) {
            kw = (kw || '').trim();
            if (!kw) return;
            var list = read().filter(function (x) { return x !== kw; });
            list.unshift(kw);
            write(list);
            render();
        }

        render();

        // 提交表单时写入历史
        if (form) {
            form.addEventListener('submit', function () {
                if (input) push(input.value);
            });
        }
        // 清空历史
        if (clearBtn) {
            clearBtn.addEventListener('click', function () {
                if (!read().length) return;
                if (window.confirm(t('search.confirm_clear', '确定清空全部搜索历史吗？'))) {
                    try { localStorage.removeItem(LS_KEY); } catch (_) {}
                    render();
                }
            });
        }
        // 点击历史标签：写入历史（已存在会置顶），由原生 href 跳转
        if (tagsEl) {
            tagsEl.addEventListener('click', function (e) {
                var a = e.target.closest('a.history-tag');
                if (!a) return;
                var kw = a.getAttribute('data-kw');
                push(kw);
            });
        }
        // 点击热门标签：写入历史
        var hotWrap = document.querySelector('.hot-tags');
        if (hotWrap) {
            hotWrap.addEventListener('click', function (e) {
                var a = e.target.closest('a.tag-pill');
                if (!a) return;
                var tag = a.getAttribute('data-tag');
                if (tag) push(tag);
            });
        }
    }

    /* ---------- 4. 底部导航激活态 ---------- */
    function initBottomNav() {
        var page = document.body.getAttribute('data-page') || '';
        var links = document.querySelectorAll('.wp-bottom-nav a[data-nav]');
        links.forEach(function (a) {
            var nav = a.getAttribute('data-nav');
            if (nav === page) a.classList.add('active');
        });
    }

    /* ---------- 5. 详情页页内放大查看 ---------- */
    function initZoomViewer() {
        var overlay = document.getElementById('zoomOverlay');
        var previewImg = document.getElementById('previewImg');
        var openBtn = document.getElementById('openZoom');
        if (!overlay || !previewImg) return;

        var zoomImg = document.getElementById('zoomImg');
        var stage = document.getElementById('zoomStage');
        var levelEl = document.getElementById('zoomLevel');
        var btnIn = document.getElementById('zoomIn');
        var btnOut = document.getElementById('zoomOut');
        var btnReset = document.getElementById('zoomReset');
        var btnClose = document.getElementById('zoomClose');

        var scale = 1, minScale = 1, maxScale = 5;
        var x = 0, y = 0;             // 平移偏移（px）
        var dragging = false, sx = 0, sy = 0, ox = 0, oy = 0;

        function src() { return previewImg.getAttribute('data-src') || previewImg.src; }

        function clamp(v, lo, hi) { return Math.max(lo, Math.min(hi, v)); }

        function render(animate) {
            if (!animate) zoomImg.classList.add('no-transition');
            else zoomImg.classList.remove('no-transition');
            zoomImg.style.transform = 'translate(' + x + 'px,' + y + 'px) scale(' + scale + ')';
            levelEl.textContent = Math.round(scale * 100) + '%';
            stage.style.cursor = scale > 1 ? 'grab' : 'zoom-in';
        }

        function reset() {
            scale = 1; x = 0; y = 0;
            render(true);
        }

        function setScale(ns, animate) {
            scale = clamp(ns, minScale, maxScale);
            // 缩到 1 时归位
            if (scale <= 1) { x = 0; y = 0; }
            render(animate);
        }

        function open() {
            zoomImg.src = src();
            reset();
            overlay.classList.add('show');
            document.body.style.overflow = 'hidden';
        }
        function close() {
            overlay.classList.remove('show');
            document.body.style.overflow = '';
        }

        // 触发入口：预览图点击 + 放大按钮
        previewImg.style.cursor = 'zoom-in';
        previewImg.addEventListener('click', open);
        if (openBtn) openBtn.addEventListener('click', open);
        if (btnClose) btnClose.addEventListener('click', close);

        // 点击图片在 1x ↔ 2x 间切换；点击空白（stage 背景或 overlay）关闭
        zoomImg.addEventListener('click', function (e) {
            e.stopPropagation();
            setScale(scale > 1 ? 1 : 2, true);
        });
        stage.addEventListener('click', function (e) {
            if (e.target === stage) close();
        });
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) close();
        });

        // 按钮缩放
        if (btnIn)  btnIn.addEventListener('click', function () { setScale(scale + 0.25, true); });
        if (btnOut) btnOut.addEventListener('click', function () { setScale(scale - 0.25, true); });
        if (btnReset) btnReset.addEventListener('click', reset);

        // 滚轮缩放（以鼠标位置为锚点）
        stage.addEventListener('wheel', function (e) {
            e.preventDefault();
            var delta = e.deltaY > 0 ? -0.15 : 0.15;
            var ns = clamp(scale + scale * delta, minScale, maxScale);
            if (ns === scale) return;
            // 简化：以图片中心缩放，配合拖动查看细节
            setScale(ns, false);
        }, { passive: false });

        // 拖动平移（仅放大时）
        stage.addEventListener('pointerdown', function (e) {
            if (scale <= 1) return;
            if (e.target === zoomImg) return; // 让图片 click 优先
            dragging = true;
            sx = e.clientX; sy = e.clientY; ox = x; oy = y;
            stage.classList.add('dragging');
            stage.setPointerCapture(e.pointerId);
        });
        stage.addEventListener('pointermove', function (e) {
            if (!dragging) return;
            x = ox + (e.clientX - sx);
            y = oy + (e.clientY - sy);
            render(false);
        });
        function endDrag(e) {
            if (!dragging) return;
            dragging = false;
            stage.classList.remove('dragging');
            try { stage.releasePointerCapture(e.pointerId); } catch (_) {}
        }
        stage.addEventListener('pointerup', endDrag);
        stage.addEventListener('pointercancel', endDrag);

        // Esc 关闭
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && overlay.classList.contains('show')) close();
        });
    }

    /* ---------- 6. 搜索表单空值校验 ---------- */
    function initSearchForms() {
        document.querySelectorAll('form.wp-search, form.big-search').forEach(function (form) {
            form.addEventListener('submit', function (e) {
                var input = form.querySelector('input[name="q"]');
                if (input && input.value.trim() === '') {
                    e.preventDefault();
                    input.focus();
                }
            });
        });
    }

    /* ---------- 7. 下载按钮波纹反馈（不阻止默认跳转） ---------- */
    function initDownloadRipple() {
        // 从 i18n 字典取文本（兜底中文）
        function t(key, fallback) {
            if (window.wp_i18n) {
                var lang = window.wp_i18n.getLang();
                var dict = window.wp_i18n.DICT[lang] || {};
                if (dict[key] !== undefined) return dict[key];
            }
            return fallback;
        }
        document.querySelectorAll('a.btn-primary[href*="/download"]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var orig = btn.innerHTML;
                btn.innerHTML = '<span>' + t('search.downloading', '下载中…') + '</span>';
                // 跳转由浏览器原生处理，这里仅做视觉反馈，1.5s 后恢复（跳转后页面卸载，恢复无副作用）
                setTimeout(function () {
                    btn.innerHTML = orig;
                }, 1500);
            });
        });
    }

    /* ---------- 8. 首页无限滚动加载 ---------- */
    function initInfiniteScroll() {
        var inf = document.querySelector('.wp-infinite');
        if (!inf) return;

        var page = parseInt(inf.getAttribute('data-page'), 10) || 1;
        var totalPages = parseInt(inf.getAttribute('data-total-pages'), 10) || 1;
        var path = inf.getAttribute('data-path') || '/';
        var sentinel = inf.querySelector('.wp-infinite-sentinel');
        var loadingEl = inf.querySelector('.wp-infinite-loading');
        var doneEl = inf.querySelector('.wp-infinite-done');
        var masonry = document.querySelector('.wp-masonry');

        function showLoading(on) {
            if (loadingEl) loadingEl.style.display = on ? 'inline-flex' : 'none';
        }
        function showDone(on) {
            if (doneEl) doneEl.style.display = on ? 'block' : 'none';
        }

        // 初始隐藏状态指示
        showLoading(false);
        showDone(false);

        if (page >= totalPages || !masonry) {
            showDone(true);
            return;
        }

        var isLoading = false;

        function sentinelVisible() {
            if (!sentinel) return false;
            var rect = sentinel.getBoundingClientRect();
            // 400px 预加载距离
            return rect.top <= (window.innerHeight + 400);
        }

        function loadNext() {
            if (isLoading) return;
            if (page >= totalPages) {
                showLoading(false);
                showDone(true);
                return;
            }
            isLoading = true;
            showLoading(true);
            showDone(false);

            var nextPage = page + 1;
            var sep = path.indexOf('?') >= 0 ? '&' : '?';
            var url = path + sep + 'page=' + nextPage;

            fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(function (r) { return r.text(); })
                .then(function (html) {
                    var doc = new DOMParser().parseFromString(html, 'text/html');
                    var newCards = doc.querySelectorAll('.wp-masonry > *');
                    if (newCards.length) {
                        newCards.forEach(function (card) {
                            masonry.appendChild(card);
                        });
                        // 重新对新图片启用懒加载
                        lazyLoad();
                    }
                    page = nextPage;
                    isLoading = false;
                    showLoading(false);
                    if (page >= totalPages) {
                        showDone(true);
                    } else if (sentinelVisible()) {
                        // 哨兵仍在可视区（一页没填满屏幕），立即加载下一页
                        loadNext();
                    }
                })
                .catch(function () {
                    isLoading = false;
                    showLoading(false);
                });
        }

        if (sentinel && 'IntersectionObserver' in window) {
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (entry.isIntersecting) loadNext();
                });
            }, { rootMargin: '400px 0px' });
            io.observe(sentinel);
        } else {
            // 降级：滚动事件
            window.addEventListener('scroll', function () {
                if (window.innerHeight + window.scrollY >= document.body.offsetHeight - 400) {
                    loadNext();
                }
            }, { passive: true });
        }
    }

    /* ---------- init ---------- */
    function init() {
        lazyLoad();
        initChipsScroll();
        initSheets();
        initQuickSearch();
        initBottomNav();
        initZoomViewer();
        initSearchForms();
        initDownloadRipple();
        initInfiniteScroll();
        // 兜底：2 秒后强制加载尚未触发的懒加载图片，防止 IntersectionObserver 漏触发
        setTimeout(function () {
            document.querySelectorAll('img.lazy[data-src]').forEach(function (img) {
                if (!img.getAttribute('data-src-loaded')) setSrc(img);
            });
        }, 2000);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
