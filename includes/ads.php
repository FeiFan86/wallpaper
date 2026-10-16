<?php
/**
 * 广告系统
 *
 * 位置标识：
 *   home_list           首页瀑布流（按 list_position 在第 N 张后插入）
 *   category_list       分类/列表页瀑布流（同上）
 *   detail_sidebar      详情页侧边栏
 *   detail_related_top  详情页相关壁纸上方
 *   detail_download     详情页下载确认弹窗内
 *
 * 广告类型：
 *   image  图片+链接（image_url + link_url）
 *   html   自定义 HTML/JS 代码
 *   text   文字链（text_content + link_url）
 *
 * 统计：impressions（曝光）/ clicks（点击），通过 ad_track.php 异步上报。
 */

/** 自动建表（后台 ads.php 首次访问时触发） */
function ads_ensure_table(): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    $sql = "CREATE TABLE IF NOT EXISTS ads (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(100) NOT NULL,
        position VARCHAR(40) NOT NULL,
        ad_type ENUM('image','html','text') NOT NULL DEFAULT 'image',
        image_url VARCHAR(500) NOT NULL DEFAULT '',
        link_url VARCHAR(500) NOT NULL DEFAULT '',
        link_target ENUM('_blank','_self') NOT NULL DEFAULT '_blank',
        html_content TEXT,
        text_content VARCHAR(255) NOT NULL DEFAULT '',
        list_position INT UNSIGNED NOT NULL DEFAULT 0,
        enabled TINYINT(1) NOT NULL DEFAULT 1,
        impressions INT UNSIGNED NOT NULL DEFAULT 0,
        clicks INT UNSIGNED NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_position_enabled (position, enabled)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    db()->exec($sql);
}

/** 所有广告位置及中文名 */
function ad_positions(): array
{
    return [
        'home_list'          => ['name' => '首页瀑布流',          'type' => 'list',  'desc' => '在首页壁纸瀑布流中按"第 N 张"位置插入广告卡片'],
        'category_list'      => ['name' => '列表页瀑布流',        'type' => 'list',  'desc' => '在分类/搜索等列表页瀑布流中按"第 N 张"位置插入广告卡片'],
        'detail_sidebar'     => ['name' => '详情页侧边栏',        'type' => 'block', 'desc' => '壁纸详情页右侧栏（信息栏下方）'],
        'detail_related_top' => ['name' => '详情页相关壁纸上方',  'type' => 'block', 'desc' => '详情页"相关壁纸"区块的上方横幅'],
        'detail_download'    => ['name' => '详情页下载弹窗',      'type' => 'block', 'desc' => '详情页"下载确认"弹窗内嵌广告位'],
    ];
}

/** 广告类型列表 */
function ad_types(): array
{
    return [
        'image' => '图片 + 链接',
        'html'  => '自定义 HTML/JS 代码',
        'text'  => '文字链',
    ];
}

/**
 * 取指定位置启用的广告（按位置固定策略：返回首条启用的广告）
 * @return array|null
 */
function ad_get(string $position): ?array
{
    static $cache = [];
    if (array_key_exists($position, $cache)) return $cache[$position];
    $stmt = db()->prepare(
        'SELECT * FROM ads WHERE position=? AND enabled=1 ORDER BY id ASC LIMIT 1'
    );
    $stmt->execute([$position]);
    $row = $stmt->fetch() ?: null;
    $cache[$position] = $row;
    return $row;
}

/**
 * 取指定位置所有启用的广告（用于瀑布流多广告场景）
 * 按 list_position ASC 排序，保证插入顺序正确
 * @return array
 */
function ad_get_all(string $position): array
{
    static $cacheAll = [];
    if (array_key_exists($position, $cacheAll)) return $cacheAll[$position];
    $stmt = db()->prepare(
        'SELECT * FROM ads WHERE position=? AND enabled=1 ORDER BY list_position ASC, id ASC'
    );
    $stmt->execute([$position]);
    $rows = $stmt->fetchAll();
    $cacheAll[$position] = $rows;
    return $rows;
}

/**
 * 渲染单个广告卡片（前端展示用）
 * 返回 HTML 字符串；无广告返回空串。
 * @param array $ad 广告行
 * @param array $opts ['extra_class' => '', 'lazy' => true]
 */
function ad_render_card(array $ad, array $opts = []): string
{
    $extraClass = $opts['extra_class'] ?? '';
    $lazy = $opts['lazy'] ?? true;
    $id = (int)$ad['id'];
    $type = $ad['ad_type'];
    $target = $ad['link_target'] === '_self' ? '' : ' target="_blank" rel="nofollow sponsored noopener"';
    $dataAttrs = ' data-ad-id="' . $id . '" data-ad-type="' . e($type) . '"';

    $inner = '';
    if ($type === 'image') {
        $raw = (string)$ad['image_url'];
        if (preg_match('#^https?://#i', $raw)) {
            if (stripos($raw, SITE_URL) === 0) {
                // 本站完整 URL → 提取相对路径
                $rel = ltrim(substr($raw, strlen(SITE_URL)), '/');
                if (preg_match('#^assets/#i', $rel)) {
                    // assets/ 下的静态资源（如 assets/img/ad.webp）→ 直接访问，不走代理
                    $imgSrc = SITE_URL . '/' . $rel;
                } else {
                    // uploads/ 下的文件 → 走 file.php 代理
                    $rel = preg_replace('#^uploads/#i', '', $rel);
                    $imgSrc = asset_url($rel, 'local');
                }
            } else {
                // 外部 http/https URL（含 WebP 等任意格式），浏览器直接加载
                $imgSrc = $raw;
            }
        } elseif ($raw !== '') {
            // 本地相对路径：ads/xxx.webp / uploads/xxx.webp / assets/img/ad.webp
            $rel = ltrim($raw, '/');
            if (preg_match('#^assets/#i', $rel)) {
                // assets/ 静态资源 → 直接访问
                $imgSrc = SITE_URL . '/' . $rel;
            } else {
                // uploads/ 下的文件 → 走 file.php 代理
                $rel = preg_replace('#^uploads/#i', '', $rel);
                $imgSrc = asset_url($rel, 'local');
            }
        } else {
            $imgSrc = SITE_URL . '/assets/img/placeholder.svg';
        }
        $imgSrc = e($imgSrc);
        $loading = $lazy ? ' loading="lazy"' : '';
        $placeholder = e(SITE_URL . '/assets/img/placeholder.svg');
        // 兜底：onerror 里给 loaded + error 双类 + 强制内联 opacity:1，确保无论什么情况都不透明
        $img = '<img class="wp-ad-img" src="' . $imgSrc . '" alt="' . e($ad['title']) . '"' . $loading . ' onload="this.classList.add(\'loaded\')" onerror="this.onerror=null;this.classList.add(\'loaded\',\'error\');this.style.cssText=this.style.cssText+\';opacity:1 !important;\';this.src=\'' . $placeholder . '\';">';
        if ($ad['link_url'] !== '') {
            $inner = '<a class="wp-ad-link" href="' . e($ad['link_url']) . '"' . $target . ' data-ad-track="click">' . $img . '</a>';
        } else {
            $inner = $img;
        }
    } elseif ($type === 'html') {
        // 自定义 HTML/JS：直接输出（注意：管理员需自行确保代码安全）
        $inner = '<div class="wp-ad-html">' . $ad['html_content'] . '</div>';
    } else { // text
        $text = e($ad['text_content']);
        if ($ad['link_url'] !== '') {
            $inner = '<a class="wp-ad-text" href="' . e($ad['link_url']) . '"' . $target . ' data-ad-track="click">' . $text . '</a>';
        } else {
            $inner = '<span class="wp-ad-text">' . $text . '</span>';
        }
    }

    return '<div class="wp-ad-card ' . e($extraClass) . '"' . $dataAttrs . '>'
        . '<span class="wp-ad-label">广告</span>'
        . $inner
        . '</div>';
}

/**
 * 渲染指定位置的广告（block 类型位置，非瀑布流）
 * 返回 HTML 字符串；无广告返回空串。
 */
function ad_render(string $position, array $opts = []): string
{
    $ad = ad_get($position);
    if (!$ad) return '';
    // 立即记录曝光（异步通过 ad_track.php 上报，避免阻塞渲染）
    $html = ad_render_card($ad, $opts);
    // 在卡片上挂载曝光上报脚本（通过 data-ad-id 已自动收集）
    return $html;
}

/**
 * 列表型位置：返回应插入到第 N 张后的广告数组（多个广告按 list_position 升序）
 * 仅 list_position ≥ 1 的广告会被返回，且不超过列表长度。
 * @return array  广告行数组
 */
function ad_get_for_list_all(string $position, int $itemCount = 0): array
{
    $ads = ad_get_all($position);
    $out = [];
    $used = []; // 防同一 list_position 重复
    foreach ($ads as $ad) {
        $pos = (int)$ad['list_position'];
        if ($pos < 1) continue;
        if ($itemCount > 0 && $pos > $itemCount) continue;
        if (isset($used[$pos])) continue;
        $used[$pos] = true;
        $out[] = $ad;
    }
    // 按 list_position 升序（SQL 已排，这里再保险一次）
    usort($out, fn($a, $b) => (int)$a['list_position'] <=> (int)$b['list_position']);
    return $out;
}

/**
 * 给列表（壁纸数组）按 list_position 插入广告卡片（支持多个广告）
 * @param array $items 壁纸列表
 * @param string $position 位置标识
 * @return array ['items' => 新列表（含广告占位项）, 'ads' => 插入的广告数组]
 *                广告占位项的格式：['_ad' => true, 'ad' => 广告行]
 */
function ad_inject_into_list(array $items, string $position): array
{
    $ads = ad_get_for_list_all($position, count($items));
    if (empty($ads)) return ['items' => $items, 'ads' => []];
    // 从后往前插入，避免前面插入导致 index 偏移
    $reversed = array_reverse($ads);
    foreach ($reversed as $ad) {
        $pos = (int)$ad['list_position'];
        if ($pos < 1) $pos = 1;
        $insertAt = min($pos, count($items));
        array_splice($items, $insertAt, 0, [['_ad' => true, 'ad' => $ad]]);
    }
    return ['items' => $items, 'ads' => $ads];
}

/** @deprecated 保留兼容：返回首个 list_position ≥ 1 的广告 */
function ad_get_for_list(string $position): ?array
{
    $ads = ad_get_for_list_all($position);
    return $ads[0] ?? null;
}

/** 记录曝光 +1 */
function ad_increment_impression(int $adId): void
{
    if ($adId <= 0) return;
    db()->prepare('UPDATE ads SET impressions = impressions + 1 WHERE id = ?')->execute([$adId]);
}

/** 记录点击 +1 */
function ad_increment_click(int $adId): void
{
    if ($adId <= 0) return;
    db()->prepare('UPDATE ads SET clicks = clicks + 1 WHERE id = ?')->execute([$adId]);
}
