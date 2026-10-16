<?php
/**
 * 系统设置：站点信息 / SEO / 存储默认值 / 每页条数 / ICP 等
 * 使用 settings 表持久化
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';

require_admin_login();
admin_require_role('admin');

// AJAX：测试 R2 连接（不落库，仅探测 bucket 是否可访问）
if (($_GET['action'] ?? '') === 'test_r2' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // 清空之前可能产生的输出（warning/notice/HTML），确保只返回 JSON
    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    ini_set('display_errors', '0');
    error_reporting(0);

    // CSRF 校验（失败时返回 JSON 而非纯文本/HTML）
    $csrfOk = false;
    $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (is_string($csrfToken) && $csrfToken !== '' && !empty($_SESSION['csrf_token'])) {
        $csrfOk = hash_equals($_SESSION['csrf_token'], $csrfToken);
    }
    if (!$csrfOk) {
        echo json_encode(['ok' => false, 'msg' => 'CSRF 校验失败，请刷新页面重试']);
        exit;
    }
    $accountId = trim((string)($_POST['r2_account_id'] ?? ''));
    $accessKey = trim((string)($_POST['r2_access_key'] ?? ''));
    $secretKey = trim((string)($_POST['r2_secret_key'] ?? ''));
    $bucket    = trim((string)($_POST['r2_bucket'] ?? ''));
    $endpoint  = trim((string)($_POST['r2_endpoint'] ?? ''));
    $publicUrl = trim((string)($_POST['r2_public_url'] ?? ''));

    // 留空字段用当前已存值兜底（Secret 用解密值），保证测试的是"保存后生效"的配置
    if ($accountId === '') $accountId = setting('r2_account_id', R2_ACCOUNT_ID);
    if ($accessKey === '') $accessKey = setting('r2_access_key', R2_ACCESS_KEY);
    if ($secretKey === '') $secretKey = setting_get_secret('r2_secret_key', R2_SECRET_KEY);
    if ($bucket    === '') $bucket    = setting('r2_bucket',     R2_BUCKET);
    if ($endpoint  === '') $endpoint  = setting('r2_endpoint',   R2_ENDPOINT);
    if ($publicUrl === '') $publicUrl = setting('r2_public_url', STORAGE_R2_BASE_URL);

    if ($accountId === '' || $accessKey === '' || $secretKey === '' || $bucket === '') {
        echo json_encode(['ok' => false, 'msg' => '必填字段缺失：Account ID / Access Key / Secret Key / Bucket 都不能为空']);
        exit;
    }
    if (!class_exists('Aws\S3\S3Client')) {
        echo json_encode(['ok' => false, 'msg' => 'AWS SDK 未加载（未安装 Composer 依赖）。如仅使用本地存储可忽略此提示；如需 R2 请执行 composer install']);
        exit;
    }
    try {
        $r2 = new R2Storage([
            'account_id' => $accountId, 'access_key' => $accessKey, 'secret_key' => $secretKey,
            'bucket' => $bucket, 'endpoint' => $endpoint, 'public_url' => $publicUrl,
        ]);
        if (!$r2->isEnabled()) {
            echo json_encode(['ok' => false, 'msg' => 'R2Storage 未能启用：' . $r2->getLastError()]);
            exit;
        }
        // 1. Read 探测：exists 对 404 返回 false 不抛；对 403/凭据错抛异常被 catch 进 lastError
        $r2->exists('__probe__');
        if ($r2->getLastError() !== '') {
            echo json_encode(['ok' => false, 'msg' => '凭据无效或无读取权限：' . $r2->getLastError()]);
            exit;
        }
        // 2. Write 探测：PutObject + Delete，验证写入权限（避免 Read OK 但 Write 403 的误判）
        $probeKey = '__probe_write_test__';
        $tmpFile = tempnam(sys_get_temp_dir(), 'r2probe_');
        file_put_contents($tmpFile, 'probe');
        $putOk = $r2->put($probeKey, $tmpFile, 'text/plain');
        @unlink($tmpFile);
        if (!$putOk) {
            echo json_encode(['ok' => false, 'msg' => '读取正常但写入被拒（' . $r2->getLastError() . '）。请到 Cloudflare R2 控制台编辑该 API Token，将权限改为「Object Read & Write」后保存，再回来测试。']);
            exit;
        }
        $r2->delete($probeKey);
        echo json_encode(['ok' => true, 'msg' => '连接成功：bucket "' . $bucket . '" 可访问，凭据有效（读 + 写均正常）']);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'msg' => '连接失败：' . $e->getMessage()]);
    }
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';
    if ($op === 'save') {
        $keys = ['site_name','site_slogan','seo_title','seo_description','seo_keywords','icp','default_per_page','default_storage','log_per_page'];
        $changed = [];
        foreach ($keys as $k) {
            $v = (string)($_POST[$k] ?? '');
            $stmt = db()->prepare('SELECT value FROM settings WHERE `key`=? LIMIT 1');
            $stmt->execute([$k]);
            $old = $stmt->fetchColumn();
            $stmt = db()->prepare('INSERT INTO settings (`key`,`value`,`updated_at`) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`),updated_at=NOW()');
            $stmt->execute([$k,$v]);
            if ($old !== false && (string)$old !== $v) $changed[$k] = ['old'=>(string)$old,'new'=>$v];
        }
        // 默认每页条数合法值
        if ((int)($_POST['default_per_page'] ?? 0) <= 0) {
            db()->prepare('UPDATE settings SET `value`=? WHERE `key`=?')->execute(['24','default_per_page']);
        }
        // 日志每页条数合法值（10~100，默认20）
        $lpp = (int)($_POST['log_per_page'] ?? 0);
        if ($lpp < 10 || $lpp > 100) {
            db()->prepare('UPDATE settings SET `value`=? WHERE `key`=?')->execute(['20','log_per_page']);
        }
        admin_log('settings','update',0,'系统设置',[],$changed);
        // 清理 settings 静态缓存
        if (function_exists('setting')) {
            try { $r = new ReflectionFunction('setting'); $s = $r->getStaticVariables(); if (isset($s['cache'])) $s['cache'] = null; } catch (Throwable $e) {}
        }
        admin_flash('ok','设置已保存');
        header('Location:?'); exit;
    }

    if ($op === 'save_r2') {
        // R2 配置：Account ID/Bucket/Endpoint/公开域名 明文存；Access Key 明文存；Secret Key 加密存
        // Access Key/Secret Key 留空 = 用户不想修改，保留原值
        $fields = [
            'r2_account_id' => false,
            'r2_access_key' => false,
            'r2_secret_key' => true,   // 加密
            'r2_bucket'     => false,
            'r2_endpoint'   => false,
            'r2_public_url' => false,
        ];
        $changed = [];
        foreach ($fields as $k => $isSecret) {
            $raw = trim((string)($_POST[$k] ?? ''));
            // 凭据类字段留空 = 不修改
            if ($raw === '' && in_array($k, ['r2_access_key', 'r2_secret_key'], true)) continue;

            // 旧值（用于日志对比，敏感字段脱敏）
            $oldStmt = db()->prepare('SELECT `value` FROM settings WHERE `key`=? LIMIT 1');
            $oldStmt->execute([$k]);
            $oldVal = (string)$oldStmt->fetchColumn();

            if ($isSecret) {
                $storeVal = setting_encrypt($raw);
                if ($storeVal === '') {
                    // sodium 扩展未启用时加密返回空串；明文兜底存储（不加密但标记 encrypted=0）
                    $storeVal = $raw;
                    $encrypted = 0;
                } else {
                    $encrypted = 1;
                }
                $oldDisplay = $oldVal !== '' ? '******' : '';
                $newDisplay = '******';
            } else {
                $storeVal = $raw;
                $encrypted = 0;
                // Access Key 日志也脱敏（前4+****+末4）
                if ($k === 'r2_access_key') {
                    $oldDisplay = $oldVal !== '' ? substr($oldVal,0,4).'****'.substr($oldVal,-4) : '';
                    $newDisplay = $raw !== '' ? substr($raw,0,4).'****'.substr($raw,-4) : '';
                } else {
                    $oldDisplay = $oldVal;
                    $newDisplay = $raw;
                }
            }

            $stmt = db()->prepare(
                'INSERT INTO settings (`key`,`value`,`encrypted`,`updated_at`)
                 VALUES (?,?,?,NOW())
                 ON DUPLICATE KEY UPDATE `value`=VALUES(`value`), `encrypted`=VALUES(`encrypted`), `updated_at`=NOW()'
            );
            $stmt->execute([$k, $storeVal, $encrypted]);
            if ($oldDisplay !== $newDisplay) $changed[$k] = ['old' => $oldDisplay, 'new' => $newDisplay];
        }
        admin_log('settings', 'update_r2', 0, 'Cloudflare R2 配置', [], $changed);
        // 清理 setting() 静态缓存（复用反射先例）
        try { $r = new ReflectionFunction('setting'); $s = $r->getStaticVariables(); if (isset($s['cache'])) $s['cache'] = null; } catch (Throwable $e) {}
        admin_flash('ok', 'R2 配置已保存' . ($changed ? '' : '（未变更）'));
        header('Location:?#r2'); exit;
    }

}

admin_render_head('系统设置', 'settings');

$S = function ($k, $d = '') { return setting($k, $d); };
$r2enabled = (storage('r2') instanceof R2Storage) && storage('r2')->isEnabled();

admin_render_topbar('系统设置');
admin_render_alerts();
?>
<div class="panel setting-panel">
  <div class="hd"><h2>站点信息 / SEO</h2></div>
  <form method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="save">
  <div class="bd"><div class="form-grid">
    <div class="field"><label>站点名称</label>
      <input class="input" name="site_name" value="<?= e($S('site_name', SITE_NAME)) ?>"></div>
    <div class="field"><label>站点 Slogan</label>
      <input class="input" name="site_slogan" value="<?= e($S('site_slogan', SITE_SLOGAN)) ?>"></div>
    <div class="field full"><label>SEO 标题</label>
      <input class="input" name="seo_title" value="<?= e($S('seo_title')) ?>"></div>
    <div class="field full"><label>SEO 描述</label>
      <textarea class="textarea" name="seo_description" maxlength="300"><?= e($S('seo_description')) ?></textarea></div>
    <div class="field full"><label>SEO 关键词（逗号分隔）</label>
      <input class="input" name="seo_keywords" value="<?= e($S('seo_keywords')) ?>"></div>
    <div class="field full"><label>自定义代码</label>
      <textarea class="textarea" name="icp" rows="6" placeholder="支持任意 HTML / JS 代码，会原样输出到页脚备案区域。例如：&lt;p&gt;&lt;a href=&quot;https://beian.miit.gov.cn/&quot;&gt;京ICP备00000000号&lt;/a&gt;&lt;/p&gt;"><?= e($S('icp')) ?></textarea>
      <div class="hint">页脚显示位置的自定义 HTML。可放备案号、公安备案图标、统计代码、版权声明等；保存时不会自动转义/过滤，请确保代码可信。</div></div>
    <div class="field"><label>列表每页条数</label>
      <input class="input" type="number" min="8" max="96" name="default_per_page" value="<?= (int)$S('default_per_page', PER_PAGE) ?>"></div>
    <div class="field"><label>日志每页条数</label>
      <input class="input" type="number" min="10" max="100" name="log_per_page" value="<?= (int)$S('log_per_page', 20) ?>">
      <div class="hint">抓取/下载/操作日志列表每页显示条数（10~100）</div></div>
    <div class="field"><label>默认存储位置</label>
      <select class="select" name="default_storage">
        <option value="local" <?= $S('default_storage', DEFAULT_STORAGE_TYPE)==='local'?'selected':'' ?>>本地</option>
        <option value="r2" <?= $S('default_storage')==='r2'?'selected':'' ?><?= $r2enabled?'':' disabled' ?>>Cloudflare R2<?= $r2enabled?'':'（未配置）' ?></option>
      </select>
      <div class="hint">R2 需先在下方 <a href="#r2">R2 配置</a> 填写凭据</div>
    </div>
  </div></div>
  <div class="setting-footer">
    <button class="btn btn-primary" type="submit">保存设置</button>
  </div></form>
</div>

<?php
$r2Cfg = [
    'account_id' => setting('r2_account_id', R2_ACCOUNT_ID),
    'access_key' => setting('r2_access_key', R2_ACCESS_KEY),
    'has_access' => setting('r2_access_key', '') !== '',
    'has_secret' => setting_get_secret('r2_secret_key', '') !== '',
    'bucket'     => setting('r2_bucket',     R2_BUCKET),
    'endpoint'   => setting('r2_endpoint',   R2_ENDPOINT),
    'public_url' => setting('r2_public_url', STORAGE_R2_BASE_URL),
];
?>
<div class="panel setting-panel" id="r2">
  <div class="hd"><h2>Cloudflare R2 配置</h2></div>
  <form method="post" id="r2Form"><?= csrf_field() ?>
    <input type="hidden" name="_op" value="save_r2">
    <div class="bd"><div class="form-grid">
      <div class="field"><label>Account ID</label>
        <input class="input" name="r2_account_id" id="r2_account_id" value="<?= e($r2Cfg['account_id']) ?>" placeholder="32 位 hex">
        <div class="hint">Cloudflare Dashboard → R2 → Account ID</div></div>

      <div class="field"><label>Bucket 名</label>
        <input class="input" name="r2_bucket" id="r2_bucket" value="<?= e($r2Cfg['bucket']) ?>" placeholder="wallpaper-fan"></div>

      <div class="field"><label>Access Key</label>
        <input class="input" name="r2_access_key" id="r2_access_key"
               value="<?= $r2Cfg['has_access'] ? '' : e($r2Cfg['access_key']) ?>"
               placeholder="<?= $r2Cfg['has_access'] ? '已配置（末4位 ' . e(substr($r2Cfg['access_key'], -4)) . '，留空=不修改）' : '20 字符' ?>"
               autocomplete="off"></div>

      <div class="field"><label>Secret Key</label>
        <input class="input" type="password" name="r2_secret_key" id="r2_secret_key" value=""
               placeholder="<?= $r2Cfg['has_secret'] ? '已加密存储（留空=不修改）' : '40 字符' ?>"
               autocomplete="new-password">
        <div class="hint">libsodium crypto_secretbox 加密存储</div></div>

      <div class="field full"><label>Endpoint（可留空）</label>
        <input class="input" name="r2_endpoint" id="r2_endpoint" value="<?= e($r2Cfg['endpoint']) ?>"
               placeholder="留空自动拼 https://{id}.r2.cloudflarestorage.com"></div>

      <div class="field full"><label>公开访问域名</label>
        <input class="input" name="r2_public_url" id="r2_public_url" value="<?= e($r2Cfg['public_url']) ?>"
               placeholder="https://cdn.wallpaper.fan"></div>
    </div>
    <div class="hint" style="margin-top:6px;"><span id="r2TestResult"></span></div>
    </div>
    <div class="setting-footer">
      <button class="btn" type="button" id="btnTestR2">测试连接</button>
      <button class="btn btn-primary" type="submit" id="btnSaveR2">保存配置</button>
    </div>
  </form>
</div>

<div class="panel setting-panel">
  <div class="hd"><h2>存储状态</h2></div>
  <div class="bd"><div class="form-grid">
    <div class="setting-box">
      <h3>本地存储</h3>
      <div class="row">
        根目录：<code><?= e(STORAGE_LOCAL_ROOT) ?></code><br>
        公开地址：<a target="_blank" href="<?= e(STORAGE_LOCAL_BASE_URL) ?>"><?= e(STORAGE_LOCAL_BASE_URL) ?></a><br>
        写入状态：<?php
          $test = STORAGE_LOCAL_ROOT . '/.write_test';
          if (@file_put_contents($test, 'ok')) { @unlink($test); echo '<span class="tag tag-ok">可写</span>'; }
          else { echo '<span class="tag tag-danger">不可写</span>'; }
        ?>
      </div>
    </div>
    <div class="setting-box">
      <h3>Cloudflare R2</h3>
      <div class="row">
        Bucket：<code><?= e(setting('r2_bucket', R2_BUCKET)) ?></code><br>
        公开地址：<?= ($pu = setting('r2_public_url', STORAGE_R2_BASE_URL)) ? '<a target="_blank" href="'.e($pu).'">'.e($pu).'</a>' : '<span style="color:var(--muted);">（未配置）</span>' ?><br>
        状态：
        <?php if ($r2enabled): ?>
          <span class="tag tag-ok">已启用</span>
          <span class="text-muted text-sm">如需验证连通性，请点上方「测试连接」</span>
        <?php else: ?>
          <span class="tag tag-warn">未启用</span>
        <?php endif; ?>
      </div>
    </div>
  </div></div>
</div>

<script>
(function(){
  var r2Form = document.getElementById('r2Form');
  if (!r2Form) return;
  var csrf = r2Form.querySelector('[name="csrf_token"]').value;
  var resultEl = document.getElementById('r2TestResult');
  var btnTest = document.getElementById('btnTestR2');
  var btnSave = document.getElementById('btnSaveR2');

  function setResult(cls, msg){
    var color = cls==='ok' ? '#16a34a' : (cls==='err' ? '#dc2626' : '#707070');
    resultEl.innerHTML = '<span style="color:' + color + ';">' + msg + '</span>';
  }
  function collectFormData(){
    var fd = new FormData(r2Form);
    fd.delete('_op');
    fd.set('csrf_token', csrf);
    return fd;
  }
  function doTest(onOk, onErr){
    fetch('?action=test_r2', {
      method: 'POST',
      body: collectFormData(),
      headers: { 'X-CSRF-Token': csrf }
    }).then(function(r){
      if (!r.ok) {
        // HTTP 错误（500/404 等），尝试读取文本给出友好提示
        return r.text().then(function(t){
          throw new Error('服务器返回错误 ' + r.status + '（可能是 PHP 版本不兼容或缺少扩展）');
        });
      }
      // 先取文本再解析，避免直接 .json() 抛模糊错误
      return r.text().then(function(text){
        try { return JSON.parse(text); }
        catch(e) {
          // 服务器返回了非 JSON（HTML 错误页 / PHP warning）
          var snippet = text.substring(0, 200);
          throw new Error('服务器返回了非 JSON 响应（可能未安装 Composer 依赖，或 PHP 有错误输出）');
        }
      });
    }).then(function(j){ onOk(j); })
      .catch(function(e){ onErr(e.message); });
  }

  // 「测试连接」按钮：只测不存
  btnTest.addEventListener('click', function(){
    btnTest.disabled = true;
    setResult('', '正在测试连接...');
    doTest(function(j){
      setResult(j.ok ? 'ok' : 'err', (j.ok ? '✓ ' : '✗ ') + j.msg);
      btnTest.disabled = false;
    }, function(msg){
      setResult('err', '请求失败：' + msg);
      btnTest.disabled = false;
    });
  });

  // 「保存配置」按钮：先测后存，用 dataset 标记防止二次拦截
  r2Form.addEventListener('submit', function(e){
    if (r2Form.dataset.submitted === '1') { r2Form.dataset.submitted = '0'; return; }
    e.preventDefault();
    btnSave.disabled = true;
    btnSave.textContent = '测试中...';
    setResult('', '保存前先测试连接...');
    doTest(function(j){
      if (j.ok) {
        setResult('ok', '✓ ' + j.msg + '，正在保存...');
        r2Form.dataset.submitted = '1';
        r2Form.submit();
      } else {
        setResult('err', '✗ 未保存：' + j.msg);
        btnSave.disabled = false;
        btnSave.textContent = '保存配置';
        if (confirm('连接测试失败：' + j.msg + '\n\n是否仍然保存配置？')) {
          r2Form.dataset.submitted = '1';
          r2Form.submit();
        }
      }
    }, function(msg){
      setResult('err', '请求失败：' + msg);
      btnSave.disabled = false;
      btnSave.textContent = '保存配置';
    });
  });
})();
</script>

<?php admin_render_foot(); ?>
