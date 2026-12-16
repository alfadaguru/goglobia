<?php
// app/views/crm/case-status.php — public customer case-status page (token-scoped).
@$SECURE or die('Access Denied!');
$v = ($crmPortal['data'] ?? null);
$case = $v['case'] ?? null;
$statusLabel = ['open' => 'Open', 'pending' => 'In progress', 'resolved' => 'Resolved', 'close' => 'Closed', 'closed' => 'Closed'];
$statusColor = ['open' => '#0058E6', 'pending' => '#C98A1E', 'resolved' => '#1F9D6B', 'close' => '#6B6B76', 'closed' => '#6B6B76'];
$st = $case['status'] ?? '';
?>
<div class="container my-5" style="max-width:600px">
  <?php if (!$case): ?>
    <div class="bg-white border border-gray-100 rounded-2xl p-8 text-center">
      <span class="material-symbols-outlined text-gray-300" style="font-size:40px">search_off</span>
      <h1 class="text-lg font-bold text-gray-900 mt-2">Case not found</h1>
      <p class="text-sm text-gray-500 mt-1">This status link is invalid or has expired.</p>
    </div>
  <?php else: ?>
    <div class="bg-white border border-gray-100 rounded-2xl p-6 md:p-8">
      <div class="flex items-center justify-between gap-3 flex-wrap">
        <div>
          <div class="text-xs text-gray-400 font-mono"><?= htmlspecialchars((string) $case['case_ref']) ?></div>
          <h1 class="text-xl font-bold text-gray-900 mt-0.5" style="text-wrap:balance"><?= htmlspecialchars((string) ($case['subject'] ?: 'Your request')) ?></h1>
        </div>
        <span class="text-xs font-semibold uppercase tracking-wide rounded-full px-3 py-1" style="color:#fff;background:<?= $statusColor[$st] ?? '#6B6B76' ?>">
          <?= htmlspecialchars($statusLabel[$st] ?? ucfirst((string) $st)) ?>
        </span>
      </div>

      <!-- Milestones -->
      <ol class="relative border-l border-gray-100 ml-2 mt-6">
        <?php foreach (($v['milestones'] ?? []) as $m): ?>
          <li class="ml-4 pb-4">
            <span class="absolute -left-[5px] w-2.5 h-2.5 rounded-full bg-violet-400"></span>
            <div class="text-sm text-gray-800 font-medium"><?= htmlspecialchars((string) $m['label']) ?></div>
            <div class="text-xs text-gray-400"><?= htmlspecialchars((string) $m['at']) ?></div>
          </li>
        <?php endforeach; ?>
      </ol>

      <!-- Email thread (customer-safe) -->
      <?php if (!empty($v['emails'])): ?>
        <h2 class="text-sm font-semibold text-gray-900 mt-4 mb-2">Messages</h2>
        <?php foreach ($v['emails'] as $em): $out = ($em['direction'] ?? '') === 'out'; ?>
          <div class="mb-2 rounded-lg border <?= $out ? 'border-violet-100 bg-violet-50/40' : 'border-gray-100' ?> p-3">
            <div class="text-[11px] text-gray-500 mb-1"><?= $out ? 'GoGlobia Care' : 'You' ?> · <?= htmlspecialchars((string) ($em['sent_at'] ?: $em['created_at'])) ?></div>
            <?php if (!empty($em['subject'])): ?><div class="text-xs font-medium text-gray-700"><?= htmlspecialchars((string) $em['subject']) ?></div><?php endif; ?>
            <div class="text-sm text-gray-800 mt-1 whitespace-pre-wrap"><?= htmlspecialchars(mb_strimwidth((string) ($em['body_text'] ?? ''), 0, 2000, '…')) ?></div>
          </div>
        <?php endforeach; ?>
      <?php endif; ?>

      <p class="text-xs text-gray-400 mt-5">Need more help? <a href="<?= root ?>help" class="text-violet-600 hover:underline">Visit our help center</a>.</p>
    </div>
  <?php endif; ?>
  <p class="text-center text-[11px] text-gray-400 mt-3">GoGlobia Customer Care</p>
</div>
