<?php @$SECURE or die('Access Denied!'); ?>
<?php
// REFEREE COMMISSIONS (owner feature 2026-12-12). Passed: $referees, $summary
// ([referee_id => ['earned','paid','pending','currency']]), $statements, $refNames.
// Owner-grade screen. Register referees + set a default fixed|percent rate; the
// per-booking attach happens on the reservation form. Earned commissions are
// settled via a statement → mark paid.
$referees   = (isset($referees) && is_array($referees)) ? $referees : [];
$summary    = (isset($summary) && is_array($summary)) ? $summary : [];
$statements = (isset($statements) && is_array($statements)) ? $statements : [];
$refNames   = (isset($refNames) && is_array($refNames)) ? $refNames : [];
$base = root . 'supplier/referees';
$n = fn($v) => number_format((float) $v, 2);
?>
<div class="max-w-5xl mx-auto px-4 py-8 space-y-6">

  <?php if (!empty($_SESSION['message'])): ?>
    <?php $__m = $_SESSION['message']; $__t = is_array($__m) ? ($__m['type'] ?? 'info') : 'info'; $__x = is_array($__m) ? ($__m['text'] ?? '') : (string) $__m; unset($_SESSION['message']); ?>
    <div class="<?= $__t === 'error' ? 'alert-error' : 'alert-success' ?>"><p class="text-sm"><?= htmlspecialchars($__x) ?></p></div>
  <?php endif; ?>

  <div>
    <p class="text-xs text-gray-400 uppercase tracking-wide">Finance</p>
    <h1 class="text-2xl font-bold text-gray-900">Referees &amp; commissions</h1>
    <p class="text-sm text-gray-600 mt-1">Register the people who introduce bookings to you and set what each earns — a flat amount or a percentage of the room. When a referral booking is <strong>checked out</strong>, their commission is earned; settle it with a statement. You attach a referee to a booking on the front-desk reservation screen.</p>
  </div>

  <!-- Referee registry -->
  <div class="card p-4 space-y-3" style="overflow:visible">
    <h2 class="text-sm font-semibold text-gray-900">Your referees</h2>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead><tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="px-3 py-2 font-medium">Name</th>
          <th class="px-3 py-2 font-medium">Contact</th>
          <th class="px-3 py-2 font-medium">Default rate</th>
          <th class="px-3 py-2 font-medium text-right">Earned (unpaid)</th>
          <th class="px-3 py-2 font-medium text-right">Paid</th>
          <th class="px-3 py-2 font-medium">Status</th>
          <th class="px-3 py-2 font-medium text-right">Action</th>
        </tr></thead>
        <tbody class="divide-y divide-gray-50">
          <?php if (empty($referees)): ?>
            <tr><td colspan="7" class="px-3 py-4 text-center text-gray-400 text-xs">No referees yet — add one below.</td></tr>
          <?php else: foreach ($referees as $r): ?>
            <?php
              $rid = (int) $r['id'];
              $s = $summary[$rid] ?? ['earned' => 0, 'paid' => 0, 'pending' => 0, 'currency' => (string) ($r['currency'] ?? '')];
              $cur = (string) ($s['currency'] ?? ($r['currency'] ?? ''));
              $rateLabel = ((string) $r['default_rate_type'] === 'percent')
                ? ($n($r['default_rate_value']) . '%')
                : (($cur ? $cur . ' ' : '') . $n($r['default_rate_value']) . ' flat');
            ?>
            <tr>
              <td class="px-3 py-1.5 text-gray-900 font-medium"><?= htmlspecialchars((string) $r['name']) ?></td>
              <td class="px-3 py-1.5 text-gray-600"><?= htmlspecialchars(trim(((string) ($r['phone'] ?? '')) . ' ' . ((string) ($r['email'] ?? '')))) ?: '—' ?></td>
              <td class="px-3 py-1.5 text-gray-700"><?= htmlspecialchars($rateLabel) ?></td>
              <td class="px-3 py-1.5 text-right tabular-nums"><?= ($cur ? htmlspecialchars($cur) . ' ' : '') . $n($s['earned']) ?></td>
              <td class="px-3 py-1.5 text-right tabular-nums text-gray-500"><?= ($cur ? htmlspecialchars($cur) . ' ' : '') . $n($s['paid']) ?></td>
              <td class="px-3 py-1.5">
                <?php if ((string) $r['status'] === 'active'): ?><span class="badge-emerald">Active</span><?php else: ?><span class="badge-gray">Inactive</span><?php endif; ?>
              </td>
              <td class="px-3 py-1.5 text-right whitespace-nowrap">
                <button type="button" class="text-xs text-indigo-600 hover:underline"
                        onclick="var e=document.getElementById('refEdit<?= $rid ?>'); if(e){e.classList.toggle('hidden');}">Edit</button>
                <?php if ((float) $s['earned'] > 0): ?>
                  <form action="<?= $base ?>/statement" method="POST" class="inline ml-2" onsubmit="return confirm('Generate a statement for this referee\'s earned commission?');">
                    <?= CSRF::tokenField() ?>
                    <input type="hidden" name="referee_id" value="<?= $rid ?>">
                    <button type="submit" class="text-xs text-emerald-700 hover:underline">Statement</button>
                  </form>
                <?php endif; ?>
              </td>
            </tr>
            <!-- inline EDIT row -->
            <tr id="refEdit<?= $rid ?>" class="hidden bg-gray-50/60">
              <td colspan="7" class="px-3 py-3">
                <form action="<?= $base ?>/update" method="POST" class="grid grid-cols-1 sm:grid-cols-6 gap-3 items-end">
                  <?= CSRF::tokenField() ?>
                  <input type="hidden" name="referee_id" value="<?= $rid ?>">
                  <div class="form-control sm:col-span-2"><label class="block text-xs text-gray-600 mb-1">Name</label><input type="text" name="name" value="<?= htmlspecialchars((string) $r['name']) ?>" class="input text-sm" required></div>
                  <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Phone</label><input type="text" name="phone" value="<?= htmlspecialchars((string) ($r['phone'] ?? '')) ?>" class="input text-sm"></div>
                  <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Rate type</label>
                    <select name="default_rate_type" class="input text-sm">
                      <option value="percent" <?= (string) $r['default_rate_type'] === 'percent' ? 'selected' : '' ?>>Percentage of room</option>
                      <option value="fixed" <?= (string) $r['default_rate_type'] === 'fixed' ? 'selected' : '' ?>>Fixed flat amount</option>
                    </select>
                  </div>
                  <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Rate value</label><input type="number" name="default_rate_value" step="0.01" min="0" value="<?= htmlspecialchars((string) (0 + $r['default_rate_value'])) ?>" class="input text-sm"></div>
                  <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Status</label>
                    <select name="status" class="input text-sm">
                      <option value="active" <?= (string) $r['status'] === 'active' ? 'selected' : '' ?>>Active</option>
                      <option value="inactive" <?= (string) $r['status'] === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                    </select>
                  </div>
                  <div class="sm:col-span-2"><button type="submit" class="btn emerald text-sm">Save changes</button></div>
                </form>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>

    <!-- Add a referee -->
    <form action="<?= $base ?>/create" method="POST" class="border-t border-gray-100 pt-3 grid grid-cols-1 sm:grid-cols-6 gap-3 items-end">
      <?= CSRF::tokenField() ?>
      <div class="form-control sm:col-span-2"><label class="block text-xs text-gray-600 mb-1">Name</label><input type="text" name="name" class="input text-sm" placeholder="e.g. Musa (taxi desk)" required></div>
      <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Phone <span class="text-gray-400">(optional)</span></label><input type="text" name="phone" class="input text-sm"></div>
      <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Rate type</label>
        <select name="default_rate_type" class="input text-sm">
          <option value="percent">Percentage of room</option>
          <option value="fixed">Fixed flat amount</option>
        </select>
      </div>
      <div class="form-control"><label class="block text-xs text-gray-600 mb-1">Rate value</label><input type="number" name="default_rate_value" step="0.01" min="0" value="0" class="input text-sm" placeholder="e.g. 10 or 5000"></div>
      <div class="sm:col-span-1"><button type="submit" class="btn emerald text-sm w-full">Add referee</button></div>
    </form>
    <p class="text-xs text-gray-400">A referee is just a name you manage — they don't get a login. The rate here is the default; you can override it per booking when you attach them.</p>
  </div>

  <!-- Statements -->
  <div class="card p-4 space-y-3">
    <h2 class="text-sm font-semibold text-gray-900">Statements</h2>
    <p class="text-xs text-gray-400">What you owe each referee. Generate a statement to roll up their earned commissions, then mark it paid once you've settled with them (cash/transfer — recorded here, not moved by the system).</p>
    <div class="overflow-x-auto">
      <table class="w-full text-sm">
        <thead><tr class="text-left text-gray-500 border-b border-gray-100">
          <th class="px-3 py-2 font-medium">Referee</th>
          <th class="px-3 py-2 font-medium">Period</th>
          <th class="px-3 py-2 font-medium text-right">Bookings</th>
          <th class="px-3 py-2 font-medium text-right">Total</th>
          <th class="px-3 py-2 font-medium">Status</th>
          <th class="px-3 py-2 font-medium text-right">Action</th>
        </tr></thead>
        <tbody class="divide-y divide-gray-50">
          <?php if (empty($statements)): ?>
            <tr><td colspan="6" class="px-3 py-4 text-center text-gray-400 text-xs">No statements yet.</td></tr>
          <?php else: foreach ($statements as $st): ?>
            <?php $cur = (string) ($st['currency'] ?? ''); $sid = (int) $st['id']; ?>
            <tr>
              <td class="px-3 py-1.5 text-gray-900"><?= htmlspecialchars((string) ($refNames[(int) $st['referee_id']] ?? ('#' . (int) $st['referee_id']))) ?></td>
              <td class="px-3 py-1.5 text-gray-600"><?= htmlspecialchars((string) ($st['period_from'] ?? '')) ?> → <?= htmlspecialchars((string) ($st['period_to'] ?? '')) ?></td>
              <td class="px-3 py-1.5 text-right tabular-nums"><?= (int) ($st['booking_count'] ?? 0) ?></td>
              <td class="px-3 py-1.5 text-right tabular-nums font-medium"><?= ($cur ? htmlspecialchars($cur) . ' ' : '') . $n($st['total_amount'] ?? 0) ?></td>
              <td class="px-3 py-1.5">
                <?php if ((string) ($st['status'] ?? '') === 'paid'): ?>
                  <span class="badge-emerald">Paid</span>
                  <?php if (!empty($st['payment_reference'])): ?><span class="text-[11px] text-gray-400 ml-1"><?= htmlspecialchars((string) $st['payment_reference']) ?></span><?php endif; ?>
                <?php else: ?><span class="badge-gray">Generated</span><?php endif; ?>
              </td>
              <td class="px-3 py-1.5 text-right whitespace-nowrap">
                <?php if ((string) ($st['status'] ?? '') !== 'paid'): ?>
                  <form action="<?= $base ?>/statement/pay" method="POST" class="inline-flex items-center gap-1">
                    <?= CSRF::tokenField() ?>
                    <input type="hidden" name="statement_id" value="<?= $sid ?>">
                    <input type="text" name="payment_reference" placeholder="ref (optional)" class="input text-xs" style="width:110px">
                    <button type="submit" class="text-xs text-emerald-700 hover:underline">Mark paid</button>
                  </form>
                <?php else: ?><span class="text-xs text-gray-400">—</span><?php endif; ?>
              </td>
            </tr>
          <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>
