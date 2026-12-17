<?php
// app/views/admin/crm/settings.php — CRM settings: canned replies + SLA policy.
@$SECURE or die('Access Denied!');
$d = $crmSettings ?? ['canned' => [], 'sla' => [], 'csrf' => ''];
?>
<div class="container my-4">
  <?php if (isset($_SESSION['message'])): ?>
    <div class="mb-4 flex items-center gap-2 p-3 rounded-lg" style="<?= $_SESSION['message']['type'] === 'success' ? 'background:#dcfce7;color:#166534' : 'background:#fee2e2;color:#991b1b' ?>">
      <span class="material-symbols-outlined"><?= $_SESSION['message']['type'] === 'success' ? 'check_circle' : 'error' ?></span>
      <div><?= htmlspecialchars($_SESSION['message']['text']) ?></div>
    </div>
    <?php unset($_SESSION['message']); ?>
  <?php endif; ?>

  <div class="mb-5 flex items-center gap-3">
    <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">tune</span></span>
    <div><h1 class="text-xl font-bold text-gray-900">CRM Settings</h1><p class="text-sm text-gray-500 mt-0.5">Canned replies and SLA targets.</p></div>
  </div>

  <div class="grid grid-cols-1 lg:grid-cols-2 gap-4">
    <!-- SLA policy -->
    <form method="post" action="<?= root.admin ?>/crm/settings/sla/save" class="bg-white border border-gray-100 rounded-xl p-5">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">SLA targets (hours to first response)</h2>
      <?php foreach (['urgent' => 'Urgent', 'high' => 'High', 'normal' => 'Normal', 'low' => 'Low'] as $k => $lbl): ?>
        <label class="flex items-center justify-between mb-2 text-sm">
          <span class="text-gray-600"><?= $lbl ?></span>
          <input name="sla_<?= $k ?>" type="number" min="1" value="<?= (int) ($d['sla'][$k] ?? 24) ?>" class="w-24 border border-gray-200 rounded-lg px-3 py-1.5 text-sm text-right">
        </label>
      <?php endforeach; ?>
      <button class="mt-3 text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#6D4AE0">Save SLA policy</button>
      <p class="text-xs text-gray-400 mt-2">The SLA sweep (every ~10 min) alerts the assignee when an open ticket passes its target.</p>
    </form>

    <!-- Canned replies -->
    <div class="bg-white border border-gray-100 rounded-xl p-5">
      <h2 class="text-sm font-semibold text-gray-900 mb-3">Canned replies</h2>
      <?php if (!empty($d['canned'])): ?>
        <div class="mb-4 divide-y divide-gray-50">
          <?php foreach ($d['canned'] as $r): ?>
            <div class="py-2 flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="text-sm font-medium text-gray-800"><?= htmlspecialchars($r['title']) ?></div>
                <div class="text-xs text-gray-500 truncate"><?= htmlspecialchars(mb_strimwidth((string) $r['body'], 0, 80, '…')) ?></div>
              </div>
              <form method="post" action="<?= root.admin ?>/crm/settings/canned/delete" onsubmit="return confirm('Delete this reply?')">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>"><input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <button class="text-xs text-red-500 hover:underline">Delete</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <form method="post" action="<?= root.admin ?>/crm/settings/canned/save">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
        <input name="title" placeholder="Title (e.g. Refund received)" required class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-2">
        <textarea name="body" rows="3" placeholder="Reply text…" required class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></textarea>
        <button class="mt-2 text-sm font-semibold px-4 py-2 rounded-lg border border-gray-200 text-gray-700">Add canned reply</button>
      </form>
    </div>

    <!-- Macros -->
    <div class="bg-white border border-gray-100 rounded-xl p-5 lg:col-span-2">
      <h2 class="text-sm font-semibold text-gray-900 mb-1">Macros</h2>
      <p class="text-xs text-gray-500 mb-3">One-click action sets agents can apply to a case (set status, assign to me, add tags, add a note).</p>
      <?php if (!empty($d['macros'])): ?>
        <div class="mb-4 divide-y divide-gray-50">
          <?php foreach ($d['macros'] as $mrow): $act = json_decode((string) $mrow['actions'], true) ?: []; ?>
            <div class="py-2 flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="text-sm font-medium text-gray-800"><?= htmlspecialchars($mrow['title']) ?></div>
                <div class="text-xs text-gray-500">
                  <?= !empty($act['set_status']) ? 'status→' . htmlspecialchars($act['set_status']) . ' · ' : '' ?>
                  <?= !empty($act['assign_me']) ? 'assign-me · ' : '' ?>
                  <?= !empty($act['add_tags']) ? 'tags: ' . htmlspecialchars(implode(',', (array) $act['add_tags'])) . ' · ' : '' ?>
                  <?= !empty($act['note']) ? 'note' : '' ?>
                </div>
              </div>
              <form method="post" action="<?= root.admin ?>/crm/macros/delete" onsubmit="return confirm('Delete this macro?')">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>"><input type="hidden" name="id" value="<?= (int) $mrow['id'] ?>">
                <button class="text-xs text-red-500 hover:underline">Delete</button>
              </form>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
      <form method="post" action="<?= root.admin ?>/crm/macros/save" class="grid grid-cols-1 md:grid-cols-2 gap-3 items-end">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
        <label class="block"><span class="text-xs text-gray-600">Title</span>
          <input name="title" required placeholder="e.g. Close as spam" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
        <label class="block"><span class="text-xs text-gray-600">Set status</span>
          <select name="set_status" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm">
            <option value="">(no change)</option><option value="pending">pending</option><option value="resolved">resolved</option><option value="close">close</option>
          </select></label>
        <label class="block"><span class="text-xs text-gray-600">Add tags (comma-sep)</span>
          <input name="add_tags" placeholder="spam, refund" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
        <label class="flex items-center gap-2 text-sm mt-5"><input type="checkbox" name="assign_me" value="1"> Assign to me</label>
        <label class="block md:col-span-2"><span class="text-xs text-gray-600">Internal note (optional)</span>
          <input name="note" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
        <button class="md:col-span-2 text-sm font-semibold px-4 py-2 rounded-lg text-white justify-self-start" style="background:#6D4AE0">Add macro</button>
      </form>
    </div>
  </div>
</div>
