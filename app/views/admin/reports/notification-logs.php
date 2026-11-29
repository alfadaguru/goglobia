<?php @$SECURE or die('Access Denied!'); ?>
<div class="container my-4">

<!-- Success/Error Messages -->
<?php if (isset($_SESSION['message'])): ?>
    <div class="<?= $_SESSION['message']['type'] === 'success' ? 'alert-success' : 'alert-error' ?> mb-4">
        <span class="material-symbols-outlined"><?= $_SESSION['message']['type'] === 'success' ? 'check_circle' : 'error' ?></span>
        <div><?= htmlspecialchars((string) $_SESSION['message']['text'], ENT_QUOTES, 'UTF-8') ?></div>
    </div>
    <?php unset($_SESSION['message']); ?>
<?php endif; ?>

<?php
// Notification delivery log (logs_notification, written by notify_log()). Read-only
// list. The status/channel cells wrap the auto-escaped {{value}} in developer-authored
// markup (CRUD::formatRowData escapes the substituted value — B-02), so no XSS even
// though recipient/error_message carry customer data (phone numbers, provider text).
echo crud()->table('logs_notification')
    ->col('booking_id,channel,notification_type,recipient,status,error_message,sent_at')
    ->title('Notification Logs')
    ->perPage(50)
    ->actions([
        'add' => false,
        'edit' => false,
        'status' => false,
        'view' => false,
        'delete' => true,
        'search' => true,
        'bulk_delete' => true
    ])
    ->order('sent_at', 'DESC')
    ->label([
        'booking_id' => 'Booking / Ref',
        'channel' => 'Channel',
        'notification_type' => 'Event',
        'recipient' => 'Recipient',
        'status' => 'Status',
        'error_message' => 'Reason / Error',
        'sent_at' => 'Sent At'
    ])
    ->row([
        // Each cell is ONE self-contained {{expression}} so CRUD::formatRowData takes
        // the eval branch (column values are base64-quoted — injection-proof — H4).
        // Status pill: green for success, red otherwise.
        'status' =>
            '{{"<span style=\"display:inline-block;padding:2px 10px;border-radius:9999px;font-size:12px;font-weight:600;" '
            . '. (status === "success" ? "background:#dcfce7;color:#166534;\">" : "background:#fee2e2;color:#991b1b;\">") '
            . '. htmlspecialchars(status) . "</span>"}}',
        // Channel chip (neutral, uppercased).
        'channel' =>
            '{{"<span style=\"display:inline-block;padding:2px 9px;border-radius:6px;font-size:12px;background:#eef2ff;color:#3730a3;text-transform:uppercase;letter-spacing:.3px;\">" '
            . '. htmlspecialchars(channel) . "</span>"}}',
        // Reason shown muted red; null/empty renders nothing (not an empty span).
        'error_message' =>
            '{{trim((string) error_message) === "" ? "" : ("<span style=\"color:#b91c1c;font-size:13px;\">" . htmlspecialchars((string) error_message) . "</span>")}}',
    ])
    ->col_width('booking_id', '130px')
    ->col_width('channel', '90px')
    ->col_width('status', '100px')
    ->col_width('sent_at', '170px')
    ->render();

?>

</div>
