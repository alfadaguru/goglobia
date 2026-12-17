<?php
// app/views/admin/crm/case.php — the CONVERSATION workspace.
// A real messaging-app layout: full-height under the sticky header, the message
// thread scrolls INTERNALLY (auto-scrolls to latest), the composer is PINNED at
// the bottom, and the right rail (contact/booking + notes + activity) scrolls on
// its own. No whole-page scroll. All case actions live in the top bar. $crmCase
// is set by the route.
@$SECURE or die('Access Denied!');
$d    = $crmCase ?? [];
$conv = $d['conv'] ?? [];
$case = $d['case'] ?? null;
$msgs = $d['messages'] ?? [];
$emails = $d['emails'] ?? [];
$parts = $case['participants'] ?? [];
$ref  = $case['case_ref'] ?? '';
$status = $case['status'] ?? 'open';
$statusColor = ['open' => '#0058E6', 'pending' => '#C2410C', 'resolved' => '#1F9D6B', 'closed' => '#6B6B76'][$status] ?? '#6B6B76';
$channel = (string) ($conv['channel'] ?? 'web');
$chanIcon = ['web' => 'language', 'whatsapp' => 'chat', 'telegram' => 'send', 'messenger' => 'forum', 'email' => 'mail'][$channel] ?? 'chat_bubble';
$custName = (string) ($case['contact_name'] ?? ($conv['channel_user_id'] ?? 'Guest'));
$actLabel = [
    'opened' => 'opened the case', 'viewed' => 'viewed', 'replied' => 'replied',
    'assigned' => 'was assigned', 'joined' => 'joined the chat', 'took_over' => 'took over from GIA',
    'attended' => 'attended (walk-in)', 'escalated' => 'escalated', 'note' => 'added a note',
    'resolved' => 'resolved the case', 'reopened' => 'reopened', 'closed' => 'closed',
    'priority' => 'changed priority', 'status' => 'changed status', 'merged' => 'merged a case',
];

// Build ONE chronological thread from chat messages + email messages.
$thread = [];
foreach ($msgs as $m) {
    $isStaff = !empty($m['is_staff']); $isUser = ($m['role'] ?? '') === 'user';
    $thread[] = [
        'who' => $isUser ? 'customer' : ($isStaff ? 'staff' : 'gia'),
        'label' => $isUser ? 'Customer' : ($isStaff ? 'Staff' : 'GIA'),
        'kind' => 'chat', 'subject' => '', 'body' => (string) ($m['text'] ?? ''),
        'at' => (string) ($m['created_at'] ?? ''),
    ];
}
foreach ($emails as $em) {
    $out = ($em['direction'] ?? 'in') === 'out';
    $thread[] = [
        'who' => $out ? 'staff' : 'customer',
        'label' => $out ? 'Sent · ' . (string) ($em['to_email'] ?? '') : 'Received · ' . (string) ($em['from_email'] ?? ''),
        'kind' => 'email', 'subject' => (string) ($em['subject'] ?? ''), 'body' => (string) ($em['body_text'] ?? ''),
        'at' => (string) ($em['sent_at'] ?: ($em['created_at'] ?? '')),
    ];
}
usort($thread, fn($a, $b) => strcmp((string) $a['at'], (string) $b['at'])); // oldest → newest
$bk = $d['booking'] ?? ($case['booking'] ?? []);
?>
<style>
  /* Full-height conversation workspace that sits under the 80px sticky header. */
  .crm-cx { height: calc(100vh - 80px); display: flex; flex-direction: column; min-height: 420px; }
  .crm-cx-body { flex: 1; display: grid; grid-template-columns: 1fr 340px; gap: 0; min-height: 0; }
  @media (max-width: 1000px) { .crm-cx { height: auto; } .crm-cx-body { grid-template-columns: 1fr; } }
  .crm-thread-col { display: flex; flex-direction: column; min-height: 0; border-right: 1px solid #EEF0F2; }
  .crm-thread { flex: 1; overflow-y: auto; padding: 18px 20px; background: #FAFAFB; min-height: 0; }
  @media (max-width: 1000px) { .crm-thread { max-height: 55vh; } .crm-thread-col { border-right: 0; border-bottom: 1px solid #EEF0F2; } }
  .crm-rail { overflow-y: auto; min-height: 0; background: #fff; }
  @media (max-width: 1000px) { .crm-rail { max-height: none; } }
  .crm-composer { border-top: 1px solid #EEF0F2; background: #fff; padding: 12px 16px; }
  .crm-bubble { max-width: 78%; border-radius: 14px; padding: 9px 12px; font-size: 13.5px; line-height: 1.45; white-space: pre-wrap; word-wrap: break-word; }
  .crm-row-c { display: flex; margin-bottom: 12px; }
  .crm-row-c.me { justify-content: flex-end; }
  .crm-meta { font-size: 10.5px; color: #9AA0A6; margin-bottom: 2px; }
</style>

<div class="crm-cx">
  <!-- Top bar: identity + actions (fixed, does not scroll) -->
  <div class="bg-white border-b border-gray-100 px-5 py-3">
    <div class="flex items-center justify-between gap-3 flex-wrap">
      <div class="flex items-center gap-3 min-w-0">
        <a href="<?= root.admin ?>/crm/inbox" class="text-gray-400 hover:text-violet-600 flex-shrink-0" title="Back to inbox"><span class="material-symbols-outlined">arrow_back</span></a>
        <span class="w-9 h-9 rounded-full bg-violet-100 flex items-center justify-center flex-shrink-0"><span class="material-symbols-outlined text-violet-600" style="font-size:20px"><?= $chanIcon ?></span></span>
        <div class="min-w-0">
          <div class="flex items-center gap-2 flex-wrap">
            <span class="text-sm font-semibold text-gray-900 truncate"><?= htmlspecialchars($custName) ?></span>
            <span class="font-mono text-[11px] text-violet-700 bg-violet-50 rounded px-1.5"><?= htmlspecialchars($ref ?: 'CASE —') ?></span>
            <span id="crm-status-pill" class="text-[10px] font-semibold uppercase tracking-wide rounded px-1.5 py-0.5" style="color:#fff;background:<?= $statusColor ?>"><?= htmlspecialchars($status) ?></span>
            <span class="text-[10px] text-gray-400 uppercase"><?= htmlspecialchars($channel) ?></span>
          </div>
          <!-- Tags -->
          <div id="crm-tags" class="flex flex-wrap items-center gap-1 mt-0.5">
            <?php foreach (($case['tags'] ?? []) as $tg): ?>
              <span class="crm-tag inline-flex items-center gap-1 text-[10px] bg-violet-50 text-violet-700 rounded-full px-2 py-0.5" data-tag="<?= htmlspecialchars($tg) ?>">
                <?= htmlspecialchars($tg) ?><?php if (!empty($d['can_resolve'])): ?><button type="button" class="crm-tag-x text-violet-400 hover:text-violet-700" title="remove">&times;</button><?php endif; ?>
              </span>
            <?php endforeach; ?>
            <?php if (!empty($d['can_resolve'])): ?><input id="crm-tag-input" class="text-[10px] border border-gray-200 rounded-full px-2 py-0.5 w-24" placeholder="+ tag" maxlength="40"><?php endif; ?>
          </div>
        </div>
      </div>
      <div class="flex items-center gap-2 flex-wrap flex-shrink-0">
        <?php if (!empty($d['can_edit']) && $ref): $curPrio = (string) ($case['priority'] ?? 'normal'); ?>
          <select id="crm-assign" class="text-xs border border-gray-200 rounded-lg px-2 py-1.5 text-gray-700" title="Assign">
            <option value="">Unassigned</option>
            <?php foreach (($d['staff'] ?? []) as $s): ?><option value="<?= htmlspecialchars($s['id']) ?>" <?= ((string) ($case['owner_staff_id'] ?? '') === $s['id']) ? 'selected' : '' ?>><?= htmlspecialchars($s['name']) ?></option><?php endforeach; ?>
          </select>
          <select id="crm-status" class="text-xs border border-gray-200 rounded-lg px-2 py-1.5 text-gray-700" title="Status">
            <?php foreach (['open' => 'Open', 'pending' => 'Pending', 'resolved' => 'Resolved', 'closed' => 'Closed'] as $sv => $sl): ?><option value="<?= $sv ?>" <?= $status === $sv ? 'selected' : '' ?>><?= $sl ?></option><?php endforeach; ?>
          </select>
          <select id="crm-priority" class="text-xs border border-gray-200 rounded-lg px-2 py-1.5 text-gray-700" title="Priority">
            <?php foreach (['low' => 'Low', 'normal' => 'Normal', 'high' => 'High', 'urgent' => 'Urgent'] as $pv => $pl): ?><option value="<?= $pv ?>" <?= $curPrio === $pv ? 'selected' : '' ?>><?= $pl ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?>
        <?php if (!empty($d['macros'])): ?>
          <select id="crm-macro" class="text-xs border border-gray-200 rounded-lg px-2 py-1.5 text-gray-600"><option value="">Macro…</option><?php foreach ($d['macros'] as $mrow): ?><option value="<?= (int) $mrow['id'] ?>"><?= htmlspecialchars($mrow['title']) ?></option><?php endforeach; ?></select>
        <?php endif; ?>
        <?php if (!empty($d['can_resolve']) && $ref && $status !== 'resolved'): ?>
          <button id="crm-resolve" class="text-xs font-semibold px-3 py-1.5 rounded-lg text-white" style="background:#1F9D6B">Resolve</button>
        <?php endif; ?>
        <span id="crm-action-result" class="text-xs"></span>
      </div>
    </div>
    <div id="crm-collision" class="hidden text-xs rounded-lg px-3 py-1.5 mt-2" style="background:#FBF1DF;color:#8a5a08"></div>
  </div>

  <!-- Body: thread (left, scrolls internally) + rail (right, scrolls independently) -->
  <div class="crm-cx-body">
    <!-- THREAD COLUMN -->
    <div class="crm-thread-col">
      <div class="crm-thread" id="crm-thread">
        <?php if (empty($thread)): ?>
          <div class="h-full flex flex-col items-center justify-center text-gray-400">
            <span class="material-symbols-outlined" style="font-size:36px">forum</span>
            <p class="text-sm mt-1">No messages yet.</p>
          </div>
        <?php else: foreach ($thread as $t):
          $me = $t['who'] === 'staff'; $gia = $t['who'] === 'gia';
          $bubbleStyle = $me ? 'background:#6D28D9;color:#fff' : ($gia ? 'background:#EAF2FF;color:#1E3A8A' : 'background:#fff;color:#1F2937;border:1px solid #EAECEF');
        ?>
          <div class="crm-row-c <?= $me ? 'me' : '' ?>">
            <div style="max-width:80%">
              <div class="crm-meta <?= $me ? 'text-right' : '' ?>"><?= htmlspecialchars($t['label']) ?> · <?= htmlspecialchars($t['at']) ?><?= $t['kind'] === 'email' ? ' · ✉' : '' ?></div>
              <?php if (!empty($t['subject'])): ?><div class="text-[11px] font-semibold <?= $me ? 'text-right text-violet-700' : 'text-gray-600' ?> mb-0.5"><?= htmlspecialchars($t['subject']) ?></div><?php endif; ?>
              <div class="crm-bubble" style="<?= $bubbleStyle ?>"><?= htmlspecialchars($t['body']) ?></div>
            </div>
          </div>
        <?php endforeach; endif; ?>
      </div>

      <!-- PINNED COMPOSER -->
      <div class="crm-composer">
        <?php if (!empty($d['is_chat'])): $cid = (int) ($conv['id'] ?? 0); ?>
          <!-- Live chat composer -->
          <?php if (empty($d['can_chat'])): ?>
            <div class="text-xs text-gray-400 py-1">You don't have permission to reply to live chats (needs the Live Desk grant).</div>
          <?php else: ?>
            <div class="flex items-center justify-between mb-1.5">
              <span class="text-[11px] <?= !empty($d['staff_active']) ? 'text-green-700' : 'text-gray-500' ?>" id="crm-chat-state"><?= !empty($d['staff_active']) ? '🟢 Your team is handling this chat' : 'GIA is handling this chat' ?></span>
              <button type="button" id="crm-chat-takeover" data-mode="<?= !empty($d['staff_active']) ? 'release' : 'take' ?>" class="text-[11px] font-semibold px-2.5 py-1 rounded-lg <?= !empty($d['staff_active']) ? 'border border-gray-200 text-gray-700' : 'text-white' ?>" style="<?= !empty($d['staff_active']) ? '' : 'background:#C2410C' ?>"><?= !empty($d['staff_active']) ? 'Release to GIA' : 'Take over' ?></button>
            </div>
            <div class="flex items-end gap-2">
              <textarea id="crm-chat-body" rows="1" class="flex-1 border border-gray-200 rounded-xl px-3 py-2 text-sm resize-none" placeholder="Reply to the customer on <?= htmlspecialchars($channel) ?>…" style="max-height:120px"></textarea>
              <button type="button" id="crm-chat-send" class="text-sm font-semibold px-4 py-2 rounded-xl text-white flex-shrink-0" style="background:#6D28D9">Send</button>
            </div>
            <span id="crm-chat-result" class="text-[11px]"></span>
          <?php endif; ?>
        <?php elseif (!empty($d['can_email']) && !empty($d['reply_to'])): $dft = $d['draft'] ?? ['subject' => '', 'body' => '']; ?>
          <!-- Email composer -->
          <div class="flex items-center gap-2 mb-1.5">
            <select id="crm-em-canned" class="border border-gray-200 rounded-lg px-2 py-1 text-[11px] text-gray-600"><option value="">Insert canned reply…</option></select>
            <?php if (!empty($dft['body'])): ?><span class="text-[11px] text-violet-600">Draft restored</span><?php endif; ?>
            <span class="text-[11px] text-gray-400 ml-auto">Reply to <?= htmlspecialchars((string) $d['reply_to']) ?></span>
          </div>
          <input id="crm-em-subject" class="w-full border border-gray-200 rounded-lg px-3 py-1.5 text-sm mb-1.5" placeholder="Subject (Re: …)" value="<?= htmlspecialchars((string) $dft['subject']) ?>">
          <div class="flex items-end gap-2">
            <textarea id="crm-em-body" rows="2" class="flex-1 border border-gray-200 rounded-xl px-3 py-2 text-sm resize-none" placeholder="Write your reply…" style="max-height:140px"><?= htmlspecialchars((string) $dft['body']) ?></textarea>
            <div class="flex flex-col gap-1 flex-shrink-0">
              <button id="crm-em-send" class="text-sm font-semibold px-4 py-2 rounded-xl text-white" style="background:#6D28D9">Send</button>
              <button id="crm-em-draft" type="button" class="text-[11px] font-semibold px-2 py-1 rounded-lg border border-gray-200 text-gray-600">Draft</button>
            </div>
          </div>
          <span id="crm-em-result" class="text-[11px]"></span>
        <?php else: ?>
          <div class="text-xs text-gray-400 py-1">No live channel to reply on for this case.</div>
        <?php endif; ?>
      </div>
    </div>

    <!-- RIGHT RAIL: contact + booking + internal notes + activity (scrolls independently) -->
    <div class="crm-rail px-4 py-4">
      <!-- Contact + booking -->
      <div class="mb-4">
        <?php $lu = $d['linked_user'] ?? []; $ub = $d['user_bookings'] ?? ['items' => [], 'count' => 0]; ?>
        <h3 class="text-[10px] font-semibold uppercase tracking-wide text-gray-400 mb-1.5 flex items-center gap-1.5">Contact
          <?php if (!empty($lu['user_id'])): ?>
            <span class="text-[9px] font-semibold text-green-700 bg-green-100 rounded-full px-1.5 py-0.5" title="Matched to a registered account by <?= htmlspecialchars((string) ($lu['matched_by'] ?? '')) ?>">● REGISTERED</span>
          <?php else: ?>
            <span class="text-[9px] font-semibold text-orange-600 bg-orange-100 rounded-full px-1.5 py-0.5">GUEST</span>
          <?php endif; ?>
        </h3>
        <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars((!empty($lu['name']) ? $lu['name'] : $custName)) ?></div>
        <?php $showEmail = $lu['email'] ?? ($case['contact_email'] ?? ''); if ($showEmail): ?><div class="text-xs text-gray-500 flex items-center gap-1 mt-0.5"><span class="material-symbols-outlined" style="font-size:13px">mail</span><?= htmlspecialchars((string) $showEmail) ?></div><?php endif; ?>
        <?php $showPhone = $lu['phone'] ?? ($case['contact_phone'] ?? ''); if ($showPhone): ?><div class="text-xs text-gray-500 flex items-center gap-1"><span class="material-symbols-outlined" style="font-size:13px">call</span><?= htmlspecialchars((string) $showPhone) ?><?= (!empty($lu['matched_by']) && $lu['matched_by'] === 'phone') ? ' <span class="text-green-600">(matched)</span>' : '' ?></div><?php endif; ?>
        <?php if (!empty($lu['user_id'])): ?>
          <a href="<?= root.admin ?>/users/edit/<?= urlencode((string) $lu['user_id']) ?>" class="text-[11px] text-violet-600 hover:underline mt-1 inline-block">Open customer profile →</a>
        <?php endif; ?>

        <!-- Their bookings (resolved from the user base by email/phone) -->
        <?php if (!empty($ub['items'])): ?>
          <div class="mt-3 pt-3 border-t border-gray-50">
            <div class="flex items-center justify-between mb-1.5">
              <span class="text-[10px] font-semibold uppercase tracking-wide text-gray-400">Bookings (<?= (int) ($ub['count'] ?? 0) ?>)</span>
              <?php if (($ub['lifetime_value'] ?? 0) > 0): ?><span class="text-[10px] text-gray-500">LTV <?= htmlspecialchars((string) ($ub['currency'] ?? '')) ?> <?= number_format((float) $ub['lifetime_value'], 0) ?></span><?php endif; ?>
            </div>
            <div class="space-y-1">
              <?php foreach (array_slice($ub['items'], 0, 6) as $bk): $paid = strtolower((string) ($bk['payment_status'] ?? '')) === 'paid'; ?>
                <a href="<?= root.admin ?>/bookings?search=<?= urlencode((string) $bk['invoice']) ?>" class="flex items-center justify-between text-[11px] rounded-lg px-2 py-1.5 bg-gray-50 hover:bg-violet-50">
                  <span class="min-w-0"><span class="font-mono text-gray-700"><?= htmlspecialchars((string) $bk['invoice']) ?></span> <span class="text-gray-400">· <?= htmlspecialchars((string) $bk['module']) ?></span></span>
                  <span class="flex items-center gap-1 flex-shrink-0">
                    <span class="rounded px-1 <?= $paid ? 'bg-green-100 text-green-700' : 'bg-gray-200 text-gray-600' ?>"><?= htmlspecialchars((string) ($bk['payment_status'] ?? '')) ?></span>
                  </span>
                </a>
              <?php endforeach; ?>
              <?php if (($ub['count'] ?? 0) > 6): ?><div class="text-[10px] text-gray-400 pl-1"><?= (int) $ub['count'] - 6 ?> more…</div><?php endif; ?>
            </div>
          </div>
        <?php elseif (!empty($case['booking_invoice'])): ?>
          <a href="<?= root.admin ?>/bookings?search=<?= urlencode((string) $case['booking_invoice']) ?>" class="mt-2 flex items-center gap-1.5 text-xs text-violet-700 bg-violet-50 rounded-lg px-2.5 py-1.5"><span class="material-symbols-outlined" style="font-size:14px">receipt_long</span>Booking <?= htmlspecialchars((string) $case['booking_invoice']) ?></a>
        <?php endif; ?>
        <?php if ($showEmail): ?><a href="<?= root.admin ?>/crm/contact?email=<?= urlencode((string) $showEmail) ?>" class="text-[11px] text-violet-600 hover:underline mt-2 inline-block">View full contact 360 →</a><?php endif; ?>
      </div>

      <?php if (!empty($case['resolved_at'])): ?>
        <div class="text-xs text-green-700 bg-green-50 rounded-lg px-2.5 py-1.5 mb-4">Resolved by <strong><?= htmlspecialchars((string) $case['resolved_by']) ?></strong><br><?= htmlspecialchars((string) $case['resolved_at']) ?></div>
      <?php endif; ?>

      <!-- Internal notes -->
      <h3 class="text-[10px] font-semibold uppercase tracking-wide text-gray-400 mb-1.5">Internal notes &amp; activity</h3>
      <?php if (!empty($d['can_edit']) && $ref): ?>
        <div class="mb-3">
          <textarea id="crm-note-body" rows="2" class="w-full border border-amber-200 bg-amber-50/40 rounded-lg px-2.5 py-2 text-xs" placeholder="Note for staff (not sent to the customer)…"></textarea>
          <div class="flex items-center gap-2 mt-1">
            <button type="button" id="crm-note-add" class="text-[11px] font-semibold px-2.5 py-1 rounded-lg text-white" style="background:#B45309">Add note</button>
            <span id="crm-note-result" class="text-[11px]"></span>
          </div>
        </div>
      <?php endif; ?>

      <?php if (empty($parts)): ?>
        <div id="crm-trail-empty" class="text-xs text-gray-400">No staff activity yet.</div>
        <ol id="crm-trail" class="relative border-l border-gray-100 ml-1.5" style="display:none"></ol>
      <?php else: ?>
        <ol id="crm-trail" class="relative border-l border-gray-100 ml-1.5">
          <?php foreach (array_reverse($parts) as $p): $isNote = ($p['action'] ?? '') === 'note'; ?>
            <li class="ml-3 pb-2.5">
              <span class="absolute -left-[5px] w-2 h-2 rounded-full <?= $isNote ? 'bg-amber-400' : 'bg-violet-400' ?>" style="margin-top:3px"></span>
              <div class="text-xs text-gray-800"><strong><?= htmlspecialchars((string) ($p['staff_name'] ?: $p['staff_id'])) ?></strong> <?= htmlspecialchars($actLabel[$p['action']] ?? $p['action']) ?></div>
              <?php if (!empty($p['detail'])): ?><div class="text-[11px] <?= $isNote ? 'text-gray-800 bg-amber-50 border border-amber-100 rounded px-2 py-1 mt-0.5 whitespace-pre-wrap' : 'text-gray-500' ?>"><?= htmlspecialchars((string) $p['detail']) ?></div><?php endif; ?>
              <div class="text-[10px] text-gray-400"><?= htmlspecialchars((string) $p['created_at']) ?></div>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
// Auto-scroll the thread to the latest message on load.
(function () { var t = document.getElementById('crm-thread'); if (t) t.scrollTop = t.scrollHeight; })();
// Auto-grow the composer textareas.
(function () {
  ['crm-chat-body', 'crm-em-body'].forEach(function (id) {
    var el = document.getElementById(id); if (!el) return;
    el.addEventListener('input', function () { el.style.height = 'auto'; el.style.height = Math.min(el.scrollHeight, 140) + 'px'; });
  });
})();

// Collision presence heartbeat.
(function () {
  var convId = <?= (int) ($conv['id'] ?? 0) ?>, banner = document.getElementById('crm-collision');
  if (!convId || !banner) { return; }
  function poll() {
    fetch('<?= root.admin ?>/crm/case/presence/' + convId).then(function (r) { return r.json(); }).then(function (j) {
      var o = (j && j.others) || [];
      if (o.length) { banner.textContent = '⚠ ' + o.map(function (x) { return x.name + (x.mode === 'replying' ? ' (replying)' : ''); }).join(', ') + (o.length === 1 ? ' is also viewing this case.' : ' are also viewing this case.'); banner.classList.remove('hidden'); }
      else { banner.classList.add('hidden'); }
    }).catch(function () {});
  }
  poll(); var iv = setInterval(poll, 15000); window.addEventListener('pagehide', function () { clearInterval(iv); });
})();

// Resolve
(function () {
  var btn = document.getElementById('crm-resolve'); if (!btn) return;
  btn.addEventListener('click', function () {
    var note = prompt('Resolution note (optional):') || '';
    btn.disabled = true; btn.textContent = 'Resolving…';
    var fd = new FormData(); fd.append('csrf_token', <?= json_encode((string) ($d['csrf'] ?? '')) ?>); fd.append('case_ref', <?= json_encode((string) $ref) ?>); fd.append('note', note);
    fetch('<?= root.admin ?>/crm/case/resolve', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (j) {
      if (j && j.ok) { location.reload(); } else { alert((j && j.message) || 'Could not resolve.'); btn.disabled = false; btn.textContent = 'Resolve'; }
    }).catch(function () { alert('Network error.'); btn.disabled = false; btn.textContent = 'Resolve'; });
  });
})();

// Macro
(function () {
  var sel = document.getElementById('crm-macro'); if (!sel) return;
  sel.addEventListener('change', function () {
    if (!sel.value) return;
    var fd = new FormData(); fd.append('csrf_token', <?= json_encode((string) ($d['csrf'] ?? '')) ?>); fd.append('case_ref', <?= json_encode((string) $ref) ?>); fd.append('macro_id', sel.value);
    sel.disabled = true;
    fetch('<?= root.admin ?>/crm/case/macro', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (j) { if (j && j.ok) { location.reload(); } else { alert((j && j.message) || 'Macro failed.'); sel.disabled = false; sel.value = ''; } }).catch(function () { alert('Network error.'); sel.disabled = false; });
  });
})();

// Assign / status / priority / note
(function () {
  var CSRF = <?= json_encode((string) ($d['csrf'] ?? '')) ?>, REF = <?= json_encode((string) $ref) ?>;
  var out = document.getElementById('crm-action-result');
  function flash(el, msg, good) { if (!el) return; el.textContent = msg; el.className = 'text-xs ' + (good ? 'text-green-700' : 'text-red-600'); }
  function action(url, extra, done) { var fd = new FormData(); fd.append('csrf_token', CSRF); fd.append('case_ref', REF); Object.keys(extra).forEach(function (k) { fd.append(k, extra[k]); }); fetch(url, { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(done).catch(function () { done({ ok: false, message: 'Network error' }); }); }
  // Assign — the dropdown already shows the chosen owner; just confirm (no reload).
  var asg = document.getElementById('crm-assign'); if (asg) asg.addEventListener('change', function () { asg.disabled = true; action('<?= root.admin ?>/crm/case/assign', { to: asg.value }, function (j) { asg.disabled = false; flash(out, j.message || (j.ok ? (asg.value ? 'Assigned' : 'Unassigned') : 'Failed'), j.ok); }); });
  // Status — update the header pill LIVE (no reload). Colours mirror the PHP map.
  var STATUS_COLORS = { open: '#0058E6', pending: '#C2410C', resolved: '#1F9D6B', closed: '#6B6B76' };
  var st = document.getElementById('crm-status'); if (st) st.addEventListener('change', function () {
    st.disabled = true;
    action('<?= root.admin ?>/crm/case/status', { status: st.value }, function (j) {
      st.disabled = false; flash(out, j.message || (j.ok ? 'Updated' : 'Failed'), j.ok);
      if (j.ok) { var pill = document.getElementById('crm-status-pill'); if (pill) { pill.textContent = st.value; pill.style.background = STATUS_COLORS[st.value] || '#6B6B76'; } }
    });
  });
  // Priority — confirmation flash is enough (no visible header pill to update).
  var pr = document.getElementById('crm-priority'); if (pr) pr.addEventListener('change', function () {
    pr.disabled = true;
    action('<?= root.admin ?>/crm/case/priority', { priority: pr.value }, function (j) { pr.disabled = false; flash(out, j.message || (j.ok ? 'Updated' : 'Failed'), j.ok); });
  });
  // Internal note — inserted LIVE into the trail (no full reload).
  function prependNote(n) {
    var ol = document.getElementById('crm-trail'); if (!ol) return;
    var empty = document.getElementById('crm-trail-empty'); if (empty) empty.style.display = 'none';
    ol.style.display = '';
    var li = document.createElement('li'); li.className = 'ml-3 pb-2.5';
    var dot = document.createElement('span'); dot.className = 'absolute -left-[5px] w-2 h-2 rounded-full bg-amber-400'; dot.style.marginTop = '3px'; li.appendChild(dot);
    var head = document.createElement('div'); head.className = 'text-xs text-gray-800';
    var strong = document.createElement('strong'); strong.textContent = n.staff_name || 'You'; head.appendChild(strong); head.appendChild(document.createTextNode(' added a note')); li.appendChild(head);
    var body = document.createElement('div'); body.className = 'text-[11px] text-gray-800 bg-amber-50 border border-amber-100 rounded px-2 py-1 mt-0.5 whitespace-pre-wrap'; body.textContent = n.detail || ''; li.appendChild(body);
    var ts = document.createElement('div'); ts.className = 'text-[10px] text-gray-400'; ts.textContent = n.created_at || ''; li.appendChild(ts);
    ol.insertBefore(li, ol.firstChild); // newest at top (trail is reverse-chronological)
  }
  var nb = document.getElementById('crm-note-add'), nbody = document.getElementById('crm-note-body'), nres = document.getElementById('crm-note-result');
  if (nb) nb.addEventListener('click', function () {
    var t = (nbody.value || '').trim(); if (!t) return;
    nb.disabled = true; flash(nres, 'Saving…', true); nres.className = 'text-[11px] text-gray-400';
    action('<?= root.admin ?>/crm/case/note', { note: t }, function (j) {
      nb.disabled = false;
      if (j.ok) { nbody.value = ''; flash(nres, '✓ Added', true); if (j.note) prependNote(j.note); else setTimeout(function () { location.reload(); }, 400); }
      else { flash(nres, j.message || 'Could not add note', false); }
    });
  });
})();

// Tags
(function () {
  var box = document.getElementById('crm-tags'); if (!box) return;
  var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>, ref = <?= json_encode((string) $ref) ?>;
  function post(op, tag) { var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('case_ref', ref); fd.append('op', op); fd.append('tag', tag); return fetch('<?= root.admin ?>/crm/case/tag', { method: 'POST', body: fd }).then(function (r) { return r.json(); }); }
  function render(tags) {
    var inp = document.getElementById('crm-tag-input');
    box.querySelectorAll('.crm-tag').forEach(function (e) { e.remove(); });
    (tags || []).forEach(function (t) {
      var s = document.createElement('span'); s.className = 'crm-tag inline-flex items-center gap-1 text-[10px] bg-violet-50 text-violet-700 rounded-full px-2 py-0.5'; s.setAttribute('data-tag', t);
      s.appendChild(document.createTextNode(t + ' '));
      var x = document.createElement('button'); x.type = 'button'; x.className = 'crm-tag-x text-violet-400 hover:text-violet-700'; x.textContent = '×'; s.appendChild(x);
      if (inp) box.insertBefore(s, inp); else box.appendChild(s);
    });
  }
  box.addEventListener('click', function (e) { if (!e.target.classList.contains('crm-tag-x')) return; var tag = e.target.closest('.crm-tag').getAttribute('data-tag'); post('remove', tag).then(function (j) { if (j && j.ok) render(j.tags); }); });
  var inp = document.getElementById('crm-tag-input');
  if (inp) inp.addEventListener('keydown', function (e) { if (e.key !== 'Enter') return; e.preventDefault(); var v = inp.value.trim(); if (!v) return; post('add', v).then(function (j) { if (j && j.ok) { render(j.tags); inp.value = ''; } }); });
})();

// Live chat reply + takeover
<?php if (!empty($d['is_chat']) && !empty($d['can_chat'])): ?>
(function () {
  var cid = <?= (int) ($conv['id'] ?? 0) ?>, csrf = '<?= htmlspecialchars((string) ($d['csrf'] ?? '')) ?>';
  var sendBtn = document.getElementById('crm-chat-send'), body = document.getElementById('crm-chat-body'), out = document.getElementById('crm-chat-result'), takeBtn = document.getElementById('crm-chat-takeover');
  function postForm(url, data, cb) { var b = new URLSearchParams(); b.append('csrf_token', csrf); Object.keys(data).forEach(function (k) { b.append(k, data[k]); }); fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'X-CSRF-TOKEN': csrf }, body: b.toString() }).then(function (r) { return r.json(); }).then(cb).catch(function () { cb({ status: false, message: 'Network error' }); }); }
  // Append a sent STAFF bubble to the thread + scroll to it (no reload).
  function appendStaffBubble(text) {
    var thread = document.getElementById('crm-thread'); if (!thread) return;
    var empty = thread.querySelector('.h-full'); if (empty) empty.remove(); // clear "no messages" state
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var d = new Date(), ts = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    var row = document.createElement('div'); row.className = 'crm-row-c me';
    var wrap = document.createElement('div'); wrap.style.maxWidth = '80%';
    var meta = document.createElement('div'); meta.className = 'crm-meta text-right'; meta.textContent = 'Staff · ' + ts; wrap.appendChild(meta);
    var bub = document.createElement('div'); bub.className = 'crm-bubble'; bub.setAttribute('style', 'background:#6D28D9;color:#fff'); bub.textContent = text; wrap.appendChild(bub);
    row.appendChild(wrap); thread.appendChild(row);
    thread.scrollTop = thread.scrollHeight;
  }
  if (sendBtn) sendBtn.addEventListener('click', function () {
    var t = (body.value || '').trim(); if (!t) return;
    sendBtn.disabled = true; if (out) { out.textContent = 'Sending…'; out.className = 'text-[11px] text-gray-400'; }
    postForm('<?= root.admin ?>/support/desk/reply', { id: cid, text: t }, function (j) {
      sendBtn.disabled = false;
      if (j.status || j.ok) {
        if (out) { out.textContent = '✓ Sent'; out.className = 'text-[11px] text-green-700'; }
        appendStaffBubble(t);
        body.value = ''; body.style.height = 'auto';
      } else if (out) { out.textContent = j.message || 'Could not send'; out.className = 'text-[11px] text-red-600'; }
    });
  });
  // Takeover changes the handling state banner — a reload is the clean way to reflect it.
  if (takeBtn) takeBtn.addEventListener('click', function () { var mode = takeBtn.getAttribute('data-mode'); takeBtn.disabled = true; postForm('<?= root.admin ?>/support/desk/takeover', { id: cid, mode: mode }, function (j) { takeBtn.disabled = false; if (j.status || j.ok) { location.reload(); } else if (out) { out.textContent = j.message || 'Could not ' + mode; out.className = 'text-[11px] text-red-600'; } }); });
})();
<?php endif; ?>

// Email reply + canned + draft
(function () {
  var send = document.getElementById('crm-em-send'); if (!send) return;
  var out = document.getElementById('crm-em-result'), bodyEl = document.getElementById('crm-em-body'), subjEl = document.getElementById('crm-em-subject');
  var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>, ref = <?= json_encode((string) $ref) ?>;
  var picker = document.getElementById('crm-em-canned');
  if (picker) {
    fetch('<?= root.admin ?>/crm/canned/list').then(function (r) { return r.json(); }).then(function (list) { (list || []).forEach(function (c) { var o = document.createElement('option'); o.value = c.id; o.textContent = c.title; o._body = c.body; picker.appendChild(o); }); }).catch(function () {});
    picker.addEventListener('change', function () { var opt = picker.options[picker.selectedIndex]; if (opt && opt._body) { bodyEl.value = (bodyEl.value ? bodyEl.value + '\n\n' : '') + opt._body; } picker.value = ''; });
  }
  var draftBtn = document.getElementById('crm-em-draft');
  if (draftBtn) draftBtn.addEventListener('click', function () {
    var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('case_ref', ref); fd.append('subject', subjEl.value || ''); fd.append('body', bodyEl.value || '');
    if (out) { out.textContent = 'Saving…'; out.style.color = '#6B6B76'; }
    fetch('<?= root.admin ?>/crm/email/draft', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (j) { if (out) { out.textContent = (j && j.message) || '—'; out.style.color = (j && j.ok) ? '#1F9D6B' : '#B4232A'; } }).catch(function () { if (out) { out.textContent = 'Network error.'; out.style.color = '#B4232A'; } });
  });
  // Append a sent EMAIL as a staff bubble in the unified thread (no reload).
  function appendEmailBubble(to, subject, body) {
    var thread = document.getElementById('crm-thread'); if (!thread) return;
    var empty = thread.querySelector('.h-full'); if (empty) empty.remove();
    var pad = function (n) { return (n < 10 ? '0' : '') + n; };
    var d = new Date(), ts = d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + ' ' + pad(d.getHours()) + ':' + pad(d.getMinutes()) + ':' + pad(d.getSeconds());
    var row = document.createElement('div'); row.className = 'crm-row-c me';
    var wrap = document.createElement('div'); wrap.style.maxWidth = '80%';
    var meta = document.createElement('div'); meta.className = 'crm-meta text-right'; meta.textContent = 'Sent · ' + (to || '') + ' · ' + ts + ' · ✉'; wrap.appendChild(meta);
    if (subject) { var subj = document.createElement('div'); subj.className = 'text-[11px] font-semibold text-right text-violet-700 mb-0.5'; subj.textContent = subject; wrap.appendChild(subj); }
    var bub = document.createElement('div'); bub.className = 'crm-bubble'; bub.setAttribute('style', 'background:#6D28D9;color:#fff'); bub.textContent = body; wrap.appendChild(bub);
    row.appendChild(wrap); thread.appendChild(row);
    thread.scrollTop = thread.scrollHeight;
  }
  send.addEventListener('click', function () {
    var body = (bodyEl.value || '').trim();
    if (!body) { if (out) { out.textContent = 'Write a reply first.'; out.style.color = '#B4232A'; } return; }
    var subject = subjEl.value || '', to = <?= json_encode((string) ($d['reply_to'] ?? '')) ?>;
    send.disabled = true; if (out) { out.textContent = 'Sending…'; out.style.color = '#6B6B76'; }
    var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('case_ref', ref); fd.append('to', to); fd.append('subject', subject); fd.append('body', body);
    fetch('<?= root.admin ?>/crm/email/reply', { method: 'POST', body: fd }).then(function (r) { return r.json(); }).then(function (j) {
      send.disabled = false;
      if (j && j.ok) {
        if (out) { out.textContent = '✓ Sent'; out.style.color = '#1F9D6B'; }
        appendEmailBubble(to, subject, body);
        bodyEl.value = ''; bodyEl.style.height = 'auto'; subjEl.value = '';
      } else { if (out) { out.textContent = (j && j.message) || 'Could not send.'; out.style.color = '#B4232A'; } }
    }).catch(function () { if (out) { out.textContent = 'Network error.'; out.style.color = '#B4232A'; } send.disabled = false; });
  });
})();
</script>
