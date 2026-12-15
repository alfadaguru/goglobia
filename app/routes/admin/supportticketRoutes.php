<?php
// app/routes/admin/supportticketRoutes.php
@$SECURE or die('Access Denied!');

// ================================ GET /admin/support/tickets
$router->get(admin.'/support/tickets', function () use ($SECURE,$db) {
    // ADMIN AUTH CHECK
    ADMIN_AUTH();
    if (!admin_can($db, 'support_tickets', 'view')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }

    // META DATA
    $title = T::support.' '.T::tickets;

    require_once views."includes/header.php";
    require_once "app/views/admin/support/tickets.php";
    require_once views."includes/footer.php";

});

// ================================ GET /admin/support/ticket/{ticket_id}
$router->get(admin.'/support/ticket/(.+)', function ($ticket_id) use ($SECURE,$db) {

    // ADMIN AUTH CHECK
    ADMIN_AUTH();
    if (!admin_can($db, 'support_tickets', 'view')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }

    // META DATA
    $title = T::support.' '.T::ticket;

    require_once views."includes/header.php";
    require_once "app/views/admin/support/ticket.php";
    require_once views."includes/footer.php";

});

// ================================ POST /admin/support/tickets/create
$router->post(admin.'/support/tickets/create', function () use ($SECURE,$db) {

    // ADMIN AUTH CHECK
    ADMIN_AUTH();
    if (!admin_can($db, 'support_tickets', 'edit')) { http_response_code(403); die('Access Denied!'); }
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }

    try {
        // Validate CSRF token
        if (!isset($_POST['csrf_token']) || !CSRF::validateToken($_POST['csrf_token'])) {
            $_SESSION['ticket_error'] = 'Invalid form submission. Please try again.';
            header('Location: ' . root . admin . '/support/ticket/new');
            exit;
        }

        // Validate required fields
        $user_id = trim($_POST['user_id'] ?? '');
        $subject = trim($_POST['subject'] ?? '');
        $priority = trim($_POST['priority'] ?? 'normal');
        $desc = $_POST['desc'] ?? '';

        // Detailed validation with specific error messages
        if (empty($user_id)) {
            $_SESSION['ticket_error'] = 'Please select a customer.';
            header('Location: ' . root . admin . '/support/ticket/new');
            exit;
        }

        if (empty($subject)) {
            $_SESSION['ticket_error'] = 'Please enter a ticket subject.';
            header('Location: ' . root . admin . '/support/ticket/new');
            exit;
        }

        if (empty($desc)) {
            $_SESSION['ticket_error'] = 'Please enter a description.';
            header('Location: ' . root . admin . '/support/ticket/new');
            exit;
        }

        // Check if user exists
        $customer = $db->get('users', '*', ['user_id' => $user_id]);
        if (!$customer) {
            $_SESSION['ticket_error'] = 'Selected customer not found.';
            header('Location: ' . root . admin . '/support/ticket/new');
            exit;
        }

        // Generate ticket ID
        $ticket_id = date('dmy') . str_pad(rand(0, 999999), 6, '0', STR_PAD_LEFT);

        // Handle attachment upload. If a file WAS provided but fails validation or
        // the move, surface the error and bounce back — do NOT silently create the
        // ticket with no attachment and report success (the admin would lose it).
        $attachment = null;
        if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/tickets/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $chk = secureUploadCheck($_FILES['attachment'], ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'zip'], 5 * 1024 * 1024);
            if (!$chk['ok']) {
                $_SESSION['ticket_error'] = $chk['error'] ?? 'Invalid attachment. Allowed: JPG, PNG, GIF, PDF, ZIP (max 5MB).';
                header('Location: ' . root . admin . '/support/ticket/new');
                exit;
            }
            $file_name = 'ticket_' . bin2hex(random_bytes(8)) . '.' . $chk['ext'];
            $upload_path = $upload_dir . $file_name;
            if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $upload_path)) {
                $_SESSION['ticket_error'] = 'Could not save the attachment. Please try again.';
                header('Location: ' . root . admin . '/support/ticket/new');
                exit;
            }
            @chmod($upload_path, 0644);
            $attachment = json_encode([$upload_path]);
        }

        // Soft SLA deadline by priority (so the ticket list SLA badge is meaningful
        // for every ticket, not just booking-linked ones). support_ticket_sla_default
        // lives in app/lib/support/tickets_ext.php (loaded globally in config.php).
        $slaDueAt = null;
        if (function_exists('support_ticket_sla_default')) {
            $slaDueAt = date('Y-m-d H:i:s', time() + support_ticket_sla_default((string) $priority) * 3600);
        }

        // Insert ticket
        $result = $db->insert('tickets', [
            'ticket_id' => $ticket_id,
            'user_id' => $user_id,
            'subject' => $subject,
            'priority' => $priority,
            'desc' => $desc,
            'status' => 'open',
            'type' => 'parent',
            'attachments' => $attachment,
            'sla_due_at' => $slaDueAt,
            'date' => date('Y-m-d H:i:s')
        ]);

        if ($result) {
            // Send email notification to assigned user
            try {
                // Fetch assigned user details
                $assignedUser = $db->get('users', ['first_name', 'last_name', 'email'], ['user_id' => $user_id]);
                
                if ($assignedUser && !empty($assignedUser['email'])) {
                    // Get admin details
                    $adminUser = $db->get('users', ['first_name', 'last_name'], ['user_id' => $_SESSION['user_id']]);
                    $adminName = ($adminUser) ? $adminUser['first_name'] . ' ' . $adminUser['last_name'] : 'Admin';
                    
                    // Prepare email data
                    $receiverName = $assignedUser['first_name'] . ' ' . $assignedUser['last_name'];
                    $actionType = 'new_ticket';
                    $ticketSubject = $subject;
                    $senderName = $adminName;
                    $senderRole = 'Admin';
                    $messagePreview = substr(strip_tags($desc), 0, 200);
                    $ticketUrl = root . 'support/ticket/' . $ticket_id;
                    $ticketId = $ticket_id;
                    $invoiceId = $ticket_id;
                    
                    // Load email template
                    ob_start();
                    include views . 'notifications/emails/header.php';
                    include views . 'notifications/emails/support/ticket_notification.php';
                    include views . 'notifications/emails/footer.php';
                    $emailBody = ob_get_clean();
                    
                    // Send email
                    $emailSubject = "New Support Ticket Assigned - #$ticket_id";
                    SENDEMAIL($assignedUser['email'], $receiverName, $emailSubject, $emailBody);
                    
                    error_log("Ticket notification sent to user: " . (function_exists('maskEmail') ? maskEmail($assignedUser['email']) : '[redacted]') . " for ticket: $ticket_id");
                }
            } catch (Exception $emailError) {
                error_log('Failed to send ticket notification email: ' . $emailError->getMessage());
                // Don't fail the ticket creation if email fails
            }

            $_SESSION['ticket_success'] = 'Ticket created successfully!';
            header('Location: ' . root . admin . '/support/ticket/' . $ticket_id);
            exit;
        } else {
            throw new Exception('Failed to create ticket.');
        }

    } catch (Exception $e) {
        error_log('Ticket Creation Error: ' . $e->getMessage());
        $_SESSION['ticket_error'] = 'Failed to create ticket: ' . $e->getMessage();
        header('Location: ' . root . admin . '/support/ticket/new');
        exit;
    }

});

// ================================ POST /admin/support/tickets/update-status
$router->post(admin.'/support/tickets/update-status', function () use ($SECURE,$db) {

    // ADMIN AUTH CHECK
    ADMIN_AUTH();

    header('Content-Type: application/json');
    if (!admin_can($db, 'support_tickets', 'edit')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Access denied.']); exit; }

    try {
        // Validate CSRF token
        if (!isset($_POST['csrf_token']) || !CSRF::validateToken($_POST['csrf_token'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid form submission']);
            exit;
        }

        // Validate required fields
        $ticket_id = trim($_POST['ticket_id'] ?? '');
        $status = trim($_POST['status'] ?? '');

        if (empty($ticket_id) || empty($status)) {
            echo json_encode(['success' => false, 'message' => 'Missing required fields']);
            exit;
        }

        // Validate status value ('resolved' added 2026-12-15 — a real help-desk
        // state between in-progress and close).
        $valid_statuses = ['open', 'in progress', 'waiting', 'resolved', 'close'];
        if (!in_array($status, $valid_statuses)) {
            echo json_encode(['success' => false, 'message' => 'Invalid status value']);
            exit;
        }

        // Record WHO changed the status and WHEN (the old path stored neither, so
        // "who resolved this and when" was unanswerable — gap audit B3/help-desk).
        $actor = $_SESSION['user_id'] ?? '';
        $now   = date('Y-m-d H:i:s');
        $fields = [
            'status'            => $status,
            'status_changed_by' => $actor,
            'status_changed_at' => $now,
        ];
        if ($status === 'resolved') {
            // Stamp the resolver only on the FIRST resolve (don't let a re-resolve
            // overwrite the original). Read current state first.
            $cur = $db->get('tickets', ['resolved_at'], ['ticket_id' => $ticket_id, 'type' => 'parent']);
            if (!$cur || empty($cur['resolved_at'])) {
                $fields['resolved_by'] = $actor;
                $fields['resolved_at'] = $now;
            }
        } elseif ($status === 'open' || $status === 'in progress') {
            // Reopen clears the resolution stamp so SLA/reporting reflects reality.
            $fields['resolved_by'] = null;
            $fields['resolved_at'] = null;
        }

        // Update ticket status
        $result = $db->update('tickets',
            $fields,
            ['ticket_id' => $ticket_id, 'type' => 'parent']
        );

        if ($result) {
            echo json_encode(['success' => true, 'message' => 'Status updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to update status']);
        }
        exit;

    } catch (Exception $e) {
        error_log('Status Update Error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'An error occurred: ' . $e->getMessage()]);
        exit;
    }

});

// ================================ POST /admin/support/tickets/assign
// Assign a ticket to an agent (or unassign with an empty agent). Records
// assigned_to + assigned_at. Gated support_tickets.edit + CSRF. (Help-desk gap:
// previously tickets had no owner — no "my tickets", no load-balancing.)
$router->post(admin.'/support/tickets/assign', function () use ($SECURE,$db) {
    ADMIN_AUTH();
    header('Content-Type: application/json');
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }
    if (!admin_can($db, 'support_tickets', 'edit')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Access denied.']); exit; }
    try {
        if (!isset($_POST['csrf_token']) || !CSRF::validateToken($_POST['csrf_token'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid form submission']); exit;
        }
        $ticket_id = trim((string) ($_POST['ticket_id'] ?? ''));
        $agent     = trim((string) ($_POST['assigned_to'] ?? ''));
        if ($ticket_id === '') { echo json_encode(['success' => false, 'message' => 'Missing ticket']); exit; }
        // Validate the agent is a real admin/employee (or blank = unassign).
        if ($agent !== '') {
            $u = $db->get('users', ['user_id', 'role'], ['user_id' => $agent]);
            if (!$u || !in_array(strtolower((string) ($u['role'] ?? '')), ['admin', 'employee'], true)) {
                echo json_encode(['success' => false, 'message' => 'Not a valid staff member']); exit;
            }
        }
        $db->update('tickets', [
            'assigned_to' => $agent !== '' ? $agent : null,
            'assigned_at' => $agent !== '' ? date('Y-m-d H:i:s') : null,
        ], ['ticket_id' => $ticket_id, 'type' => 'parent']);
        echo json_encode(['success' => true, 'message' => $agent !== '' ? 'Ticket assigned.' : 'Ticket unassigned.']);
    } catch (\Throwable $e) {
        error_log('Ticket assign: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'Could not assign.']);
    }
    exit;
});

// ================================ POST /admin/support/tickets/reply
$router->post(admin.'/support/tickets/reply', function () use ($SECURE,$db) {

    // ADMIN AUTH CHECK
    ADMIN_AUTH();
    if (!admin_can($db, 'support_tickets', 'edit')) { http_response_code(403); die('Access Denied!'); }
    // Guarantee the P6 ext columns (is_internal/sla_due_at/related_invoice) exist
    // before we write is_internal — self-sufficient, no manual migration needed.
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }

    try {
        // Validate CSRF token
        if (!isset($_POST['csrf_token']) || !CSRF::validateToken($_POST['csrf_token'])) {
            $_SESSION['ticket_error'] = 'Invalid form submission. Please try again.';
            // NB: '.' binds tighter than '??', so the old
            //   'Location: ' . $_SERVER['HTTP_REFERER'] ?? root…
            // parsed as ('Location: '.REFERER) ?? root — the fallback was dead and a
            // missing referer produced a broken 'Location: '. Resolve the target first.
            $back = $_SERVER['HTTP_REFERER'] ?? (root . admin . '/support/tickets');
            header('Location: ' . $back);
            exit;
        }

        // Validate required fields
        $ticket_id = trim($_POST['ticket_id'] ?? '');
        $desc = $_POST['desc'] ?? '';

        // Internal note (staff-only): stored with is_internal=1, NEVER emailed to
        // the customer and NEVER shown in the customer-facing ticket view. Only an
        // admin/support session may flag a reply internal.
        $isStaff     = (($_SESSION['user_role'] ?? '') === 'admin' || ($_SESSION['user_role'] ?? '') === 'support'
                        || (function_exists('admin_can') && admin_can($db, 'support_tickets', 'view')));
        $isInternal  = ($isStaff && !empty($_POST['is_internal'])) ? 1 : 0;
        // The staff "Send email" checkbox (unchecked => suppress the customer email
        // even for a normal reply). Non-staff always notify.
        $notifyEmail = $isStaff ? !empty($_POST['notify_email']) : true;

        if (empty($ticket_id) || empty($desc)) {
            $_SESSION['ticket_error'] = 'Please enter a reply message.';
            header('Location: ' . root . admin . '/support/ticket/' . $ticket_id);
            exit;
        }

        // Check if parent ticket exists
        $parent_ticket = $db->get('tickets', '*', ['ticket_id' => $ticket_id, 'type' => 'parent']);
        if (!$parent_ticket) {
            $_SESSION['ticket_error'] = 'Ticket not found.';
            header('Location: ' . root . admin . '/support/tickets');
            exit;
        }

        // Handle attachment upload
        $attachment = null;
        if (isset($_FILES['attachment']) && $_FILES['attachment']['error'] === UPLOAD_ERR_OK) {
            // SECURITY: validate REAL MIME (finfo) + derive a SAFE extension from
            // it — this reply-attachment upload had NO type check and used the user
            // filename's extension, so shell.php could land in the web-served
            // uploads/tickets/ dir.
            $chk = secureUploadCheck(
                $_FILES['attachment'],
                ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf'],
                5 * 1024 * 1024
            );
            if (!$chk['ok']) {
                echo json_encode(['success' => false, 'message' => $chk['error'] ?? 'Invalid file type']);
                exit;
            }

            $upload_dir = 'uploads/tickets/';
            if (!is_dir($upload_dir)) {
                mkdir($upload_dir, 0755, true);
            }

            $file_name = uniqid('reply_') . '_' . bin2hex(random_bytes(4)) . '.' . $chk['ext'];
            $upload_path = $upload_dir . $file_name;

            if (!move_uploaded_file($_FILES['attachment']['tmp_name'], $upload_path)) {
                // Surface the failure instead of silently adding the reply without it.
                echo json_encode(['success' => false, 'message' => 'Could not save the attachment. Please try again.']);
                exit;
            }
            @chmod($upload_path, 0644);
            $attachment = json_encode([$upload_path]);
        }

        // Insert reply
        $result = $db->insert('tickets', [
            'ticket_id' => $ticket_id,
            'user_id' => $_SESSION['user_id'],
            'desc' => $desc,
            'status' => $parent_ticket['status'],
            'type' => 'reply',
            'is_internal' => $isInternal,
            'attachments' => $attachment,
            'date' => date('Y-m-d H:i:s')
        ]);

        if ($result) {
            // Send email notification to ticket owner (user) — SKIPPED for internal
            // notes and when the staff "Send email" box is unchecked.
            try {
              if (!$isInternal && $notifyEmail) {
                // Get ticket owner details
                $ticketOwner = $db->get('users', ['first_name', 'last_name', 'email'], ['user_id' => $parent_ticket['user_id']]);
                
                // Only send if owner exists and is not the admin replying (no self-notification)
                if ($ticketOwner && !empty($ticketOwner['email']) && $parent_ticket['user_id'] != $_SESSION['user_id']) {
                    // Get admin details
                    $adminUser = $db->get('users', ['first_name', 'last_name'], ['user_id' => $_SESSION['user_id']]);
                    $adminName = ($adminUser) ? $adminUser['first_name'] . ' ' . $adminUser['last_name'] : 'Admin';
                    
                    // Prepare email data
                    $receiverName = $ticketOwner['first_name'] . ' ' . $ticketOwner['last_name'];
                    $actionType = 'new_reply';
                    $ticketSubject = $parent_ticket['subject'];
                    $senderName = $adminName;
                    $senderRole = 'Admin';
                    $messagePreview = substr(strip_tags($desc), 0, 200);
                    $ticketUrl = root . 'support/ticket/' . $ticket_id;
                    $ticketId = $ticket_id;
                    $invoiceId = $ticket_id;
                    
                    // Load email template
                    ob_start();
                    include views . 'notifications/emails/header.php';
                    include views . 'notifications/emails/support/ticket_notification.php';
                    include views . 'notifications/emails/footer.php';
                    $emailBody = ob_get_clean();
                    
                    // Send email
                    $emailSubject = "New Reply on Ticket #$ticket_id";
                    SENDEMAIL($ticketOwner['email'], $receiverName, $emailSubject, $emailBody);
                    
                    error_log("Reply notification sent to user: " . (function_exists('maskEmail') ? maskEmail($ticketOwner['email']) : '[redacted]') . " for ticket: $ticket_id");
                }
              } // end if (!$isInternal && $notifyEmail)
            } catch (Exception $emailError) {
                error_log('Failed to send reply notification email: ' . $emailError->getMessage());
                // Don't fail the reply if email fails
            }

            $_SESSION['ticket_success'] = 'Reply added successfully!';
            header('Location: ' . root . admin . '/support/ticket/' . $ticket_id);
            exit;
        } else {
            throw new Exception('Failed to add reply.');
        }

    } catch (Exception $e) {
        error_log('Reply Error: ' . $e->getMessage());
        $_SESSION['ticket_error'] = 'Failed to add reply: ' . $e->getMessage();
        header('Location: ' . root . admin . '/support/ticket/' . ($ticket_id ?? ''));
        exit;
    }

});

// ================================ POST /admin/support/tickets/delete
$router->post(admin.'/support/tickets/delete', function () use ($SECURE,$db) {

    // ADMIN AUTH CHECK
    ADMIN_AUTH();

    header('Content-Type: application/json');
    if (!admin_can($db, 'support_tickets', 'delete')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Access denied.']); exit; }

    try {
        // Validate CSRF token
        if (!isset($_POST['csrf_token']) || !CSRF::validateToken($_POST['csrf_token'])) {
            echo json_encode(['success' => false, 'message' => 'Invalid form submission']);
            exit;
        }

        // Validate required fields
        $ticket_id = trim($_POST['ticket_id'] ?? '');

        if (empty($ticket_id)) {
            echo json_encode(['success' => false, 'message' => 'Missing ticket ID']);
            exit;
        }

        // Delete all tickets (parent and replies) with this ticket_id
        $result = $db->delete('tickets', ['ticket_id' => $ticket_id]);

        if ($result) {
            echo json_encode(['success' => true, 'message' => 'Ticket deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to delete ticket']);
        }
        exit;

    } catch (Exception $e) {
        error_log('Delete Ticket Error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'message' => 'An error occurred: ' . $e->getMessage()]);
        exit;
    }

});

// ============================================================================
// P6 — RAISE A SUPPORT TICKET FROM A BOOKING. Posted from the admin booking edit
// page so a support agent can open a ticket already linked to the invoice (SLA +
// related_invoice pre-filled). Reuses support_ticket_create_for_booking().
// ============================================================================
$router->post(admin . '/support/tickets/from-booking', function () use ($SECURE, $db) {
    ADMIN_AUTH();
    if (class_exists('CSRF')) { CSRF::guard(); }
    header('Content-Type: application/json');
    if (!admin_can($db, 'support_tickets', 'edit')) { http_response_code(403); echo json_encode(['success' => false, 'message' => 'Access denied.']); exit; }
    if (function_exists('ensureSupportTicketExtSchema')) { ensureSupportTicketExtSchema($db); }

    $invoice  = trim((string) ($_POST['invoice_id'] ?? ''));
    $subject  = trim((string) ($_POST['subject'] ?? ''));
    $desc     = trim((string) ($_POST['desc'] ?? ''));
    $priority = in_array($_POST['priority'] ?? '', ['low', 'normal', 'high'], true) ? $_POST['priority'] : 'normal';
    if ($invoice === '') { echo json_encode(['success' => false, 'message' => 'Missing invoice.']); exit; }

    $booking = $db->get('bookings', '*', ['invoice_id' => $invoice]);
    if (!$booking) { echo json_encode(['success' => false, 'message' => 'Booking not found.']); exit; }

    if (!function_exists('support_ticket_create_for_booking')) {
        echo json_encode(['success' => false, 'message' => 'Ticketing is unavailable.']); exit;
    }
    $ticketId = support_ticket_create_for_booking($db, $booking, $subject, $desc, $priority);
    if ($ticketId === '') { echo json_encode(['success' => false, 'message' => 'Could not raise the ticket.']); exit; }
    echo json_encode([
        'success'   => true,
        'ticket_id' => $ticketId,
        'url'       => root . admin . '/support/ticket/' . $ticketId,
        'message'   => 'Ticket ' . $ticketId . ' raised for ' . $invoice . '.',
    ]);
    exit;
});