<?php
require_once __DIR__ . '/config.php';
login_required();

$isAdmin = is_main_admin();
$role = $_SESSION['role'] ?? 'staff';
$branchId = current_branch_id();
$today = date('Y-m-d');
$sixMonthsAgo = date('Y-m-d', strtotime('-6 months'));
$from = trim((string)($_GET['from'] ?? $sixMonthsAgo));
$to = trim((string)($_GET['to'] ?? $today));
$search = trim((string)($_GET['q'] ?? ''));

// Never allow the date range to extend beyond the previous six months.
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || $from < $sixMonthsAgo || $from > $today) $from = $sixMonthsAgo;
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to > $today || $to < $sixMonthsAgo) $to = $today;
if ($from > $to) { $tmp = $from; $from = $to; $to = $tmp; }

$sql = 'SELECT p.id,p.customer_id,p.receipt_no,p.paid_at,p.bill_date,p.amount,p.method,c.customer_code,c.customer_name,c.phone,sc.scheme_name,b.branch_name,b.branch_code
        FROM payments p
        JOIN customers c ON c.id=p.customer_id
        JOIN schemes sc ON sc.id=p.scheme_id
        LEFT JOIN branches b ON b.id=p.branch_id
        WHERE COALESCE(p.bill_date, DATE(p.paid_at)) BETWEEN ? AND ?';
$params = [$from, $to];
if (!$isAdmin) { $sql .= ' AND p.branch_id=?'; $params[] = $branchId; }
if ($search !== '') {
    $sql .= ' AND (p.receipt_no LIKE ? OR c.customer_name LIKE ? OR c.phone LIKE ? OR c.customer_code LIKE ? OR CONCAT(CHAR(65,86,71),LPAD(c.id+78600000,8,CHAR(48))) LIKE ?)';
    $term = '%' . $search . '%';
    array_push($params, $term, $term, $term, $term, $term);
}
$sql .= ' ORDER BY COALESCE(p.bill_date, DATE(p.paid_at)) DESC,p.paid_at DESC,p.id DESC LIMIT 1000';
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bills = $stmt->fetchAll();
$totalAmount = array_sum(array_map(static fn($row) => (float)$row['amount'], $bills));
$title = 'Old Bills · Reprint';
require 'header.php';
?>
<div class="welcome-row">
  <div><h1>Old Bills / Reprint</h1><p>Search and reprint receipts from the last six months.</p></div>
  <div class="hero-banner"><img src="assets/agilavetri-logo.png" alt=""><div><b>AVG STOCK PLUS</b><small>OLD BILL SEARCH &amp; RECEIPT REPRINT</small></div></div>
</div>
<section class="panel">
  <div class="panel-heading"><h2><span>◷</span> Find Previous Bill</h2><span class="hint">Last 6 months only</span></div>
  <form method="get" class="filters old-bill-filters">
    <label>From date<input type="date" name="from" value="<?=e($from)?>" min="<?=e($sixMonthsAgo)?>" max="<?=e($today)?>"></label>
    <label>To date<input type="date" name="to" value="<?=e($to)?>" min="<?=e($sixMonthsAgo)?>" max="<?=e($today)?>"></label>
    <label>Receipt / Customer / Phone<input type="search" name="q" value="<?=e($search)?>" placeholder="e.g. AVG/TPT/001 or customer name"></label>
    <button type="submit">Search Bills</button>
    <a class="button" href="old_bills.php">Reset</a>
  </form>
  <p class="hint">Access: <?= $isAdmin ? 'All branches' : e(($_SESSION['branch_name'] ?? 'Your branch') . ' only') ?>. Reprinting does not create a new bill or add another collection.</p>
</section>
<section class="panel">
  <div class="panel-heading"><h2><span>▤</span> Previous Receipts</h2><strong><?=count($bills)?> bill(s) · <?=money($totalAmount)?></strong></div>
  <?php if (!$bills): ?>
    <div class="empty-state"><div class="empty-icon">▤</div><strong>No bills found</strong><p>Try a different receipt number, customer, phone number, or date range.</p></div>
  <?php else: ?>
  <div class="scroll"><table>
    <thead><tr><th>Receipt Number</th><th>Date &amp; Time</th><th>Customer ID</th><th>Customer</th><th>Phone</th><th>Branch</th><th>Scheme</th><th>Amount</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($bills as $bill):
      $shortCode = preg_replace('/^AVG/i', '', (string)$bill['branch_code']);
      $displayNo = (string)$bill['receipt_no'];
      if (preg_match('/^AGV\/[^\/]+\/(\d+)$/', (string)$bill['receipt_no'], $m)) $displayNo = 'AGV/' . $shortCode . '/' . $m[1];
    ?>
      <tr>
        <td><strong><?=e($displayNo)?></strong></td>
        <td><?=e(($bill['bill_date'] ? date('d M Y', strtotime($bill['bill_date'])) : date('d M Y, h:i:s A', strtotime($bill['paid_at']))))?></td>
        <td><?=e(customer_display_code($bill['customer_id'] ?? 0))?></td>
        <td><?=e($bill['customer_name'])?></td>
        <td><?=e($bill['phone'] ?? '-')?></td>
        <td><?=e($bill['branch_name'] ?? 'Head Office')?> (<?=e($shortCode ?: ($bill['branch_code'] ?? 'HO'))?>)</td>
        <td><?=e($bill['scheme_name'])?></td>
        <td><strong><?=money($bill['amount'])?></strong></td>
        <td class="old-bill-actions">
          <a class="button" href="receipt.php?id=<?=(int)$bill['id']?>">View / Reprint</a>
          <?php if ($isAdmin): ?>
            <a class="button" href="edit_payment.php?id=<?=(int)$bill['id']?>">Edit</a>
            <form method="post" action="delete_payment.php" class="inline-form" onsubmit="return confirm('Delete receipt <?=e($displayNo)?> permanently? This cannot be undone.');">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="id" value="<?=(int)$bill['id']?>">
              <input type="hidden" name="return_to" value="old_bills.php">
              <button type="submit" style="background:#d92343">Delete</button>
            </form>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php require 'footer.php'; ?>
