<?php
/**
 * API 自动抓取 - 定时任务管理
 *   列表/创建/编辑/启用停用/立即执行/删除
 *   自动执行：访客访问前端时通过 cron_tick.php 触发（5分钟节流），无需宝塔 Cron
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/media.php';
require_once __DIR__ . '/../includes/cron_lib.php';

require_admin_login();

$action = $_GET['action'] ?? 'list';
$editId = (int)($_GET['id'] ?? 0);

/* --------------------------------------------------------------------
 * POST 处理
 * ------------------------------------------------------------------ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = (string)($_POST['_op'] ?? '');
    $adminId = (int)$_SESSION['admin_id'];
    admin_require_role('admin');

    // ----- 保存（新建或编辑）-----
    if ($op === 'save') {
        $id           = (int)($_POST['id'] ?? 0);
        $name         = trim((string)($_POST['name'] ?? ''));
        $sourceKey    = trim((string)($_POST['source_key'] ?? ''));
        $targetCatId  = (int)($_POST['target_cat_id'] ?? 0);
        $storageType  = trim((string)($_POST['storage_type'] ?? ''));
        $intervalKey  = trim((string)($_POST['interval_key'] ?? ''));
        $intervalExtra = max(0, min(72, (int)($_POST['interval_extra'] ?? 0)));
        $enabled      = (int)(($_POST['enabled'] ?? 0) == 1 ? 1 : 0);

        $imp = ImporterRegistry::get($sourceKey);
        if (!$imp) { admin_flash('err','无效数据源'); header('Location:?'); exit; }

        // 收集并校验该导入器的参数
        $params = [];
        foreach ($imp->info()['params'] as $p) {
            $nm = $p['name'];
            if ($p['type'] === 'checkbox' || ($p['type'] === 'select' && !empty($p['multiple']))) {
                // 多选：表单提交的是数组
                $vals = $_POST[$nm] ?? [];
                if (!is_array($vals)) $vals = [$vals];
                $vals = array_values(array_filter($vals, fn($v) => !empty($p['options'][$v])));
                if (empty($vals) && !empty($p['default'])) $vals = $p['default'];
                if (empty($vals) && !empty($p['required'])) {
                    admin_flash('err', '请至少勾选一个「' . $p['label'] . '」');
                    header('Location:' . ($id ? "?action=edit&id=$id" : "?action=create")); exit;
                }
                $params[$nm] = $vals;
            } elseif ($p['type'] === 'number') {
                $val = (int)($_POST[$nm] ?? ($p['default'] ?? 0));
                if (isset($p['min'])) $val = max($p['min'], $val);
                if (isset($p['max'])) $val = min($p['max'], $val);
                $params[$nm] = $val;
            } else {
                $val = trim((string)($_POST[$nm] ?? ($p['default'] ?? '')));
                if (!empty($p['options']) && !isset($p['options'][$val])) {
                    $val = (string)($p['default'] ?? '');
                }
                $params[$nm] = $val;
            }
        }
        $paramsJson = json_encode($params, JSON_UNESCAPED_UNICODE);
        // 任务名没填就自动生成
        if ($name === '') {
            $subLabels = [];
            foreach (($params['subs'] ?? [$params['sub'] ?? 'meinvpic']) as $sk) {
                if (method_exists($imp, 'subs')) {
                    $allSubs = $imp::subs();
                    if (isset($allSubs[$sk])) $subLabels[] = $allSubs[$sk][0];
                }
            }
            $name = $imp->info()['name'] . ' · ' . implode('/', $subLabels ?: ['全部']) . ' · ' . cron_interval_label($intervalKey, $intervalExtra);
        }
        if (!in_array($storageType, ['local','r2'], true)) $storageType = setting('default_storage', DEFAULT_STORAGE_TYPE);
        $allInts = cron_intervals();
        if (!isset($allInts[$intervalKey])) $intervalKey = 'every6h';

        if ($id > 0) {
            // 编辑：保留 next_run_at 旧值；如果用户改了周期/开关，重新计算
            $row = db()->prepare('SELECT * FROM api_schedules WHERE id=? LIMIT 1');
            $row->execute([$id]); $old = $row->fetch();
            if (!$old) { admin_flash('err','任务不存在'); header('Location:?'); exit; }

            $needReCalc = ((string)$old['interval_key'] !== $intervalKey)
                       || ((int)$old['interval_extra'] !== $intervalExtra)
                       || ($old['enabled'] == 0 && $enabled == 1); // 从停用重新启用时重算
            if ($needReCalc) {
                $nextAt = cron_calc_next($intervalKey, $intervalExtra)->format('Y-m-d H:i:s');
            } else {
                $nextAt = $old['next_run_at'];
            }

            db()->prepare('UPDATE api_schedules SET
                name=?,source_key=?,params_json=?,target_cat_id=?,storage_type=?,interval_key=?,interval_extra=?,enabled=?,next_run_at=?,updated_at=NOW()
                WHERE id=? LIMIT 1')->execute([
                    $name,$sourceKey,$paramsJson,$targetCatId,$storageType,$intervalKey,$intervalExtra,$enabled,$nextAt,$id
                ]);
            admin_log('schedule','edit',$id,'编辑定时任务',[],['id'=>$id,'name'=>$name]);
            admin_flash('ok', '任务已保存，下次执行时间：' . ($nextAt ?: '—'));
        } else {
            $nextAt = cron_calc_next($intervalKey, $intervalExtra)->format('Y-m-d H:i:s');
            $pdo = db();
            $pdo->prepare('INSERT INTO api_schedules
                (name,source_key,params_json,target_cat_id,storage_type,interval_key,interval_extra,next_run_at,last_status,run_count,enabled,operator_id,created_at,updated_at)
                VALUES (?,?,?,?,?,?,?,?,\'idle\',0,?,?,NOW(),NOW())')->execute([
                    $name,$sourceKey,$paramsJson,$targetCatId,$storageType,$intervalKey,$intervalExtra,$nextAt,$enabled,$adminId
                ]);
            admin_log('schedule','create',(int)$pdo->lastInsertId(),'创建定时任务',[],['name'=>$name,'source'=>$sourceKey]);
            admin_flash('ok', '任务已创建，首次执行时间：' . $nextAt);
        }
        header('Location:?'); exit;
    }

    // ----- 启用/停用切换 -----
    if ($op === 'toggle') {
        $id = (int)($_POST['id'] ?? 0);
        $r = db()->prepare('SELECT enabled FROM api_schedules WHERE id=? LIMIT 1');
        $r->execute([$id]); $row = $r->fetch();
        if (!$row) { admin_flash('err','任务不存在'); header('Location:?'); exit; }
        $to = $row['enabled'] == 1 ? 0 : 1;
        // 启用时立即计算 next_run_at，避免启用后 next_run_at 还在过去导致立刻狂跑
        $nextFix = '';
        if ($to == 1) {
            $meta = db()->prepare('SELECT interval_key,interval_extra FROM api_schedules WHERE id=? LIMIT 1');
            $meta->execute([$id]); $m = $meta->fetch();
            $nxt = cron_calc_next((string)$m['interval_key'], (int)$m['interval_extra'])->format('Y-m-d H:i:s');
            $nextFix = ",next_run_at=" . db()->quote($nxt);
        }
        db()->exec("UPDATE api_schedules SET enabled=$to,updated_at=NOW()$nextFix WHERE id=$id LIMIT 1");
        admin_log('schedule','toggle',$id,($to?'启用':'停用').'定时任务');
        admin_flash('ok', ($to?'已启用':'已停用'));
        header('Location:?'); exit;
    }

    // ----- 删除 -----
    if ($op === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        db()->prepare('DELETE FROM api_schedules WHERE id=? LIMIT 1')->execute([$id]);
        admin_log('schedule','delete',$id,'删除定时任务');
        admin_flash('ok','已删除');
        header('Location:?'); exit;
    }

    // ----- 批量删除 -----
    if ($op === 'bulk_delete') {
        admin_require_role('admin');
        $ids = $_POST['ids'] ?? [];
        if (!is_array($ids)) $ids = [];
        $ids = array_filter(array_map('intval', $ids));
        $count = 0;
        foreach ($ids as $id) {
            db()->prepare('DELETE FROM api_schedules WHERE id=? LIMIT 1')->execute([$id]);
            admin_log('schedule','delete',$id,'删除定时任务',[],['bulk'=>true]);
            $count++;
        }
        admin_flash('ok', "已删除 {$count} 个定时任务");
        header('Location:?'); exit;
    }

    // ----- 立即执行一次（不走周期，手动触发）-----
    if ($op === 'run') {
        $id = (int)($_POST['id'] ?? 0);
        $r = cron_run_single($id, $adminId, true);
        if (empty($r['ok'])) {
            admin_flash('err', '执行失败：' . ($r['error'] ?? '未知'));
        } else {
            $msg = '执行完毕：' . $r['summary'];
            $errs = $r['result']['errors'] ?? [];
            if ($errs) $msg .= '。首批错误：' . implode('；', array_slice($errs, 0, 3));
            admin_log('schedule','manual_run',$id,'手动触发定时任务',[],['status'=>$r['status'],'summary'=>$r['summary']]);
            admin_flash($r['status'] === 'fail' ? 'err' : 'ok', $msg);
        }
        header('Location:?'); exit;
    }
}

/* --------------------------------------------------------------------
 * 创建/编辑表单页（共用）
 * ------------------------------------------------------------------ */
if ($action === 'create' || $action === 'edit') {
    $isEdit = $action === 'edit';
    $row = null;
    if ($isEdit) {
        $s = db()->prepare('SELECT * FROM api_schedules WHERE id=? LIMIT 1');
        $s->execute([$editId]); $row = $s->fetch();
        if (!$row) { admin_flash('err','任务不存在'); header('Location:?'); exit; }
    }

    // 旧值（编辑时用）
    // 注意：数据源下拉 onchange="this.form.submit()" 会提交 POST 但不带 _op（不是按钮触发），
    // 此时不保存任何数据，仅用 POST 里的值"预填"到表单上，以刷新参数面板、周期预览等内容。
    $isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
    // onchange 模式（POST 无 _op）：新建和编辑都应从 POST 取值刷新表单
    $isOnchange = $isPost && !isset($_POST['_op']);
    $old = [
        'name'          => $isOnchange ? trim((string)($_POST['name'] ?? '')) : ($row ? (string)$row['name'] : ''),
        'source_key'    => $isOnchange ? trim((string)($_POST['source_key'] ?? '')) : ($row ? (string)$row['source_key'] : 'xxapi'),
        'params'        => $isOnchange ? [] : ($row ? (array)(json_decode((string)$row['params_json'], true) ?: []) : []),
        'target_cat_id' => $isOnchange ? (int)($_POST['target_cat_id'] ?? 0) : ($row ? (int)$row['target_cat_id'] : 0),
        'storage_type'  => $isOnchange ? trim((string)($_POST['storage_type'] ?? '')) : ($row ? (string)$row['storage_type'] : setting('default_storage', DEFAULT_STORAGE_TYPE)),
        'interval_key'  => $isOnchange ? trim((string)($_POST['interval_key'] ?? '')) : ($row ? (string)$row['interval_key'] : 'every6h'),
        'interval_extra'=> $isOnchange ? max(1,min(72,(int)($_POST['interval_extra'] ?? 6))) : ($row ? (int)$row['interval_extra'] : 6),
        'enabled'       => $isOnchange ? (int)(($_POST['enabled'] ?? 0) == 1 ? 1 : 0) : ($row ? (int)$row['enabled'] : 1),
    ];
    // onchange 模式下，把 POST 里的各参数塞到 old.params，以保证切换数据源后"数量 / 终端"等字段也保持用户刚填写的值
    if ($isOnchange) {
        $curImpTmp = ImporterRegistry::get($old['source_key']);
        if ($curImpTmp) {
            $pTmp = [];
            foreach ($curImpTmp->info()['params'] as $p) {
                $nm = $p['name'];
                if (!isset($_POST[$nm])) continue;
                $v = $_POST[$nm];
                if ($p['type'] === 'number') {
                    $v = (int)$v;
                    if (isset($p['min'])) $v = max($p['min'], $v);
                    if (isset($p['max'])) $v = min($p['max'], $v);
                } else {
                    $v = trim((string)$v);
                    if (!empty($p['options']) && !isset($p['options'][$v])) $v = (string)($p['default'] ?? '');
                }
                $pTmp[$nm] = $v;
            }
            $old['params'] = $pTmp;
        }
    }
    if (!in_array($old['storage_type'], ['local','r2'], true)) $old['storage_type'] = setting('default_storage', DEFAULT_STORAGE_TYPE);
    $allIntsTmp = cron_intervals();
    if (!isset($allIntsTmp[$old['interval_key']])) $old['interval_key'] = 'every6h';

    $categories = get_categories();
    $importers  = ImporterRegistry::all();
    // 选中数据源
    $curSourceKey = $old['source_key'];
    if (!isset($importers[$curSourceKey])) $curSourceKey = array_key_first($importers);
    $curImp = $importers[$curSourceKey];
    $curInfo = $curImp->info();

    // 兼容旧任务：如果 params 里有旧的 sub（单选），转成 subs 数组
    if (isset($old['params']['sub']) && !isset($old['params']['subs'])) {
        $old['params']['subs'] = [$old['params']['sub']];
    }

    // onchange 模式下，POST checkbox 也补到 old.params
    if ($isOnchange) {
        foreach ($curInfo['params'] as $p) {
            $nm = $p['name'];
            if ($p['type'] === 'checkbox') {
                $old['params'][$nm] = $_POST[$nm] ?? ($p['default'] ?? []);
            } elseif (isset($_POST[$nm])) {
                $old['params'][$nm] = $p['type'] === 'number' ? (int)$_POST[$nm] : trim((string)$_POST[$nm]);
            }
        }
    }

    $intervals = cron_intervals();

    admin_render_head($isEdit ? '编辑定时任务' : '新建定时任务', 'schedules');
    admin_render_topbar(
        $isEdit ? '编辑定时任务' : '新建定时任务',
        '<a class="text-muted" href="'.e(SITE_URL).'/admin/api-schedules.php">定时任务</a> › '.($isEdit ? '编辑 #'.$editId : '新建'),
        ['<a class="btn" href="'.e(SITE_URL).'/admin/api-schedules.php">返回列表</a>']
    );
    admin_render_alerts();
    ?>

<div class="panel">
  <form method="post" id="f_sch">
    <?= csrf_field() ?>
    <input type="hidden" name="id" value="<?= $editId ?>">
    <div class="bd">

      <!-- 必填区：数据源 -->
      <div style="margin-bottom:18px;">
        <div class="field" style="margin:0;">
          <label>数据源 <span style="color:#F04844">*</span></label>
          <select id="f_source" class="select" name="source_key" required onchange="this.form.submit();" style="max-width:400px;">
            <?php foreach ($importers as $k => $im):
                $info = $im->info();
            ?>
              <option value="<?= e($k) ?>" <?= $curSourceKey === $k ? 'selected' : '' ?>><?= e($info['name']) ?> (<?= e($k) ?>)</option>
            <?php endforeach; ?>
          </select>
          <div class="hint"><?= e($curInfo['desc']) ?></div>
        </div>
      </div>

      <?php
        // 分类参数：checkbox / select+multiple 多选 / select 单选 / number 为必填，其他（text 等）进高级
        $checkboxParams = [];
        $selectParams   = [];
        $numberParams   = [];
        $otherParams    = [];
        foreach ($curInfo['params'] as $p) {
            if ($p['type'] === 'checkbox') $checkboxParams[] = $p;
            elseif ($p['type'] === 'select' && !empty($p['multiple'])) $checkboxParams[] = $p;
            elseif ($p['type'] === 'select') $selectParams[] = $p;
            elseif ($p['type'] === 'number') $numberParams[] = $p;
            else $otherParams[] = $p;
        }
      ?>

      <!-- 必填区：checkbox 多选类型（网格勾选） -->
      <?php foreach ($checkboxParams as $p):
          $nm = $p['name'];
          $curVals = $old['params'][$nm] ?? ($p['default'] ?? []);
          if (!is_array($curVals)) $curVals = [$curVals];
      ?>
      <div class="field" style="margin:0 0 18px;">
        <label><?= e($p['label']) ?> <span style="color:#F04844">*</span></label>
        <?php if (!empty($p['desc'])): ?><div class="hint" style="margin-bottom:4px;"><?= e($p['desc']) ?></div><?php endif; ?>
        <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;">
          <?php foreach ($p['options'] as $v => $label):
              $checked = in_array($v, $curVals, true);
          ?>
            <label class="checkbox-field" style="display:flex;align-items:center;gap:8px;padding:8px 12px;border-radius:10px;border:1px solid <?= $checked ? 'var(--accent)' : 'var(--line)' ?>;background:<?= $checked ? '#FAFBFF' : '#fff' ?>;cursor:pointer;">
              <input type="checkbox" name="<?= e($nm) ?>[]" value="<?= e($v) ?>" <?= $checked ? 'checked' : '' ?> style="width:16px;height:16px;accent-color:var(--accent);">
              <span><?= e($label) ?></span>
            </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>

      <!-- 必填区：select/number 参数 -->
      <?php if (!empty($numberParams) || !empty($selectParams)): ?>
      <div class="form-grid" style="margin-bottom:18px;">
        <?php foreach ($numberParams as $p):
            $nm = $p['name'];
            $curVal = $old['params'][$nm] ?? ($p['default'] ?? 10);
        ?>
        <div class="field" style="margin:0;">
          <label><?= e($p['label']) ?></label>
          <input class="input" type="number" name="<?= e($nm) ?>" value="<?= e($curVal) ?>"
                 <?= isset($p['min']) ? 'min="'.$p['min'].'"' : '' ?>
                 <?= isset($p['max']) ? 'max="'.$p['max'].'"' : '' ?>>
          <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
        </div>
        <?php endforeach; ?>
        <?php foreach ($selectParams as $p):
            $nm = $p['name'];
            $curVal = $old['params'][$nm] ?? ($p['default'] ?? '');
        ?>
        <div class="field" style="margin:0;">
          <label><?= e($p['label']) ?></label>
          <select class="select" name="<?= e($nm) ?>">
            <?php foreach ($p['options'] as $v => $label): ?>
              <option value="<?= e($v) ?>" <?= (string)$curVal === (string)$v ? 'selected' : '' ?>><?= e($label) ?></option>
            <?php endforeach; ?>
          </select>
          <?php if (!empty($p['desc'])): ?><div class="hint"><?= e($p['desc']) ?></div><?php endif; ?>
        </div>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <?php
      // 收集 checkbox 渲染后需要的样式/脚本：
      //  - JS 切换时高亮边框/底色
      ?>
      <script>
      document.addEventListener('change', function(e){
        if (e.target.matches('.checkbox-field input[type="checkbox"]')) {
          var row = e.target.closest('.checkbox-field');
          if (e.target.checked) { row.style.borderColor = getComputedStyle(document.documentElement).getPropertyValue('--accent'); row.style.background = '#FAFBFF'; }
          else { row.style.borderColor = ''; row.style.background = '#fff'; }
        }
      });
      </script>

      <!-- 执行周期（details 不折叠，保持 inline） -->
      <details class="form-details" open style="margin-top:4px;">
        <summary>执行周期</summary>
        <div class="form-grid" style="margin:4px 0 14px 0;">
          <div class="field">
            <label>任务名（留空自动生成）</label>
            <input class="input" name="name" maxlength="120" value="<?= e($old['name']) ?>" placeholder="如：XXAPI · 每6小时自动抓取">
            <div class="hint">留空时自动按「数据源 · 类型列表 · 周期」生成任务名</div>
          </div>
          <div class="field">
            <label>执行周期 <span style="color:#F04844">*</span></label>
            <select id="f_interval" class="select" name="interval_key" required>
              <?php foreach ($intervals as $k => $it): ?>
                <option value="<?= e($k) ?>" <?= $old['interval_key'] === $k ? 'selected' : '' ?>><?= e($it['label']) ?></option>
              <?php endforeach; ?>
            </select>
            <div class="hint">首次执行时间将自动在保存时计算</div>
          </div>
          <div class="field">
            <label>状态</label>
            <select class="select" name="enabled">
              <option value="1" <?= $old['enabled'] == 1 ? 'selected' : '' ?>>启用</option>
              <option value="0" <?= $old['enabled'] == 0 ? 'selected' : '' ?>>停用</option>
            </select>
          </div>
          <div class="field">
            <label>每 N 小时（自定义）</label>
            <input class="input" type="number" name="interval_extra" min="1" max="72" value="<?= max(1, min(72, (int)$old['interval_extra'])) ?>">
            <div class="hint">仅当选择「每 N 小时」周期时生效</div>
          </div>
          <div class="field">
            <label>下次执行时间</label>
            <div id="interval_preview" style="padding:8px 12px;background:#F4F6F8;border-radius:8px;">
              <?= (new DateTime('now'))->modify('+6 hours')->format('Y-m-d H:i') ?>
            </div>
          </div>
          <div class="field">
            <label>执行预览</label>
            <div style="padding:8px 12px;background:#F4F6F8;border-radius:8px;color:#555;">
              下次执行：<span id="next_run_preview">——</span>
            </div>
          </div>
        </div>
      </details>

      <!-- 更多设置（折叠，只对复杂场景有用） -->
      <details class="form-details" style="margin-top:4px;">
        <summary>更多设置</summary>
        <div class="form-grid" style="margin-top:4px;">
          <div class="field">
            <label>存储位置</label>
            <select class="select" name="storage_type">
              <option value="local" <?= $old['storage_type'] === 'local' ? 'selected' : '' ?>>本地</option>
              <option value="r2" <?= $old['storage_type'] === 'r2' ? 'selected' : '' ?>>Cloudflare R2</option>
            </select>
          </div>
          <div class="field">
            <label>目标分类</label>
            <select class="select" name="target_cat_id">
              <option value="0">自动匹配</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= (int)$c['id'] ?>" <?= $old['target_cat_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                  <?= e($c['name']) ?> (<?= (int)$c['wallpaper_count'] ?>)
                </option>
              <?php endforeach; ?>
            </select>
            <div class="hint">一般保持默认即可</div>
          </div>
          <?php foreach ($otherParams as $p):
              $nm = $p['name'];
              $curVal = $old['params'][$nm] ?? ($p['default'] ?? '');
          ?>
          <div class="field">
            <label><?= e($p['label']) ?></label>
            <input class="input" type="text" name="<?= e($nm) ?>" value="<?= e($curVal) ?>">
          </div>
          <?php endforeach; ?>
        </div>
      </details>

    </div>

    <!-- 底部按钮区 -->
    <div class="form-footer">
      <a class="btn" href="<?= e(SITE_URL) ?>/admin/api-schedules.php">取消</a>
      <button class="btn btn-primary" type="submit" name="_op" value="save"><?= $isEdit ? '保存修改' : '创建任务' ?></button>
    </div>
  </form>
</div>
    <?php
    admin_render_foot();
    exit;
}

/* --------------------------------------------------------------------
 * 列表页
 * ------------------------------------------------------------------ */
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(10, min(100, (int)setting('log_per_page', 20)));
$offset = ($page - 1) * $perPage;

$totalStmt = db()->query('SELECT COUNT(*) FROM api_schedules');
$total = (int)$totalStmt->fetchColumn();
$totalPages = max(1, (int)ceil($total / $perPage));

$stmt = db()->prepare('SELECT s.*, c.name AS cat_name FROM api_schedules s LEFT JOIN categories c ON c.id=s.target_cat_id ORDER BY s.id DESC LIMIT ?, ?');
$stmt->bindValue(1, $offset, PDO::PARAM_INT);
$stmt->bindValue(2, $perPage, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

$statusMap = [
    'idle'    => ['tag-mute',    '⏸ 未执行'],
    'success' => ['tag-ok',      '✅ 全部成功'],
    'partial' => ['tag-warn',    '⚠ 部分失败'],
    'fail'    => ['tag-danger',  '❌ 完全失败'],
];

admin_render_head('定时任务', 'schedules');
admin_render_topbar(
    '定时任务',
    '',
    [
        '<a class="btn btn-primary" href="'.e(SITE_URL).'/admin/api-schedules.php?action=create">新建定时任务</a>',
    ]
);
admin_render_alerts();

// 自动执行状态信息
$lastTickStr = '';
try {
    $tStmt = db()->prepare("SELECT `value` FROM settings WHERE `key`='cron_last_tick' LIMIT 1");
    $tStmt->execute();
    $lastTickStr = (string)$tStmt->fetchColumn();
} catch (Throwable) {}
$lastTickTs = $lastTickStr !== '' ? (int)$lastTickStr : 0;
$lastTickAgo = '从未';
if ($lastTickTs > 0) {
    $diff = time() - $lastTickTs;
    if ($diff < 60) $lastTickAgo = $diff . ' 秒前';
    elseif ($diff < 3600) $lastTickAgo = floor($diff / 60) . ' 分钟前';
    elseif ($diff < 86400) $lastTickAgo = floor($diff / 3600) . ' 小时前';
    else $lastTickAgo = floor($diff / 86400) . ' 天前';
}
$nextDueTask = '';
try {
    $nStmt = db()->query("SELECT MIN(next_run_at) AS m FROM api_schedules WHERE enabled=1");
    $nextDueTask = (string)$nStmt->fetchColumn();
} catch (Throwable) {}
$autoActive = $lastTickTs > 0 && (time() - $lastTickTs < 600);
?>

<!-- 自动执行状态卡片 -->
<div class="panel" style="margin-bottom:16px;">
  <div class="bd" style="display:flex;align-items:center;gap:24px;flex-wrap:wrap;padding:16px 20px;">
    <div style="display:flex;align-items:center;gap:10px;">
      <span class="tag <?= $autoActive ? 'tag-ok' : 'tag-mute' ?>" style="font-size:12px;padding:4px 10px;">
        ● <?= $autoActive ? '自动执行已激活' : '自动执行未激活' ?>
      </span>
      <span class="hint" style="font-size:12px;">有访客访问时自动检查到期任务（5分钟节流）</span>
    </div>
    <div style="font-size:13px;color:var(--text-soft);">
      上次检查：<b><?= e($lastTickAgo) ?></b>
    </div>
    <?php if ($nextDueTask): ?>
    <div style="font-size:13px;color:var(--text-soft);">
      下次到期：<b><?= e($nextDueTask) ?></b>
    </div>
    <?php endif; ?>
    <div style="margin-left:auto;">
      <a class="btn btn-sm btn-secondary" href="cron_tick.php" target="_blank" onclick="event.preventDefault();var i=new Image();i.src=this.href+'?_t='+Date.now();alert('已触发检查，到期任务将在后台执行');">手动触发检查</a>
    </div>
  </div>
</div>

<form method="post" id="schBulkForm">
<?= csrf_field() ?><input type="hidden" name="_op" value="bulk_delete">
<div class="panel">
  <div class="hd">
    <h2>任务列表 <span class="tag tag-mute">共 <?= $total ?> 条</span></h2>
    <span class="hint">
      <b>自动执行：</b>无需配置宝塔 Cron / 系统计划任务，只要有访客访问网站就会自动检查并执行到期任务（每 5 分钟最多触发 1 次）
    </span>
  </div>
  <div class="bd">
    <?php admin_render_bulk_bar('sch', '确定删除选中的定时任务？此操作不可恢复。'); ?>
    <?php if (!$rows): ?>
    <div class="empty-state">
      暂无定时任务。点击右上角「新建定时任务」创建第一个吧。
    </div>
    <?php else: ?>
    <table class="tbl compact">
      <thead>
        <tr>
          <th style="width:40px;"></th>
          <th style="width:52px;">ID</th>
          <th>任务名 / 数据源 / 参数</th>
          <th>目标分类</th>
          <th>存储</th>
          <th>周期</th>
          <th>状态 / 最近结果</th>
          <th>下次执行</th>
          <th>次数</th>
          <th style="width:210px;">操作</th>
        </tr>
      </thead>
      <tbody>
      <?php foreach ($rows as $r):
          $impInfo = null;
          try { $_imp = ImporterRegistry::get((string)$r['source_key']); if ($_imp) $impInfo = $_imp->info(); } catch (Throwable) {}
          $stBadge = $statusMap[$r['last_status']] ?? $statusMap['idle'];
      ?>
        <tr>
          <td><input type="checkbox" name="ids[]" value="<?= (int)$r['id'] ?>" class="schCheck" onchange="adminUpdateCount('sch')"></td>
          <td class="mono">#<?= (int)$r['id'] ?></td>
          <td>
            <div style="font-weight:600;margin-bottom:4px;">
              <?php if ($r['enabled'] != 1): ?><span class="tag tag-mute" style="margin-right:6px;">已停用</span><?php endif; ?>
              <?= e($r['name']) ?>
            </div>
            <div class="hint" style="margin-bottom:4px;">
              数据源：<?= $impInfo ? e($impInfo['name']) : e($r['source_key']) ?>
              <span class="mono">(<?= e($r['source_key']) ?>)</span>
            </div>
            <div class="hint"><?= cron_format_params((string)$r['source_key'], (string)$r['params_json']) ?></div>
          </td>
          <td>
            <?php if ((int)$r['target_cat_id'] === 0): ?>
              <span class="tag tag-info">自动分类</span>
            <?php else: ?>
              <?= e($r['cat_name'] ?? '(已删除 #'.(int)$r['target_cat_id'].')') ?>
            <?php endif; ?>
          </td>
          <td>
            <span class="tag <?= $r['storage_type'] === 'r2' ? 'tag-xy' : 'tag-info' ?>">
              <?= $r['storage_type'] === 'r2' ? '☁ R2' : '💾 本地' ?>
            </span>
          </td>
          <td><?= e(cron_interval_label((string)$r['interval_key'], (int)$r['interval_extra'])) ?></td>
          <td>
            <div style="margin-bottom:6px;"><span class="tag <?= $stBadge[0] ?>"><?= $stBadge[1] ?></span></div>
            <?php if ($r['last_run_at']): ?>
              <div class="hint mono">最近运行：<?= e($r['last_run_at']) ?></div>
            <?php endif; ?>
            <?php if ($r['last_summary']): ?>
              <div class="hint"><?= e($r['last_summary']) ?></div>
            <?php endif; ?>
            <?php if ($r['last_batch_no']): ?>
              <div class="hint mono">批次：<?= e($r['last_batch_no']) ?></div>
            <?php endif; ?>
          </td>
          <td class="mono">
            <?php
              if ($r['next_run_at']) {
                $diff = strtotime($r['next_run_at']) - time();
                $hint = '';
                if ($r['enabled'] != 1) { $hint = '(停用中)'; }
                elseif ($diff < 0) { $hint = ' (过期未跑)'; }
                elseif ($diff < 3600) { $hint = ' ('.(int)ceil($diff/60).'分钟后)'; }
                elseif ($diff < 86400) { $hint = ' ('.(int)ceil($diff/3600).'小时后)'; }
                else { $hint = ' ('.(int)ceil($diff/86400).'天后)'; }
                echo e($r['next_run_at']), '<span class="text-muted">', e($hint), '</span>';
              } else {
                echo '<span class="text-muted">—</span>';
              }
            ?>
          </td>
          <td class="mono"><?= (int)$r['run_count'] ?></td>
          <td>
            <div style="display:flex;flex-wrap:wrap;gap:6px;">
              <button class="btn btn-sm btn-primary" type="button" onclick="adminPost('run',{id:<?= (int)$r['id'] ?>},'立即手动执行一次？\n不会影响原周期的下次执行时间。')">▶ 执行</button>
              <a class="btn btn-sm" href="?action=edit&id=<?= (int)$r['id'] ?>">✏ 编辑</a>
              <button class="btn btn-sm" type="button" onclick="adminPost('toggle',{id:<?= (int)$r['id'] ?>})"><?= $r['enabled'] == 1 ? '⏸ 停用' : '▶ 启用' ?></button>
              <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('delete',{id:<?= (int)$r['id'] ?>},'确定删除任务 #<?= (int)$r['id'] ?> 吗？')">🗑 删除</button>
            </div>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($totalPages > 1):
        $query = $_GET;
    ?>
    <div class="pager" style="margin-top:12px;">
      <?= admin_paginate($page, $totalPages, $total, $perPage) ?>
    </div>
    <?php endif; ?>

    <?php endif; ?>
  </div>
</div>
</form>
<?php
admin_render_bulk_js();
admin_render_foot();
