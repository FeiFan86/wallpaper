<?php
/**
 * XXAPI 数据源（xxapi.cn）
 *
 * 7 个子接口均为：GET https://v2.xxapi.cn/api/{sub}?return=json
 * 返回格式统一：{code: 200|"200", msg: "数据请求成功", data: "图片 URL"}
 * 每次只返回 1 张随机图，抓取 N 张时按数量循环 N 次，请求间加 150ms 延迟避免限流。
 *
 * 子接口列表：
 *   - meinvpic      随机小姐姐        → 系统分类：美女
 *   - heisi         随机黑丝图片       → 系统分类：黑丝
 *   - baisi         随机白丝图片       → 系统分类：白丝
 *   - randomAcgPic  随机二次元图片     → 系统分类：动漫   （需传 type=pc|wap）
 *   - wallpaper     随机综合壁纸       → 系统分类：精选
 *   - wapmeinvpic   手机端小姐姐竖屏   → 系统分类：美女
 *   - yscos         原神 Cosplay       → 系统分类：Cosplay
 *
 * 文档：https://xxapi.cn/doc/meinvpic 等对应子页面
 */
class XxapiImporter implements WallpaperImporter
{
    /** 子接口定义：key => [中文名, 系统分类名] */
    public static function subs(): array
    {
        return [
            'meinvpic'      => ['随机小姐姐',        '美女'],
            'heisi'         => ['随机黑丝',          '黑丝'],
            'baisi'         => ['随机白丝',          '白丝'],
            'randomAcgPic'  => ['二次元动漫',        '动漫'],
            'wallpaper'     => ['综合随机壁纸',      '精选'],
            'wapmeinvpic'   => ['手机竖屏小姐姐',    '美女'],
            'yscos'         => ['原神 Cosplay',      'Cosplay'],
        ];
    }

    /** randomAcgPic 的终端类型 */
    public static function acgTypes(): array
    {
        return [
            'pc'  => '电脑端（横图）',
            'wap' => '手机端（竖屏）',
        ];
    }

    public function info(): array
    {
        $subs = self::subs();
        $subOptions = [];
        foreach ($subs as $k => [$label, $_cat]) $subOptions[$k] = $label;

        return [
            'key'  => 'xxapi',
            'name' => 'XXAPI',
            'desc' => 'XXAPI.CN 免费随机图 · 7 种子接口：美女/黑丝/白丝/二次元/综合壁纸/手机美女/原神COS · 每次返回 1 张，按数量循环抓取',
            'home' => 'https://xxapi.cn/',
            'params' => [
                [
                    'name'    => 'subs',
                    'label'   => '抓取类型（可多选）',
                    'type'    => 'checkbox',
                    'options' => $subOptions,
                    'default' => array_keys($subOptions),
                    'required' => true,
                    'desc'    => '勾选你想要的类型，一个任务就能全抓',
                ],
                [
                    'name'    => 'type',
                    'label'   => '终端（仅 二次元动漫 需要）',
                    'type'    => 'select',
                    'options' => self::acgTypes(),
                    'default' => 'pc',
                    'required' => false,
                    'desc'    => '仅「二次元动漫」时生效，其他子接口自动忽略',
                ],
                [
                    'name'  => 'count',
                    'label' => '每种类型抓几张（1-30）',
                    'type'  => 'number',
                    'default' => 5,
                    'min'   => 1,
                    'max'   => 30,
                    'required' => true,
                ],
            ],
        ];
    }

    public function fetch(array $params): array
    {
        $subs = self::subs();

        // 支持多选子类型：subs 是数组时遍历每个子类型；兼容旧的单选 sub
        $subKeys = [];
        if (isset($params['subs']) && is_array($params['subs'])) {
            foreach ($params['subs'] as $s) {
                if (isset($subs[$s])) $subKeys[] = $s;
            }
        } elseif (isset($params['sub']) && isset($subs[$params['sub']])) {
            $subKeys[] = (string)$params['sub'];
        }
        // 旧任务或默认：全选
        if (empty($subKeys)) $subKeys = ['meinvpic'];

        $count = max(1, min(30, (int)($params['count'] ?? 5)));
        $type  = (string)($params['type'] ?? 'pc');
        if (!isset(self::acgTypes()[$type])) $type = 'pc';

        $out = [];
        $errors = [];
        $globalIdx = 0;

        foreach ($subKeys as $sub) {
            [$subLabel, $catName] = $subs[$sub];

            for ($i = 0; $i < $count; $i++) {
                $globalIdx++;

                $qs = ['return' => 'json'];
                if ($sub === 'randomAcgPic') {
                    $qs['type'] = $type;
                    $subLabelAlt = ($type === 'wap') ? '手机动漫' : '电脑动漫';
                } else {
                    $subLabelAlt = $subLabel;
                }
                $apiUrl = 'https://v2.xxapi.cn/api/' . $sub . '?' . http_build_query($qs);

                $resp = $this->httpGet($apiUrl);
                if ($resp['code'] >= 400 || $resp['resp'] === false) {
                    $errors[] = $subLabel . ' 第 ' . ($i + 1) . ' 张请求失败：HTTP ' . $resp['code'] . ($resp['err'] ? ' (' . $resp['err'] . ')' : '');
                    continue;
                }
                $json = json_decode($resp['resp'], true);
                if (!is_array($json)) {
                    $errors[] = $subLabel . ' 第 ' . ($i + 1) . ' 张响应非 JSON';
                    continue;
                }
                $code = (string)($json['code'] ?? '');
                if ($code !== '200') {
                    $errors[] = $subLabel . ' 第 ' . ($i + 1) . ' 张业务失败 code=' . $code;
                    continue;
                }
                $url = trim((string)($json['data'] ?? ''));
                if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors[] = $subLabel . ' 第 ' . ($i + 1) . ' 张返回 data 为空';
                    continue;
                }

                $tagsParts = [$subLabelAlt, $catName];
                if ($sub === 'wapmeinvpic') $tagsParts[] = '手机竖屏';
                if ($sub === 'randomAcgPic' && $type === 'wap') $tagsParts[] = '手机竖屏';
                if ($sub === 'heisi' || $sub === 'baisi') $tagsParts[] = '丝袜美腿';
                if ($sub === 'yscos') $tagsParts[] = '游戏COS';
                $tagsStr = implode(',', array_unique(array_filter($tagsParts)));

                $out[] = [
                    'url'           => $url,
                    'title'         => '',
                    'category_name' => $catName,
                    'source_id'     => substr(md5($url), 0, 12),
                    'tags'          => $tagsStr,
                ];

                // 非末次请求加 150ms 延迟
                if ($globalIdx < count($subKeys) * $count) {
                    usleep(150000);
                }
            }
        }
        return ['items' => $out, 'errors' => $errors];
    }

    private function httpGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'Wallpaper.Fan Importer/1.0 (+https://wallpaper.fan)',
            CURLOPT_HTTPHEADER     => [
                'Accept: application/json, text/plain, */*',
                'Referer: https://xxapi.cn/',
            ],
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        return ['resp' => $resp, 'code' => $code, 'err' => $err];
    }
}
