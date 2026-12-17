<?php
// app/views/admin/crm/overview.php — unified Care CRM landing (Phase A shell).
// Live counters across channels + a capability-gated tile grid of the CRM areas.
// Tiles the viewer can't access are hidden; areas that arrive in later build
// phases show a "coming" badge and link to their current home where one exists.
// $crm is set by crmRoutes.php (all fail-soft).
@$SECURE or die('Access Denied!');
$crm = $crm ?? [];

// Tiles mirror the §4 menu groups. 'live' = reachable now (existing screen or this
// phase); 'coming' = lands in a later phase. 'show' = the viewer's crm_* grant.
$tiles = [
    ['icon' => 'forum',               'name' => 'Inbox',        'blurb' => 'Every conversation — web, WhatsApp, Telegram, Messenger, email — in one queue.', 'url' => root.admin.'/crm/inbox',          'show' => !empty($crm['can_inbox']),     'state' => 'live'],
    ['icon' => 'mail',                'name' => 'Email',        'blurb' => 'Shared team mailboxes: read, assign and reply in-app.',                          'url' => root.admin.'/crm/inbox?filter=emails', 'show' => !empty($crm['can_email']),  'state' => 'live'],
    ['icon' => 'confirmation_number', 'name' => 'Tickets',      'blurb' => 'Formal cases with SLA — reply, resolve, escalate.',                              'url' => root.admin.'/crm/inbox?filter=tickets', 'show' => !empty($crm['can_tickets']), 'state' => 'live'],
    ['icon' => 'contacts',            'name' => 'Contacts',     'blurb' => 'Customers & leads with a 360° history view.',                                    'url' => root.admin.'/crm/contact',        'show' => !empty($crm['can_contacts']),  'state' => 'live'],
    ['icon' => 'folder_shared',       'name' => 'Cases',        'blurb' => 'One Case ID per interaction — who handled it, who resolved it, when.',           'url' => root.admin.'/crm/cases',          'show' => !empty($crm['can_cases']),     'state' => 'live'],
    ['icon' => 'campaign',            'name' => 'Campaigns',    'blurb' => 'Ad campaigns, attribution & the conversion funnel.',                             'url' => root.admin.'/support/campaigns',  'show' => !empty($crm['can_campaigns']), 'state' => 'live'],
    ['icon' => 'groups',              'name' => 'Team',         'blurb' => 'Presence, attendance, shifts, targets & leaderboard.',                           'url' => root.admin.'/employees',          'show' => !empty($crm['can_team']),      'state' => 'live'],
    ['icon' => 'smart_toy',           'name' => 'GIA controls', 'blurb' => 'The AI engine: on/off, channels, reports. Admin only.',                          'url' => root.admin.'/gia',                'show' => !empty($crm['can_gia']),       'state' => 'live'],
    ['icon' => 'tune',                'name' => 'Settings',     'blurb' => 'Notifications, canned replies, SLA policies, signatures.',                       'url' => root.admin.'/crm/settings',        'show' => !empty($crm['can_settings']),  'state' => 'live'],
];

$counter = function (string $label, $val, string $icon, string $color): string {
    $show = $val === null ? '—' : (string) $val;
    return '<div class="border border-gray-100 rounded-xl p-4 bg-white flex items-center gap-3">'
        . '<span class="material-symbols-outlined !text-[26px]" style="color:' . $color . '">' . htmlspecialchars($icon) . '</span>'
        . '<div><div class="text-xl font-bold text-gray-900">' . htmlspecialchars($show) . '</div>'
        . '<div class="text-xs text-gray-500">' . htmlspecialchars($label) . '</div></div></div>';
};
?>

<div class="container my-4">
  <?php if (isset($_SESSION['message'])): ?>
    <div class="mb-4 flex items-center gap-2 p-3 rounded-lg"
         style="<?= $_SESSION['message']['type'] === 'success' ? 'background:#dcfce7;color:#166534' : 'background:#fee2e2;color:#991b1b' ?>">
      <span class="material-symbols-outlined"><?= $_SESSION['message']['type'] === 'success' ? 'check_circle' : 'error' ?></span>
      <div><?= htmlspecialchars($_SESSION['message']['text']) ?></div>
    </div>
    <?php unset($_SESSION['message']); ?>
  <?php endif; ?>

  <div class="mb-5 flex items-center gap-3">
    <span class="w-10 h-10 rounded-xl bg-violet-100 flex items-center justify-center flex-shrink-0">
      <span class="material-symbols-outlined text-violet-600">hub</span>
    </span>
    <div>
      <h1 class="text-xl font-bold text-gray-900">Care CRM</h1>
      <p class="text-sm text-gray-500 mt-0.5">One home for every customer conversation, ticket and case — across all channels.</p>
    </div>
  </div>

  <div class="grid grid-cols-2 md:grid-cols-4 gap-3 mb-6">
    <?= $counter('Open conversations', $crm['open_convos'] ?? null, 'forum', '#6D4AE0') ?>
    <?= $counter('Needs a human', $crm['needs_human'] ?? null, 'pan_tool', '#C2410C') ?>
    <?= $counter('Open tickets', $crm['open_tickets'] ?? null, 'confirmation_number', '#0058E6') ?>
    <?= $counter('Agents online', $crm['agents_online'] ?? null, 'headset_mic', '#1F9D6B') ?>
  </div>

  <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
    <?php foreach ($tiles as $t): if (empty($t['show'])) { continue; } ?>
      <a href="<?= htmlspecialchars($t['url']) ?>"
         class="group border border-gray-100 rounded-xl p-5 bg-white hover:border-violet-300 hover:shadow-sm transition flex flex-col gap-2">
        <div class="flex items-center justify-between">
          <span class="w-9 h-9 rounded-lg bg-gray-50 group-hover:bg-violet-50 flex items-center justify-center">
            <span class="material-symbols-outlined text-gray-500 group-hover:text-violet-600 !text-[22px]"><?= htmlspecialchars($t['icon']) ?></span>
          </span>
          <?php if ($t['state'] === 'coming'): ?>
            <span class="text-[10px] font-semibold uppercase tracking-wide text-violet-600 bg-violet-50 rounded px-2 py-0.5">Coming</span>
          <?php endif; ?>
        </div>
        <div class="text-sm font-semibold text-gray-900"><?= htmlspecialchars($t['name']) ?></div>
        <div class="text-xs text-gray-500 leading-relaxed"><?= htmlspecialchars($t['blurb']) ?></div>
      </a>
    <?php endforeach; ?>
  </div>

  <p class="text-xs text-gray-400 mt-6">
    Care CRM is rolling out in phases. Live areas open their current screen; “Coming” areas
    (unified Inbox, shared Email, Cases, Settings) arrive in the next build phases.
  </p>
</div>
