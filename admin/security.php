<?php
/**
 * 安全防护：黑名单管理 / 频率限制配置 / 防盗链 / 拦截统计
 *
 * 模块：includes/security.php
 *   - ip_blacklist    黑名单（temp 自动 / manual 手动）
 *   - ip_rate_limits  频率计数（按分钟桶）
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/admin_ui.php';
require_once __DIR__ . '/../includes/security.php';

require_admin_login();
admin_require_role('admin');

/* ============================================================
 * POST 处理
 * ============================================================ */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $op = $_POST['_op'] ?? '';

    // ---------- 保存配置 ----------
    if ($op === 'save_settings') {
        $keys = [
            'security_enabled',
            'security_download_rate_per_min',
            'security_download_rate_per_hour',
            'security_file_rate_per_min',
            'security_auto_ban_minutes',
            'security_referer_check',
            'security_referer_allow_empty',
            'security_log_retention_days',
            'security_trusted_proxies',
        ];
        $changed = [];
        foreach ($keys as $k) {
            $v = (string)($_POST[$k] ?? '');
            if (in_array($k, ['security_download_rate_per_min', 'security_download_rate_per_hour', 'security_file_rate_per_min', 'security_auto_ban_minutes', 'security_log_retention_days'], true)) {
                $v = (string)max(0, (int)$v);
            }
            if (in_array($k, ['security_enabled', 'security_referer_check', 'security_referer_allow_empty'], true)) {
                $v = $v === '1' ? '1' : '0';
            }
            $stmt = db()->prepare('SELECT value FROM settings WHERE `key`=? LIMIT 1');
            $stmt->execute([$k]);
            $old = $stmt->fetchColumn();
            $stmt = db()->prepare('INSERT INTO settings (`key`,`value`,`updated_at`) VALUES (?,?,NOW()) ON DUPLICATE KEY UPDATE `value`=VALUES(`value`),updated_at=NOW()');
            $stmt->execute([$k, $v]);
            if ($old !== false && (string)$old !== $v) $changed[$k] = ['old'=>(string)$old,'new'=>$v];
        }
        admin_log('settings', 'update', 0, '安全防护设置', [], $changed);
        try { $r = new ReflectionFunction('setting'); $s = $r->getStaticVariables(); if (isset($s['cache'])) $s['cache'] = null; } catch (Throwable $e) {}
        admin_flash('ok', '防护配置已保存');
        header('Location:?tab=settings'); exit;
    }

    // ---------- 添加黑名单 ----------
    if ($op === 'ban_add') {
        $ip = trim((string)($_POST['ip'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $minutes = (int)($_POST['minutes'] ?? 0); // 0=永久
        if ($reason === '') $reason = '后台手动添加';
        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            admin_flash('err', 'IP 格式不正确');
            header('Location:?tab=blacklist'); exit;
        }
        security_ban_ip($ip, 'manual', $minutes, $reason);
        admin_log('security', 'ban_add', 0, $ip . ' / ' . $reason . ($minutes > 0 ? " / {$minutes}分钟" : ' / 永久'));
        admin_flash('ok', "已将 {$ip} 加入黑名单");
        header('Location:?tab=blacklist'); exit;
    }

    // ---------- 解除屏蔽 ----------
    if ($op === 'ban_remove') {
        $ip = trim((string)($_POST['ip'] ?? ''));
        security_unban_ip($ip);
        admin_log('security', 'ban_remove', 0, $ip);
        admin_flash('ok', "已解除 {$ip} 的屏蔽");
        header('Location:?tab=blacklist'); exit;
    }

    // ---------- 批量解除屏蔽 ----------
    if ($op === 'bulk_unban') {
        $ips = $_POST['ips'] ?? [];
        if (!is_array($ips)) $ips = [];
        $ips = array_filter($ips, function ($i) { return filter_var($i, FILTER_VALIDATE_IP); });
        $count = 0;
        foreach ($ips as $ip) {
            security_unban_ip($ip);
            $count++;
        }
        admin_log('security', 'bulk_unban', 0, "批量解除 {$count} 个 IP");
        admin_flash('ok', "已解除 {$count} 个 IP 的屏蔽");
        header('Location:?tab=blacklist'); exit;
    }

    // ---------- 立即清理过期 ----------
    if ($op === 'cleanup') {
        $n1 = security_cleanup_expired();
        $n2 = security_cleanup_rate_limits();
        admin_log('security', 'cleanup', 0, "清理过期黑名单 {$n1} 条，过期限流记录 {$n2} 条");
        admin_flash('ok', "已清理过期黑名单 {$n1} 条、过期限流记录 {$n2} 条");
        header('Location:?tab=blacklist'); exit;
    }

    // ---------- 优化索引 ----------
    if ($op === 'ensure_indexes') {
        $r = security_ensure_indexes();
        admin_log('security', 'ensure_indexes', 0, $r['msg']);
        admin_flash($r['ok'] ? 'ok' : 'err', $r['msg']);
        header('Location:?tab=settings'); exit;
    }
}

/* ============================================================
 * 数据加载
 * ============================================================ */
$tab = $_GET['tab'] ?? 'overview';
$tab = in_array($tab, ['overview', 'blacklist', 'blocked', 'settings'], true) ? $tab : 'overview';

// 统计卡片
$todayDownloads = security_stat_today_downloads();
$todayBlocked   = security_stat_today_blocked();
$activeBans     = security_stat_active_bans();

// Top 10 IP（今日）
$topIps = security_stat_top_ips(10);

// 黑名单列表（分页）
$blPage    = max(1, (int)($_GET['page'] ?? 1));
$blPerPage = 30;
$blType    = $_GET['btype'] ?? '';
$blType    = in_array($blType, ['temp', 'manual', ''], true) ? $blType : '';
$blWhere   = '';
$blParams  = [];
if ($blType !== '') {
    $blWhere = 'WHERE type = ?';
    $blParams[] = $blType;
}
$cStmt = db()->prepare("SELECT COUNT(*) FROM ip_blacklist {$blWhere}");
$cStmt->execute($blParams);
$blTotal = (int)$cStmt->fetchColumn();
$blOffset = ($blPage - 1) * $blPerPage;
$blStmt = db()->prepare("SELECT * FROM ip_blacklist {$blWhere} ORDER BY
    (expires_at IS NULL) DESC, expires_at DESC, created_at DESC
    LIMIT ?, ?");
$blParams[] = $blOffset; $blParams[] = $blPerPage;
$blStmt->execute($blParams);
$blacklist = $blStmt->fetchAll();

// 拦截记录列表（最近 200 条 blocked=1 的限流记录）
$bkPage    = max(1, (int)($_GET['page'] ?? 1));
$bkPerPage = 30;
$bkTotal   = (int)db()->query("SELECT COUNT(*) FROM ip_rate_limits WHERE blocked = 1")->fetchColumn();
$bkOffset  = ($bkPage - 1) * $bkPerPage;
$bkStmt = db()->prepare("SELECT * FROM ip_rate_limits WHERE blocked = 1
    ORDER BY updated_at DESC LIMIT ?, ?");
$bkStmt->bindValue(1, $bkOffset, PDO::PARAM_INT);
$bkStmt->bindValue(2, $bkPerPage, PDO::PARAM_INT);
$bkStmt->execute();
$blockedLogs = $bkStmt->fetchAll();

admin_render_head('安全防护', 'security');
admin_render_topbar('安全防护', '', [
    '<span class="tag tag-info">今日下载 ' . number_format($todayDownloads) . '</span>',
    '<span class="tag tag-danger">今日拦截 ' . number_format($todayBlocked) . '</span>',
    '<span class="tag tag-mute">当前黑名单 ' . number_format($activeBans) . '</span>',
]);
admin_render_alerts();
?>

<!-- ===== Tab 切换 ===== -->
<div class="panel" style="padding:0;margin-bottom:16px;">
  <div class="sec-tabs">
    <a class="sec-tab <?= $tab === 'overview' ? 'active' : '' ?>" href="?tab=overview">防护概览</a>
    <a class="sec-tab <?= $tab === 'blacklist' ? 'active' : '' ?>" href="?tab=blacklist">黑名单管理</a>
    <a class="sec-tab <?= $tab === 'blocked' ? 'active' : '' ?>" href="?tab=blocked">拦截记录</a>
    <a class="sec-tab <?= $tab === 'settings' ? 'active' : '' ?>" href="?tab=settings">防护配置</a>
  </div>
</div>

<style>
.sec-tabs { display:flex; gap:0; border-bottom:1px solid var(--line); padding:0 4px; }
.sec-tab {
  padding:10px 18px; font-size:13px; font-weight:600;
  color:var(--muted); text-decoration:none;
  border-bottom:2px solid transparent;
  transition:all .15s;
  margin-bottom:-1px;
}
.sec-tab:hover { color:var(--text); }
.sec-tab.active { color:var(--accent); border-bottom-color:var(--accent); }
</style>

<?php if ($tab === 'overview'): ?>
<!-- ===== 概览统计卡片 ===== -->
<div class="stats">
  <div class="stat-card">
    <div class="label">今日下载次数</div>
    <div class="value"><?= number_format($todayDownloads) ?></div>
    <div class="delta">含已拦截请求</div>
  </div>
  <div class="stat-card">
    <div class="label">今日被拦截</div>
    <div class="value" style="color:var(--danger);"><?= number_format($todayBlocked) ?></div>
    <div class="delta">触发限流或黑名单</div>
  </div>
  <div class="stat-card">
    <div class="label">当前有效黑名单</div>
    <div class="value" style="color:var(--danger);"><?= number_format($activeBans) ?></div>
    <div class="delta">含临时 + 手动</div>
  </div>
  <div class="stat-card">
    <div class="label">防护状态</div>
    <div class="value" style="font-size:18px;color:<?= setting('security_enabled', '1') === '1' ? 'var(--ok)' : 'var(--muted)' ?>;">
      <?= setting('security_enabled', '1') === '1' ? '已启用' : '已关闭' ?>
    </div>
    <div class="delta"><?= setting('security_referer_check', '1') === '1' ? '防盗链开启' : '防盗链关闭' ?></div>
  </div>
</div>

<!-- 今日 Top IP -->
<div class="panel">
  <div class="hd"><h2>今日下载 Top 10 IP</h2></div>
  <div class="bd" style="padding:0;">
    <table class="tbl compact"><thead><tr>
      <th style="width:60px;">排名</th><th>IP 地址</th><th style="width:140px;">下载次数</th><th style="width:160px;">操作</th>
    </tr></thead><tbody>
    <?php if (!$topIps): ?>
      <tr><td colspan="4" class="empty-state">今日暂无下载记录</td></tr>
    <?php else: foreach ($topIps as $i => $r): ?>
      <tr>
        <td>#<?= $i + 1 ?></td>
        <td><code class="code-tag"><?= e($r['ip']) ?></code></td>
        <td><b style="color:#111;"><?= (int)$r['cnt'] ?></b> 次</td>
        <td><div class="row-act">
          <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('ban_add',{ip:'<?= e($r['ip']) ?>',reason:'后台从下载 Top 列表加入',minutes:60},'确定将 <?= e($r['ip']) ?> 加入黑名单 60 分钟？')">加入黑名单</button>
        </div></td>
      </tr>
    <?php endforeach; endif; ?>
    </tbody></table>
  </div>
</div>
<?php endif; // overview ?>


<?php if ($tab === 'blacklist'): ?>
<!-- ===== 黑名单管理 ===== -->
<div class="panel">
  <div class="hd">
    <h2>IP 黑名单</h2>
    <div class="op">
      <a class="btn btn-sm" href="?tab=blacklist">全部 (<?= number_format($blTotal) ?>)</a>
      <a class="btn btn-sm" href="?tab=blacklist&btype=temp">临时</a>
      <a class="btn btn-sm" href="?tab=blacklist&btype=manual">手动</a>
      <a class="btn btn-sm" href="#" onclick="if(confirm('立即清理已过期的临时黑名单？')){adminPost('cleanup');}return false;">清理过期</a>
    </div>
  </div>
  <div class="bd" style="border-bottom:1px solid var(--line);">
    <form method="post" style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;">
      <?= csrf_field() ?>
      <input type="hidden" name="_op" value="ban_add">
      <div class="field" style="flex:1;min-width:200px;"><label>IP 地址 <span style="color:#F04844">*</span></label>
        <input class="input" name="ip" placeholder="如 1.2.3.4 或 2001:db8::1" required></div>
      <div class="field" style="flex:2;min-width:240px;"><label>原因</label>
        <input class="input" name="reason" placeholder="如 恶意爬取" value="后台手动添加"></div>
      <div class="field" style="width:140px;"><label>屏蔽时长（分钟，0=永久）</label>
        <input class="input" name="minutes" type="number" min="0" value="0"></div>
      <button class="btn btn-primary" type="submit">加入黑名单</button>
    </form>
  </div>

  <form id="blBulkForm" method="post"><?= csrf_field() ?><input type="hidden" name="_op" value="bulk_unban">
    <?php admin_render_bulk_bar('bl', '确定解除选中 IP 的屏蔽？'); ?>
    <table class="tbl compact"><thead><tr>
      <th style="width:40px;"></th>
      <th style="width:180px;">IP 地址</th><th style="width:80px;">类型</th>
      <th>原因</th><th style="width:180px;">过期时间</th><th style="width:160px;">创建时间</th><th style="width:120px;">操作</th>
    </tr></thead><tbody>
    <?php foreach ($blacklist as $r):
        $isExpired = !empty($r['expires_at']) && strtotime($r['expires_at']) <= time();
    ?>
    <tr<?= $isExpired ? ' style="opacity:.5;"' : '' ?>>
      <td><input type="checkbox" name="ips[]" value="<?= e($r['ip']) ?>" class="blCheck" onchange="adminUpdateCount('bl')"></td>
      <td><code class="code-tag"><?= e($r['ip']) ?></code></td>
      <td><?= $r['type'] === 'manual'
                ? '<span class="tag tag-danger">手动</span>'
                : '<span class="tag tag-warn">临时</span>' ?></td>
      <td class="text-sm"><?= e($r['reason'] ?: '-') ?></td>
      <td class="text-muted text-sm">
        <?= $r['expires_at'] ? e($r['expires_at']) . ($isExpired ? ' <span class="tag tag-mute">已过期</span>' : '') : '<span class="tag tag-danger">永久</span>' ?>
      </td>
      <td class="text-muted text-sm"><?= e($r['created_at']) ?></td>
      <td><div class="row-act">
        <button class="btn btn-sm" type="button" onclick="adminPost('ban_remove',{ip:'<?= e($r['ip']) ?>'},'确定解除 <?= e($r['ip']) ?> 的屏蔽？')">解除</button>
      </div></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$blacklist): ?><tr><td colspan="7" class="empty-state">黑名单为空</td></tr><?php endif; ?>
    </tbody></table>
    <?= admin_paginate($blPage, (int)ceil($blTotal / $blPerPage), $blTotal, $blPerPage, ['tab'=>'blacklist','btype'=>$blType]) ?>
  </form>
</div>
<?php endif; // blacklist ?>


<?php if ($tab === 'blocked'): ?>
<!-- ===== 拦截记录 ===== -->
<div class="panel">
  <div class="hd"><h2>拦截记录（最近）</h2></div>
  <table class="tbl compact"><thead><tr>
    <th style="width:60px;">ID</th><th style="width:180px;">IP 地址</th><th style="width:100px;">动作</th>
    <th style="width:100px;">分钟桶</th><th style="width:80px;">计数</th><th style="width:180px;">拦截时间</th><th style="width:120px;">操作</th>
  </tr></thead><tbody>
  <?php foreach ($blockedLogs as $r): ?>
    <tr>
      <td>#<?= (int)$r['id'] ?></td>
      <td><code class="code-tag"><?= e($r['ip']) ?></code></td>
      <td><?= $r['action'] === 'download' ? '<span class="tag tag-info">下载</span>' : '<span class="tag tag-mute">图片</span>' ?></td>
      <td class="text-sm"><?= e($r['bucket_min']) ?></td>
      <td><b style="color:var(--danger);"><?= (int)$r['count'] ?></b></td>
      <td class="text-muted text-sm"><?= e($r['updated_at']) ?></td>
      <td><div class="row-act">
        <button class="btn btn-sm btn-danger" type="button" onclick="adminPost('ban_add',{ip:'<?= e($r['ip']) ?>',reason:'拦截记录加入永久黑名单',minutes:0},'确定将 <?= e($r['ip']) ?> 永久加入黑名单？')">永封</button>
      </div></td>
    </tr>
  <?php endforeach; ?>
  <?php if (!$blockedLogs): ?><tr><td colspan="7" class="empty-state">暂无拦截记录</td></tr><?php endif; ?>
  </tbody></table>
  <?= admin_paginate($bkPage, (int)ceil($bkTotal / $bkPerPage), $bkTotal, $bkPerPage, ['tab'=>'blocked']) ?>
</div>
<?php endif; // blocked ?>


<?php if ($tab === 'settings'): ?>
<!-- ===== 防护配置 ===== -->
<div class="panel">
  <div class="hd"><h2>防护配置</h2></div>
  <form method="post">
    <?= csrf_field() ?>
    <input type="hidden" name="_op" value="save_settings">
    <div class="bd">
      <div class="form-grid">
        <div class="field">
          <label>启用防护总开关</label>
          <select class="select" name="security_enabled">
            <option value="1" <?= setting('security_enabled', '1') === '1' ? 'selected' : '' ?>>启用（推荐）</option>
            <option value="0" <?= setting('security_enabled', '1') !== '1' ? 'selected' : '' ?>>关闭（仅诊断时用）</option>
          </select>
          <div class="hint">关闭后所有防护失效，download.php / file.php 直通</div>
        </div>
        <div class="field">
          <label>下载每分钟上限</label>
          <input class="input" type="number" name="security_download_rate_per_min" min="0" value="<?= e(setting('security_download_rate_per_min', '10')) ?>">
          <div class="hint">单 IP 每分钟最大下载次数（推荐 10）</div>
        </div>
        <div class="field">
          <label>下载每小时上限</label>
          <input class="input" type="number" name="security_download_rate_per_hour" min="0" value="<?= e(setting('security_download_rate_per_hour', '200')) ?>">
          <div class="hint">单 IP 每小时最大下载次数（推荐 200）</div>
        </div>
        <div class="field">
          <label>图片请求每分钟上限</label>
          <input class="input" type="number" name="security_file_rate_per_min" min="0" value="<?= e(setting('security_file_rate_per_min', '60')) ?>">
          <div class="hint">单 IP 每分钟最大图片代理次数（推荐 60，页面加载会同时拉几十张缩略图）</div>
        </div>
        <div class="field">
          <label>超频自动屏蔽时长（分钟）</label>
          <input class="input" type="number" name="security_auto_ban_minutes" min="0" value="<?= e(setting('security_auto_ban_minutes', '15')) ?>">
          <div class="hint">触发限流后自动加入临时黑名单的时长（0=不自动屏蔽，仅本次拦截）</div>
        </div>
        <div class="field">
          <label>下载日志保留天数</label>
          <input class="input" type="number" name="security_log_retention_days" min="1" value="<?= e(setting('security_log_retention_days', '30')) ?>">
          <div class="hint">cron_tick 自动清理超过此天数的下载日志（推荐 30）</div>
        </div>
        <div class="field">
          <label>防盗链 Referer 校验</label>
          <select class="select" name="security_referer_check">
            <option value="1" <?= setting('security_referer_check', '1') === '1' ? 'selected' : '' ?>>启用（推荐）</option>
            <option value="0" <?= setting('security_referer_check', '1') !== '1' ? 'selected' : '' ?>>关闭</option>
          </select>
          <div class="hint">仅对 download.php 生效，file.php 不校验（避免页面加载图片被误杀）</div>
        </div>
        <div class="field">
          <label>允许空 Referer</label>
          <select class="select" name="security_referer_allow_empty">
            <option value="1" <?= setting('security_referer_allow_empty', '1') === '1' ? 'selected' : '' ?>>允许（推荐，书签/分享可访问）</option>
            <option value="0" <?= setting('security_referer_allow_empty', '1') !== '1' ? 'selected' : '' ?>>拒绝（更严格，可能误伤）</option>
          </select>
          <div class="hint">浏览器直接打开下载链接时 Referer 为空</div>
        </div>
        <div class="field full">
          <label>可信代理 IP / CIDR（仅这些来源的 XFF 才被信任）</label>
          <input class="input" name="security_trusted_proxies" value="<?= e(setting('security_trusted_proxies', '')) ?>" placeholder="如 173.245.48.0/20, 103.21.244.0/22（Cloudflare）">
          <div class="hint">
            <b>留空 = 不信任任何 XFF，一律用 REMOTE_ADDR（最安全）</b><br>
            若站点在 Cloudflare/Nginx 反代后，填写反代 IP 段（CIDR，逗号分隔），来自这些 IP 的请求才会解析 X-Forwarded-For 取真实客户端 IP。<br>
            Cloudflare IP 段参考：<a href="https://www.cloudflare.com/ips/" target="_blank" rel="nofollow">https://www.cloudflare.com/ips/</a>
          </div>
        </div>
      </div>
    </div>
    <div class="form-footer">
      <a class="btn" href="#" onclick="if(confirm('为 download_logs 表添加索引（ip+wallpaper_id+created_at 和 created_at）。\n大表可能锁表几十秒，建议低峰期执行。继续？')){adminPost('ensure_indexes');}return false;">优化数据库索引</a>
      <button class="btn btn-primary" type="submit">保存配置</button>
    </div>
  </form>
</div>
<?php endif; // settings ?>

<?php
admin_render_bulk_js();
admin_render_foot();
