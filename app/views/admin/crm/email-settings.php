<?php
// app/views/admin/crm/email-settings.php — add/configure shared team mailboxes.
// One username + password per mailbox (IMAP pull + SMTP send). $crmMail from route.
@$SECURE or die('Access Denied!');
$d = $crmMail ?? ['boxes' => [], 'roles' => [], 'csrf' => '', 'imap' => true];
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
    <span class="w-10 h-10 rounded-xl flex items-center justify-center" style="background:#EDE9FE"><span class="material-symbols-outlined" style="color:#6D28D9">mail</span></span>
    <div>
      <h1 class="text-xl font-bold text-gray-900">Shared mailboxes</h1>
      <p class="text-sm text-gray-500 mt-0.5">Add a team inbox (care@, bookings@, complaints@). One login is used for both receiving and sending.</p>
    </div>
  </div>

  <?php if (empty($d['imap'])): ?>
    <div class="mb-4 p-3 rounded-lg bg-orange-50 text-orange-800 text-sm">The PHP <code>imap</code> extension isn't enabled on this server — receiving won't work until it is. Sending (SMTP) is unaffected.</div>
  <?php endif; ?>

  <!-- Existing mailboxes -->
  <?php if (!empty($d['boxes'])): ?>
    <div class="bg-white border border-gray-100 rounded-xl overflow-hidden mb-6">
      <?php foreach ($d['boxes'] as $b): ?>
        <div class="flex items-center gap-3 px-4 py-3 border-b border-gray-50 last:border-0">
          <span class="material-symbols-outlined !text-[20px] <?= $b['active'] ? 'text-green-500' : 'text-gray-300' ?>">mail</span>
          <div class="min-w-0 flex-1">
            <div class="text-sm font-medium text-gray-900"><?= htmlspecialchars($b['label'] ?: $b['email']) ?> <span class="text-xs text-gray-400 font-normal">· <?= htmlspecialchars($b['email']) ?></span></div>
            <div class="text-xs text-gray-500">IMAP <?= htmlspecialchars($b['imap_host']) ?>:<?= (int) $b['imap_port'] ?> · poll <?= (int) $b['poll_seconds'] ?>s
              <?php if (!empty($b['last_error'])): ?><span class="text-red-600">· last error: <?= htmlspecialchars(mb_strimwidth($b['last_error'], 0, 50, '…')) ?></span>
              <?php elseif (!empty($b['last_poll_at'])): ?><span class="text-green-600">· last ok <?= htmlspecialchars($b['last_poll_at']) ?></span><?php endif; ?>
            </div>
          </div>
          <button type="button" class="crm-mb-edit text-xs text-violet-600 hover:underline"
            data-json='<?= htmlspecialchars(json_encode($b), ENT_QUOTES) ?>'>Edit</button>
          <form method="post" action="<?= root.admin ?>/crm/email/settings/delete" onsubmit="return confirm('Remove this mailbox?')" class="inline">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
            <input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
            <button class="text-xs text-red-500 hover:underline">Remove</button>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>

  <!-- Add / edit form -->
  <form method="post" action="<?= root.admin ?>/crm/email/settings/save" class="bg-white border border-gray-100 rounded-xl p-5 max-w-2xl">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($d['csrf']) ?>">
    <input type="hidden" name="id" id="mb-id" value="0">
    <h2 class="text-sm font-semibold text-gray-900 mb-4" id="mb-formtitle">Add a mailbox</h2>

    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
      <label class="block"><span class="text-xs font-medium text-gray-600">Label</span>
        <input name="label" id="mb-label" placeholder="Customer Care" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">Email address *</span>
        <input name="email" id="mb-email" type="email" placeholder="care@goglobia.com" required class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">IMAP host *</span>
        <input name="imap_host" id="mb-imap_host" placeholder="imap.gmail.com" required class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">IMAP port</span>
        <input name="imap_port" id="mb-imap_port" type="number" value="993" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">SMTP host</span>
        <input name="smtp_host" id="mb-smtp_host" placeholder="smtp.gmail.com" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">SMTP port</span>
        <input name="smtp_port" id="mb-smtp_port" type="number" value="465" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">Username * (same for IMAP + SMTP)</span>
        <input name="username" id="mb-username" placeholder="care@goglobia.com" required class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">Password <span class="text-gray-400">(blank = keep)</span></span>
        <input name="password" id="mb-password" type="password" placeholder="app-password" autocomplete="new-password" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">Route to team role</span>
        <select name="team_role" id="mb-team_role" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm">
          <option value="">(any / general)</option>
          <?php foreach ($d['roles'] as $r): ?><option value="<?= htmlspecialchars($r['slug'] ?? '') ?>"><?= htmlspecialchars($r['type_name'] ?? '') ?></option><?php endforeach; ?>
        </select></label>
      <label class="block"><span class="text-xs font-medium text-gray-600">Poll interval (seconds)</span>
        <input name="poll_seconds" id="mb-poll_seconds" type="number" value="120" min="60" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm"></label>
    </div>
    <label class="block mt-4"><span class="text-xs font-medium text-gray-600">Signature</span>
      <textarea name="signature" id="mb-signature" rows="2" class="mt-1 w-full border border-gray-200 rounded-lg px-3 py-2 text-sm" placeholder="— The GoGlobia Care Team"></textarea></label>
    <label class="flex items-center gap-2 mt-3 text-sm"><input type="checkbox" name="active" id="mb-active" value="1" checked> Active (poll this mailbox)</label>

    <div class="flex items-center gap-3 mt-5">
      <button class="text-sm font-semibold px-4 py-2 rounded-lg text-white" style="background:#6D4AE0">Save mailbox</button>
      <button type="button" id="mb-test" class="text-sm font-semibold px-4 py-2 rounded-lg border border-gray-200 text-gray-700">Test connection</button>
      <span id="mb-testresult" class="text-sm"></span>
    </div>
    <p class="text-xs text-gray-400 mt-3">The password is stored encrypted and used only server-side for IMAP + SMTP. For Gmail/Workspace, use an app-password.</p>
  </form>
</div>

<script>
(function () {
  var csrf = <?= json_encode((string) ($d['csrf'] ?? '')) ?>;
  // Edit -> fill the form
  document.querySelectorAll('.crm-mb-edit').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var b; try { b = JSON.parse(btn.getAttribute('data-json')); } catch (e) { return; }
      ['id','label','email','imap_host','imap_port','smtp_host','smtp_port','username','team_role','signature','poll_seconds'].forEach(function (k) {
        var el = document.getElementById('mb-' + k); if (el && b[k] != null) { el.value = b[k]; }
      });
      document.getElementById('mb-active').checked = !!(+b.active);
      document.getElementById('mb-password').value = '';
      document.getElementById('mb-formtitle').textContent = 'Edit mailbox — ' + (b.email || '');
      window.scrollTo({ top: document.body.scrollHeight, behavior: 'smooth' });
    });
  });
  // Test connection
  var tb = document.getElementById('mb-test'), out = document.getElementById('mb-testresult');
  if (tb) tb.addEventListener('click', function () {
    out.textContent = 'Testing…'; out.style.color = '#6B6B76';
    var fd = new FormData();
    fd.append('csrf_token', csrf);
    ['id','imap_host','imap_port','username','password'].forEach(function (k) {
      var el = document.getElementById('mb-' + k); fd.append(k, el ? el.value : '');
    });
    fetch('<?= root.admin ?>/crm/email/settings/test', { method: 'POST', body: fd })
      .then(function (r) { return r.json(); })
      .then(function (j) { out.textContent = (j && j.message) || '—'; out.style.color = (j && j.ok) ? '#1F9D6B' : '#B4232A'; })
      .catch(function () { out.textContent = 'Network error.'; out.style.color = '#B4232A'; });
  });
})();
</script>
