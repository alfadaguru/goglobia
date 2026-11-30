<?php @$SECURE or die('Access Denied!');
// Cron dashboard: every background job, its interval, last-run, due status, and a
// manual "Run now". Data comes from cron_registry() + the cron_heartbeat table.
require_once dirname(__DIR__, 3) . '/lib/cron_registry.php';
$jobs = function_exists('cron_registry') ? cron_registry() : [];

// last_run per key.
$lastRun = [];
try {
    foreach ((array) $db->select('cron_heartbeat', ['job_key', 'last_run_at']) as $r) {
        $lastRun[$r['job_key']] = $r['last_run_at'];
    }
} catch (\Throwable $e) { /* table self-heals on first tick */ }

$now = time();
$fmtAgo = function ($ts) use ($now) {
    if (!$ts) { return '—'; }
    $d = $now - strtotime($ts);
    if ($d < 0) { $d = 0; }
    if ($d < 60) { return $d . 's ago'; }
    if ($d < 3600) { return floor($d / 60) . 'm ago'; }
    if ($d < 86400) { return floor($d / 3600) . 'h ago'; }
    return floor($d / 86400) . 'd ago';
};
$fmtInt = function ($s) {
    if ($s % 86400 === 0) { return ($s / 86400) . 'd'; }
    if ($s % 3600 === 0) { return ($s / 3600) . 'h'; }
    if ($s % 60 === 0) { return ($s / 60) . 'm'; }
    return $s . 's';
};
$csrf = function_exists('CSRF') || class_exists('CSRF') ? CSRF::getToken() : '';
?>
<div class="container my-4">
<?php if (isset($_SESSION['message'])): ?>
    <div class="<?= $_SESSION['message']['type'] === 'success' ? 'alert-success' : 'alert-error' ?> mb-4">
        <span class="material-symbols-outlined"><?= $_SESSION['message']['type'] === 'success' ? 'check_circle' : 'error' ?></span>
        <div><?= htmlspecialchars((string) $_SESSION['message']['text'], ENT_QUOTES, 'UTF-8') ?></div>
    </div>
    <?php unset($_SESSION['message']); ?>
<?php endif; ?>

<div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap;">
    <h2 style="margin:0;font-size:20px;font-weight:700;">Cron Jobs</h2>
    <div style="font-size:13px;color:#64748b;">
        One endpoint drives all: <code style="background:#f1f5f9;padding:2px 6px;border-radius:4px;">* * * * * curl -s "<?= htmlspecialchars((string)($GLOBALS['app']['app_url'] ?? ''), ENT_QUOTES) ?>cron/run"</code>
    </div>
</div>

<div style="overflow-x:auto;border:1px solid #e2e8f0;border-radius:10px;">
<table style="width:100%;border-collapse:collapse;font-size:14px;min-width:760px;">
<thead>
<tr style="background:#f8fafc;text-align:left;">
    <th style="padding:10px 12px;">Job</th>
    <th style="padding:10px 12px;">Every</th>
    <th style="padding:10px 12px;">Last run</th>
    <th style="padding:10px 12px;">Status</th>
    <th style="padding:10px 12px;">Run</th>
</tr>
</thead>
<tbody>
<?php foreach ($jobs as $j):
    $key = $j['key'];
    $lr = $lastRun[$key] ?? null;
    $due = !$lr || (strtotime($lr) < ($now - (int) $j['interval']));
    if (empty($j['enabled'])) { $statLabel = 'off (opt-in)'; $statBg = '#f1f5f9'; $statFg = '#64748b'; }
    elseif (!empty($j['secret'])) { $statLabel = 'secret-gated'; $statBg = '#fef3c7'; $statFg = '#92400e'; }
    elseif ($due) { $statLabel = 'due'; $statBg = '#dcfce7'; $statFg = '#166534'; }
    else { $statLabel = 'idle'; $statBg = '#eef2ff'; $statFg = '#3730a3'; }
?>
<tr style="border-top:1px solid #e2e8f0;">
    <td style="padding:10px 12px;">
        <div style="font-weight:600;"><?= htmlspecialchars((string) $j['label'], ENT_QUOTES) ?></div>
        <div style="font-size:12px;color:#94a3b8;"><?= htmlspecialchars((string) $key, ENT_QUOTES) ?></div>
    </td>
    <td style="padding:10px 12px;white-space:nowrap;"><?= htmlspecialchars($fmtInt((int) $j['interval']), ENT_QUOTES) ?></td>
    <td style="padding:10px 12px;white-space:nowrap;"><?= htmlspecialchars($fmtAgo($lr), ENT_QUOTES) ?></td>
    <td style="padding:10px 12px;">
        <span style="display:inline-block;padding:2px 10px;border-radius:9999px;font-size:12px;font-weight:600;background:<?= $statBg ?>;color:<?= $statFg ?>;"><?= htmlspecialchars($statLabel, ENT_QUOTES) ?></span>
    </td>
    <td style="padding:10px 12px;">
        <form method="post" action="<?= root . admin ?>/reports/cron/run" style="margin:0;">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf, ENT_QUOTES) ?>">
            <input type="hidden" name="job_key" value="<?= htmlspecialchars((string) $key, ENT_QUOTES) ?>">
            <button type="submit" style="padding:5px 12px;border:1px solid #cbd5e1;border-radius:6px;background:#fff;cursor:pointer;font-size:13px;">Run now</button>
        </form>
    </td>
</tr>
<?php endforeach; ?>
</tbody>
</table>
</div>
<p style="font-size:12px;color:#94a3b8;margin-top:12px;">
    "Run now" forces this one job immediately (ignores its interval). The page-load self-tick and <code>/cron/run</code> run due jobs automatically. Secret-gated jobs run from here (admin-authenticated); over <code>/cron/run</code> they need the CRON_SECRET.
</p>
</div>
