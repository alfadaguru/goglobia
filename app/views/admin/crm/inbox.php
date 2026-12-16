<?php
// app/views/admin/crm/inbox.php — unified CRM inbox (Phase B).
// One queue across every channel; each row opens its Case. $crmInbox set by route.
@$SECURE or die('Access Denied!');
$d = $crmInbox ?? ['rows' => [], 'filter' => 'all', 'me' => '', 'can_edit' => false];
$filters = [
    'all' => 'All', 'unassigned' => 'Unassigned', 'mine' => 'Assigned to me',
    'needs_human' => 'Needs human',
    'channel:web' => 'Web', 'channel:whatsapp' => 'WhatsApp',
    'channel:telegram' => 'Telegram', 'channel:messenger' => 'Messenger', 'channel:email' => 'Email',
];
$chIcon = ['web' => 'language', 'whatsapp' => 'chat', 'telegram' => 'send', 'messenger' => 'forum', 'email' => 'mail'];
?>
<div class="container my-4">
  <div class="mb-4 flex items-center gap-3">
    <span class="w-9 h-9 rounded-lg bg-violet-100 flex items-center justify-center"><span class="material-symbols-outlined text-violet-600">forum</span></span>
    <div>
      <h1 class="text-xl font-bold text-gray-900">Inbox</h1>
      <p class="text-sm text-gray-500 mt-0.5">Every conversation, every channel — one queue.</p>
    </div>
  </div>

  <div class="flex flex-wrap gap-2 mb-4">
    <?php foreach ($filters as $key => $label): $on = ($d['filter'] === $key) || ($d['filter'] === '' && $key === 'all'); ?>
      <a href="<?= root.admin ?>/crm/inbox?filter=<?= urlencode($key) ?>"
         class="text-xs font-medium px-3 py-1.5 rounded-full border <?= $on ? 'bg-violet-600 text-white border-violet-600' : 'bg-white text-gray-600 border-gray-200 hover:border-violet-300' ?>">
        <?= htmlspecialchars($label) ?>
      </a>
    <?php endforeach; ?>
    <?php if (!empty($d['all_tags'])): $curTag = strpos((string)$d['filter'],'tag:')===0 ? substr($d['filter'],4) : ''; ?>
      <select onchange="if(this.value)location.href='<?= root.admin ?>/crm/inbox?filter=tag:'+encodeURIComponent(this.value); else location.href='<?= root.admin ?>/crm/inbox';"
              class="text-xs border rounded-full px-3 py-1.5 <?= $curTag!==''?'bg-violet-600 text-white border-violet-600':'bg-white text-gray-600 border-gray-200' ?>">
        <option value="">Tag…</option>
        <?php foreach ($d['all_tags'] as $tg): ?>
          <option value="<?= htmlspecialchars($tg['tag']) ?>" <?= $curTag===$tg['tag']?'selected':'' ?>><?= htmlspecialchars($tg['tag']) ?> (<?= (int)$tg['n'] ?>)</option>
        <?php endforeach; ?>
      </select>
    <?php endif; ?>
  </div>

  <?php if (!empty($d['saved_views']) || (!empty($d['filter']) && $d['filter'] !== 'all')): ?>
  <div class="flex flex-wrap items-center gap-2 mb-4 text-xs">
    <?php if (!empty($d['saved_views'])): ?><span class="text-gray-400">Saved:</span><?php endif; ?>
    <?php foreach (($d['saved_views'] ?? []) as $v): ?>
      <span class="inline-flex items-center gap-1 bg-gray-100 rounded-full pl-2.5 pr-1 py-0.5">
        <a href="<?= root.admin ?>/crm/inbox?filter=<?= urlencode($v['filter']) ?>" class="text-gray-700 hover:text-violet-700"><?= htmlspecialchars($v['name']) ?></a>
        <form method="post" action="<?= root.admin ?>/crm/inbox/view/delete" class="inline" onsubmit="return confirm('Delete saved view?')">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>"><input type="hidden" name="id" value="<?= (int) $v['id'] ?>">
          <button class="text-gray-400 hover:text-red-600">&times;</button>
        </form>
      </span>
    <?php endforeach; ?>
    <?php if (!empty($d['filter']) && $d['filter'] !== 'all' && !empty($d['can_edit'])): ?>
      <form method="post" action="<?= root.admin ?>/crm/inbox/view/save" class="inline-flex items-center gap-1">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
        <input type="hidden" name="filter" value="<?= htmlspecialchars($d['filter']) ?>">
        <input name="name" placeholder="name this view" maxlength="80" class="border border-gray-200 rounded-full px-2 py-0.5 text-xs w-32" required>
        <button class="text-violet-600 hover:underline">★ Save view</button>
      </form>
    <?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
    <?php if (empty($d['rows'])): ?>
      <div class="p-8 text-center text-sm text-gray-400">No conversations in this view.</div>
    <?php else: foreach ($d['rows'] as $r):
      $ch = (string) ($r['channel'] ?? 'web');
      $icon = $chIcon[$ch] ?? 'chat_bubble';
      $who = $r['channel_user_id'] ?: ($r['user_id'] ?: 'Guest');
      $msg = trim((string) ($r['last_message'] ?? '')) ?: '(no message yet)';
    ?>
      <div class="flex items-center border-b border-gray-50 last:border-0 hover:bg-gray-50">
      <?php if (!empty($d['can_edit']) && !empty($r['case_ref'])): ?>
        <input type="checkbox" class="crm-bulk-cb ml-3 flex-shrink-0" value="<?= htmlspecialchars($r['case_ref']) ?>">
      <?php endif; ?>
      <?php
        // Conversation-backed rows link by numeric id; EMAIL-origin cases (id=0,
        // no gia_conversation) link by case_ref so they're reachable at all.
        $caseHref = ((int) $r['id'] > 0)
            ? (root.admin.'/crm/case/'.(int) $r['id'])
            : (root.admin.'/crm/case/ref/'.rawurlencode((string) ($r['case_ref'] ?? '')));
      ?>
      <a href="<?= $caseHref ?>"
         class="flex items-center gap-3 px-4 py-3 flex-1 min-w-0 transition">
        <span class="material-symbols-outlined !text-[20px] text-gray-400 flex-shrink-0"><?= htmlspecialchars($icon) ?></span>
        <div class="min-w-0 flex-1">
          <div class="flex items-center gap-2">
            <span class="text-sm font-medium text-gray-900 truncate"><?= htmlspecialchars((string) $who) ?></span>
            <span class="text-[10px] uppercase tracking-wide text-gray-400"><?= htmlspecialchars($ch) ?></span>
            <?php if (!empty($r['case_ref'])): ?>
              <span class="text-[10px] font-mono text-violet-600 bg-violet-50 rounded px-1.5 py-0.5"><?= htmlspecialchars($r['case_ref']) ?></span>
            <?php endif; ?>
            <?php foreach (($d['row_tags'][$r['case_ref']] ?? []) as $tg): ?>
              <span class="text-[10px] text-gray-600 bg-gray-100 rounded-full px-1.5 py-0.5"><?= htmlspecialchars($tg) ?></span>
            <?php endforeach; ?>
          </div>
          <div class="text-xs text-gray-500 truncate"><?= htmlspecialchars(mb_strimwidth($msg, 0, 90, '…')) ?></div>
        </div>
        <div class="flex items-center gap-1.5 flex-shrink-0">
          <?php if (!empty($r['needs_human'])): ?><span class="text-[10px] font-semibold text-orange-700 bg-orange-100 rounded px-2 py-0.5">needs human</span><?php endif; ?>
          <?php if (!empty($r['staff_active'])): ?><span class="text-[10px] font-semibold text-green-700 bg-green-100 rounded px-2 py-0.5">staff active</span><?php endif; ?>
          <?php if (!empty($r['assigned_staff_id'])): ?><span class="material-symbols-outlined !text-[16px] text-gray-400 mr-3" title="assigned">person</span><?php endif; ?>
        </div>
      </a>
      </div>
    <?php endforeach; endif; ?>
  </div>
  <p class="text-xs text-gray-400 mt-3">Showing up to 100 most-recent open conversations.</p>

  <?php if (!empty($d['can_edit'])): ?>
  <!-- Bulk action bar (appears when rows are selected) -->
  <div id="crm-bulkbar" class="fixed bottom-4 left-1/2 -translate-x-1/2 bg-gray-900 text-white rounded-xl shadow-lg px-4 py-2.5 flex items-center gap-3 text-sm" style="display:none;z-index:60">
    <span id="crm-bulkn">0 selected</span>
    <button data-act="assign_me" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Assign to me</button>
    <button data-act="resolve" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Resolve</button>
    <button data-act="close" class="crm-bulk-act px-3 py-1 rounded-lg bg-white/10 hover:bg-white/20">Close</button>
    <button id="crm-bulk-clear" class="text-white/50 hover:text-white">✕</button>
  </div>
  <script>
  (function () {
    var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>;
    var bar = document.getElementById('crm-bulkbar'), n = document.getElementById('crm-bulkn');
    function selected() { return [].slice.call(document.querySelectorAll('.crm-bulk-cb:checked')).map(function (c) { return c.value; }); }
    function refresh() { var s = selected(); n.textContent = s.length + ' selected'; bar.style.display = s.length ? 'flex' : 'none'; }
    document.querySelectorAll('.crm-bulk-cb').forEach(function (c) { c.addEventListener('change', refresh); });
    var clr = document.getElementById('crm-bulk-clear');
    if (clr) clr.addEventListener('click', function () { document.querySelectorAll('.crm-bulk-cb:checked').forEach(function (c) { c.checked = false; }); refresh(); });
    document.querySelectorAll('.crm-bulk-act').forEach(function (b) {
      b.addEventListener('click', function () {
        var refs = selected(); if (!refs.length) return;
        var act = b.getAttribute('data-act');
        if (!confirm(act.replace('_', ' ') + ' ' + refs.length + ' case(s)?')) return;
        var fd = new FormData(); fd.append('csrf_token', csrf); fd.append('action', act); fd.append('case_refs', refs.join(','));
        b.disabled = true;
        fetch('<?= root.admin ?>/crm/inbox/bulk', { method: 'POST', body: fd })
          .then(function (r) { return r.json(); })
          .then(function (j) { if (j && j.ok) { location.reload(); } else { alert((j && j.message) || 'Bulk action failed.'); b.disabled = false; } })
          .catch(function () { alert('Network error.'); b.disabled = false; });
      });
    });
  })();
  </script>
  <?php endif; ?>
</div>
