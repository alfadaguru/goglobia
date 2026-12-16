<?php
// app/views/crm/rate.php — public CSAT rating page (token-scoped, no login).
@$SECURE or die('Access Denied!');
$d = $crmRate ?? [];
$survey = $d['survey'] ?? null;
$token  = (string) ($d['token'] ?? '');
$done   = !empty($d['done']);
$csrf   = class_exists('CSRF') ? CSRF::getToken() : '';
?>
<div class="container my-5" style="max-width:520px">
  <div class="bg-white border border-gray-100 rounded-2xl p-6 md:p-8 text-center shadow-sm">
    <?php if (!$survey): ?>
      <span class="material-symbols-outlined text-gray-300" style="font-size:40px">link_off</span>
      <h1 class="text-lg font-bold text-gray-900 mt-2">Survey not found</h1>
      <p class="text-sm text-gray-500 mt-1">This rating link is invalid or has expired.</p>

    <?php elseif ($done): ?>
      <span class="material-symbols-outlined text-green-500" style="font-size:44px">check_circle</span>
      <h1 class="text-lg font-bold text-gray-900 mt-2">Thank you!</h1>
      <p class="text-sm text-gray-500 mt-1">
        <?php if (!empty($survey['score'])): ?>
          You rated this <strong><?= (int) $survey['score'] ?>/5</strong>. We appreciate the feedback.
        <?php else: ?>
          Your feedback has been recorded.
        <?php endif; ?>
      </p>
      <?php if (!empty($d['error'])): ?><p class="text-sm text-red-600 mt-2"><?= htmlspecialchars($d['error']) ?></p><?php endif; ?>

    <?php else: ?>
      <h1 class="text-lg font-bold text-gray-900">How did we do?</h1>
      <p class="text-sm text-gray-500 mt-1">Your request <span class="font-mono text-violet-600"><?= htmlspecialchars((string) $survey['case_ref']) ?></span> was resolved. Tap a rating.</p>
      <?php if (!empty($d['error'])): ?><p class="text-sm text-red-600 mt-2"><?= htmlspecialchars($d['error']) ?></p><?php endif; ?>

      <form method="post" action="<?= root ?>crm/rate/<?= htmlspecialchars($token) ?>" class="mt-5">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
        <input type="hidden" name="score" id="rate-score" value="">
        <div class="flex justify-center gap-2 mb-4" id="rate-stars">
          <?php for ($i = 1; $i <= 5; $i++): ?>
            <button type="button" data-v="<?= $i ?>"
              class="rate-star w-12 h-12 rounded-full border border-gray-200 text-lg font-bold text-gray-400 hover:border-violet-400 hover:text-violet-600 transition"><?= $i ?></button>
          <?php endfor; ?>
        </div>
        <div class="flex justify-between text-[11px] text-gray-400 px-1 mb-4"><span>Poor</span><span>Excellent</span></div>
        <textarea name="comment" rows="3" placeholder="Anything to add? (optional)"
          class="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm mb-3"></textarea>
        <button type="submit" id="rate-submit" disabled
          class="w-full text-sm font-semibold px-4 py-2.5 rounded-lg text-white disabled:opacity-40" style="background:#6D4AE0">Submit rating</button>
      </form>
    <?php endif; ?>
  </div>
  <p class="text-center text-[11px] text-gray-400 mt-3">GoGlobia Customer Care</p>
</div>

<script>
(function () {
  var stars = document.getElementById('rate-stars'); if (!stars) return;
  var scoreEl = document.getElementById('rate-score'), submit = document.getElementById('rate-submit');
  stars.querySelectorAll('.rate-star').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = parseInt(b.getAttribute('data-v'), 10);
      scoreEl.value = v; submit.disabled = false;
      stars.querySelectorAll('.rate-star').forEach(function (x) {
        var on = parseInt(x.getAttribute('data-v'), 10) <= v;
        x.style.background = on ? '#6D4AE0' : '';
        x.style.color = on ? '#fff' : '';
        x.style.borderColor = on ? '#6D4AE0' : '';
      });
    });
  });
})();
</script>
