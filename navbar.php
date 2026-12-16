<?php
require_once 'auth.php';
// ========== CONFIGURATION ==========
$branch_name = 'rajaiswari';

// ========== LICENSE DB CONNECTION ==========
$db_host = "localhost";
$db_user = "root";
$db_pass = "";
$db_name = "license_manager";

$license_conn = new mysqli($db_host, $db_user, $db_pass, $db_name);

if ($license_conn->connect_error) {
    die("License database connection failed: " . $license_conn->connect_error);
}

$license_conn->set_charset("utf8mb4");

// ========== FETCH LICENSE ==========
$stmt = $license_conn->prepare("SELECT expire_date, status FROM licenses WHERE branch_name = ? LIMIT 1");
$stmt->bind_param("s", $branch_name);
$stmt->execute();
$result = $stmt->get_result();

if ($result->num_rows > 0) {
    $row = $result->fetch_assoc();
    $expire_date_from_db = $row['expire_date'];
    $status_from_db      = $row['status'];
} else {
    $expire_date_from_db = '2025-01-01';
    $status_from_db      = 'expired';
}
$stmt->close();
$license_conn->close();

// ========== CALCULATE DATES ==========
$expire_date   = date('Y-m-d', strtotime($expire_date_from_db));
$today         = date('Y-m-d');
$date1         = new DateTime($today);
$date2         = new DateTime($expire_date);
$diff          = $date1->diff($date2);
$days_remaining = $diff->days;
$is_expired    = ($today > $expire_date);

$is_blocked = false;
if ($status_from_db == 'expired' || $status_from_db == 'suspended') {
    $is_blocked = true;
}
if ($is_expired) {
    $is_blocked = true;
}

// ========== FORMAT BRANCH NAME ==========
function getShortBranchName($branch_name) {
    $cleaned = preg_replace('/[^a-zA-Z0-9]+/', ' ', $branch_name);
    $words   = explode(' ', trim($cleaned));
    return ucfirst(strtolower($words[0]));
}

$display_branch_name = getShortBranchName($branch_name);

// ========== BADGE COLOR & ALERT ==========
if ($is_blocked) {
    $badge_color = 'expired';
    $alert_color = '#dc2626';
    $alert_text  = 'EXPIRED';
} else {
    if ($days_remaining <= 7) {
        $badge_color = 'critical';
        $alert_color = '#dc2626';
        $alert_text  = 'CRITICAL';
    } elseif ($days_remaining <= 30) {
        $badge_color = 'warning';
        $alert_color = '#d97706';
        $alert_text  = 'WARNING';
    } else {
        $badge_color = 'active';
        $alert_color = '#059669';
        $alert_text  = 'ACTIVE';
    }
}
?>

<?php if ($is_blocked): ?>
<!-- ========== FULL SCREEN LICENSE BLOCK ========== -->
<div class="nb-block-overlay">
    <div class="nb-block-box">
        <div class="nb-block-icon">
            <i class="fas fa-ban"></i>
        </div>
        <h1 class="nb-block-title">LICENSE <?= strtoupper($status_from_db) ?></h1>
        <p class="nb-block-msg">
            <?= $status_from_db == 'suspended'
                ? 'Your license has been suspended. Please contact support.'
                : 'Your license has expired. Please renew to continue.' ?>
        </p>
        <div class="nb-block-details">
            <p><strong>Branch:</strong> <?= htmlspecialchars($branch_name) ?></p>
            <p><strong>Status:</strong> <?= strtoupper($status_from_db) ?></p>
            <p><strong>Expiry:</strong> <?= date('M d, Y', strtotime($expire_date)) ?></p>
        </div>
        <a href="https://wa.me/8801570258084?text=Hi%2C%20I%20need%20to%20renew%20my%20license.%0ABranch%3A%20<?= urlencode($branch_name) ?>%0AExpiry%3A%20<?= urlencode($expire_date) ?>"
           target="_blank" class="nb-wa-btn">
            <i class="fab fa-whatsapp"></i> Contact via WhatsApp
        </a>
        <p style="margin-top:1.25rem;">
            <a href="logout.php" style="color:#6b7280;font-size:.85rem;">Logout</a>
        </p>
    </div>
</div>
<?php endif; ?>

<?php
// ========== MOBILE BOTTOM TAB BAR STATE ==========
$nbCur = basename($_SERVER['PHP_SELF']);
$nbTabs = [
    'dashboard' => ['dashboard.php'],
    'sales'     => ['reports.php'],
    'custrep'   => ['view_customer_reports.php','create_tunch_report.php','create_hallmark_report.php',
                    'view_tunch_report.php','edit_customer_report_form.php'],
    'order'     => ['order.php'],
];
$nbInTab = false;
foreach ($nbTabs as $nbT) { if (in_array($nbCur, $nbT)) { $nbInTab = true; break; } }
?>

<!-- ========== MOBILE TOP APP BAR ========== -->
<div class="nb-mobile-bar" id="nbMobileBar">
    <a href="dashboard.php" class="nb-logo-link">
        <img src="rajaiswari-wotbg.png" alt="Rajaiswari" class="nb-logo">
    </a>
    <div class="nb-mini-badge nb-badge-<?= $badge_color ?>" id="nbTopBadge">
        <span class="nb-dot"></span>
        <span><?= $is_blocked ? 'BLOCKED' : $days_remaining . 'd' ?></span>
    </div>
</div>

<!-- ========== MOBILE BOTTOM TAB BAR ========== -->
<nav class="nb-tabbar" id="nbTabbar" aria-label="Main navigation">
    <a href="dashboard.php" class="nb-tab <?= in_array($nbCur, $nbTabs['dashboard']) ? 'nb-tab-active' : '' ?>">
        <i class="fas fa-gauge-high"></i><span>Dashboard</span>
    </a>
    <a href="reports.php" class="nb-tab <?= in_array($nbCur, $nbTabs['sales']) ? 'nb-tab-active' : '' ?>">
        <i class="fas fa-chart-bar"></i><span>Sales</span>
    </a>
    <a href="view_customer_reports.php" class="nb-tab <?= in_array($nbCur, $nbTabs['custrep']) ? 'nb-tab-active' : '' ?>">
        <i class="fas fa-file-lines"></i><span>Cust. Reports</span>
    </a>
    <a href="order.php" class="nb-tab <?= in_array($nbCur, $nbTabs['order']) ? 'nb-tab-active' : '' ?>">
        <i class="fas fa-plus-circle"></i><span>Order</span>
    </a>
    <button type="button" class="nb-tab <?= !$nbInTab ? 'nb-tab-active' : '' ?>" id="nbToggle" aria-label="Open menu">
        <i class="fas fa-bars"></i><span>Menu</span>
    </button>
</nav>

<!-- ========== SIDEBAR OVERLAY ========== -->
<div class="nb-overlay" id="nbOverlay"></div>

<!-- ========== SIDEBAR (desktop) / BOTTOM SHEET (mobile) ========== -->
<aside class="nb-sidebar" id="nbSidebar">

    <!-- Bottom-sheet header (mobile only) -->
    <div class="nb-sheet-head">
        <div class="nb-sheet-handle" id="nbSheetHandle"></div>
        <div class="nb-sheet-title-row">
            <span class="nb-sheet-title">Menu</span>
            <button type="button" class="nb-sheet-close" id="nbSheetClose" aria-label="Close menu">&times;</button>
        </div>
    </div>

    <!-- Logo -->
    <div class="nb-sidebar-head">
        <a href="dashboard.php" class="nb-logo-link">
            <img src="rajaiswari-wotbg.png" alt="Rajaiswari" class="nb-logo">
        </a>
    </div>

    <!-- Nav -->
    <nav class="nb-nav">

        <a class="nb-link nb-desk-only <?= basename($_SERVER['PHP_SELF']) == 'dashboard.php' ? 'nb-active' : '' ?>"
           href="dashboard.php">
            <i class="fas fa-gauge-high"></i><span>Dashboard</span>
        </a>

        <a class="nb-link nb-desk-only <?= basename($_SERVER['PHP_SELF']) == 'order.php' ? 'nb-active' : '' ?>"
           href="order.php">
            <i class="fas fa-plus-circle"></i><span>Order</span>
        </a>

        <!-- Customers -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array(basename($_SERVER['PHP_SELF']), ['customers_list.php','create_customer.php']) ? 'nb-active' : '' ?>"
                 data-target="nbCustomers">
                <i class="fas fa-users nb-gi"></i>
                <span>Customers</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array(basename($_SERVER['PHP_SELF']), ['customers_list.php','create_customer.php']) ? 'nb-open' : '' ?>"
                 id="nbCustomers">
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'customers_list.php' ? 'nb-active' : '' ?>"
                   href="customers_list.php">
                    <i class="fas fa-list"></i><span>View Customers</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'create_customer.php' ? 'nb-active' : '' ?>"
                   href="create_customer.php">
                    <i class="fas fa-user-plus"></i><span>Add Customer</span>
                </a>
            </div>
        </div>

        <!-- Bills -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array(basename($_SERVER['PHP_SELF']), ['unpaid_bills.php','edit_bills.php']) ? 'nb-active' : '' ?>"
                 data-target="nbBills">
                <i class="fas fa-file-invoice nb-gi"></i>
                <span>Bills</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array(basename($_SERVER['PHP_SELF']), ['unpaid_bills.php','edit_bills.php']) ? 'nb-open' : '' ?>"
                 id="nbBills">
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'unpaid_bills.php' ? 'nb-active' : '' ?>"
                   href="unpaid_bills.php">
                    <i class="fas fa-triangle-exclamation"></i><span>Unpaid Bills</span>
                </a>
                <?php if (isset($_SESSION['role']) && $_SESSION['role'] === 'admin'): ?>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'edit_bills.php' ? 'nb-active' : '' ?>"
                   href="edit_bills.php">
                    <i class="fas fa-pen-to-square"></i><span>Edit Bills</span>
                </a>
                <?php endif; ?>
            </div>
        </div>

        <!-- Customer Reports -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array(basename($_SERVER['PHP_SELF']), ['create_tunch_report.php','create_hallmark_report.php','view_customer_reports.php']) ? 'nb-active' : '' ?>"
                 data-target="nbReports">
                <i class="fas fa-file-lines nb-gi"></i>
                <span>Customer Reports</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array(basename($_SERVER['PHP_SELF']), ['create_tunch_report.php','create_hallmark_report.php','view_customer_reports.php']) ? 'nb-open' : '' ?>"
                 id="nbReports">
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'create_tunch_report.php' ? 'nb-active' : '' ?>"
                   href="create_tunch_report.php">
                    <i class="fas fa-plus-square"></i><span>Make Tunch Report</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'create_hallmark_report.php' ? 'nb-active' : '' ?>"
                   href="create_hallmark_report.php">
                    <i class="fas fa-plus-square"></i><span>Make Hallmark Report</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'view_customer_reports.php' ? 'nb-active' : '' ?>"
                   href="view_customer_reports.php">
                    <i class="fas fa-eye"></i><span>View Reports</span>
                </a>
            </div>
        </div>

        <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'daily_expenses.php' ? 'nb-active' : '' ?>"
           href="daily_expenses.php">
            <i class="fas fa-wallet"></i><span>Expenses</span>
        </a>

        <a class="nb-link nb-desk-only <?= basename($_SERVER['PHP_SELF']) == 'reports.php' ? 'nb-active' : '' ?>"
           href="reports.php">
            <i class="fas fa-chart-bar"></i><span>Sales Reports</span>
        </a>

        <!-- Inventory -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array(basename($_SERVER['PHP_SELF']), ['inventory.php','stock_in.php','stock_out.php']) ? 'nb-active' : '' ?>"
                 data-target="nbInventory">
                <i class="fas fa-boxes-stacked nb-gi"></i>
                <span>Inventory</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array(basename($_SERVER['PHP_SELF']), ['inventory.php','stock_in.php','stock_out.php','products.php']) ? 'nb-open' : '' ?>"
                 id="nbInventory">
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'inventory.php' ? 'nb-active' : '' ?>"
                   href="inventory.php">
                    <i class="fas fa-warehouse"></i><span>View Inventory</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'stock_in.php' ? 'nb-active' : '' ?>"
                   href="stock_in.php">
                    <i class="fas fa-download"></i><span>Stock In</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'stock_out.php' ? 'nb-active' : '' ?>"
                   href="stock_out.php">
                    <i class="fas fa-upload"></i><span>Stock Out</span>
                </a>
                <!--<a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'products.php' ? 'nb-active' : '' ?>"-->
                <!--   href="products.php">-->
                <!--    <i class="fas fa-box"></i><span>Products</span>-->
                <!--</a>-->
            </div>
        </div>

        <?php if (function_exists('can_access_engineering') && can_access_engineering()):
            $nbPage = basename($_SERVER['PHP_SELF']);
            // pages that belong to each menu item (list + form + pdf/print + history)
            $engItems = [
                'dashboard' => ['engineering_dashboard.php'],
                'reports'   => ['machines_report_list.php','machines_report_form.php','machines_report_pdf.php'],
                'billing'   => ['machines_billing_list.php','machines_billing_form.php','machines_billing_pdf.php'],
                'quotations'=> ['quotation_list.php','quotation_form.php','quotation_pdf.php'],
                'convey'    => ['conveyance_list.php','conveyance_form.php','conveyance_print.php'],
                'actions'   => ['machines_report_action_list.php'],
                'labs'      => ['gold_labs_list.php'],               // + the history page of ONE lab (see below)
                'machines'  => ['gold_lab_machines.php'],
                'histall'   => ['gold_lab_history.php'],             // history of ALL labs (no ?id=)
            ];
            $engPages = array_merge(...array_values($engItems));
            $nbHist    = ($nbPage === 'gold_lab_history.php');
            $nbHistAll = $nbHist && (int)($_GET['id'] ?? 0) === 0; ?>
        <!-- Engineering (admin + engineers only) -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array($nbPage, $engPages) ? 'nb-active' : '' ?>"
                 data-target="nbEngineering">
                <i class="fas fa-helmet-safety nb-gi"></i>
                <span>Engineering</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array($nbPage, $engPages) ? 'nb-open' : '' ?>"
                 id="nbEngineering">
                <a class="nb-link <?= in_array($nbPage, $engItems['dashboard']) ? 'nb-active' : '' ?>"
                   href="engineering_dashboard.php">
                    <i class="fas fa-grip"></i><span>Dashboard</span>
                </a>
                <a class="nb-link <?= in_array($nbPage, $engItems['reports']) ? 'nb-active' : '' ?>"
                   href="machines_report_list.php">
                    <i class="fas fa-screwdriver-wrench"></i><span>Service/Installation Report</span>
                </a>
                <a class="nb-link <?= in_array($nbPage, $engItems['billing']) ? 'nb-active' : '' ?>"
                   href="machines_billing_list.php">
                    <i class="fas fa-file-invoice-dollar"></i><span>Bills Report</span>
                </a>
                <a class="nb-link <?= in_array($nbPage, $engItems['quotations']) ? 'nb-active' : '' ?>"
                   href="quotation_list.php">
                    <i class="fas fa-file-signature"></i><span>Quotations</span>
                </a>
                <a class="nb-link <?= in_array($nbPage, $engItems['convey']) ? 'nb-active' : '' ?>"
                   href="conveyance_list.php">
                    <i class="fas fa-route"></i><span>Conveyance Bills</span>
                </a>
                <a class="nb-link <?= in_array($nbPage, $engItems['actions']) ? 'nb-active' : '' ?>"
                   href="machines_report_action_list.php">
                    <i class="fas fa-list-check"></i><span>Report Actions</span>
                </a>
                <a class="nb-link <?= (in_array($nbPage, $engItems['labs']) || ($nbHist && !$nbHistAll)) ? 'nb-active' : '' ?>"
                   href="gold_labs_list.php">
                    <i class="fas fa-flask-vial"></i><span>Gold Testing Labs</span>
                </a>
                <!-- <a class="nb-link <?= in_array($nbPage, $engItems['machines']) ? 'nb-active' : '' ?>"
                   href="gold_lab_machines.php">
                    <i class="fas fa-microchip"></i><span>Lab Machines</span>
                </a>
                <a class="nb-link <?= $nbHistAll ? 'nb-active' : '' ?>"
                   href="gold_lab_history.php">
                    <i class="fas fa-clock-rotate-left"></i><span>All Labs History</span>
                </a> -->
            </div>
        </div>
        <?php endif; ?>
        
        <?php if (isset($_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'employee'])): ?>
        <!-- Manage -->
        <div class="nb-group">
            <div class="nb-group-toggle <?= in_array(basename($_SERVER['PHP_SELF']), ['users.php','account.php','manage_licenses.php','buyers.php','suppliers.php']) ? 'nb-active' : '' ?>"
                 data-target="nbManage">
                <i class="fas fa-gear nb-gi"></i>
                <span>Manage</span>
                <i class="fas fa-chevron-down nb-chevron"></i>
            </div>
            <div class="nb-submenu <?= in_array(basename($_SERVER['PHP_SELF']), ['users.php','account.php','manage_licenses.php','buyers.php','suppliers.php']) ? 'nb-open' : '' ?>"
                 id="nbManage">
                <?php if ($_SESSION['role'] === 'admin'): ?>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'users.php' ? 'nb-active' : '' ?>"
                   href="users.php">
                    <i class="fas fa-users-gear"></i><span>Manage Users</span>
                </a>
                <!--<a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'buyers.php' ? 'nb-active' : '' ?>"-->
                <!--   href="buyers.php">-->
                <!--    <i class="fas fa-cart-shopping"></i><span>Buyers</span>-->
                <!--</a>-->
                <!--<a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'suppliers.php' ? 'nb-active' : '' ?>"-->
                <!--   href="suppliers.php">-->
                <!--    <i class="fas fa-truck"></i><span>Suppliers</span>-->
                <!--</a>-->
                <?php endif; ?>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'account.php' ? 'nb-active' : '' ?>"
                   href="account.php">
                    <i class="fas fa-chart-line"></i><span>Finance Panel</span>
                </a>
                <a class="nb-link <?= basename($_SERVER['PHP_SELF']) == 'manage_licenses.php' ? 'nb-active' : '' ?>"
                   href="manage_licenses.php">
                    <i class="fas fa-id-card"></i><span>Licenses</span>
                </a>
            </div>
        </div>
        <?php endif; ?>

    </nav>

    <!-- Footer -->
    <div class="nb-footer">
        <!-- License badge -->
        <div class="nb-lic-badge nb-badge-<?= $badge_color ?>" id="nbLicBadge">
            <span class="nb-dot"></span>
            <span class="nb-lic-text">
                <?= $is_blocked ? 'BLOCKED' : $days_remaining . ' days left' ?>
            </span>
            <i class="fas fa-bell" style="font-size:.7rem;margin-left:auto;"></i>
        </div>

        <!-- User card -->
        <div class="nb-user-card">
            <div class="nb-avatar"><i class="fas fa-user"></i></div>
            <div class="nb-user-info">
                <div class="nb-user-name">
                    <?= !empty($_SESSION['name']) ? htmlspecialchars($_SESSION['name'])
                        : (isset($_SESSION['username']) ? htmlspecialchars($_SESSION['username']) : 'Guest') ?>
                </div>
                <div class="nb-user-branch"><?= htmlspecialchars($branch_name) ?></div>
            </div>
        </div>

        <!-- Logout -->
        <a href="logout.php" class="nb-logout">
            <i class="fas fa-right-from-bracket"></i> Logout
        </a>

    </div>
</aside>

<!-- ========== LICENSE MODAL ========== -->
<div class="nb-modal-wrap" id="nbModal">
    <div class="nb-modal">

        <div class="nb-modal-head" style="background:<?= $alert_color ?>;">
            <div class="nb-modal-head-left">
                <div class="nb-modal-head-ico">
                    <?php if ($is_blocked): ?>
                        <i class="fas fa-ban"></i>
                    <?php elseif ($badge_color == 'critical'): ?>
                        <i class="fas fa-circle-exclamation"></i>
                    <?php elseif ($badge_color == 'warning'): ?>
                        <i class="fas fa-triangle-exclamation"></i>
                    <?php else: ?>
                        <i class="fas fa-shield-halved"></i>
                    <?php endif; ?>
                </div>
                <div>
                    <div class="nb-modal-head-sub">License Status</div>
                    <div class="nb-modal-head-title"><?= $alert_text ?></div>
                </div>
            </div>
            <button class="nb-modal-close" id="nbModalClose">&times;</button>
        </div>

        <div class="nb-modal-body">
            <div class="nb-modal-row">
                <div class="nb-modal-row-ico"><i class="fas fa-store"></i></div>
                <div class="nb-modal-row-body">
                    <div class="nb-modal-row-lbl">Branch</div>
                    <div class="nb-modal-row-val"><?= htmlspecialchars($branch_name) ?></div>
                </div>
            </div>
            <div class="nb-modal-row">
                <div class="nb-modal-row-ico"><i class="fas fa-circle-check"></i></div>
                <div class="nb-modal-row-body">
                    <div class="nb-modal-row-lbl">Status</div>
                    <div class="nb-modal-row-val">
                        <span class="nb-modal-status" style="background:<?= $alert_color ?>;">
                            <span class="nb-sdot"></span><?= $alert_text ?>
                        </span>
                    </div>
                </div>
            </div>
            <div class="nb-modal-row">
                <div class="nb-modal-row-ico"><i class="fas fa-calendar-alt"></i></div>
                <div class="nb-modal-row-body">
                    <div class="nb-modal-row-lbl">Expiry Date</div>
                    <div class="nb-modal-row-val" style="color:<?= $alert_color ?>;">
                        <?= date('d M Y', strtotime($expire_date)) ?>
                    </div>
                </div>
            </div>
            <div class="nb-modal-row" style="border-bottom:none;">
                <div class="nb-modal-row-ico"><i class="fas fa-clock"></i></div>
                <div class="nb-modal-row-body">
                    <div class="nb-modal-row-lbl"><?= $is_blocked ? 'Notice' : 'Remaining' ?></div>
                    <?php if ($is_blocked): ?>
                        <div class="nb-modal-row-val" style="color:<?= $alert_color ?>;font-size:.8rem;white-space:normal;">
                            <?= $status_from_db == 'suspended' ? 'License suspended. Contact support.' : 'License expired. Renew to continue.' ?>
                        </div>
                    <?php else: ?>
                        <div style="display:flex;align-items:baseline;gap:.3rem;">
                            <span style="font-size:1.6rem;font-weight:800;color:<?= $alert_color ?>;line-height:1;">
                                <?= $days_remaining ?>
                            </span>
                            <span style="font-size:.7rem;font-weight:600;color:#9ca3af;text-transform:uppercase;letter-spacing:.05em;">
                                days left
                            </span>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="nb-modal-foot">
            <a href="https://wa.me/8801570258084?text=Hi%2C%20I%20need%20help%20with%20my%20license.%0ABranch%3A%20<?= urlencode($branch_name) ?>%0AStatus%3A%20<?= strtoupper($status_from_db) ?>%0AExpiry%3A%20<?= date('M d, Y', strtotime($expire_date)) ?>"
               target="_blank" class="nb-wa-btn-sm">
                <i class="fab fa-whatsapp"></i> WhatsApp
            </a>
            <button class="nb-modal-close-btn" id="nbModalCloseFooter">Close</button>
        </div>

    </div>
</div>

<!-- ========== NAVBAR SCOPED CSS ========== -->
<style>
/* All navbar styles are prefixed nb- to prevent bleeding into page CSS */
.nb-sidebar, .nb-sidebar *, .nb-mobile-bar, .nb-mobile-bar *, .nb-tabbar, .nb-tabbar * { box-sizing: border-box; }

/* ── Sidebar shell ───────────────────────────────────────── */
.nb-sidebar {
    position: fixed;
    top: 0; left: 0;
    width: 200px;
    min-width: 200px;
    height: 100vh;
    z-index: 1040;
    background: linear-gradient(180deg, #f8f9fa 0%, #e9ecef 100%);
    border-right: 1px solid rgba(0,0,0,.08);
    box-shadow: 2px 0 12px rgba(0,0,0,.07);
    display: flex;
    flex-direction: column;
    overflow-y: auto;
    overflow-x: hidden;
    transition: transform .3s ease;
}

/* ── Sidebar header ──────────────────────────────────────── */
.nb-sidebar-head {
    padding: 1rem;
    border-bottom: 1px solid rgba(0,0,0,.07);
    flex-shrink: 0;
}

.nb-logo-link { display: inline-flex; align-items: center; }

.nb-logo {
    height: 34px;
    width: auto;
    max-width: 130px;
    object-fit: contain;
}

/* ── Nav ─────────────────────────────────────────────────── */
.nb-nav {
    flex: 1;
    padding: .5rem 0;
    overflow-y: auto;
    overflow-x: hidden;
}

.nb-link {
    display: flex;
    align-items: center;
    gap: .55rem;
    padding: .48rem 1rem;
    color: #495057;
    text-decoration: none;
    font-size: .8375rem;
    font-weight: 500;
    position: relative;
    white-space: nowrap;
    transition: background .15s, color .15s;
}

.nb-link i {
    width: 15px;
    font-size: .8rem;
    flex-shrink: 0;
    text-align: center;
}

.nb-link:hover {
    background: rgba(13,202,240,.08);
    color: #0dcaf0;
    text-decoration: none;
}

.nb-link.nb-active {
    background: rgba(13,202,240,.13);
    color: #0dcaf0;
}

.nb-link.nb-active::before {
    content: '';
    position: absolute;
    left: 0; top: 0; bottom: 0;
    width: 3px;
    background: #0dcaf0;
    border-radius: 0 3px 3px 0;
}

/* ── Groups / submenus ───────────────────────────────────── */
.nb-group { position: relative; }

.nb-group-toggle {
    display: flex;
    align-items: center;
    gap: .55rem;
    padding: .48rem 1rem;
    color: #495057;
    font-size: .8375rem;
    font-weight: 500;
    cursor: pointer;
    user-select: none;
    white-space: nowrap;
    transition: background .15s, color .15s;
}

.nb-gi {
    width: 15px;
    font-size: .8rem;
    flex-shrink: 0;
    text-align: center;
}

.nb-group-toggle:hover { background: rgba(108,117,125,.08); color: #343a40; }
.nb-group-toggle.nb-active { background: rgba(13,202,240,.1); color: #0dcaf0; }

.nb-chevron {
    margin-left: auto;
    font-size: .65rem;
    transition: transform .22s ease;
    flex-shrink: 0;
}

.nb-group-toggle.nb-open .nb-chevron { transform: rotate(180deg); }

.nb-submenu {
    display: none;
    background: rgba(0,0,0,.02);
    border-left: 2px solid rgba(13,202,240,.2);
    margin-left: 1rem;
}

.nb-submenu.nb-open { display: block; }

.nb-submenu .nb-link {
    padding: .4rem .8rem .4rem .85rem;
    font-size: .8rem;
    color: #6c757d;
}

/* long submenu labels wrap onto a second line instead of being cut off */
.nb-submenu .nb-link { white-space: normal; align-items: flex-start; line-height: 1.3; }
.nb-submenu .nb-link i { margin-top: .12rem; }

.nb-submenu .nb-link:hover { color: #0dcaf0; background: rgba(13,202,240,.07); }
.nb-submenu .nb-link.nb-active { color: #0dcaf0; }

/* ── Sidebar footer ──────────────────────────────────────── */
.nb-footer {
    flex-shrink: 0;
    border-top: 1px solid rgba(0,0,0,.07);
    padding: .75rem;
}
/* License badge */
.nb-lic-badge {
    display: flex;
    align-items: center;
    gap: .4rem;
    padding: .42rem .65rem;
    border-radius: 8px;
    font-size: .75rem;
    font-weight: 600;
    cursor: pointer;
    border: 1.5px solid;
    margin-bottom: .55rem;
    transition: all .2s;
    width: 100%;
}

.nb-lic-badge:hover { filter: brightness(.95); transform: scale(1.01); }

.nb-dot {
    width: 7px; height: 7px;
    border-radius: 50%;
    background: currentColor;
    flex-shrink: 0;
    animation: nb-pulse 2s infinite;
}

.nb-badge-active   { background: #f0fdf4; color: #22c55e; border-color: #22c55e; }
.nb-badge-warning  { background: #fffbeb; color: #d97706; border-color: #d97706; }
.nb-badge-critical { background: #fef2f2; color: #dc2626; border-color: #dc2626; }
.nb-badge-expired  {
    background: #dc2626; color: #fff; border-color: #991b1b;
    box-shadow: 0 0 10px rgba(220,38,38,.4);
    animation: nb-vibrate .45s infinite;
}

@keyframes nb-pulse {
    0%,100% { opacity:1; transform:scale(1); }
    50%      { opacity:.6; transform:scale(1.2); }
}

@keyframes nb-vibrate {
    0%,100% { transform:translateX(0); }
    20%     { transform:translateX(-2px); }
    40%     { transform:translateX(2px); }
    60%     { transform:translateX(-2px); }
    80%     { transform:translateX(2px); }
}

/* User card */
.nb-user-card {
    display: flex;
    align-items: center;
    gap: .5rem;
    background: rgba(108,117,125,.06);
    border: 1px solid rgba(108,117,125,.11);
    border-radius: 9px;
    padding: .6rem .7rem;
    margin-bottom: .55rem;
}

.nb-avatar {
    width: 30px; height: 30px;
    background: rgba(13,202,240,.13);
    border-radius: 50%;
    display: flex; align-items: center; justify-content: center;
    color: #0dcaf0;
    font-size: .85rem;
    flex-shrink: 0;
}

.nb-user-info { flex: 1; min-width: 0; }

.nb-user-name {
    font-size: .8rem; font-weight: 600; color: #343a40;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}

.nb-user-branch {
    font-size: .7rem; color: #6c757d;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}

/* Logout */
.nb-logout {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: .4rem;
    width: 100%;
    padding: .42rem .75rem;
    background: linear-gradient(135deg, #fde8ea 0%, #f9c8cd 100%);
    border: 1px solid #f9c8cd;
    border-radius: 8px;
    color: #842029;
    font-size: .8rem;
    font-weight: 500;
    text-decoration: none;
    transition: all .2s;
}

.nb-logout:hover {
    background: linear-gradient(135deg, #f9c8cd 0%, #f5adb5 100%);
    color: #721c24;
    text-decoration: none;
    transform: translateY(-1px);
}

/* ── Mobile topbar ───────────────────────────────────────── */
.nb-mobile-bar {
    display: none;
    position: fixed;
    top: 0; left: 0; right: 0;
    z-index: 1050;
    height: 52px;
    background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
    border-bottom: 1px solid rgba(0,0,0,.08);
    box-shadow: 0 2px 8px rgba(0,0,0,.07);
    padding: 0 1rem;
    align-items: center;
    gap: .75rem;
}

/* ── Mobile bottom tab bar ───────────────────────────────── */
.nb-tabbar {
    display: none;
    position: fixed;
    left: 0; right: 0; bottom: 0;
    z-index: 1050;
    height: calc(60px + env(safe-area-inset-bottom, 0px));
    padding-bottom: env(safe-area-inset-bottom, 0px);
    background: rgba(255,255,255,.97);
    -webkit-backdrop-filter: saturate(180%) blur(12px);
    backdrop-filter: saturate(180%) blur(12px);
    border-top: 1px solid rgba(0,0,0,.08);
    box-shadow: 0 -2px 12px rgba(0,0,0,.06);
}

.nb-tab {
    flex: 1 1 0;
    min-width: 0;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 3px;
    background: none;
    border: none;
    padding: 6px 2px 4px;
    margin: 0;
    color: #6c757d;
    font: inherit;
    font-size: .66rem;
    font-weight: 600;
    line-height: 1.1;
    text-decoration: none;
    cursor: pointer;
    position: relative;
    -webkit-tap-highlight-color: transparent;
    transition: color .15s;
}

.nb-tab span {
    max-width: 100%;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
}

.nb-tab i {
    font-size: 1.15rem;
    width: 52px;
    height: 28px;
    display: flex; align-items: center; justify-content: center;
    border-radius: 14px;
    transition: background .2s, transform .15s;
}

.nb-tab:hover, .nb-tab:focus { color: #0aa2c0; text-decoration: none; outline: none; }
.nb-tab:active i { transform: scale(.9); }

.nb-tab.nb-tab-active, .nb-tab.nb-tab-open { color: #0aa2c0; }
.nb-tab.nb-tab-active i, .nb-tab.nb-tab-open i { background: rgba(13,202,240,.16); }

/* ── Bottom sheet header (mobile only) ───────────────────── */
.nb-sheet-head { display: none; }

.nb-mini-badge {
    margin-left: auto;
    display: flex; align-items: center; gap: .3rem;
    padding: .28rem .6rem;
    border-radius: 20px;
    font-size: .72rem; font-weight: 600;
    border: 1.5px solid;
    cursor: pointer;
}

/* ── Overlay ─────────────────────────────────────────────── */
.nb-overlay {
    display: none;
    position: fixed; inset: 0;
    background: rgba(0,0,0,.38);
    z-index: 1039;
}

.nb-overlay.nb-show { display: block; }

/* ── License block overlay ───────────────────────────────── */
.nb-block-overlay {
    position: fixed; inset: 0;
    background: rgba(220,38,38,.94);
    z-index: 9999;
    display: flex; align-items: center; justify-content: center;
}

.nb-block-box {
    background: #fff;
    padding: 2.5rem;
    border-radius: 18px;
    box-shadow: 0 20px 60px rgba(0,0,0,.45);
    text-align: center;
    max-width: 480px;
    width: 90%;
}

.nb-block-icon {
    font-size: 4.5rem; color: #dc2626;
    margin-bottom: 1.25rem;
    animation: nb-shake .5s infinite;
}

@keyframes nb-shake {
    0%,100% { transform: rotate(0); }
    25%     { transform: rotate(-10deg); }
    75%     { transform: rotate(10deg); }
}

.nb-block-title {
    font-size: 1.75rem; font-weight: 800;
    color: #dc2626; margin-bottom: .75rem;
}

.nb-block-msg {
    font-size: 1rem; color: #4b5563; margin-bottom: 1.5rem;
}

.nb-block-details {
    background: #f9fafb; padding: 1.25rem;
    border-radius: 10px; margin-bottom: 1.5rem;
    text-align: left;
}

.nb-block-details p { margin: .4rem 0; font-size: .9rem; color: #374151; }
.nb-block-details strong { color: #dc2626; }

.nb-wa-btn {
    display: inline-flex; align-items: center; gap: .5rem;
    background: #25D366; color: #fff;
    padding: .85rem 2rem;
    border-radius: 10px; border: none;
    font-size: 1rem; font-weight: 700;
    text-decoration: none;
    transition: background .15s;
}

.nb-wa-btn:hover { background: #1ebe5d; color: #fff; text-decoration: none; }

/* ── License modal ───────────────────────────────────────── */
.nb-modal-wrap {
    display: none;
    position: fixed; inset: 0;
    background: rgba(0,0,0,.65);
    z-index: 99999;
    align-items: center; justify-content: center;
    backdrop-filter: blur(3px);
}

.nb-modal-wrap.nb-show { display: flex; }

.nb-modal {
    background: #fff;
    border-radius: 12px;
    width: 350px;
    max-width: 93vw;
    overflow: hidden;
    box-shadow: 0 20px 60px rgba(0,0,0,.3);
}

.nb-modal-head {
    display: flex; align-items: center;
    justify-content: space-between;
    padding: 1rem 1.1rem;
}

.nb-modal-head-left {
    display: flex; align-items: center; gap: .5rem;
}

.nb-modal-head-ico {
    width: 32px; height: 32px;
    background: rgba(255,255,255,.22);
    border-radius: 8px;
    display: flex; align-items: center; justify-content: center;
    font-size: .95rem; color: #fff; flex-shrink: 0;
}

.nb-modal-head-sub {
    font-size: .68rem; font-weight: 500;
    opacity: .8; text-transform: uppercase;
    letter-spacing: .07em; color: #fff;
}

.nb-modal-head-title {
    font-size: 1rem; font-weight: 800;
    color: #fff; letter-spacing: .01em;
}

.nb-modal-close {
    background: rgba(255,255,255,.18);
    border: none; color: #fff;
    width: 26px; height: 26px;
    border-radius: 50%;
    cursor: pointer; font-size: 1rem;
    display: flex; align-items: center; justify-content: center;
    transition: background .15s;
}

.nb-modal-close:hover { background: rgba(255,255,255,.3); }

.nb-modal-body { background: #fff; }

.nb-modal-row {
    display: flex; align-items: center;
    padding: .65rem 1.1rem;
    border-bottom: 1px solid #f1f3f5;
    gap: .75rem;
}

.nb-modal-row-ico {
    width: 28px; height: 28px;
    border-radius: 7px;
    background: #f1f3f5;
    display: flex; align-items: center; justify-content: center;
    font-size: .75rem; color: #6c757d; flex-shrink: 0;
}

.nb-modal-row-body { flex: 1; min-width: 0; }

.nb-modal-row-lbl {
    font-size: .67rem; font-weight: 700;
    text-transform: uppercase; letter-spacing: .06em;
    color: #adb5bd; margin-bottom: .15rem;
}

.nb-modal-row-val {
    font-size: .9rem; font-weight: 700; color: #212529;
    white-space: nowrap; overflow: hidden; text-overflow: ellipsis;
}

.nb-modal-status {
    display: inline-flex; align-items: center; gap: .3rem;
    color: #fff; font-size: .7rem; font-weight: 800;
    letter-spacing: .07em; text-transform: uppercase;
    padding: .2rem .6rem; border-radius: 5px;
}

.nb-sdot {
    width: 5px; height: 5px;
    border-radius: 50%; background: rgba(255,255,255,.7);
}

.nb-modal-foot {
    background: #f8f9fa;
    border-top: 1px solid #e9ecef;
    padding: .7rem 1.1rem;
    display: flex; align-items: center;
    justify-content: space-between; gap: .5rem;
}

.nb-wa-btn-sm {
    display: inline-flex; align-items: center; gap: .4rem;
    background: #25D366; color: #fff;
    font-size: .8rem; font-weight: 700;
    padding: .38rem .85rem;
    border-radius: 7px; border: none;
    text-decoration: none; cursor: pointer;
    transition: background .15s;
}

.nb-wa-btn-sm:hover { background: #1ebe5d; color: #fff; text-decoration: none; }

.nb-modal-close-btn {
    background: #e9ecef; color: #495057;
    font-size: .8rem; font-weight: 600;
    padding: .38rem .85rem;
    border-radius: 7px; border: none;
    cursor: pointer; transition: background .15s;
}

.nb-modal-close-btn:hover { background: #dee2e6; }

/* ── Responsive ──────────────────────────────────────────── */
@media (max-width: 991.98px) {
    /* leave room for the fixed bottom tab bar on every page */
    html body { padding-bottom: calc(60px + env(safe-area-inset-bottom, 0px)); }

    .nb-mobile-bar { display: flex; justify-content: space-between; }
    .nb-tabbar     { display: flex; }

    /* sidebar becomes a bottom sheet that slides up above the tab bar */
    .nb-sidebar {
        top: auto;
        left: 0; right: 0;
        bottom: calc(60px + env(safe-area-inset-bottom, 0px));
        width: 100%; min-width: 0;
        height: auto;
        max-height: calc(100vh - 60px - 52px - env(safe-area-inset-bottom, 0px));
        max-height: calc(100dvh - 60px - 52px - env(safe-area-inset-bottom, 0px));
        background: #fff;
        border-right: none;
        border-radius: 20px 20px 0 0;
        box-shadow: 0 -8px 30px rgba(0,0,0,.18);
        transform: translateY(110%);
        transition: transform .3s cubic-bezier(.2,.8,.2,1);
        z-index: 1041;
        overflow: hidden;
    }
    .nb-sidebar.nb-open { transform: translateY(0); }
    .nb-sidebar.nb-dragging { transition: none; }

    .nb-sidebar-head, .nb-desk-only { display: none !important; }

    .nb-sheet-head {
        display: block;
        flex-shrink: 0;
        padding: 8px 16px 6px;
        border-bottom: 1px solid #f1f3f5;
        touch-action: none;
    }
    .nb-sheet-handle {
        width: 40px; height: 5px;
        border-radius: 3px;
        background: #ced4da;
        margin: 0 auto 8px;
    }
    .nb-sheet-title-row { display: flex; align-items: center; justify-content: space-between; }
    .nb-sheet-title { font-size: 1.05rem; font-weight: 700; color: #212529; }
    .nb-sheet-close {
        width: 32px; height: 32px;
        border-radius: 50%;
        border: none;
        background: #f1f3f5;
        color: #495057;
        font-size: 1.3rem; line-height: 1;
        display: flex; align-items: center; justify-content: center;
        cursor: pointer;
    }

    .nb-nav {
        padding: 6px 8px;
        -webkit-overflow-scrolling: touch;
        overscroll-behavior: contain;
    }

    /* bigger, native-feeling touch targets */
    .nb-link, .nb-group-toggle {
        min-height: 48px;
        padding: .7rem .9rem;
        font-size: .95rem;
        border-radius: 12px;
        gap: .85rem;
    }
    .nb-link i, .nb-gi { width: 20px; font-size: 1rem; }
    .nb-link.nb-active::before { display: none; }
    .nb-submenu { margin: 2px 0 6px 1.4rem; border-radius: 0 10px 10px 0; }
    .nb-submenu .nb-link { min-height: 44px; font-size: .9rem; padding: .6rem .8rem; }

    .nb-footer {
        display: grid;
        grid-template-columns: 1fr auto;
        gap: .5rem;
        padding: .75rem 1rem;
        background: #f8f9fa;
    }
    .nb-footer .nb-lic-badge { grid-column: 1 / -1; margin-bottom: 0; }
    .nb-footer .nb-user-card { margin-bottom: 0; }
    .nb-footer .nb-logout    { width: auto; padding: .5rem 1rem; }

    .nb-overlay { z-index: 1040; }
}

@media (min-width: 992px) {
    .nb-mobile-bar, .nb-tabbar { display: none !important; }
    .nb-sidebar { transform: none !important; }
}

@media print {
    .nb-mobile-bar, .nb-tabbar, .nb-sidebar, .nb-overlay { display: none !important; }
    html body { padding-bottom: 0 !important; }
}
</style>

<!-- ========== NAVBAR JS ========== -->
<script>
(function () {
    // ── Mobile sidebar ────────────────────────────────────
    var sidebar  = document.getElementById('nbSidebar');
    var overlay  = document.getElementById('nbOverlay');
    var toggle   = document.getElementById('nbToggle');

    var sheetX   = document.getElementById('nbSheetClose');
    var sheetHd  = sidebar ? sidebar.querySelector('.nb-sheet-head') : null;

    function openSidebar()  {
        sidebar.style.transform = '';
        sidebar.classList.add('nb-open');  overlay.classList.add('nb-show');
        if (toggle) toggle.classList.add('nb-tab-open');
        document.body.style.overflow = 'hidden';
    }
    function closeSidebar() {
        sidebar.style.transform = '';
        sidebar.classList.remove('nb-open'); overlay.classList.remove('nb-show');
        if (toggle) toggle.classList.remove('nb-tab-open');
        document.body.style.overflow = '';
    }

    if (toggle)  toggle.addEventListener('click', function () { sidebar.classList.contains('nb-open') ? closeSidebar() : openSidebar(); });
    if (overlay) overlay.addEventListener('click', closeSidebar);
    if (sheetX)  sheetX.addEventListener('click', closeSidebar);
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && sidebar.classList.contains('nb-open')) closeSidebar();
    });

    // swipe the sheet header down to dismiss (mobile)
    if (sheetHd) {
        var startY = null, dy = 0;
        sheetHd.addEventListener('touchstart', function (e) {
            startY = e.touches[0].clientY; dy = 0;
            sidebar.classList.add('nb-dragging');
        }, { passive: true });
        sheetHd.addEventListener('touchmove', function (e) {
            if (startY === null) return;
            dy = Math.max(0, e.touches[0].clientY - startY);
            sidebar.style.transform = 'translateY(' + dy + 'px)';
        }, { passive: true });
        sheetHd.addEventListener('touchend', function () {
            sidebar.classList.remove('nb-dragging');
            if (dy > 80) closeSidebar(); else sidebar.style.transform = '';
            startY = null; dy = 0;
        });
    }

    // close the sheet if the screen grows to desktop size
    window.addEventListener('resize', function () {
        if (window.innerWidth >= 992 && sidebar.classList.contains('nb-open')) closeSidebar();
    });

    // ── Collapsible submenus ──────────────────────────────
    document.querySelectorAll('.nb-group-toggle').forEach(function (t) {
        var menu = document.getElementById(t.getAttribute('data-target'));
        if (menu && menu.classList.contains('nb-open')) t.classList.add('nb-open');

        t.addEventListener('click', function () {
            if (!menu) return;
            var isOpen = menu.classList.contains('nb-open');

            document.querySelectorAll('.nb-submenu').forEach(function (m) { m.classList.remove('nb-open'); });
            document.querySelectorAll('.nb-group-toggle').forEach(function (x) { x.classList.remove('nb-open'); });

            if (!isOpen) { menu.classList.add('nb-open'); t.classList.add('nb-open'); }
        });
    });

    // ── License modal ─────────────────────────────────────
    var modal       = document.getElementById('nbModal');
    var licBadge    = document.getElementById('nbLicBadge');
    var topBadge    = document.getElementById('nbTopBadge');
    var closeX      = document.getElementById('nbModalClose');
    var closeFoot   = document.getElementById('nbModalCloseFooter');

    function openModal()  { modal.classList.add('nb-show');    document.body.style.overflow = 'hidden'; }
    function closeModal() { modal.classList.remove('nb-show'); document.body.style.overflow = ''; }

    if (licBadge)  licBadge.addEventListener('click', openModal);
    if (topBadge)  topBadge.addEventListener('click', openModal);
    if (closeX)    closeX.addEventListener('click', closeModal);
    if (closeFoot) closeFoot.addEventListener('click', closeModal);

    if (modal) {
        modal.addEventListener('click', function (e) { if (e.target === modal) closeModal(); });
    }

    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeModal(); });
})();
</script>