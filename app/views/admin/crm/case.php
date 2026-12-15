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
      </div>
      <?php if (!empty($d['can_resolve']) && $ref && $status !== 'resolved'): ?>
        <button id="crm-resolve" class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#1F9D6B">Mark resolved</button>
      <?php endif; ?>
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
</script>
