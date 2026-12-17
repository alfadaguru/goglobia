<?php
// app/views/admin/crm/reports.php — Care CRM reporting dashboard (read-only).
// $rep set by the route (all fail-soft).
@$SECURE or die('Access Denied!');
$d = $rep ?? [];
$s = $d['summary'] ?? [];
$fmtH = fn($h) => $h === null ? '—' : ($h < 1 ? round($h * 60) . 'm' : round($h, 1) . 'h');
$fmtM = fn($m) => $m === null ? '—' : ($m >= 60 ? round($m / 60, 1) . 'h' : round($m) . 'm');
$kpi = function (string $label, string $val, string $sub = '') {
    return '<div class="border border-gray-100 rounded-xl p-4 bg-white">'
        . '<div class="text-2xl font-bold text-gray-900" style="font-variant-numeric:tabular-nums">' . htmlspecialchars($val) . '</div>'
        . '<div class="text-xs text-gray-500 mt-0.5">' . htmlspecialchars($label) . '</div>'
        . ($sub !== '' ? '<div class="text-[11px] text-gray-400 mt-0.5">' . htmlspecialchars($sub) . '</div>' : '')
        . '</div>';
};
?>
<div class="container my-4">
  <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <div class="flex items-center gap-3">
      <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">leaderboard</span></span>
      <div><h1 class="text-xl font-bold text-gray-900">CRM Reports</h1>
        <p class="text-sm text-gray-500 mt-0.5">Volume, response &amp; resolution times, SLA attainment and agent performance.</p></div>
    </div>
    <form method="get" action="<?= root.admin ?>/crm/reports" class="flex items-end gap-2">
      <label class="text-xs text-gray-500">From<input type="date" name="from" value="<?= htmlspecialchars((string)($d['from']??'')) ?>" class="block border border-gray-200 rounded-lg px-2 py-1.5 text-sm"></label>
      <label class="text-xs text-gray-500">To<input type="date" name="to" value="<?= htmlspecialchars((string)($d['to']??'')) ?>" class="block border border-gray-200 rounded-lg px-2 py-1.5 text-sm"></label>
      <button class="text-sm font-semibold px-3 py-2 rounded-lg text-white" style="background:#6D4AE0">Apply</button>
    </form>
  </div>

  <!-- KPI row -->
  <div class="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-7 gap-3 mb-6">
    <?= $kpi('Opened', (string)($s['opened'] ?? 0)) ?>
    <?= $kpi('Resolved', (string)($s['resolved'] ?? 0)) ?>
    <?= $kpi('Open now', (string)($s['open_now'] ?? 0), 'backlog') ?>
    <?= $kpi('Avg resolution', $fmtH($s['avg_resolution_h'] ?? null), 'median ' . $fmtH($s['median_resolution_h'] ?? null)) ?>
    <?= $kpi('Avg 1st response', $fmtM($s['avg_first_response_m'] ?? null)) ?>
    <?= $kpi('SLA attainment', ($s['sla_attainment_pct'] ?? null) === null ? '—' : $s['sla_attainment_pct'] . '%', ($s['sla_met'] ?? 0) . ' met / ' . ($s['sla_breached'] ?? 0) . ' missed') ?>
    <?= $kpi('CSAT', ($d['csat']['avg'] ?? null) === null ? '—' : ($d['csat']['avg'] . '/5'), (($d['csat']['satisfied_pct'] ?? null) === null ? '' : $d['csat']['satisfied_pct'] . '% satisfied · ') . (int)($d['csat']['responses'] ?? 0) . ' responses') ?>
  </div>

  <!-- Trend chart -->
  <div class="border border-gray-100 rounded-xl p-5 bg-white mb-6">
    <div class="flex items-center justify-between mb-3">
      <h2 class="text-sm font-semibold text-gray-900">Opened vs resolved</h2>
      <div class="text-xs text-gray-400"><span style="color:#6D4AE0">■</span> opened &nbsp; <span style="color:#1F9D6B">■</span> resolved</div>
    </div>
    <canvas id="crmTrend" height="90" style="width:100%"></canvas>
  </div>

  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <!-- By channel -->
    <div class="border border-gray-100 rounded-xl p-5 bg-white">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">By channel</h2>
      <?php if (empty($d['by_channel'])): ?><div class="text-sm text-gray-400">No cases in this window.</div>
      <?php else: $max = max(array_map(fn($r)=>$r['total'], $d['by_channel'])) ?: 1; foreach ($d['by_channel'] as $c): ?>
        <div class="mb-2">
          <div class="flex justify-between text-xs mb-0.5"><span class="text-gray-700"><?= htmlspecialchars($c['channel']) ?></span><span class="text-gray-400"><?= (int)$c['total'] ?> total · <?= (int)$c['open'] ?> open</span></div>
          <div class="h-2 rounded bg-gray-100 overflow-hidden"><div class="h-2 rounded" style="width:<?= round(100*$c['total']/$max) ?>%;background:#6D4AE0"></div></div>
        </div>
      <?php endforeach; endif; ?>
    </div>

    <!-- By agent -->
    <div class="border border-gray-100 rounded-xl p-5 bg-white">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">Agent performance (resolved)</h2>
      <?php if (empty($d['by_agent'])): ?><div class="text-sm text-gray-400">No resolutions in this window.</div>
      <?php else: ?>
        <table class="w-full text-sm"><thead><tr class="text-left text-[11px] uppercase tracking-wide text-gray-400"><th class="pb-1">Agent</th><th class="pb-1 text-right">Resolved</th><th class="pb-1 text-right">Avg time</th></tr></thead><tbody>
        <?php foreach ($d['by_agent'] as $a): ?>
          <tr class="border-t border-gray-50"><td class="py-1.5 text-gray-800"><?= htmlspecialchars($a['name']) ?></td>
            <td class="py-1.5 text-right" style="font-variant-numeric:tabular-nums"><?= (int)$a['resolved'] ?></td>
            <td class="py-1.5 text-right text-gray-500" style="font-variant-numeric:tabular-nums"><?= $fmtH($a['avg_resolution_h'] ?? null) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
      <?php endif; ?>
    </div>
  </div>

  <p class="text-xs text-gray-400 mt-5">Window <?= htmlspecialchars((string)($d['from']??'')) ?> → <?= htmlspecialchars((string)($d['to']??'')) ?>. Figures computed live from cases, participant trail and tickets.</p>
</div>

<script>
(function () {
  var data = <?= json_encode(array_map(fn($r)=>['d'=>substr($r['date'],5),'o'=>(int)$r['opened'],'r'=>(int)$r['resolved']], $d['trend'] ?? []), JSON_UNESCAPED_SLASHES) ?>;
  var cv = document.getElementById('crmTrend'); if (!cv || !data.length) return;
  function draw() {
    var dpr = window.devicePixelRatio || 1, w = cv.clientWidth, h = 90;
    cv.width = w * dpr; cv.height = h * dpr; var x = cv.getContext('2d'); x.scale(dpr, dpr);
    x.clearRect(0,0,w,h);
    var pad = 4, max = 1; data.forEach(function(p){ max = Math.max(max, p.o, p.r); });
    var n = data.length, bw = (w - pad*2) / n;
    function bars(key, color, off){
      x.fillStyle = color;
      data.forEach(function(p, i){
        var val = p[key], bh = (h - 16) * (val / max);
        x.fillRect(pad + i*bw + off, h - 10 - bh, Math.max(1, bw/2 - 1), bh);
      });
    }
    bars('o', '#6D4AE0', 0);
    bars('r', '#1F9D6B', bw/2);
    // sparse x labels
    x.fillStyle = '#9aa0a6'; x.font = '9px ui-monospace,monospace'; x.textAlign='center';
    var step = Math.ceil(n/8);
    data.forEach(function(p,i){ if(i%step===0){ x.fillText(p.d, pad + i*bw + bw/2, h-1); } });
  }
  draw(); window.addEventListener('resize', draw);
})();
</script>
