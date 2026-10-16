<?php
/**
 * API 自动抓取 - 公共库（被 cron_tick.php 访问触发 和 admin/api-schedules.php「立即执行」共同调用）
 */
require_once __DIR__ . '/import_runner.php';

/**
 * 周期预设列表：key => [label, 描述, next_at 闭包(DateTime $from, int $extra): DateTimeInterface]
 * 注意：所有闭包都"从当前整分钟起"往后推，避免同一分钟被重复触发。
 */
function cron_intervals(): array
{
    static $list;
    if ($list !== null) return $list;

    // 通用：下一个满足「整点时间」形如 base+offsetHours + k*stepHours（k≥0整数） 且严格大于当前时间的时刻
    //   例：step=6,offset=3 → 03/09/15/21 点
    //   例：step=12,offset=3 → 03/15 点
    //   例：step=1,offset=0 → 每个整点
    //   例：step=72,offset=0 → 每 3 天一次，当天 0 点开始累加
    $hourCeil = function (DateTimeImmutable $from, int $stepHours, int $offsetHours = 0): DateTimeImmutable {
        $stepHours = max(1, $stepHours);
        $offsetHours = max(0, $offsetHours);
        // 从当日 00:00 + offset 起开始找第一个候选点
        $candidate = (clone $from)->setTime(0, 0, 0)->modify('+' . $offsetHours . ' hours');
        // 极端情况：offset 跨天（不应该出现，但兜底）→ 如果 $candidate 的 day 已经不对，回退
        if ($candidate->format('Y-m-d') !== $from->format('Y-m-d')) {
            $candidate = (clone $from)->setTime(0, 0, 0);
        }
        // 一直加 step，直到严格大于 $from
        while ($candidate <= $from) {
            $candidate = $candidate->modify('+' . $stepHours . ' hours');
        }
        return $candidate;
    };

    $dailyAt = function (DateTimeImmutable $from, int $hour24): DateTimeImmutable {
        $t = $from->setTime($hour24, 0, 0);
        if ($t <= $from) $t = $t->modify('+1 day');
        return $t;
    };

    $list = [
        'hourly'     => [
            'label'   => '每小时 (整点)',
            'hint'    => '00:00, 01:00, 02:00 … 每天 24 次',
            'next_at' => fn(DateTimeImmutable $f, int $e) => $hourCeil($f, 1, 0),
        ],
        'every6h'    => [
            'label'   => '每 6 小时',
            'hint'    => '03:00, 09:00, 15:00, 21:00（每天 4 次，错开 0 点高峰期）',
            'next_at' => fn(DateTimeImmutable $f, int $e) => $hourCeil($f, 6, 3),
        ],
        'every12h'   => [
            'label'   => '每 12 小时',
            'hint'    => '03:00, 15:00（每天 2 次，早间+午间）',
            'next_at' => fn(DateTimeImmutable $f, int $e) => $hourCeil($f, 12, 3),
        ],
        'daily3am'   => [
            'label'   => '每天凌晨 3 点',
            'hint'    => '服务器低峰期运行，适合大批量',
            'next_at' => fn(DateTimeImmutable $f, int $e) => $dailyAt($f, 3),
        ],
        'daily12pm'  => [
            'label'   => '每天中午 12 点',
            'hint'    => '午间高峰前更新一次',
            'next_at' => fn(DateTimeImmutable $f, int $e) => $dailyAt($f, 12),
        ],
        'weeklyMon3' => [
            'label'   => '每周一凌晨 3 点',
            'hint'    => '每周一次，适合低频大批量',
            'next_at' => function (DateTimeImmutable $f, int $e): DateTimeImmutable {
                // 先算"本周周一 03:00"，不行就下周一
                $base = (clone $f)->setTime(3, 0, 0);
                $dow = (int)$base->format('N'); // 1=Mon,7=Sun
                $thisMon = $base->modify('- ' . ($dow - 1) . ' days');
                if ($thisMon <= $f) $thisMon = $thisMon->modify('+7 days');
                return $thisMon;
            },
        ],
        'custom'     => [
            'label'   => '自定义（每隔 N 小时）',
            'hint'    => '配合下方「自定义小时数 1-72」使用，按整点对齐',
            'next_at' => function (DateTimeImmutable $f, int $e) use ($hourCeil): DateTimeImmutable {
                $e = max(1, min(72, $e));
                return $hourCeil($f, $e, 0);
            },
        ],
    ];
    return $list;
}

/** 获取某个周期的 label（未知 key 时兜底） */
function cron_interval_label(string $key, int $extra = 0): string
{
    $all = cron_intervals();
    if (!isset($all[$key])) return '未知周期(' . $key . ')';
    $label = $all[$key]['label'];
    if ($key === 'custom') {
        $label .= ' · ' . max(1, min(72, $extra)) . ' 小时';
    }
    return $label;
}

/** 计算下次执行时间 */
function cron_calc_next(string $key, int $extra = 0, ?DateTimeInterface $from = null): DateTimeInterface
{
    $all = cron_intervals();
    if (!isset($all[$key])) $key = 'every6h';
    if ($from === null) $from = new DateTimeImmutable('now');
    if (!$from instanceof DateTimeImmutable) $from = DateTimeImmutable::createFromInterface($from);
    return $all[$key]['next_at']($from, max(1, min(72, $extra)));
}

/** 格式化一条任务 params_json 为人类可读（列表展示用） */
function cron_format_params(string $sourceKey, string $json): string
{
    $data = json_decode($json, true);
    if (!is_array($data) || !$data) return '—';
    try {
        $imp = ImporterRegistry::get($sourceKey);
        $defs = $imp ? $imp->info()['params'] : [];
        $nameMap = [];
        foreach ($defs as $p) $nameMap[$p['name']] = $p;
        $parts = [];
        foreach ($data as $k => $v) {
            $label = $nameMap[$k]['label'] ?? $k;
            if (isset($nameMap[$k]) && ($nameMap[$k]['type'] === 'checkbox' || ($nameMap[$k]['type'] === 'select' && !empty($nameMap[$k]['multiple'])))) {
                // 多选：把每个 key 翻译成中文
                if (!is_array($v)) $v = [$v];
                $labels = [];
                foreach ($v as $vv) $labels[] = $nameMap[$k]['options'][$vv] ?? $vv;
                $v = implode('、', $labels);
            } elseif (isset($nameMap[$k]) && $nameMap[$k]['type'] === 'select') {
                $v = $nameMap[$k]['options'][$v] ?? $v;
            } elseif (is_array($v)) {
                $v = json_encode($v, JSON_UNESCAPED_UNICODE);
            }
            $parts[] = $label . ':' . (string)$v;
        }
        return implode(' / ', $parts);
    } catch (Throwable) {
        return htmlspecialchars(trim((string)$json), ENT_QUOTES);
    }
}

/* --------------------------------------------------------------------
 * 核心：执行单条定时任务
 *   $operatorId = 0 表示来自系统 Cron（import_logs.operator_id=0）
 *   $manual     = true 表示后台点击「立即执行」，此时不更新 last_* 状态（避免打乱原周期）
 * ------------------------------------------------------------------ */
function cron_run_single(int $scheduleId, int $operatorId = 0, bool $manual = false): array
{
    $s = db()->prepare('SELECT * FROM api_schedules WHERE id = ? LIMIT 1');
    $s->execute([$scheduleId]);
    $row = $s->fetch();
    if (!$row) return ['ok' => false, 'error' => '任务不存在'];

    $imp = ImporterRegistry::get((string)$row['source_key']);
    if (!$imp) return ['ok' => false, 'error' => '导入器未注册：' . $row['source_key']];

    $params = json_decode((string)$row['params_json'], true);
    if (!is_array($params)) $params = [];

    // ---- 抢占锁（防重入）：把 next_run_at 往未来推 5 分钟，让并发 cron 扫不到 ----
    if (!$manual) {
        $lockUntil = (new DateTimeImmutable('now'))->modify('+5 minutes')->format('Y-m-d H:i:s');
        $upd = db()->prepare('UPDATE api_schedules SET next_run_at = ?, last_status = CASE WHEN last_status="idle" THEN "idle" ELSE last_status END WHERE id = ?');
        $upd->execute([$lockUntil, $scheduleId]);
    }

    $runStart = new DateTimeImmutable('now');

    // 主流程：执行抓取入库（后处理异常不影响主结果）
    try {
        $result = admin_run_import(
            $imp,
            $params,
            (int)$row['target_cat_id'],
            (string)$row['storage_type'],
            $operatorId > 0 ? $operatorId : 0
        );
    } catch (Throwable $e) {
        $result = ['total' => 0, 'success' => 0, 'skip' => 0, 'fail' => 1, 'errors' => [$e->getMessage()], 'batch_no' => ''];
    }

    // 后处理：把 trigger_type 改为 cron（仅在系统 cron 触发时），独立 try-catch 不影响主结果
    if (!$manual && !empty($result['batch_no'])) {
        try {
            $fix = db()->prepare('UPDATE import_logs SET trigger_type = ?, operator_id = ? WHERE batch_no = ? LIMIT 1');
            $fix->execute(['cron', $operatorId, $result['batch_no']]);
        } catch (Throwable) {}
    }

    $runEnd = new DateTimeImmutable('now');

    // 计算状态
    if ($result['fail'] > 0 && $result['success'] === 0) $status = 'fail';
    elseif ($result['fail'] > 0)                      $status = 'partial';
    elseif ($result['total'] === 0 && !empty($result['errors'])) $status = 'fail';
    elseif ($result['total'] === 0)                   $status = 'idle';  // 执行成功但无数据
    else                                               $status = 'success';
    $summary = sprintf('成功%d/跳过%d/失败%d/合计%d',
        $result['success'], $result['skip'], $result['fail'], $result['total']);

    if (!$manual) {
        // 系统 cron 触发：更新状态 + 重新计算下次执行时间
        $nextAt = cron_calc_next((string)$row['interval_key'], (int)$row['interval_extra'], $runStart);
        $upd = db()->prepare('UPDATE api_schedules SET
              last_run_at = ?,
              last_finished_at = ?,
              last_status = ?,
              last_batch_no = ?,
              last_summary = ?,
              run_count = run_count + 1,
              next_run_at = ?
            WHERE id = ? LIMIT 1');
        $upd->execute([
            $runStart->format('Y-m-d H:i:s'),
            $runEnd->format('Y-m-d H:i:s'),
            $status,
            (string)($result['batch_no'] ?? ''),
            $summary,
            $nextAt->format('Y-m-d H:i:s'),
            $scheduleId,
        ]);
    }

    return ['ok' => true, 'status' => $status, 'summary' => $summary, 'result' => $result];
}

/* --------------------------------------------------------------------
 * 扫描并执行所有到期任务（cron_tick.php 访问触发时调用）
 * 返回：[tasks => [...], errors => [...]]
 * ------------------------------------------------------------------ */
function cron_scan_and_run(int $operatorId = 0): array
{
    $now = (new DateTimeImmutable('now'))->format('Y-m-d H:i:s');
    $stmt = db()->prepare("SELECT id FROM api_schedules WHERE enabled=1 AND (next_run_at IS NULL OR next_run_at <= ?) ORDER BY id ASC LIMIT 50");
    $stmt->execute([$now]);
    $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $summary = ['started_at' => $now, 'ran' => [], 'errors' => []];
    foreach ($ids as $id) {
        try {
            $r = cron_run_single($id, $operatorId, false);
            if ($r['ok']) $summary['ran'][$id] = $r['status'] . ': ' . $r['summary'];
            else          $summary['errors'][$id] = $r['error'];
        } catch (Throwable $e) {
            $summary['errors'][$id] = $e->getMessage();
        }
    }
    return $summary;
}
