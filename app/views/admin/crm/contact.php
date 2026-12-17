<?php
// app/views/admin/crm/contact.php — Contact 360: one person's whole history.
// Keyed by email; $crmContact from the route.
@$SECURE or die('Access Denied!');
$d = $crmContact ?? [];
$c = $d['c'] ?? ['email' => '', 'name' => '', 'phone' => '', 'user_id' => ''];
$sec = function (string $title, int $n): string {
    return '<h2 class="text-sm font-semibold text-gray-900 mb-2 mt-5 flex items-center gap-2">' . htmlspecialchars($title)
        . '<span class="text-[11px] font-normal text-gray-400">' . $n . '</span></h2>';
};
?>
<div class="container my-4">
  <div class="mb-4 flex items-center gap-3">
    <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">contacts</span></span>
    <div>
      <h1 class="text-xl font-bold text-gray-900">Contact 360</h1>
      <p class="text-sm text-gray-500 mt-0.5">Everything we know about one customer, in one place.</p>
    </div>
  </div>

  <!-- Lookup -->
  <form method="get" action="<?= root.admin ?>/crm/contact" class="flex gap-2 mb-5 max-w-lg">
    <input name="email" type="email" value="<?= htmlspecialchars($c['email']) ?>" placeholder="customer@example.com"
           class="flex-1 border border-gray-200 rounded-lg px-3 py-2 text-sm" required>
    <button class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#6D4AE0">Look up</button>
  </form>

  <?php if ($c['email'] === ''): ?>
    <div class="bg-white border border-gray-100 rounded-xl py-14 px-6 text-center max-w-lg">
      <span class="w-14 h-14 rounded-full bg-violet-50 flex items-center justify-center mx-auto"><span class="material-symbols-outlined text-violet-500" style="font-size:30px">person_search</span></span>
      <h3 class="text-sm font-semibold text-gray-800 mt-3">Look up a customer</h3>
      <p class="text-xs text-gray-500 mt-1 max-w-xs mx-auto">Enter an email above to see everything in one place — lifetime value, bookings, every case, email and chat, and their CSAT.</p>
    </div>
  <?php else: ?>
    <!-- Identity card -->
    <?php $deep = $d['deep'] ?? []; ?>
    <div class="bg-white border border-gray-100 rounded-xl p-5 mb-2">
      <div class="text-base font-semibold text-gray-900"><?= htmlspecialchars($c['name'] ?: $c['email']) ?></div>
      <div class="text-sm text-gray-500"><?= htmlspecialchars($c['email']) ?><?= $c['phone'] ? ' · ' . htmlspecialchars($c['phone']) : '' ?></div>
      <?php if (empty($c['user_id'])): ?><div class="text-xs text-orange-600 mt-1">No registered account — lead/guest contact.</div><?php endif; ?>
      <!-- 360 depth metrics -->
      <?php if (!empty($deep)): ?>
        <div class="grid grid-cols-2 md:grid-cols-5 gap-2 mt-3">
          <div class="rounded-lg bg-gray-50 p-2"><div class="text-sm font-bold text-gray-900" style="font-variant-numeric:tabular-nums"><?= $deep['lifetime_value'] > 0 ? htmlspecialchars((string) $deep['currency']) . ' ' . number_format((float) $deep['lifetime_value'], 2) : '—' ?></div><div class="text-[11px] text-gray-500">Lifetime value</div></div>
          <div class="rounded-lg bg-gray-50 p-2"><div class="text-sm font-bold text-gray-900"><?= (int) ($deep['bookings'] ?? 0) ?></div><div class="text-[11px] text-gray-500">Bookings</div></div>
          <div class="rounded-lg bg-gray-50 p-2"><div class="text-sm font-bold text-gray-900"><?= (int) ($deep['cases_total'] ?? 0) ?></div><div class="text-[11px] text-gray-500">Cases (<?= (int) ($deep['cases_open'] ?? 0) ?> open)</div></div>
          <div class="rounded-lg bg-gray-50 p-2"><div class="text-sm font-bold text-gray-900"><?= (int) ($deep['cases_resolved'] ?? 0) ?></div><div class="text-[11px] text-gray-500">Resolved</div></div>
          <div class="rounded-lg bg-gray-50 p-2"><div class="text-sm font-bold text-gray-900"><?= ($deep['csat_avg'] ?? null) === null ? '—' : $deep['csat_avg'] . '/5' ?></div><div class="text-[11px] text-gray-500">CSAT</div></div>
        </div>
      <?php endif; ?>
      <!-- Merge a duplicate into this contact -->
      <?php if (!empty($d['canMerge']) && $c['email'] !== ''): ?>
        <details class="mt-3">
          <summary class="text-xs text-violet-600 cursor-pointer">Merge a duplicate into this contact</summary>
          <form method="post" action="<?= root.admin ?>/crm/contact/merge" class="flex items-end gap-2 mt-2"
                onsubmit="return confirm('Merge that contact\'s history into <?= htmlspecialchars($c['email']) ?>? This cannot be undone.');">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($d['csrf'] ?? '')) ?>">
            <input type="hidden" name="survivor_email" value="<?= htmlspecialchars($c['email']) ?>">
            <label class="text-xs text-gray-500">Duplicate email to fold in
              <input name="loser_email" type="email" required placeholder="dupe@example.com" class="mt-1 block border border-gray-200 rounded-lg px-2 py-1.5 text-sm w-64"></label>
            <button class="text-sm font-semibold px-3 py-2 rounded-lg text-white" style="background:#C2410C">Merge in</button>
          </form>
        </details>
      <?php endif; ?>
    </div>

    <?php $cases = $d['cases'] ?? []; echo $sec('Cases', count($cases)); ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($cases)): ?><div class="p-4 text-sm text-gray-400">No cases.</div>
      <?php else: foreach ($cases as $x): ?>
        <a href="<?= root.admin ?>/crm/case/<?= (int) ($x['conv_id'] ?: 0) ?>" class="flex items-center justify-between px-4 py-2.5 border-b border-gray-50 last:border-0 hover:bg-gray-50">
          <span class="font-mono text-xs text-violet-700"><?= htmlspecialchars($x['case_ref']) ?></span>
          <span class="text-xs text-gray-500"><?= htmlspecialchars((string) $x['channel']) ?> · <?= htmlspecialchars((string) $x['status']) ?> · <?= htmlspecialchars((string) $x['created_at']) ?></span>
        </a>
      <?php endforeach; endif; ?>
    </div>

    <?php $emails = $d['emails'] ?? []; echo $sec('Emails', count($emails)); ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($emails)): ?><div class="p-4 text-sm text-gray-400">No emails.</div>
      <?php else: foreach ($emails as $x): ?>
        <div class="px-4 py-2.5 border-b border-gray-50 last:border-0 text-sm">
          <span class="text-[10px] uppercase <?= ($x['direction'] ?? '') === 'out' ? 'text-violet-600' : 'text-gray-400' ?>"><?= ($x['direction'] ?? '') === 'out' ? 'sent' : 'received' ?></span>
          <span class="text-gray-800"><?= htmlspecialchars((string) ($x['subject'] ?? '(no subject)')) ?></span>
          <span class="text-xs text-gray-400">· <?= htmlspecialchars((string) ($x['sent_at'] ?: $x['created_at'])) ?></span>
        </div>
      <?php endforeach; endif; ?>
    </div>

    <?php $tickets = $d['tickets'] ?? []; echo $sec('Tickets', count($tickets)); ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($tickets)): ?><div class="p-4 text-sm text-gray-400">No tickets.</div>
      <?php else: foreach ($tickets as $x): ?>
        <a href="<?= root.admin ?>/support/ticket/<?= htmlspecialchars($x['ticket_id']) ?>" class="flex items-center justify-between px-4 py-2.5 border-b border-gray-50 last:border-0 hover:bg-gray-50">
          <span class="text-sm text-gray-800">#<?= htmlspecialchars($x['ticket_id']) ?> · <?= htmlspecialchars(mb_strimwidth((string) ($x['subject'] ?? ''), 0, 50, '…')) ?></span>
          <span class="text-xs text-gray-500"><?= htmlspecialchars((string) $x['status']) ?> · <?= htmlspecialchars((string) ($x['priority'] ?? '')) ?></span>
        </a>
      <?php endforeach; endif; ?>
    </div>

    <?php $convos = $d['convos'] ?? []; echo $sec('Conversations', count($convos)); ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($convos)): ?><div class="p-4 text-sm text-gray-400">No chat conversations.</div>
      <?php else: foreach ($convos as $x): ?>
        <a href="<?= root.admin ?>/crm/case/<?= (int) $x['id'] ?>" class="flex items-center justify-between px-4 py-2.5 border-b border-gray-50 last:border-0 hover:bg-gray-50">
          <span class="text-sm text-gray-700 truncate"><?= htmlspecialchars((string) $x['channel']) ?> · <?= htmlspecialchars(mb_strimwidth((string) ($x['last_message'] ?? ''), 0, 60, '…')) ?></span>
          <span class="text-xs text-gray-400"><?= htmlspecialchars((string) $x['last_at']) ?></span>
        </a>
      <?php endforeach; endif; ?>
    </div>

    <?php $bk = $d['bookings'] ?? []; echo $sec('Bookings', count($bk)); ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden">
      <?php if (empty($bk)): ?><div class="p-4 text-sm text-gray-400">No bookings.</div>
      <?php else: foreach ($bk as $x): ?>
        <div class="flex items-center justify-between px-4 py-2.5 border-b border-gray-50 last:border-0 text-sm">
          <span class="text-gray-800"><?= htmlspecialchars((string) $x['invoice_id']) ?> · <?= htmlspecialchars((string) $x['module']) ?></span>
          <span class="text-xs text-gray-500"><?= htmlspecialchars((string) $x['booking_status']) ?> · <?= htmlspecialchars((string) $x['payment_status']) ?></span>
        </div>
      <?php endforeach; endif; ?>
    </div>
  <?php endif; ?>
</div>
