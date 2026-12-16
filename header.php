<?php require_once __DIR__.'/config.php'; ?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title><?=e($title ?? 'AVG STOCK PLUS Billing')?></title><link rel="stylesheet" href="assets/style.css?v=20261021sidebarScroll9"><link rel="stylesheet" href="assets/mobile-menu-fix.css?v=20261021sidebarScroll9"></head><body>
<?php if (!empty($_SESSION['uid'])):
  // Resolve the current account from the database so position changes apply
  // even if the current login session was created before the change.
  $navIsMainAdmin = is_main_admin();
  $pendingApprovalCount = 0;
  // Keep the notification badge connected to actual pending ABM/SO requests.
  if ($navIsMainAdmin && isset($pdo)) {
    try {
      $pendingApprovalCount = (int)$pdo->query("SELECT COUNT(*) FROM team_change_requests WHERE status='pending'")->fetchColumn();
    } catch (Throwable $ignored) {
      // The requests table is created by team.php / approval_requests.php.
      $pendingApprovalCount = 0;
    }
  }
  $navIsBranchManager = false;
  $navIsDirector = false;
  $navIsBranchHead = false;
  $navIsWarehouse = false;
  $navIsCashier = (($_SESSION['role'] ?? '') === 'cashier');
  $navCanCashApproval = $navIsMainAdmin;
  $navUser = [];
  if (!$navIsMainAdmin && isset($pdo)) {
    try {
      $navUserStmt = $pdo->prepare('SELECT role, position FROM users WHERE id=? LIMIT 1');
      $navUserStmt->execute([(int)$_SESSION['uid']]);
      $navUser = $navUserStmt->fetch(PDO::FETCH_ASSOC) ?: [];

      // Cash Approval is shown only when Main Admin explicitly checks its permission.
      // Unchecking it in Staff Management deletes the permission row, so the menu disappears.
      try {
        $cashPermissionStmt = $pdo->prepare(
          "SELECT 1 FROM user_page_permissions WHERE user_id=? AND page_key='cash_approval' LIMIT 1"
        );
        $cashPermissionStmt->execute([(int)$_SESSION['uid']]);
        $navCanCashApproval = (bool)$cashPermissionStmt->fetchColumn();
      } catch (Throwable $permissionError) {
        $navCanCashApproval = false; // fail closed for non-admin accounts
      }

      // Read role from the database too, so changed roles take effect without a fresh login.
      $navPosition = strtoupper(trim((string)($navUser['position'] ?? '')));
      $navRole = strtolower(trim((string)($navUser['role'] ?? ($_SESSION['role'] ?? ''))));
      $navIsCashier = ($navRole === 'cashier');
      // A Branch Head may use the legacy cashier role, but must receive the full Branch Head dashboard/navigation.
      // Only true Cashier accounts use the Cash Verification-only navigation.
      $navIsCashier = ($navRole === 'cashier' && !$navIsBranchHead);
      // Warehouse Stock accounts must see ONLY the warehouse navigation.
      // Recognize both the dedicated role and legacy/position variants so an
      // existing warehouse account cannot accidentally inherit billing links.
      $navIsWarehouse = function_exists('is_warehouse_stock_user')
        ? is_warehouse_stock_user()
        : ($navRole === 'warehouse_stock' || in_array($navPosition, ['WAREHOUSE STOCK', 'WAREHOUSE_STOCK', 'WAREHOUSE-STOCK'], true));
      $navIsDirector = ($navRole === 'director');
      $navIsBranchManager = ($navRole === 'branch_admin') || $navPosition === 'BM';
      $navIsDirector = ($navRole === 'director');
      $navIsBranchHead = in_array($navRole, ['branch_head', 'branch-head', 'branch head'], true)
        || in_array($navPosition, ['BRANCH HEAD', 'BRANCH_HEAD', 'BRANCH-HEAD', 'BH'], true);
      // If the account is a Branch Head, never let the legacy cashier role hide the dashboard.
      $navIsCashier = ($navRole === 'cashier' && !$navIsBranchHead);
    } catch (Throwable $e) {
      $navCanCashApproval = false;
      $navRole = strtolower(trim((string)($_SESSION['role'] ?? '')));
      $navPosition = strtoupper(trim((string)($_SESSION['position'] ?? '')));
      $navIsBranchManager = ($navRole === 'branch_admin') || $navPosition === 'BM';
      $navIsDirector = ($navRole === 'director');
      $navIsBranchHead = in_array($navRole, ['branch_head', 'branch-head', 'branch head'], true)
        || in_array($navPosition, ['BRANCH HEAD', 'BRANCH_HEAD', 'BRANCH-HEAD', 'BH'], true);
      $navIsCashier = ($navRole === 'cashier' && !$navIsBranchHead);
    }
  }
?>
<style>
.notification-enable{border:0;background:rgba(255,255,255,.14);color:#fff;border-radius:10px;width:38px;height:38px;cursor:pointer;font-size:18px;margin-right:8px;box-shadow:0 4px 12px rgba(0,0,0,.12)}
.notification-enable:hover{background:rgba(255,255,255,.24)}
.notification-enable.notification-enabled{background:#07864b}
@media(max-width:760px){.notification-enable{width:34px;height:34px;margin-right:4px;font-size:16px}}
</style>
<div class="app-shell">
<header class="topbar">
  <button class="mobile-menu-toggle" type="button" aria-label="Open navigation menu" aria-expanded="false" aria-controls="app-sidebar" onclick="toggleMobileMenu(true)">☰</button>
  <a class="top-brand" href="index.php"><img src="assets/agilavetri-logo.png" alt="AVG STOCK PLUS logo"><span><b>AVG STOCK PLUS</b><small>Branch Billing &amp; Collection System</small></span></a>
  <div class="topbar-spacer"></div>
  
<div class="top-date">
  <span class="date-icon">▦</span>
  <span>
    <b id="live-date">Loading date...</b>
    <small id="live-day"></small>
  </span>
</div>

  <div class="top-clock" aria-label="Live current time"><span class="clock-icon">◷</span><span id="live-clock">--:--:--</span><small>Local Time</small></div>
  <script>
  (function () {
    const dateEl = document.getElementById('live-date');
    const dayEl = document.getElementById('live-day');
    const clockEl = document.getElementById('live-clock');
    const timeZone = 'Asia/Kolkata';

    function updateDateTime() {
      const now = new Date();

      if (dateEl) {
        dateEl.textContent = new Intl.DateTimeFormat('en-IN', {
          day: '2-digit',
          month: 'short',
          year: 'numeric',
          timeZone: timeZone
        }).format(now);
      }

      if (dayEl) {
        dayEl.textContent = new Intl.DateTimeFormat('en-IN', {
          weekday: 'long',
          timeZone: timeZone
        }).format(now);
      }

      if (clockEl) {
        clockEl.textContent = new Intl.DateTimeFormat('en-IN', {
          hour: '2-digit',
          minute: '2-digit',
          second: '2-digit',
          hour12: true,
          timeZone: timeZone
        }).format(now);
      }
    }

    updateDateTime();
    setInterval(updateDateTime, 1000);
  })();
  </script>
  <?php if ($navIsMainAdmin): ?>
    <a class="top-notice" href="approval_requests.php" title="Open pending ABM / SO approval requests" aria-label="Pending approval requests: <?=$pendingApprovalCount?>">
      <span aria-hidden="true">♧</span>
      <?php if ($pendingApprovalCount > 0): ?><sup><?=number_format($pendingApprovalCount)?></sup><?php endif; ?>
    </a>
  <?php else: ?>
    <div class="top-notice" title="Notifications" aria-label="Notifications"><span aria-hidden="true">♧</span></div>
  <?php endif; ?>
  <button type="button" id="notification-enable" class="notification-enable" title="Enable phone notifications" aria-label="Enable phone notifications" onclick="window.agilavetriEnableNotifications && window.agilavetriEnableNotifications()">🔔</button>
  <div class="user-chip"><span class="user-avatar">♟</span><span><b><?=e($_SESSION['full_name']??'User')?></b><small><?=is_main_admin()?'Main Admin':($navIsWarehouse?'Warehouse Stock':($navIsDirector?'Director · Assigned Branches':e(($_SESSION['branch_name']??'Branch').' ('.($_SESSION['branch_code']??'').')')))?></small></span></div>
</header>
<div class="mobile-menu-overlay" onclick="toggleMobileMenu(false)" aria-hidden="true"></div>
<script>window.AGILAVETRI_FCM_VAPID_KEY = <?=json_encode(defined('AGILAVETRI_FIREBASE_VAPID_KEY') ? AGILAVETRI_FIREBASE_VAPID_KEY : '', JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;</script>
<script src="fcm-client.js"></script>
<script>
(function () {
  function setMobileMenu(open) {
    if (window.matchMedia('(min-width: 761px)').matches) {
      document.body.classList.remove('mobile-menu-open');
      return;
    }
    document.body.classList.toggle('mobile-menu-open', Boolean(open));
    var btn = document.querySelector('.mobile-menu-toggle');
    if (btn) {
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.setAttribute('aria-label', open ? 'Navigation menu open' : 'Open navigation menu');
    }
    var overlay = document.querySelector('.mobile-menu-overlay');
    if (overlay) overlay.setAttribute('aria-hidden', open ? 'false' : 'true');
  }
  // Keep the inline button actions globally available.
  window.toggleMobileMenu = setMobileMenu;
  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') setMobileMenu(false);
  });
  // Close the drawer after a real navigation link is activated; do not cancel navigation.
  document.addEventListener('click', function (event) {
    var link = event.target && event.target.closest ? event.target.closest('.side-nav a[href]') : null;
    if (link) setMobileMenu(false);
  }, false);
  window.addEventListener('resize', function () {
    if (window.matchMedia('(min-width: 761px)').matches) setMobileMenu(false);
  });
})();
</script>
<div class="app-body">
<aside class="sidebar" id="app-sidebar" aria-label="Main navigation">
  <button class="mobile-menu-close" type="button" aria-label="Close navigation menu" onclick="toggleMobileMenu(false)">×</button>
  <nav class="side-nav">
    <?php if ($navIsWarehouse): ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='product_stock.php'?'active':''?>" href="product_stock.php"><i>▣</i>Warehouse Stock</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='product_transfers.php'?'active':''?>" href="product_transfers.php"><i>⇄</i>Branch Stock Transfer</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='product_request_admin.php'?'active':''?>" href="product_request_admin.php"><i>✓</i>Product Requests</a>
    <?php elseif ($navIsCashier): ?>
      <?php if ($navCanCashApproval): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='cash_approvals.php'?'active':''?>" href="cash_approvals.php"><i>✓</i>Cash Verification</a><?php endif; ?>
    <?php else: ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='index.php'?'active':''?>" href="index.php"><i>⌂</i>Dashboard</a>
      <?php if (!$navIsBranchHead): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='payment.php'?'active':''?>" href="payment.php"><i>▧</i>New Payment / Bill</a><?php endif; ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='old_bills.php'?'active':''?>" href="old_bills.php"><i>◷</i>Old Bills / Reprint</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='customers.php'?'active':''?>" href="customers.php"><i>♟</i>Customers</a>
      <?php if ($navCanCashApproval): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='cash_approvals.php'?'active':''?>" href="cash_approvals.php"><i>✓</i>Cash Approval</a><?php endif; ?>
      <?php if (is_main_admin()): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='branches.php'?'active':''?>" href="branches.php"><i>▦</i>Branches</a><?php endif; ?>
      <?php if (is_main_admin() || $navIsDirector): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='branch_head_setup.php'?'active':''?>" href="branch_head_setup.php"><i>▣</i>Branch Head Setup</a><?php endif; ?>
      <?php if (is_main_admin()): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='director_setup.php'?'active':''?>" href="director_setup.php"><i>◆</i>Director Setup</a><?php endif; ?>
      <?php if ($navIsMainAdmin || $navIsBranchManager || $navIsDirector): ?>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='staff.php'?'active':''?>" href="staff.php"><i>♟</i><?=$navIsMainAdmin?'Staff Management':($navIsDirector?'Branch Head Management':'Add Staff')?></a>
        <?php if (!$navIsDirector): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='team.php'?'active':''?>" href="team.php"><i>♙</i>ABM / SO Directory</a><?php endif; ?>
      <?php endif; ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='wallet.php'?'active':''?>" href="wallet.php"><i>₹</i>Wallet</a>
      <?php if (is_main_admin() || $navIsBranchManager || strtoupper(trim((string)($navUser['position'] ?? ($_SESSION['position'] ?? '')))) === 'SO'): ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='so_commission_wallet.php'?'active':''?>" href="so_commission_wallet.php"><i>₹</i>SO Commission Wallet</a>
      <?php endif; ?>
      <?php if (!$navIsCashier && (is_main_admin() || $navIsBranchManager || $navIsDirector || $navIsBranchHead || !empty($_SESSION['branch_id']))): ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='product_sale.php'?'active':''?>" href="product_sale.php" target="_blank"><i>🛒</i>Product Sales</a>
      <?php endif; ?>
      <?php if (!$navIsCashier && !is_main_admin() && !empty($_SESSION['branch_id'])): ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='branch_product_request.php'?'active':''?>" href="branch_product_request.php"><i>📦</i>Product Request</a>
      <?php endif; ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='land_saving.php'?'active':''?>" href="land_saving.php"><i>◆</i>Land Saving Scheme</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='gold_coin_saving.php'?'active':''?>" href="gold_coin_saving.php"><i>◆</i>Gold Coin Saving</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='gold_monthly_tracking.php'?'active':''?>" href="gold_monthly_tracking.php"><i>◇</i>Gold Monthly Card</a>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='reports.php'?'active':''?>" href="reports.php"><i>▥</i>Reports</a>
      <?php if ($navIsMainAdmin || $navIsBranchHead || $navIsDirector || $navIsBranchManager): ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='branch_payout.php'?'active':''?>" href="branch_payout.php"><i>％</i>Branch Incentive / Payout</a>
      <?php endif; ?>
      <?php if (is_main_admin()): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='daily_report.php'?'active':''?>" href="daily_report.php"><i>🏆</i>Daily Branch Rank</a><?php endif; ?>
      <?php if (is_main_admin()): ?>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='approval_requests.php'?'active':''?>" href="approval_requests.php"><i>✓</i>Approval Requests</a>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='schemes.php'?'active':''?>" href="schemes.php"><i>◇</i>Scheme Management</a>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='product_management.php'?'active':''?>" href="product_management.php"><i>▣</i>Product Management</a>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='product_statement.php'?'active':''?>" href="product_statement.php"><i>▤</i>Product Statement</a>
        <a class="<?=basename($_SERVER['PHP_SELF'])==='product_request_admin.php'?'active':''?>" href="product_request_admin.php"><i>📦</i>Product Requests</a>
      <?php endif; ?>
      <?php if ($navIsMainAdmin): ?><a class="<?=basename($_SERVER['PHP_SELF'])==='audit_trail.php'?'active':''?>" href="audit_trail.php"><i>▤</i>Audit Trail</a><?php endif; ?>
      <a class="<?=basename($_SERVER['PHP_SELF'])==='settings.php'?'active':''?>" href="settings.php"><i>⚙</i>Settings</a>
    <?php endif; ?>
    <?php if ($navIsMainAdmin): ?>
    <a class="<?=basename($_SERVER['PHP_SELF'])==='change_password.php'?'active':''?>" href="change_password.php"><i>🔑</i>Change Password</a>
    <?php endif; ?>
    <a href="logout.php" class="logout-link"><i>⏻</i>Logout</a>
  </nav>
  <div class="sidebar-logo"><img src="assets/agilavetri-logo.png" alt=""><b>AVG STOCK PLUS</b><small>Branch Billing &amp; Collection</small></div>
</aside>
<div class="app-main">
<main>
<?php else: ?>
<header class="auth-header"><a class="side-brand" href="login.php"><img src="assets/agilavetri-logo.png" alt="AVG STOCK PLUS logo"><span><b>AVG STOCK PLUS</b><small>Branch Billing &amp; Collection System</small></span></a></header><main class="auth-main">
<?php endif; ?>
