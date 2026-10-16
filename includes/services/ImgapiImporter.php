<?php
/**
 * IMGAPI 数据源（imgapi.cn）
 *
 * 接口：https://imgapi.cn/api.php?fl={分类}&zd={终端}&gs=json
 * 特点：免费随机壁纸，每次只返回 1 张图（含 imgurl/width/height）。
 *       抓取 N 张时按数量循环 N 次请求，请求间加 150ms 延迟避免压垮服务器。
 * 分类：fengjing(风景) / dongman(动漫) / meizi(美女)，均为明确分类名，可按名称匹配/创建系统分类。
 * 终端：pc(横图) / mobile(竖图) / zsy(自适应)。
 *
 * 文档：https://imgapi.cn/wiki.html
 */
class ImgapiImporter implements WallpaperImporter
{
    /** imgapi 分类映射：fl => 中文名（用于匹配/创建系统分类） */
    public static function categories(): array
    {
        return [
            'fengjing' => '风景',
            'dongman'  => '动漫',
            'meizi'    => '美女',
        ];
    }

    /** 终端映射：zd => 中文说明 */
    public static function terminals(): array
    {
        return [
            'pc'     => '横图（PC）',
            'mobile' => '竖图（手机）',
            'zsy'    => '自适应',
        ];
    }

    public function info(): array
    {
        return [
            'key'  => 'imgapi',
            'name' => 'IMGAPI',
            'desc' => '免费随机壁纸 · 3 个分类 · 支持横图/竖图/自适应 · 每次返回 1 张，按数量循环抓取',
            'home' => 'https://imgapi.cn/',
            'params' => [
                [
                    'name'    => 'fl',
                    'label'   => '分类',
                    'type'    => 'select',
                    'multiple' => true,
                    'options' => self::categories(),
                    'default' => ['fengjing'],
                    'required' => true,
                ],
                [
                    'name'    => 'zd',
                    'label'   => '终端',
                    'type'    => 'select',
                    'options' => self::terminals(),
                    'default' => 'pc',
                    'required' => true,
                ],
                [
                    'name'  => 'count',
                    'label' => '数量（1-20）',
                    'type'  => 'number',
                    'default' => 5,
                    'min'   => 1,
                    'max'   => 20,
                    'desc'  => '多选分类时，每个分类各抓取该数量，总计 = 分类数 × 数量。',
                    'required' => true,
                ],
            ],
        ];
    }

    public function fetch(array $params): array
    {
        $cats = self::categories();
        $flVals = $params['fl'] ?? [];
        if (!is_array($flVals)) $flVals = [$flVals];
        $flVals = array_values(array_filter($flVals, fn($v) => isset($cats[$v])));
        if (empty($flVals)) {
            return ['items' => [], 'errors' => ['无效的分类']];
        }

        $terms = self::terminals();
        $zd    = (string)($params['zd'] ?? 'pc');
        if (!isset($terms[$zd])) $zd = 'pc';

        $count = max(1, min(20, (int)($params['count'] ?? 5)));

        $out = [];
        $errors = [];
        $totalReqs = $count * count($flVals);
        $done = 0;
        // 轮流从每个分类抓取，均匀分布
        for ($i = 0; $i < $count; $i++) {
            foreach ($flVals as $fl) {
                $fl = (string)$fl;
                $catName = $cats[$fl];
                $done++;
                $apiUrl = 'https://imgapi.cn/api.php?fl=' . urlencode($fl) . '&zd=' . urlencode($zd) . '&gs=json';
                $resp = $this->httpGet($apiUrl);
                if ($resp['code'] >= 400 || $resp['resp'] === false) {
                    $errors[] = '第 ' . $done . ' 次请求失败（' . $catName . '）：HTTP ' . $resp['code'] . ($resp['err'] ? ' (' . $resp['err'] . ')' : '');
                    continue;
                }
                $json = json_decode($resp['resp'], true);
                if (!is_array($json) || (string)($json['code'] ?? '') !== '200') {
                    $errors[] = '第 ' . $done . ' 次请求返回错误（' . $catName . '）：' . ($json['code'] ?? '响应非 JSON');
                    continue;
                }
                $url = trim((string)($json['imgurl'] ?? ''));
                if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
                    $errors[] = '第 ' . $done . ' 次返回 imgurl 为空或非法（' . $catName . '）';
                    continue;
                }
                $out[] = [
                    'url'           => $url,
                    'title'         => '',
                    'category_name' => $catName,
                    'source_id'     => substr(md5($url), 0, 12),
                    'tags'          => $catName,
                ];
                // 请求间加 150ms 延迟，避免请求过快被限流（非末次）
                if ($done < $totalReqs) {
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
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => false,
            CURLOPT_USERAGENT      => 'Wallpaper.Fan Importer/1.0',
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        return ['resp' => $resp, 'code' => $code, 'err' => $err];
    }
}
