<?php
// app/views/admin/crm/inbox.php — professional CONVERSATION inbox.
// One row per customer-contact (WhatsApp number / email / registered user) rolling
// up all their tickets + emails + chats into a single thread. Shows invoice/task,
// Case ID, and an inline reply so agents respond without leaving the queue.
@$SECURE or die('Access Denied!');
$d = $crmInbox ?? ['convos' => [], 'counts' => [], 'filter' => 'all', 'me' => '', 'can_edit' => false];
$convos = $d['convos'] ?? [];
$counts = $d['counts'] ?? ['tickets' => 0, 'emails' => 0, 'chats' => 0, 'breaching' => 0];
$cur    = $d['filter'] ?? 'all';
$csrf   = (string) ($d['csrf'] ?? '');

$chanMeta = [
    'ticket'   => ['icon' => 'confirmation_number', 'label' => 'Ticket',   'bg' => '#EEF2FF', 'fg' => '#4338CA'],
    'email'    => ['icon' => 'mail',                'label' => 'Email',    'bg' => '#ECFDF5', 'fg' => '#047857'],
    'chat'     => ['icon' => 'forum',               'label' => 'Chat',     'bg' => '#FEF3C7', 'fg' => '#B45309'],
    'web'      => ['icon' => 'language',             'label' => 'Web',      'bg' => '#FEF3C7', 'fg' => '#B45309'],
    'whatsapp' => ['icon' => 'chat',                'label' => 'WhatsApp', 'bg' => '#DCFCE7', 'fg' => '#15803D'],
    'telegram' => ['icon' => 'send',                'label' => 'Telegram', 'bg' => '#E0F2FE', 'fg' => '#0369A1'],
    'messenger'=> ['icon' => 'forum',               'label' => 'Messenger','bg' => '#EDE9FE', 'fg' => '#6D28D9'],
];
$prioMeta   = ['urgent' => ['#FEE2E2', '#B91C1C'], 'high' => ['#FFEDD5', '#C2410C'], 'normal' => ['#F1F5F9', '#475569'], 'low' => ['#F8FAFC', '#94A3B8']];
$statusMeta = ['open' => ['#DBEAFE', '#1D4ED8'], 'in progress' => ['#FEF9C3', '#A16207'], 'waiting' => ['#F3E8FF', '#7E22CE'], 'needs human' => ['#FEE2E2', '#B91C1C']];
$initials = function (string $s): string {
    $p = preg_split('/[\s@._+-]+/', trim($s), -1, PREG_SPLIT_NO_EMPTY);
    return strtoupper(($p[0][0] ?? '?') . ($p[1][0] ?? ''));
};
$ago = function (string $ts): string {
    $t = $ts !== '' ? strtotime($ts) : 0; if (!$t) return '';
    $s = max(0, time() - $t);
    return $s < 60 ? $s.'s' : ($s < 3600 ? floor($s/60).'m' : ($s < 86400 ? floor($s/3600).'h' : floor($s/86400).'d'));
};
$tabs = [
    'all'        => ['All', array_sum([$counts['tickets'] ?? 0, $counts['emails'] ?? 0, $counts['chats'] ?? 0])],
    'tickets'    => ['Tickets', $counts['tickets'] ?? 0],
    'emails'     => ['Emails', $counts['emails'] ?? 0],
    'chats'      => ['Chat hand-offs', $counts['chats'] ?? 0],
    'unassigned' => ['Unassigned', null],
    'mine'       => ['Mine', null],
    'breaching'  => ['SLA breaching', $counts['breaching'] ?? 0],
];
?>
<div class="container my-4" style="max-width:1120px">
  <div class="mb-4 flex items-center justify-between gap-3 flex-wrap">
    <div class="flex items-center gap-3">
      <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">inbox</span></span>
      <div>
        <h1 class="text-xl font-bold text-gray-900">Care Inbox</h1>
        <p class="text-sm text-gray-500 mt-0.5">One conversation per customer — tickets, emails &amp; chats grouped, each tracked by Case&nbsp;ID.</p>
      </div>
    </div>
    <!-- quick search by customer -->
    <input id="crm-q" type="search" placeholder="Filter by name, email, phone, case…" class="border border-gray-200 rounded-lg px-3 py-2 text-sm w-64" oninput="crmFilterRows(this.value)">
  </div>

  <!-- Filters -->
  <div class="flex flex-wrap gap-2 mb-4">
    <?php foreach ($tabs as $key => [$label, $n]): $on = $cur === $key; ?>
      <a href="<?= root.admin ?>/crm/inbox?filter=<?= urlencode($key) ?>"
         class="inline-flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-full border transition <?= $on ? 'text-white border-transparent' : 'bg-white text-gray-600 border-gray-200 hover:border-violet-300' ?>"
         style="<?= $on ? 'background:#6D28D9' : '' ?>">
        <?= htmlspecialchars($label) ?>
        <?php if ($n !== null): ?><span class="<?= $on ? 'bg-white/25' : 'bg-gray-100 text-gray-600' ?> rounded-full px-1.5" style="font-variant-numeric:tabular-nums"><?= (int) $n ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </div>

  <!-- Saved views: a staff member's named filters -->
  <?php $savedViews = $d['saved_views'] ?? []; if (!empty($savedViews) || ($cur !== 'all' && !empty($d['can_edit']))): ?>
  <div class="flex flex-wrap items-center gap-2 mb-4 text-xs">
    <?php if (!empty($savedViews)): ?><span class="text-gray-400">Saved:</span><?php endif; ?>
    <?php foreach ($savedViews as $v): ?>
      <span class="inline-flex items-center gap-1 bg-gray-100 rounded-full pl-2.5 pr-1 py-0.5">
        <a href="<?= root.admin ?>/crm/inbox?filter=<?= urlencode((string) $v['filter']) ?>" class="text-gray-700 hover:text-violet-700"><?= htmlspecialchars((string) $v['name']) ?></a>
        <?php if (!empty($d['can_edit'])): ?>
        <form method="post" action="<?= root.admin ?>/crm/inbox/view/delete" class="inline" onsubmit="return confirm('Delete saved view?')">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
          <button class="text-gray-400 hover:text-red-600" title="Delete view">&times;</button>
        </form>
        <?php endif; ?>
      </span>
    <?php endforeach; ?>
    <?php if ($cur !== 'all' && !empty($d['can_edit'])): ?>
      <form method="post" action="<?= root.admin ?>/crm/inbox/view/save" class="inline-flex items-center gap-1">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="filter" value="<?= htmlspecialchars($cur) ?>">
        <input name="name" placeholder="name this view" maxlength="80" class="border border-gray-200 rounded-full px-2 py-0.5 text-xs w-32" required>
        <button class="text-violet-600 hover:underline">★ Save view</button>
      </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="bg-white border border-gray-100 rounded-xl overflow-hidden" id="crm-list">
    <?php if (empty($convos)): ?>
      <div class="p-10 text-center">
        <span class="material-symbols-outlined text-gray-300" style="font-size:40px">check_circle</span>
        <p class="text-sm text-gray-500 mt-2">Nothing in this view — the queue is clear.</p>
      </div>
    <?php else: foreach ($convos as $g):
      $cust  = $g['customer'] ?? [];
      $name  = trim((string) ($cust['name'] ?? '')) ?: ((string) ($cust['email'] ?? '') ?: 'Unknown customer');
      $pm    = $prioMeta[$g['priority']] ?? $prioMeta['normal'];
      $sm    = $statusMeta[$g['status']] ?? ['#F1F5F9', '#475569'];
      $bk    = $g['booking'] ?? [];
      $tags  = $d['row_tags'][$g['primary_case']] ?? [];
      $primaryChan = $g['channels'][0] ?? 'chat';
      $pcm = $chanMeta[$primaryChan] ?? ['icon' => 'chat_bubble', 'bg' => '#F1F5F9', 'fg' => '#475569'];
      // searchable haystack
      $hay = strtolower(trim($name . ' ' . ($cust['email'] ?? '') . ' ' . ($cust['phone'] ?? '') . ' ' . ($g['primary_case'] ?? '') . ' ' . ($bk['invoice'] ?? '')));
      $isEmail = in_array('email', $g['types'], true);
      $replyTo = (string) ($cust['email'] ?? '');
    ?>
      <div class="crm-row border-b border-gray-50 last:border-0" data-hay="<?= htmlspecialchars($hay) ?>">
        <div class="flex items-start gap-3 px-4 py-3.5 hover:bg-violet-50/30 transition">
          <?php if (!empty($d['can_edit']) && !empty($g['primary_case'])): ?>
            <input type="checkbox" class="crm-bulk-cb mt-3 flex-shrink-0" value="<?= htmlspecialchars((string) $g['primary_case']) ?>" onclick="event.stopPropagation()">
          <?php endif; ?>
          <span class="flex-shrink-0 w-9 h-9 rounded-full flex items-center justify-center text-[11px] font-bold mt-0.5" style="background:<?= $pcm['bg'] ?>;color:<?= $pcm['fg'] ?>"><?= htmlspecialchars($initials($name)) ?></span>

          <a href="<?= htmlspecialchars((string) $g['primary_url']) ?>" class="min-w-0 flex-1 block">
            <!-- customer + channels + case id -->
            <div class="flex items-center gap-2 flex-wrap">
              <span class="text-sm font-semibold text-gray-900 truncate"><?= htmlspecialchars($name) ?></span>
              <?php foreach ($g['channels'] as $ch): $c = $chanMeta[$ch] ?? null; if (!$c) continue; ?>
                <span class="inline-flex items-center gap-0.5 text-[10px] font-semibold uppercase rounded px-1.5 py-0.5" style="background:<?= $c['bg'] ?>;color:<?= $c['fg'] ?>">
                  <span class="material-symbols-outlined" style="font-size:12px"><?= $c['icon'] ?></span><?= htmlspecialchars($c['label']) ?>
                </span>
              <?php endforeach; ?>
              <?php if ((int) $g['count'] > 1): ?><span class="text-[10px] text-gray-500 bg-gray-100 rounded-full px-1.5">· <?= (int) $g['count'] ?> touchpoints</span><?php endif; ?>
              <?php if (!empty($g['primary_case'])): ?><span class="text-[10px] font-mono text-violet-700 bg-violet-50 rounded px-1.5 py-0.5" title="Case ID"><?= htmlspecialchars((string) $g['primary_case']) ?></span><?php endif; ?>
              <?php foreach ($tags as $tg): ?><span class="text-[10px] text-gray-600 bg-gray-100 rounded-full px-1.5 py-0.5"><?= htmlspecialchars($tg) ?></span><?php endforeach; ?>
            </div>
            <!-- latest message -->
            <div class="text-sm text-gray-700 truncate mt-0.5"><?= htmlspecialchars(mb_strimwidth((string) ($g['latest_summary'] ?? ''), 0, 115, '…')) ?></div>
            <!-- identity + task/invoice -->
            <div class="flex items-center gap-x-3 flex-wrap text-[11px] text-gray-400 mt-1">
              <?php if (!empty($cust['email'])): ?><span class="inline-flex items-center gap-1"><span class="material-symbols-outlined" style="font-size:12px">mail</span><?= htmlspecialchars((string) $cust['email']) ?></span><?php endif; ?>
              <?php if (!empty($cust['phone'])): ?><span class="inline-flex items-center gap-1"><span class="material-symbols-outlined" style="font-size:12px">call</span><?= htmlspecialchars((string) $cust['phone']) ?></span><?php endif; ?>
              <?php if (!empty($bk['invoice'])): ?>
                <span class="inline-flex items-center gap-1 text-gray-600"><span class="material-symbols-outlined" style="font-size:12px">receipt_long</span><?= htmlspecialchars((string) $bk['invoice']) ?> · <?= htmlspecialchars((string) ($bk['module'] ?? '')) ?> <span class="rounded px-1" style="background:#F1F5F9"><?= htmlspecialchars((string) ($bk['booking_status'] ?? '')) ?></span></span>
              <?php endif; ?>
            </div>
          </a>

          <!-- right rail -->
          <div class="flex flex-col items-end gap-1 flex-shrink-0 text-right">
            <span class="text-[10px] text-gray-400"><?= htmlspecialchars($ago((string) ($g['latest_at'] ?? ''))) ?></span>
            <span class="text-[10px] font-semibold uppercase rounded px-1.5 py-0.5" style="background:<?= $sm[0] ?>;color:<?= $sm[1] ?>"><?= htmlspecialchars((string) $g['status']) ?></span>
            <div class="flex items-center gap-1">
              <?php if (!empty($g['sla_breached'])): ?><span class="text-[10px] font-bold text-red-600 bg-red-50 rounded px-1.5 py-0.5">SLA</span><?php endif; ?>
              <span class="text-[10px] font-semibold uppercase rounded px-1.5 py-0.5" style="background:<?= $pm[0] ?>;color:<?= $pm[1] ?>"><?= htmlspecialchars((string) $g['priority']) ?></span>
            </div>
            <span class="text-[10px] <?= empty($g['assignee']) ? 'text-orange-500' : 'text-gray-500' ?>"><?= empty($g['assignee']) ? 'unassigned' : 'assigned' ?></span>
            <?php if (!empty($d['can_email']) && $isEmail && $replyTo !== '' && !empty($g['primary_case'])): ?>
              <button type="button" class="text-[11px] font-semibold text-violet-700 hover:underline mt-0.5" onclick="crmToggleReply('<?= htmlspecialchars((string) $g['primary_case']) ?>')">Reply</button>
            <?php endif; ?>
          </div>
        </div>

        <!-- inline reply (email conversations) -->
        <?php if (!empty($d['can_email']) && $isEmail && $replyTo !== '' && !empty($g['primary_case'])): ?>
          <div id="reply-<?= htmlspecialchars((string) $g['primary_case']) ?>" class="px-4 pb-3.5 pl-16" style="display:none">
            <form onsubmit="return crmSendReply(event, '<?= htmlspecialchars((string) $g['primary_case']) ?>', '<?= htmlspecialchars($replyTo) ?>')">
              <textarea rows="2" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm" placeholder="Reply to <?= htmlspecialchars($replyTo) ?>…" required></textarea>
              <div class="flex items-center gap-2 mt-1.5">
                <button class="text-xs font-semibold text-white px-3 py-1.5 rounded-lg" style="background:#6D28D9">Send reply</button>
                <span class="text-[11px] text-gray-400">Sends from the shared mailbox · tracked on <?= htmlspecialchars((string) $g['primary_case']) ?></span>
              </div>
            </form>
          </div>
        <?php endif; ?>
      </div>
    <?php endforeach; endif; ?>
  </div>

  <p class="text-xs text-gray-400 mt-3">Showing real customer conversations — bot-only chat sessions are excluded; one row per customer-contact.</p>
</div>

<?php if (!empty($d['can_edit'])): ?>
<!-- Bulk action bar (appears when conversations are selected) -->
<div id="crm-bulkbar" class="fixed bottom-4 left-1/2 -translate-x-1/2 bg-gray-900 text-white rounded-xl shadow-lg px-4 py-2.5 flex items-center gap-3 text-sm" style="display:none;z-index:60">
  <span id="crm-bulkn">0 selected</span>
  <button data-act="assign_me" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Assign to me</button>
  <button data-act="resolve" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Resolve</button>
  <button data-act="close" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Close</button>
  <button id="crm-bulk-clear" class="text-white/50 hover:text-white">&times;</button>
</div>
<?php endif; ?>

<script>
  // Instant client-side filter across the loaded conversations.
  function crmFilterRows(q) {
    q = (q || '').toLowerCase().trim();
    document.querySelectorAll('#crm-list .crm-row').forEach(function (r) {
      r.style.display = (!q || (r.getAttribute('data-hay') || '').indexOf(q) !== -1) ? '' : 'none';
    });
  }
  // Bulk actions over selected conversations (by primary case_ref).
  (function () {
    var bar = document.getElementById('crm-bulkbar'); if (!bar) return;
    var nEl = document.getElementById('crm-bulkn');
    function selected() { return [].slice.call(document.querySelectorAll('.crm-bulk-cb:checked')).map(function (c) { return c.value; }); }
    function refresh() { var s = selected(); nEl.textContent = s.length + ' selected'; bar.style.display = s.length ? 'flex' : 'none'; }
    document.querySelectorAll('.crm-bulk-cb').forEach(function (c) { c.addEventListener('change', refresh); });
    var clr = document.getElementById('crm-bulk-clear');
    if (clr) clr.addEventListener('click', function () { document.querySelectorAll('.crm-bulk-cb:checked').forEach(function (c) { c.checked = false; }); refresh(); });
    document.querySelectorAll('.crm-bulk-act').forEach(function (b) {
      b.addEventListener('click', function () {
        var refs = selected(); if (!refs.length) return;
        var act = b.getAttribute('data-act');
        if (act === 'close' && !confirm('Close ' + refs.length + ' conversation(s)?')) return;
        b.disabled = true;
        var fd = new URLSearchParams();
        fd.append('csrf_token', '<?= htmlspecialchars($csrf) ?>'); fd.append('action', act); fd.append('case_refs', refs.join(','));
        fetch('<?= root.admin ?>/crm/inbox/bulk', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: fd.toString() })
          .then(function (r) { return r.json(); })
          .then(function (j) { if (j.ok || j.done) { location.reload(); } else { alert(j.message || 'Bulk action failed.'); b.disabled = false; } })
          .catch(function () { alert('Network error.'); b.disabled = false; });
      });
    });
  })();
  function crmToggleReply(id) {
    var el = document.getElementById('reply-' + id);
    if (el) el.style.display = el.style.display === 'none' ? 'block' : 'none';
  }
  function crmSendReply(ev, caseRef, to) {
    ev.preventDefault();
    var form = ev.target, body = form.querySelector('textarea').value.trim();
    if (!body) return false;
    var btn = form.querySelector('button'); btn.disabled = true; btn.textContent = 'Sending…';
    var fd = new URLSearchParams();
    fd.append('csrf_token', '<?= htmlspecialchars($csrf) ?>'); fd.append('case_ref', caseRef); fd.append('to', to); fd.append('body', body);
    fetch('<?= root.admin ?>/crm/email/reply', { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: fd.toString() })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j.ok) { form.innerHTML = '<div class="text-xs text-green-700 py-1.5">✓ Reply sent &amp; logged on ' + caseRef + '</div>'; }
        else { btn.disabled = false; btn.textContent = 'Send reply'; alert(j.message || 'Could not send. Check the mailbox is configured.'); }
      })
      .catch(function () { btn.disabled = false; btn.textContent = 'Send reply'; alert('Network error — try again.'); });
    return false;
  }
</script>
