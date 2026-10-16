<?php
/**
 * 抓取入库公共流程
 *
 * 注册所有数据源导入器，并提供 admin_run_import() ——
 * 统一负责：下载远程图片、MD5 去重、分类解析、入库、写 import_logs、刷新分类计数。
 * 各导入器只负责"按参数拿到 URL 列表"。
 */
require_once __DIR__ . '/services/ImporterInterface.php';
require_once __DIR__ . '/services/Upx8Importer.php';
require_once __DIR__ . '/services/ImgapiImporter.php';
require_once __DIR__ . '/services/BingImporter.php';
require_once __DIR__ . '/services/XxapiImporter.php';
require_once __DIR__ . '/media.php'; // admin_handle_remote_image() / make_thumb_binary() 等

/**
 * 当 API 未返回标题时，按 分类 + 随机形容词 + 场景 + 分辨率 + 随机后缀 生成丰富长标题。
 * 形容词和后缀按分类匹配，每张随机取，避免重复；分辨率描述体现清晰度。
 */
function generate_wallpaper_title(string $categoryName, int $w, int $h): string
{
    // 分类 → [形容词池, 场景词, 后缀池]
    $dict = [
        '风景'     => [['壮丽', '宁静', '梦幻', '清新', '瑰丽', '苍茫', '辽阔', '静谧', '绚丽', '磅礴', '秀美', '空灵'], '风光壁纸', ['自然之美', '山水画卷', '治愈系', '桌面精选', '高清收藏', '视觉盛宴']],
        '动漫'     => [['梦幻', '治愈', '唯美', '精致', '炫酷', '热血', '温馨', '奇幻', '清新', '绚丽'], '动漫美图', ['二次元', '高质量', '手机壁纸', '插画精选', '治愈系', '收藏推荐']],
        '游戏'     => [['震撼', '史诗', '炫酷', '精美', '沉浸', '热血', '恢弘', '硬核'], '游戏原画', ['高画质', '场景概念图', '桌面壁纸', '游戏截图', '收藏级', '视觉震撼']],
        '动物'     => [['灵动', '可爱', '威武', '憨态', '优雅', '机敏', '萌趣', '野性'], '动物写真', ['高清特写', '自然生态', '治愈系', '手机壁纸', '壁纸精选', '萌宠']],
        '城市'     => [['繁华', '璀璨', '霓虹', '都市', '喧嚣', '摩登', '流光', '夜色'], '城市风光', ['夜景摄影', '都市天际线', '桌面壁纸', '建筑之美', '街景实拍', '光影艺术']],
        '抽象'     => [['艺术', '几何', '流动', '色彩', '梦幻', '律动', '迷幻', '极简'], '抽象艺术', ['创意设计', '视觉冲击', '桌面精选', '现代美学', '色彩搭配', '壁纸收藏']],
        '宇宙'     => [['浩瀚', '深邃', '璀璨', '神秘', '壮丽', '绚烂', '幽远', '震撼'], '星空宇宙', ['天文摄影', '银河星云', '深空探索', '桌面壁纸', '宇宙之美', '高清收藏']],
        '汽车'     => [['炫酷', '流线', '动感', '豪华', '速度', '硬朗', '复古', '精致'], '汽车壁纸', ['超清特写', '机械美学', '速度与激情', '桌面精选', '高清摄影', '车模鉴赏']],
        '美女'     => [['清新', '优雅', '时尚', '唯美', '靓丽', '温柔', '知性', '甜美'], '人像写真', ['高清写真', '手机壁纸', '气质佳人', '光影人像', '时尚大片', '壁纸精选']],
        '黑丝'     => [['魅惑', '性感', '优雅', '精致', '御姐', '柔美', '妩媚', '高级'], '黑丝写真', ['丝袜美腿', '气质女神', '时尚大片', '高清写真', '手机壁纸', '桌面精选']],
        '白丝'     => [['清纯', '甜美', '可爱', '萝莉', '纯欲', '软萌', '精致', '梦幻'], '白丝写真', ['丝袜美腿', '清新女神', '可爱风', '高清写真', '手机壁纸', '桌面精选']],
        'Cosplay'  => [['绝美', '神还原', '精致', '华丽', '炫酷', '仙气', '霸气', '可爱'], 'COS 写真', ['游戏COS', '动漫COS', '高质量还原', '角色扮演', '高清写真', '壁纸收藏']],
        '精选'     => [['精选', '高清', '典藏', '每日', '甄选', '独家', '限定', '精美'], '综合壁纸', ['每日精选', '高清收藏', '桌面精选', '手机壁纸', '热门推荐', '视觉盛宴']],
        '运动'     => [['激燃', '动感', '力量', '热血', '拼搏', '速度', '激情', '飞扬'], '运动瞬间', ['高清抓拍', '竞技之美', '力量与速度', '壁纸精选', '体育摄影', '动感瞬间']],
        '必应'     => [['精选', '典藏', '每日', '高清', '微软', '甄选', '限定', '独家'], '必应壁纸', ['每日一图', '高清收藏', '微软精选', '桌面壁纸', '全球美景', '摄影大赛']],
    ];

    $key = $categoryName;
    if (!isset($dict[$key])) $key = '风景';
    [$adjs, $scene, $suffixes] = $dict[$key];
    $adj    = $adjs[array_rand($adjs)];
    $suffix = $suffixes[array_rand($suffixes)];

    // 分辨率描述
    if ($h > $w && $h >= 1920) {
        $resDesc = '竖版超清';
    } elseif ($w >= 3840) {
        $resDesc = '4K超清';
    } elseif ($w >= 2560) {
        $resDesc = '2K高清';
    } elseif ($w >= 1920) {
        $resDesc = '全高清';
    } else {
        $resDesc = '高清';
    }

    // 比例描述
    if ($h > $w) {
        $ratio = '手机竖屏';
    } elseif ($w >= 2 * $h) {
        $ratio = '带鱼屏';
    } else {
        $ratio = '宽屏';
    }

    // 组合：形容词 + 分类场景 + 分辨率 + 比例 + 随机后缀
    return sprintf('%s%s · %s %s · %s', $adj, $scene, $resDesc, $ratio, $suffix);
}

/**
 * 当 API 已返回标题时，追加分辨率和比例描述让标题更丰富。
 * 如果原标题已包含分辨率信息则不重复追加。
 */
function enrich_title(string $title, int $w, int $h): string
{
    // 已含分辨率关键词则不追加
    if (preg_match('/\d{3,4}\s*[x×*]\s*\d{3,4}/i', $title)) return $title;

    // 分辨率描述
    if ($h > $w && $h >= 1920) {
        $resDesc = '竖版超清';
    } elseif ($w >= 3840) {
        $resDesc = '4K超清';
    } elseif ($w >= 2560) {
        $resDesc = '2K高清';
    } elseif ($w >= 1920) {
        $resDesc = '全高清';
    } else {
        $resDesc = '高清';
    }

    // 比例描述
    if ($h > $w) {
        $ratio = '手机竖屏';
    } elseif ($w >= 2 * $h) {
        $ratio = '带鱼屏';
    } else {
        $ratio = '宽屏';
    }

    return $title . ' · ' . $resDesc . ' ' . $ratio;
}

class ImporterRegistry
{
    /** @return array<string,WallpaperImporter> key => 实例 */
    public static function all(): array
    {
        return [
            'upx8'   => new Upx8Importer(),
            'imgapi' => new ImgapiImporter(),
            'bing'   => new BingImporter(),
            'xxapi'  => new XxapiImporter(),
        ];
    }

    public static function get(string $key): ?WallpaperImporter
    {
        return self::all()[$key] ?? null;
    }
}

/**
 * 解析目标分类：
 * - $targetCatId > 0：用户指定了具体分类，直接用
 * - 否则按 $hint（来源分类中文名）匹配现有分类，找不到则创建
 *
 * @param string|null $hint        来源建议分类名
 * @param int         $targetCatId 用户在表单选择的目标分类（0 = 自动）
 * @return int 分类 ID（0 表示无法解析）
 */
function admin_resolve_category(?string $hint, int $targetCatId): int
{
    if ($targetCatId > 0) return $targetCatId;
    $hint = trim((string)$hint);
    if ($hint === '') return 0;

    // 1) 名称精确匹配
    $stmt = db()->prepare('SELECT id FROM categories WHERE name = ? LIMIT 1');
    $stmt->execute([$hint]);
    $id = (int)($stmt->fetchColumn() ?: 0);
    if ($id > 0) return $id;

    // 2) 创建（slug 用稳定哈希，避免中文转拼音依赖）
    $slug = 'auto-' . substr(md5($hint), 0, 8);
    // slug 唯一性兜底
    $suf = 1; $slugTest = $slug;
    while (true) {
        $s = db()->prepare('SELECT id FROM categories WHERE slug = ? LIMIT 1');
        $s->execute([$slugTest]);
        if (!$s->fetch()) break;
        $slugTest = $slug . '-' . (++$suf);
    }
    $pdo = db();
    $pdo->prepare('INSERT INTO categories (name,slug,description,sort,status,created_at,updated_at) VALUES (?,?,?,0,1,NOW(),NOW())')
        ->execute([$hint, $slugTest, $hint . '壁纸精选']);
    return (int)$pdo->lastInsertId();
}

/**
 * 生成唯一 slug（从标题；中文会被剥离，兜底用 md5 前缀）
 */
function admin_make_wallpaper_slug(string $title, string $md5): string
{
    $base = preg_replace('/[^a-zA-Z0-9]+/', '-', $title);
    $base = strtolower(trim($base, '-'));
    if ($base === '') $base = 'wp-' . substr($md5, 0, 8);
    $slug = $base; $suf = 1;
    while (true) {
        $s = db()->prepare('SELECT id FROM wallpapers WHERE slug = ? LIMIT 1');
        $s->execute([$slug]);
        if (!$s->fetch()) break;
        $slug = $base . '-' . (++$suf);
    }
    return $slug;
}

/**
 * 执行抓取入库（公共流程）
 *
 * @param WallpaperImporter $imp
 * @param array             $params      表单参数（已校验）
 * @param int               $targetCatId 目标分类（0=自动按来源分类名匹配/创建）
 * @param string            $storage     存储类型 local|r2
 * @param int               $operatorId  操作员 ID
 * @return array{total:int,success:int,skip:int,fail:int,errors:array,batch_no:string}
 */
function admin_run_import(WallpaperImporter $imp, array $params, int $targetCatId, string $storage, int $operatorId): array
{
    $info      = $imp->info();
    $sourceKey  = $info['key'];
    $sourceName = $info['name'];
    $batchNo    = $sourceKey . '_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(2)), 0, 4);

    // 写入 import_logs（开始）—— 用同一个 PDO 实例确保 lastInsertId 正确
    $pdo = db();
    $pdo->prepare('INSERT INTO import_logs
        (source_id,source_name,batch_no,trigger_type,storage_type,total_items,success_count,skip_count,fail_count,operator_id,started_at)
        VALUES (0,?,?,?,?,0,0,0,0,?,NOW())')
        ->execute([$sourceName, $batchNo, 'manual', $storage, $operatorId]);
    $logId = (int)$pdo->lastInsertId();

    $total = 0; $success = 0; $skip = 0; $fail = 0;
    $errors = [];

    // 1) 拉取 URL 列表
    $fr = $imp->fetch($params);
    $errors = $fr['errors'];
    $items  = $fr['items'];
    $total  = count($items);

    if ($total === 0 && $errors) {
        // 拉取阶段就失败，直接收尾
        db()->prepare('UPDATE import_logs SET total_items=0,success_count=0,skip_count=0,fail_count=0,error_msg=?,finished_at=NOW() WHERE id=?')
            ->execute([implode("\n", array_slice($errors, 0, 10)), $logId]);
        return ['total' => 0, 'success' => 0, 'skip' => 0, 'fail' => 0, 'errors' => $errors, 'batch_no' => $batchNo];
    }

    // 2) 逐张下载入库
    foreach ($items as $idx => $item) {
        $url = trim((string)($item['url'] ?? ''));
        if ($url === '') { $fail++; $errors[] = '#' . ($idx + 1) . ' URL 为空'; continue; }

        $r = admin_handle_remote_image($url, $storage, 480);
        if (!$r['ok']) { $fail++; $errors[] = '#' . ($idx + 1) . ' ' . $r['msg']; continue; }
        $d = $r['data'];

        // 3) MD5 去重
        $chk = db()->prepare('SELECT id FROM wallpapers WHERE md5_hash = ? LIMIT 1');
        $chk->execute([$d['md5']]);
        if ($chk->fetch()) { $skip++; continue; }

        // 4) 分类解析
        $catId = admin_resolve_category($item['category_name'] ?? null, $targetCatId);
        if ($catId <= 0) { $fail++; $errors[] = '#' . ($idx + 1) . ' 无有效分类'; continue; }

        // 5) 标题 / slug / 标签
        $title = trim((string)($item['title'] ?? ''));
        $w = (int)$d['width'];
        $h = (int)$d['height'];
        if ($title === '') {
            $title = generate_wallpaper_title($item['category_name'] ?? '壁纸', $w, $h);
        } else {
            // API 有标题时，追加分辨率描述让标题更丰富
            $title = enrich_title($title, $w, $h);
        }
        $slug = admin_make_wallpaper_slug($title, $d['md5']);
        $tags = trim((string)($item['tags'] ?? ''));
        if ($tags === '') $tags = $item['category_name'] ?? '';

        // 6) 入库
        $resolution = $d['width'] . 'x' . $d['height'];
        try {
            db()->prepare('INSERT INTO wallpapers
                (category_id,title,slug,description,tags_cache,storage_type,file_path,thumb_path,file_format,width,height,resolution,file_size,md5_hash,source,source_id,import_batch,status,created_by,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),NOW())')
                ->execute([
                    $catId, $title, $slug, '', $tags,
                    $storage, $d['file_path'], $d['thumb_path'], $d['file_format'],
                    $d['width'], $d['height'], $resolution, $d['file_size'], $d['md5'],
                    $sourceKey, (string)($item['source_id'] ?? ''), $batchNo, 'published', $operatorId,
                ]);
            $success++;
        } catch (Throwable $e) {
            $fail++;
            $errors[] = '#' . ($idx + 1) . ' 入库失败：' . $e->getMessage();
        }
    }

    // 7) 刷新分类计数（单引号字面量，避免 ANSI_QUOTES 模式下被解释为标识符）
    db()->exec("UPDATE categories c SET wallpaper_count = (SELECT COUNT(*) FROM wallpapers w WHERE w.category_id = c.id AND w.status = 'published')");

    // 8) 更新 import_logs
    $errorMsg = $errors ? implode("\n", array_slice($errors, 0, 10)) : null;
    db()->prepare('UPDATE import_logs SET total_items=?,success_count=?,skip_count=?,fail_count=?,error_msg=?,finished_at=NOW() WHERE id=?')
        ->execute([$total, $success, $skip, $fail, $errorMsg, $logId]);

    // 9) 写操作日志（cron 上下文未加载 auth.php 时跳过，避免 undefined function）
    if (function_exists('admin_log')) {
        admin_log('api_source', 'crawl', 0, $sourceName . ' 抓取 ' . $total . ' 张', [], [
            'source' => $sourceKey, 'batch' => $batchNo, 'total' => $total, 'success' => $success, 'skip' => $skip, 'fail' => $fail,
        ]);
    }

    return ['total' => $total, 'success' => $success, 'skip' => $skip, 'fail' => $fail, 'errors' => $errors, 'batch_no' => $batchNo];
}
