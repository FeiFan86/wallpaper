<?php
/**
 * 必应每日壁纸数据源
 *
 * 接口：https://cn.bing.com/HPImageArchive.aspx?format=js&idx={0-7}&n={1-8}&mkt=zh-CN
 * 特点：微软 Bing 每日精选高清壁纸，可回溯 8 天，每天最多 8 张（共约 64 张）。
 * 响应：images[] 数组，每项含 url(相对路径，需拼接 https://cn.bing.com)、
 *       copyright(标题 © 作者)、hsh(哈希)、enddate(日期)。
 *
 * 说明：Bing 无分类概念，统一归入"必应"分类（按名称匹配/创建）。
 */
class BingImporter implements WallpaperImporter
{
    public function info(): array
    {
        return [
            'key'  => 'bing',
            'name' => '必应每日壁纸',
            'desc' => '微软 Bing 每日精选高清 · 可回溯 8 天 · 每天 8 张 · 高质量',
            'home' => 'https://cn.bing.com/',
            'params' => [
                [
                    'name'    => 'idx',
                    'label'   => '起始天（0=今天，1=昨天 … 7）',
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                    'max'     => 7,
                    'required' => true,
                ],
                [
                    'name'  => 'n',
                    'label' => '数量（1-8）',
                    'type'  => 'number',
                    'default' => 8,
                    'min'   => 1,
                    'max'   => 8,
                    'required' => true,
                ],
            ],
        ];
    }

    public function fetch(array $params): array
    {
        $idx = max(0, min(7, (int)($params['idx'] ?? 0)));
        $n   = max(1, min(8, (int)($params['n'] ?? 8)));
        $apiUrl = 'https://cn.bing.com/HPImageArchive.aspx?format=js&idx=' . $idx . '&n=' . $n . '&mkt=zh-CN';

        $resp = $this->httpGet($apiUrl);
        if ($resp['code'] >= 400 || $resp['resp'] === false) {
            return ['items' => [], 'errors' => ['API 请求失败：HTTP ' . $resp['code'] . ($resp['err'] ? ' (' . $resp['err'] . ')' : '')]];
        }
        $json   = json_decode($resp['resp'], true);
        $images = $json['images'] ?? [];
        if (!is_array($images)) {
            return ['items' => [], 'errors' => ['API 响应格式异常']];
        }

        $out = [];
        foreach ($images as $im) {
            $u = trim((string)($im['url'] ?? ''));
            if ($u === '') continue;
            // url 是相对路径，拼接完整地址
            if (strpos($u, 'http') !== 0) $u = 'https://cn.bing.com' . $u;
            // copyright 形如 "非斯皇宫装饰华丽的大门，摩洛哥 (© 作者)"，取 (© 之前作标题
            $cp    = (string)($im['copyright'] ?? '');
            $title = trim(preg_split('/\(\s*©/', $cp)[0]);
            if ($title === '') $title = '必应壁纸 ' . (string)($im['enddate'] ?? '');
            $out[] = [
                'url'           => $u,
                'title'         => $title,
                'category_name' => '必应',
                'source_id'     => (string)($im['hsh'] ?? ''),
                'tags'          => '必应,每日精选',
            ];
        }
        return ['items' => $out, 'errors' => []];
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
            CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Wallpaper.Fan/1.0',
        ]);
        $resp = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        return ['resp' => $resp, 'code' => $code, 'err' => $err];
    }
}
