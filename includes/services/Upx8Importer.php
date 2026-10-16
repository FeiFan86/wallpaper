<?php
/**
 * UPX8 数据源（wp.upx8.com）
 *
 * 接口：https://wp.upx8.com/api.php?format=json&category={key}&count={n}
 * 特点：随机壁纸，10 个分类，单次最多 10 张，约 60 次/分钟限流。
 * 响应：count=1 时 data 是对象，count>1 时是数组，需兼容。
 */
class Upx8Importer implements WallpaperImporter
{
    /** UPX8 分类映射：key => 中文名（中文名用于匹配/创建系统分类） */
    public static function categories(): array
    {
        return [
            'nature'   => '风景',
            'anime'    => '动漫',
            'game'     => '游戏',
            'animal'   => '动物',
            'city'     => '城市',
            'abstract' => '抽象',
            'space'    => '宇宙',
            'car'      => '汽车',
            'girl'     => '美女',
            'sport'    => '运动',
        ];
    }

    public function info(): array
    {
        return [
            'key'  => 'upx8',
            'name' => 'UPX8',
            'desc' => '免费开放 · 双数据源自动切换 · 10 个分类 · 60次/分钟限流 · 随机返回',
            'home' => 'https://wp.upx8.com/',
            'params' => [
                [
                    'name'    => 'category',
                    'label'   => '分类',
                    'type'    => 'select',
                    'multiple' => true,
                    'options' => self::categories(),
                    'default' => ['nature'],
                    'required' => true,
                ],
                [
                    'name'  => 'count',
                    'label' => '数量（1-10）',
                    'type'  => 'number',
                    'default' => 5,
                    'min'   => 1,
                    'max'   => 10,
                    'desc'  => '多选分类时，每个分类各抓取该数量，总计 = 分类数 × 数量。',
                    'required' => true,
                ],
            ],
        ];
    }

    public function fetch(array $params): array
    {
        $cats = self::categories();
        $catVals = $params['category'] ?? [];
        if (!is_array($catVals)) $catVals = [$catVals];
        $count = max(1, min(10, (int)($params['count'] ?? 5)));

        $out = [];
        $errors = [];
        foreach ($catVals as $cat) {
            $cat = (string)$cat;
            if (!isset($cats[$cat])) {
                $errors[] = '无效的分类：' . $cat;
                continue;
            }
            $catName = $cats[$cat];
            $apiUrl  = 'https://wp.upx8.com/api.php?format=json&category=' . urlencode($cat) . '&count=' . $count;

            $resp = $this->httpGet($apiUrl);
            if ($resp['code'] >= 400 || $resp['resp'] === false) {
                $errors[] = 'API 请求失败（' . $catName . '）：HTTP ' . $resp['code'] . ($resp['err'] ? ' (' . $resp['err'] . ')' : '');
                continue;
            }
            $json = json_decode($resp['resp'], true);
            if (!isset($json['code']) || $json['code'] !== 200) {
                $errors[] = 'API 返回错误（' . $catName . '）：' . ($json['message'] ?? '未知错误');
                continue;
            }

            $items = $json['data'] ?? [];
            if (isset($items['url'])) $items = [$items];

            foreach ($items as $it) {
                $url = trim((string)($it['url'] ?? ''));
                if ($url === '') continue;
                $out[] = [
                    'url'           => $url,
                    'title'         => trim((string)($it['title'] ?? '')),
                    'category_name' => $catName,
                    'source_id'     => $cat,
                    'tags'          => $catName,
                ];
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
