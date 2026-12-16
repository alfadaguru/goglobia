<?php
// app/views/admin/crm/case.php — a conversation's Case record (Phase B).
// Header (Case ID, status, resolver/when) + transcript + people-involved trail +
// resolve action. $crmCase set by the route.
@$SECURE or die('Access Denied!');
$d    = $crmCase ?? [];
$conv = $d['conv'] ?? [];
$case = $d['case'] ?? null;
$msgs = $d['messages'] ?? [];
$parts = $case['participants'] ?? [];
$ref  = $case['case_ref'] ?? '';
$status = $case['status'] ?? 'open';
$statusColor = ['open' => '#0058E6', 'pending' => '#C2410C', 'resolved' => '#1F9D6B', 'closed' => '#6B6B76'][$status] ?? '#6B6B76';
$actLabel = [
    'opened' => 'opened the case', 'viewed' => 'viewed', 'replied' => 'replied',
    'assigned' => 'was assigned', 'joined' => 'joined the chat', 'took_over' => 'took over from GIA',
    'attended' => 'attended (walk-in)', 'escalated' => 'escalated', 'note' => 'added a note',
    'resolved' => 'resolved the case', 'reopened' => 'reopened', 'closed' => 'closed',
];
?>
<div class="container my-4">
  <a href="<?= root.admin ?>/crm/inbox" class="text-xs text-gray-500 hover:text-violet-600 inline-flex items-center gap-1 mb-3">
    <span class="material-symbols-outlined !text-[16px]">arrow_back</span> Back to inbox
  </a>

  <!-- Collision banner (populated by presence poll) -->
  <div id="crm-collision" class="mb-3 hidden text-sm rounded-lg px-3 py-2" style="background:#FBF1DF;color:#8a5a08"></div>

  <!-- Case header -->
  <div class="bg-white border border-gray-100 rounded-xl p-5 mb-4">
    <div class="flex items-start justify-between gap-4 flex-wrap">
      <div>
        <div class="flex items-center gap-3">
          <span class="font-mono text-sm font-bold text-violet-700"><?= htmlspecialchars($ref ?: 'CASE —') ?></span>
          <span class="text-[11px] font-semibold uppercase tracking-wide rounded px-2 py-0.5" style="color:#fff;background:<?= $statusColor ?>"><?= htmlspecialchars($status) ?></span>
          <span class="text-[11px] text-gray-400 uppercase"><?= htmlspecialchars((string) ($conv['channel'] ?? 'web')) ?></span>
        </div>
        <div class="text-sm text-gray-700 mt-1"><?= htmlspecialchars((string) ($case['contact_name'] ?? ($conv['channel_user_id'] ?? 'Guest'))) ?></div>
        <?php if (!empty($case['resolved_at'])): ?>
          <div class="text-xs text-green-700 mt-1">Resolved by <strong><?= htmlspecialchars((string) $case['resolved_by']) ?></strong> on <?= htmlspecialchars((string) $case['resolved_at']) ?></div>
        <?php endif; ?>
        <!-- Tags -->
        <div id="crm-tags" class="flex flex-wrap items-center gap-1.5 mt-2">
          <?php foreach (($case['tags'] ?? []) as $tg): ?>
            <span class="crm-tag inline-flex items-center gap-1 text-[11px] bg-violet-50 text-violet-700 rounded-full px-2 py-0.5" data-tag="<?= htmlspecialchars($tg) ?>">
              <?= htmlspecialchars($tg) ?>
              <?php if (!empty($d['can_resolve'])): ?><button type="button" class="crm-tag-x text-violet-400 hover:text-violet-700" title="remove">&times;</button><?php endif; ?>
            </span>
          <?php endforeach; ?>
          <?php if (!empty($d['can_resolve'])): ?>
            <input id="crm-tag-input" class="text-[11px] border border-gray-200 rounded-full px-2 py-0.5 w-28" placeholder="+ add tag" maxlength="40">
          <?php endif; ?>
        </div>
      </div>
      <div class="flex items-center gap-2">
        <?php if (!empty($d['macros'])): ?>
          <select id="crm-macro" class="text-xs border border-gray-200 rounded-lg px-2 py-2 text-gray-600">
            <option value="">Apply macro…</option>
            <?php foreach ($d['macros'] as $mrow): ?><option value="<?= (int) $mrow['id'] ?>"><?= htmlspecialchars($mrow['title']) ?></option><?php endforeach; ?>
          </select>
        <?php endif; ?>
        <?php if (!empty($d['can_resolve']) && $ref && $status !== 'resolved'): ?>
          <button id="crm-resolve" class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#1F9D6B">Mark resolved</button>
        <?php endif; ?>
      </div>
    </div>
  </div>

  <div class="grid grid-cols-1 lg:grid-cols-3 gap-4">
    <!-- Transcript -->
    <div class="lg:col-span-2 bg-white border border-gray-100 rounded-xl p-5">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">Conversation</h2>
      <?php if (empty($msgs)): ?>
        <div class="text-sm text-gray-400">No messages recorded.</div>
      <?php else: foreach ($msgs as $m):
        $isStaff = !empty($m['is_staff']); $isUser = ($m['role'] ?? '') === 'user';
        $align = $isUser ? 'items-start' : 'items-end';
        $bubble = $isUser ? 'bg-gray-100 text-gray-800' : ($isStaff ? 'bg-violet-600 text-white' : 'bg-blue-50 text-blue-900');
        $tag = $isUser ? 'Customer' : ($isStaff ? ('Staff' . (!empty($m['staff_id']) ? ' · ' . htmlspecialchars((string) $m['staff_id']) : '')) : 'GIA');
      ?>
        <div class="flex flex-col <?= $align ?> mb-3">
          <span class="text-[10px] text-gray-400 mb-0.5"><?= $tag ?> · <?= htmlspecialchars((string) ($m['created_at'] ?? '')) ?></span>
          <div class="max-w-[85%] rounded-xl px-3 py-2 text-sm <?= $bubble ?>"><?= nl2br(htmlspecialchars((string) ($m['text'] ?? ''))) ?></div>
        </div>
      <?php endforeach; endif; ?>
    </div>

    <!-- Email thread + reply (only when the case has email) -->
    <?php $emails = $d['emails'] ?? []; if (!empty($emails)): ?>
    <div class="lg:col-span-2 bg-white border border-gray-100 rounded-xl p-5">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">Email</h2>
      <?php foreach ($emails as $em): $out = ($em['direction'] ?? 'in') === 'out'; ?>
        <div class="mb-3 rounded-lg border <?= $out ? 'border-violet-100 bg-violet-50/40' : 'border-gray-100' ?> p-3">
          <div class="text-[11px] text-gray-500 mb-1">
            <strong><?= $out ? 'Sent' : 'Received' ?></strong>
            · from <?= htmlspecialchars((string) ($em['from_email'] ?? '')) ?>
            <?= !empty($em['to_email']) ? '→ ' . htmlspecialchars((string) $em['to_email']) : '' ?>
            · <?= htmlspecialchars((string) ($em['sent_at'] ?: $em['created_at'])) ?>
          </div>
          <div class="text-xs font-medium text-gray-700"><?= htmlspecialchars((string) ($em['subject'] ?? '')) ?></div>
          <div class="text-sm text-gray-800 mt-1 whitespace-pre-wrap"><?= htmlspecialchars(mb_strimwidth((string) ($em['body_text'] ?? ''), 0, 1200, '…')) ?></div>
        </div>
      <?php endforeach; ?>

      <?php if (!empty($d['can_email']) && !empty($d['reply_to'])): $dft = $d['draft'] ?? ['subject' => '', 'body' => '']; ?>
        <div class="border-t border-gray-100 pt-3 mt-3">
          <div class="flex items-center gap-2 mb-2">
            <select id="crm-em-canned" class="border border-gray-200 rounded-lg px-2 py-1.5 text-xs text-gray-600">
              <option value="">Insert canned reply…</option>
            </select>
            <?php if (!empty($dft['body'])): ?><span class="text-[11px] text-violet-600">Draft restored</span><?php endif; ?>
          </div>
          <input id="crm-em-subject" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2" placeholder="Subject (Re: …)" value="<?= htmlspecialchars((string) $dft['subject']) ?>">
          <textarea id="crm-em-body" rows="3" class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm" placeholder="Reply to <?= htmlspecialchars((string) $d['reply_to']) ?>…"><?= htmlspecialchars((string) $dft['body']) ?></textarea>
          <div class="flex items-center gap-3 mt-2">
            <button id="crm-em-send" class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#6D4AE0">Send reply</button>
            <button id="crm-em-draft" type="button" class="text-sm font-semibold px-4 py-2 rounded-lg border border-gray-200 text-gray-700">Save draft</button>
            <span id="crm-em-result" class="text-sm"></span>
          </div>
        </div>
      <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- People involved -->
    <div class="bg-white border border-gray-100 rounded-xl p-5">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">People involved</h2>
      <?php if (empty($parts)): ?>
        <div class="text-sm text-gray-400">No staff activity recorded yet.</div>
      <?php else: ?>
        <ol class="relative border-l border-gray-100 ml-2">
          <?php foreach ($parts as $p): ?>
            <li class="ml-4 pb-3">
              <span class="absolute -left-[5px] w-2.5 h-2.5 rounded-full bg-violet-400"></span>
              <div class="text-sm text-gray-800">
                <strong><?= htmlspecialchars((string) ($p['staff_name'] ?: $p['staff_id'])) ?></strong>
                <?= htmlspecialchars($actLabel[$p['action']] ?? $p['action']) ?>
              </div>
              <?php if (!empty($p['detail'])): ?><div class="text-xs text-gray-500"><?= htmlspecialchars((string) $p['detail']) ?></div><?php endif; ?>
              <div class="text-[10px] text-gray-400"><?= htmlspecialchars((string) $p['created_at']) ?></div>
            </li>
          <?php endforeach; ?>
        </ol>
      <?php endif; ?>
    </div>
  </div>
</div>

<script>
// Collision detection: heartbeat presence, warn if another agent is here too.
(function () {
  var convId = <?= (int) ($conv['id'] ?? 0) ?>;
  var banner = document.getElementById('crm-collision');
  if (!convId || !banner) { return; }
  function poll() {
    fetch('<?= root.admin ?>/crm/case/presence/' + convId)
      .then(function (r) { return r.json(); })
      .then(function (j) {
        var o = (j && j.others) || [];
        if (o.length) {
          var names = o.map(function (x) { return x.name + (x.mode === 'replying' ? ' (replying)' : ''); }).join(', ');
          banner.textContent = '⚠ ' + names + (o.length === 1 ? ' is also viewing this case.' : ' are also viewing this case.');
          banner.classList.remove('hidden');
        } else { banner.classList.add('hidden'); }
      })
      .catch(function () {});
  }
  poll();
  var iv = setInterval(poll, 15000);
  window.addEventListener('pagehide', function () { clearInterval(iv); });
})();

(function () {
  var btn = document.getElementById('crm-resolve');
  if (!btn) { return; }
  btn.addEventListener('click', function () {
    var note = prompt('Resolution note (optional):') || '';
    btn.disabled = true; btn.textContent = 'Resolving…';
    var fd = new FormData();
    fd.append('csrf_token', <?= json_encode((string) ($d['csrf'] ?? '')) ?>);
    fd.append('case_ref', <?= json_encode((string) $ref) ?>);
    fd.append('note', note);
    fetch('<?= root.admin ?>/crm/case/resolve', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok) { location.reload(); }
        else { alert((j && j.message) || 'Could not resolve.'); btn.disabled = false; btn.textContent = 'Mark resolved'; }
      })
      .catch(function () { alert('Network error.'); btn.disabled = false; btn.textContent = 'Mark resolved'; });
  });
})();

// Macro: apply to this case then reload
(function () {
  var sel = document.getElementById('crm-macro'); if (!sel) return;
  sel.addEventListener('change', function () {
    if (!sel.value) return;
    var fd = new FormData();
    fd.append('csrf_token', <?= json_encode((string) ($d['csrf'] ?? '')) ?>);
    fd.append('case_ref', <?= json_encode((string) $ref) ?>);
    fd.append('macro_id', sel.value);
    sel.disabled = true;
    fetch('<?= root.admin ?>/crm/case/macro', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) { if (j && j.ok) { location.reload(); } else { alert((j && j.message) || 'Macro failed.'); sel.disabled = false; sel.value = ''; } })
      .catch(function () { alert('Network error.'); sel.disabled = false; });
  });
})();

// Tags: add on Enter, remove on ×
(function () {
  var box = document.getElementById('crm-tags'); if (!box) return;
  var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>, ref = <?= json_encode((string) $ref) ?>;
  function post(op, tag) {
    var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('case_ref', ref); fd.append('op', op); fd.append('tag', tag);
    return fetch('<?= root.admin ?>/crm/case/tag', { method: 'POST', body: fd }).then(function (r) { return r.json(); });
  }
  function render(tags) {
    var inp = document.getElementById('crm-tag-input');
    box.querySelectorAll('.crm-tag').forEach(function (e) { e.remove(); });
    (tags || []).forEach(function (t) {
      var s = document.createElement('span');
      s.className = 'crm-tag inline-flex items-center gap-1 text-[11px] bg-violet-50 text-violet-700 rounded-full px-2 py-0.5';
      s.setAttribute('data-tag', t);
      s.innerHTML = '';
      s.appendChild(document.createTextNode(t + ' '));
      var x = document.createElement('button'); x.type = 'button'; x.className = 'crm-tag-x text-violet-400 hover:text-violet-700'; x.textContent = '×';
      s.appendChild(x);
      box.insertBefore(s, inp);
    });
  }
  box.addEventListener('click', function (e) {
    if (!e.target.classList.contains('crm-tag-x')) return;
    var tag = e.target.closest('.crm-tag').getAttribute('data-tag');
    post('remove', tag).then(function (j) { if (j && j.ok) render(j.tags); });
  });
  var inp = document.getElementById('crm-tag-input');
  if (inp) inp.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter') return; e.preventDefault();
    var v = inp.value.trim(); if (!v) return;
    post('add', v).then(function (j) { if (j && j.ok) { render(j.tags); inp.value = ''; } });
  });
})();

// Email reply + canned replies + draft
(function () {
  var send = document.getElementById('crm-em-send');
  if (!send) { return; }
  var out = document.getElementById('crm-em-result');
  var bodyEl = document.getElementById('crm-em-body');
  var subjEl = document.getElementById('crm-em-subject');
  var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>;
  var ref = <?= json_encode((string) $ref) ?>;

  // Load canned replies into the picker; inserting appends to the body.
  var picker = document.getElementById('crm-em-canned');
  if (picker) {
    fetch('<?= root.admin ?>/crm/canned/list').then(function (r) { return r.json(); }).then(function (list) {
      (list || []).forEach(function (c) {
        var o = document.createElement('option'); o.value = c.id; o.textContent = c.title; o._body = c.body; picker.appendChild(o);
      });
    }).catch(function () {});
    picker.addEventListener('change', function () {
      var opt = picker.options[picker.selectedIndex];
      if (opt && opt._body) { bodyEl.value = (bodyEl.value ? bodyEl.value + '\n\n' : '') + opt._body; }
      picker.value = '';
    });
  }

  // Save draft
  var draftBtn = document.getElementById('crm-em-draft');
  if (draftBtn) draftBtn.addEventListener('click', function () {
    var fd = new FormData();
    fd.append('csrf_token', csrf); fd.append('case_ref', ref);
    fd.append('subject', subjEl.value || ''); fd.append('body', bodyEl.value || '');
    out.textContent = 'Saving…'; out.style.color = '#6B6B76';
    fetch('<?= root.admin ?>/crm/email/draft', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) { out.textContent = (j && j.message) || '—'; out.style.color = (j && j.ok) ? '#1F9D6B' : '#B4232A'; })
      .catch(function () { out.textContent = 'Network error.'; out.style.color = '#B4232A'; });
  });

  send.addEventListener('click', function () {
    var body = (document.getElementById('crm-em-body').value || '').trim();
    if (!body) { out.textContent = 'Write a reply first.'; out.style.color = '#B4232A'; return; }
    send.disabled = true; out.textContent = 'Sending…'; out.style.color = '#6B6B76';
    var fd = new FormData();
    fd.append('csrf_token', <?= json_encode((string) ($d['csrf'] ?? '')) ?>);
    fd.append('case_ref', <?= json_encode((string) $ref) ?>);
    fd.append('to', <?= json_encode((string) ($d['reply_to'] ?? '')) ?>);
    fd.append('subject', document.getElementById('crm-em-subject').value || '');
    fd.append('body', body);
    fetch('<?= root.admin ?>/crm/email/reply', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) {
        if (j && j.ok) { location.reload(); }
        else { out.textContent = (j && j.message) || 'Could not send.'; out.style.color = '#B4232A'; send.disabled = false; }
      })
      .catch(function () { out.textContent = 'Network error.'; out.style.color = '#B4232A'; send.disabled = false; });
  });
})();
</script>
