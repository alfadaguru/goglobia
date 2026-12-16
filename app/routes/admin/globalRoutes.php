<?php
// app/routes/globalRoutes.php
@$SECURE or die('Access Denied!');

$router->get(admin.'/get-started', function () use ($SECURE,$db) {
ADMIN_AUTH();
admin_require($db, 'dashboard', 'view');

// META DATA
$title = $GLOBALS['app']['home_title'];
$description = $GLOBALS['app']['meta_description'];
require_once views."includes/header.php";
// Don't show setup progress alert on the get-started page itself
require_once "app/views/admin/get-started.php";
require_once views."includes/footer.php";

});

$router->get(admin, function () use ($SECURE,$db) {

// ADMIN_AUTH() redirects+exits itself when the visitor is not an admin, and
// returns void for an authenticated admin. The previous `if (!ADMIN_AUTH())`
// wrapped that in a negation, so it redirected EVEN authenticated admins to
// /login. Call it as a plain statement (L1 fix), then send the admin to the
// dashboard.
ADMIN_AUTH();
// Send the user to a page they can actually see. Full admins + anyone with the
// `dashboard` area go to the dashboard; a care/employee role WITHOUT `dashboard`
// (Support Lead/Agent/Marketing) goes to its first permitted area instead of
// being forced to /admin/dashboard — which re-denied and looped back to /admin
// (ERR_TOO_MANY_REDIRECTS). admin_landing_url() resolves the safe target.
$__landing = admin_landing_url($db);
header('Location: ' . $__landing);
exit;

});
