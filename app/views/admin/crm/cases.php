<?php
// app/views/admin/crm/cases.php — the unified CASE tracking screen.
// Every conversation (any channel) as a Case: who the customer is, the channel,
// the owner, status, and response/resolution timing. Plus a MERGE tool to fold
// duplicate/related cases (an email + ticket + chat, or a split WhatsApp number)
// into one tracked conversation. $crmCases from the route.
@$SECURE or die('Access Denied!');
$d = $crmCases ?? ['cases' => [], 'counts' => [], 'filter' => 'all', 'q' => '', 'can_merge' => false, 'csrf' => ''];
$cases  = $d['cases'] ?? [];
$counts = $d['counts'] ?? [];
$cur    = $d['filter'] ?? 'all';
$csrf   = (string) ($d['csrf'] ?? '');

$originMeta = [
    'ticket' => ['confirmation_number', 'Ticket', '#4338CA', '#EEF2FF'],
    'email'  => ['mail', 'Email', '#047857', '#ECFDF5'],
    'chat'   => ['forum', 'Chat', '#B45309', '#FEF3C7'],
];
$statusMeta = [
    'open' => ['#1D4ED8', '#DBEAFE'], 'pending' => ['#A16207', '#FEF9C3'],
    'resolved' => ['#15803D', '#DCFCE7'], 'closed' => ['#475569', '#F1F5F9'],
];
$prioMeta = ['urgent' => ['#B91C1C', '#FEE2E2'], 'high' => ['#C2410C', '#FFEDD5'], 'normal' => ['#475569', '#F1F5F9'], 'low' => ['#94A3B8', '#F8FAFC']];
$fmtMins = function ($m) {
    if ($m === null) return '—';
    if ($m < 60) return $m . 'm';
    if ($m < 1440) return round($m / 60, 1) . 'h';
    return round($m / 1440, 1) . 'd';
};
$tabs = [
    'all' => 'All', 'open' => 'Open', 'pending' => 'Pending', 'resolved' => 'Resolved',
    'closed' => 'Closed', 'unassigned' => 'Unassigned', 'mine' => 'Mine',
];
?>
<div class="container my-4" style="max-width:1140px">
  <div class="mb-4 flex items-center justify-between gap-3 flex-wrap">
    <div class="flex items-center gap-3">
      <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EEF2FF"><span class="material-symbols-outlined" style="color:#4338CA">folder_shared</span></span>
      <div>
        <h1 class="text-xl font-bold text-gray-900">Cases</h1>
        <p class="text-sm text-gray-500 mt-0.5">Every conversation tracked — who handled it, who solved it, and how fast. Select cases to merge duplicates into one.</p>
      </div>
    </div>
    <form method="get" action="<?= root.admin ?>/crm/cases" class="flex gap-2">
      <input type="hidden" name="filter" value="<?= htmlspecialchars($cur) ?>">
      <input name="q" value="<?= htmlspecialchars((string) $d['q']) ?>" placeholder="Search case, customer, invoice…" class="border border-gray-200 rounded-lg px-3 py-2 text-sm w-60">
      <button class="text-sm px-3 py-2 rounded-lg border border-gray-200 text-gray-700">Search</button>
    </form>
  </div>

  <!-- status filters -->
  <div class="flex flex-wrap gap-2 mb-4">
    <?php foreach ($tabs as $key => $label): $on = $cur === $key; $n = $counts[$key] ?? null; ?>
      <a href="<?= root.admin ?>/crm/cases?filter=<?= urlencode($key) ?><?= $d['q'] !== '' ? '&q=' . urlencode((string) $d['q']) : '' ?>"
         class="inline-flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border transition <?= $on ? 'text-white border-transparent' : 'bg-white text-gray-600 border-gray-200 hover:border-indigo-300' ?>"
         style="<?= $on ? 'background:#4338CA' : '' ?>">
        <?= htmlspecialchars($label) ?>
        <?php if ($n !== null): ?><span class="<?= $on ? 'bg-white/25' : 'bg-gray-100 text-gray-600' ?> rounded-full px-1.5" style="font-variant-numeric:tabular-nums"><?= (int) $n ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>

  <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
    <div class="overflow-x-auto">
      <table class="w-full text-sm" style="min-width:860px">
        <thead>
          <tr class="text-left text-[10px] uppercase tracking-wide text-gray-400 bg-gray-50">
            <?php if (!empty($d['can_merge'])): ?><th class="py-2.5 px-3 w-8"></th><?php endif; ?>
            <th class="py-2.5 px-3">Case</th><th class="py-2.5 px-3">Customer</th>
            <th class="py-2.5 px-3">Channel</th><th class="py-2.5 px-3">Status</th>
            <th class="py-2.5 px-3">Owner</th><th class="py-2.5 px-3 text-right">1st response</th>
            <th class="py-2.5 px-3 text-right">Resolved in</th><th class="py-2.5 px-3 text-right">Created</th>
          </tr>
        </thead>
        <tbody>
        <?php if (empty($cases)): ?>
          <tr><td colspan="9" class="py-10 text-center text-gray-400">No cases in this view.</td></tr>
        <?php else: foreach ($cases as $c):
          $om = $originMeta[$c['origin']] ?? ['chat_bubble', ucfirst((string) $c['origin']), '#475569', '#F1F5F9'];
          $sm = $statusMeta[$c['status']] ?? ['#475569', '#F1F5F9'];
          $pm = $prioMeta[$c['priority']] ?? $prioMeta['normal'];
          $cust = trim((string) ($c['contact_name'] ?? '')) ?: ((string) ($c['contact_email'] ?? '') ?: '—');
        ?>
          <tr class="border-t border-gray-50 hover:bg-indigo-50/30">
            <?php if (!empty($d['can_merge'])): ?>
              <td class="py-2.5 px-3"><input type="checkbox" class="crm-mc" value="<?= htmlspecialchars((string) $c['case_ref']) ?>" data-label="<?= htmlspecialchars($cust . ' · ' . $c['case_ref']) ?>"></td>
            <?php endif; ?>
            <td class="py-2.5 px-3">
              <a href="<?= htmlspecialchars((string) $c['url']) ?>" class="font-mono text-xs text-indigo-700 font-semibold"><?= htmlspecialchars((string) $c['case_ref']) ?></a>
              <?php if (!empty($c['subject'])): ?><div class="text-[11px] text-gray-400 truncate" style="max-width:220px"><?= htmlspecialchars(mb_strimwidth((string) $c['subject'], 0, 44, '…')) ?></div><?php endif; ?>
              <?php foreach (($c['tags'] ?? []) as $tg): ?><span class="text-[9px] text-gray-600 bg-gray-100 rounded px-1 mr-0.5"><?= htmlspecialchars($tg) ?></span><?php endforeach; ?>
            </td>
            <td class="py-2.5 px-3">
              <div class="text-gray-800 font-medium truncate" style="max-width:170px"><?= htmlspecialchars($cust) ?></div>
              <?php if (!empty($c['booking_invoice'])): ?><div class="text-[11px] text-gray-400"><span class="material-symbols-outlined align-middle" style="font-size:12px">receipt_long</span> <?= htmlspecialchars((string) $c['booking_invoice']) ?></div><?php endif; ?>
            </td>
            <td class="py-2.5 px-3"><span class="inline-flex items-center gap-1 text-[10px] font-semibold uppercase rounded px-1.5 py-0.5" style="color:<?= $om[2] ?>;background:<?= $om[3] ?>"><span class="material-symbols-outlined" style="font-size:12px"><?= $om[0] ?></span><?= htmlspecialchars((string) $om[1]) ?></span></td>
            <td class="py-2.5 px-3">
              <span class="text-[10px] font-semibold uppercase rounded px-1.5 py-0.5" style="color:<?= $sm[0] ?>;background:<?= $sm[1] ?>"><?= htmlspecialchars((string) $c['status']) ?></span>
              <span class="text-[9px] font-semibold uppercase rounded px-1 ml-0.5" style="color:<?= $pm[0] ?>;background:<?= $pm[1] ?>"><?= htmlspecialchars((string) $c['priority']) ?></span>
            </td>
            <td class="py-2.5 px-3"><?= !empty($c['owner_staff_id']) ? '<span class="text-[11px] text-gray-600">assigned</span>' : '<span class="text-[11px] text-orange-500">—</span>' ?></td>
            <td class="py-2.5 px-3 text-right text-gray-600" style="font-variant-numeric:tabular-nums"><?= htmlspecialchars($fmtMins($c['response_mins'])) ?></td>
            <td class="py-2.5 px-3 text-right text-gray-600" style="font-variant-numeric:tabular-nums"><?= htmlspecialchars($fmtMins($c['resolution_mins'])) ?></td>
            <td class="py-2.5 px-3 text-right text-[11px] text-gray-400"><?= htmlspecialchars((string) ($c['created_at'] ?? '')) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
  <p class="text-xs text-gray-400 mt-3">First-response &amp; resolution times computed from the case participant trail. Showing up to 300 cases.</p>
</div>

<?php if (!empty($d['can_merge'])): ?>
<!-- Merge bar -->
<div id="crm-mergebar" class="fixed bottom-4 left-1/2 -translate-x-1/2 bg-gray-900 text-white rounded-xl shadow-lg px-4 py-2.5 flex items-center gap-3 text-sm" style="display:none;z-index:60">
  <span id="crm-mergen">0 selected</span>
  <button id="crm-merge-go" class="font-semibold px-3 py-1 rounded-lg" style="background:#6D28D9">Merge into one case…</button>
  <button id="crm-merge-clear" class="text-white/50 hover:text-white">✕</button>
</div>
<script>
  (function () {
    var bar = document.getElementById('crm-mergebar'), n = document.getElementById('crm-mergen');
    function sel() { return [].slice.call(document.querySelectorAll('.crm-mc:checked')); }
    function refresh() { var s = sel(); n.textContent = s.length + ' selected'; bar.style.display = s.length >= 2 ? 'flex' : 'none'; }
    document.querySelectorAll('.crm-mc').forEach(function (c) { c.addEventListener('change', refresh); });
    document.getElementById('crm-merge-clear').addEventListener('click', function () { sel().forEach(function (c) { c.checked = false; }); refresh(); });
    document.getElementById('crm-merge-go').addEventListener('click', function () {
      var s = sel(); if (s.length < 2) return;
      var opts = s.map(function (c, i) { return (i + 1) + '. ' + c.getAttribute('data-label'); }).join('\n');
      var pick = prompt('Merge these ' + s.length + ' cases into ONE conversation.\nWhich one should be KEPT as the survivor? Enter its number:\n\n' + opts, '1');
      if (pick === null) return;
      var idx = parseInt(pick, 10) - 1;
      if (isNaN(idx) || idx < 0 || idx >= s.length) { alert('Enter a number from 1 to ' + s.length + '.'); return; }
      var survivor = s[idx].value;
      var losers = s.filter(function (_, i) { return i !== idx; }).map(function (c) { return c.value; });
      if (!confirm('Keep ' + survivor + ' and fold ' + losers.length + ' case(s) into it? The others will be closed.')) return;
      var fd = new URLSearchParams();
      fd.append('csrf_token', '<?= htmlspecialchars($csrf) ?>'); fd.append('survivor', survivor); fd.append('losers', losers.join(','));
      fetch('<?= root.admin ?>/crm/cases/merge', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: fd.toString() })
        .then(function (r) { return r.json(); })
        .then(function (j) { alert(j.message || (j.ok ? 'Merged.' : 'Could not merge.')); if (j.ok) location.reload(); })
        .catch(function () { alert('Network error — try again.'); });
    });
  })();
</script>
<?php endif; ?>
