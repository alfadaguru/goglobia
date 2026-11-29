<?php @$SECURE or die('Access Denied!'); ?>
<?php
  $events      = (isset($events) && is_array($events)) ? $events : [];
  $actorNames  = (isset($actorNames) && is_array($actorNames)) ? $actorNames : [];
  $staffList   = (isset($staffList) && is_array($staffList)) ? $staffList : [];
  $eventLabels = (isset($eventLabels) && is_array($eventLabels)) ? $eventLabels : [];
  $propList    = (isset($propList) && is_array($propList)) ? $propList : [];
  $f           = (isset($filters) && is_array($filters)) ? $filters : [];
  $base        = root . 'supplier/staff-activity';
  // Icon per event family.
  $iconFor = function (string $ev): string {
      if (strpos($ev, 'reservation') === 0) return 'event_available';
      if (strpos($ev, 'guest') === 0)       return 'person';
      if (strpos($ev, 'customer') === 0)    return 'contacts';
      if (strpos($ev, 'cashier') === 0)     return 'point_of_sale';
      if (strpos($ev, 'hk') === 0 || strpos($ev, 'room') === 0) return 'cleaning_services';
      if (strpos($ev, 'lostfound') === 0)   return 'inventory';
      if (strpos($ev, 'laundry') === 0)     return 'local_laundry_service';
      if (strpos($ev, 'minibar') === 0)     return 'liquor';
      if (strpos($ev, 'pos') === 0)         return 'restaurant';
      if (strpos($ev, 'payment') === 0 || strpos($ev, 'tax') === 0) return 'payments';
      if (strpos($ev, 'role') === 0 || strpos($ev, 'staff') === 0)  return 'admin_panel_settings';
      if (strpos($ev, 'property') === 0)    return 'apartment';
      return 'bolt';
  };
?>
<div class="max-w-7xl mx-auto px-4 py-8 space-y-5">

  <div class="flex items-start justify-between gap-3 flex-wrap">
    <div>
      <h1 class="text-2xl font-bold text-gray-900">Staff activity</h1>
      <p class="text-sm text-gray-600">A detailed record of everything your staff do — who did what, to what, when, and from which IP. Write actions only.</p>
    </div>
    <a href="<?= root ?>supplier/dashboard" class="text-sm text-blue-600 hover:underline whitespace-nowrap">&larr; Dashboard</a>
  </div>

  <!-- Filters -->
  <form method="GET" action="<?= $base ?>" class="card p-4 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">Staff member</label>
      <select name="actor" class="input text-sm">
        <option value="">All staff</option>
        <?php foreach ($staffList as $uid => $nm): ?>
          <option value="<?= htmlspecialchars((string) $uid) ?>" <?= ($f['actor'] ?? '') === (string) $uid ? 'selected' : '' ?>><?= htmlspecialchars((string) $nm) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">Action</label>
      <select name="event" class="input text-sm">
        <option value="">All actions</option>
        <?php foreach ($eventLabels as $ev => $lbl): ?>
          <option value="<?= htmlspecialchars((string) $ev) ?>" <?= ($f['event'] ?? '') === (string) $ev ? 'selected' : '' ?>><?= htmlspecialchars((string) $lbl) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php if (!empty($propList)): ?>
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">Property</label>
      <select name="stay_id" class="input text-sm">
        <option value="0">All properties</option>
        <?php foreach ($propList as $pid => $pn): ?>
          <option value="<?= (int) $pid ?>" <?= (int) ($f['stay_id'] ?? 0) === (int) $pid ? 'selected' : '' ?>><?= htmlspecialchars((string) $pn) ?></option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">From</label>
      <input type="date" name="from" value="<?= htmlspecialchars((string) ($f['from'] ?? '')) ?>" class="input text-sm">
    </div>
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">To</label>
      <input type="date" name="to" value="<?= htmlspecialchars((string) ($f['to'] ?? '')) ?>" class="input text-sm">
    </div>
    <div class="form-control">
      <label class="block text-xs text-gray-600 mb-1">Search</label>
      <input type="text" name="q" value="<?= htmlspecialchars((string) ($f['q'] ?? '')) ?>" placeholder="action / subject…" class="input text-sm">
    </div>
    <div class="flex gap-2 sm:col-span-2 lg:col-span-6">
      <button type="submit" class="btn emerald text-sm"><span class="flex items-center gap-1"><span class="material-symbols-outlined text-sm">filter_alt</span> Apply</span></button>
      <a href="<?= $base ?>" class="btn secondary text-sm">Clear</a>
      <span class="ml-auto self-center text-xs text-gray-400"><?= count($events) ?> record<?= count($events) === 1 ? '' : 's' ?> (latest 500)</span>
    </div>
  </form>

  <!-- Table -->
  <div class="card p-0 overflow-hidden">
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead>
          <tr class="text-left text-gray-500 bg-gray-50 border-b border-gray-200">
            <th class="px-4 py-2.5 font-medium">When</th>
            <th class="px-4 py-2.5 font-medium">Staff member</th>
            <th class="px-4 py-2.5 font-medium">Action</th>
            <th class="px-4 py-2.5 font-medium">On</th>
            <th class="px-4 py-2.5 font-medium">IP</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-gray-100">
          <?php if (empty($events)): ?>
            <tr><td colspan="5" class="px-4 py-10 text-center text-gray-400 text-sm">No staff activity recorded for these filters yet.</td></tr>
          <?php else: foreach ($events as $e):
            $ev   = (string) ($e['event'] ?? '');
            $meta = json_decode((string) ($e['meta'] ?? ''), true); if (!is_array($meta)) { $meta = []; }
            $label = (string) ($meta['label'] ?? ($eventLabels[$ev] ?? $ev));
            $actor = (string) ($e['actor_user_id'] ?? '');
            $actorNm = $actorNames[$actor] ?? ($staffList[$actor] ?? $actor);
            $isOwner = (($meta['actor_role'] ?? '') === 'owner');
            $subjType = (string) ($e['subject_type'] ?? '');
            $subjId   = (string) ($e['subject_id'] ?? '');
            $stayNm   = (!empty($meta['stay_id']) && isset($propList[(int) $meta['stay_id']])) ? $propList[(int) $meta['stay_id']] : '';
          ?>
            <tr class="hover:bg-gray-50">
              <td class="px-4 py-2.5 text-gray-500 whitespace-nowrap text-xs"><?= htmlspecialchars((string) ($e['created_at'] ?? '')) ?></td>
              <td class="px-4 py-2.5">
                <span class="font-medium text-gray-900"><?= htmlspecialchars((string) $actorNm) ?></span>
                <?php if ($isOwner): ?><span class="ml-1 text-[10px] font-semibold text-violet-700 bg-violet-50 rounded px-1">OWNER</span>
                <?php else: ?><span class="ml-1 text-[10px] font-semibold text-blue-700 bg-blue-50 rounded px-1">STAFF</span><?php endif; ?>
              </td>
              <td class="px-4 py-2.5">
                <span class="inline-flex items-center gap-1.5 text-gray-800">
                  <span class="material-symbols-outlined text-base text-gray-400"><?= htmlspecialchars($iconFor($ev)) ?></span>
                  <?= htmlspecialchars($label) ?>
                </span>
              </td>
              <td class="px-4 py-2.5 text-gray-600 text-xs">
                <?php if ($subjType !== ''): ?><?= htmlspecialchars($subjType) ?><?= $subjId !== '' ? ' <span class="text-gray-400">#' . htmlspecialchars($subjId) . '</span>' : '' ?><?php endif; ?>
                <?php if ($stayNm !== ''): ?><span class="block text-[11px] text-gray-400"><?= htmlspecialchars($stayNm) ?></span><?php endif; ?>
              </td>
              <td class="px-4 py-2.5 text-gray-400 text-xs font-mono"><?= htmlspecialchars((string) ($e['ip'] ?? '')) ?></td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <p class="text-xs text-gray-400">Only write actions (creating, editing, deleting) are recorded — searches and page views are not. The log is append-only; staff cannot edit or delete it.</p>
</div>
