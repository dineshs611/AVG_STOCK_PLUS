<?php
require_once __DIR__ . '/config.php';
login_required();

$from = $_GET['from'] ?? date('Y-m-01');
$to = $_GET['to'] ?? date('Y-m-d');
$isAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$isDirector = is_director();
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);
$branchScope = ($isBranchHead || $isDirector) ? ($assignedIds ? ' IN ('.implode(',', array_map('intval',$assignedIds)).')' : ' IN (0)') : '';
$branchId = (int)($_SESSION['branch_id'] ?? 0);
$selectedBranchId = max(0, (int)($_GET['branch_id'] ?? 0));
$selectedSchemeId = max(0, (int)($_GET['scheme_id'] ?? 0));
// Branch Heads see all branches assigned to them by default; selecting a branch narrows the report.
$branchSelectionRequired = false;

// Dropdown options follow the same access scope as the report.
$branchSql = 'SELECT id, branch_name, branch_code FROM branches WHERE 1=1';
$branchParams = [];
if ($isBranchHead || $isDirector) { $branchSql .= ' AND id'.$branchScope; } elseif (!$isAdmin) { $branchSql .= ' AND id=?'; $branchParams[] = $branchId; }
$branchSql .= ' ORDER BY branch_name';
$branchStmt = $pdo->prepare($branchSql);
$branchStmt->execute($branchParams);
$reportBranches = $branchStmt->fetchAll(PDO::FETCH_ASSOC);
$schemeStmt = $pdo->query('SELECT id, scheme_name FROM schemes ORDER BY scheme_name');
$reportSchemes = $schemeStmt->fetchAll(PDO::FETCH_ASSOC);

// Normal bill collection summary.
$summarySql = "SELECT b.id AS branch_id,b.branch_name,b.branch_code,sc.scheme_name,
               COUNT(p.id) cnt,COALESCE(SUM(p.amount),0) total
               FROM branches b
               CROSS JOIN schemes sc
               LEFT JOIN payments p
                 ON p.branch_id=b.id AND p.scheme_id=sc.id
                AND COALESCE(p.bill_date, DATE(p.paid_at)) BETWEEN ? AND ?
               WHERE 1=1";
$summaryParams = [$from, $to];
if ($isBranchHead || $isDirector) { $summarySql .= ' AND b.id'.$branchScope; } elseif (!$isAdmin) { $summarySql .= " AND b.id=?"; $summaryParams[] = $branchId; }
if ($selectedBranchId > 0) { $summarySql .= ' AND b.id=?'; $summaryParams[] = $selectedBranchId; }
if ($selectedSchemeId > 0) { $summarySql .= ' AND sc.id=?'; $summaryParams[] = $selectedSchemeId; }
$summarySql .= " GROUP BY b.id,sc.id,b.branch_name,b.branch_code,sc.scheme_name ORDER BY b.branch_name,sc.scheme_name";
$stmt = $pdo->prepare($summarySql);
$stmt->execute($summaryParams);
$summary = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Land Scheme is already a normal payment row. Manual incentive is stored separately and does not create a second collection row.
usort($summary, static fn($a,$b) => strcmp((string)$a['branch_name'],(string)$b['branch_name']) ?: strcmp((string)$a['scheme_name'],(string)$b['scheme_name']));

// Bill records.
$paymentsSql = "SELECT p.*, c.customer_name, c.phone AS customer_phone, sc.scheme_name,
                       b.branch_name, b.branch_code,
                       cp.full_name AS current_collection_person,
                       abm.full_name AS current_abm_name,
                       ct.bank_name AS collector_bank_name, ct.account_holder AS collector_account_holder,
                       ct.account_number AS collector_account_number, ct.ifsc_code AS collector_ifsc_code,
                       ct.bank_branch AS collector_bank_branch,
                       'bill' AS record_type
                FROM payments p
                JOIN customers c ON c.id=p.customer_id
                JOIN schemes sc ON sc.id=p.scheme_id
                JOIN branches b ON b.id=p.branch_id
                LEFT JOIN users cp ON cp.id=p.collection_person_id
                LEFT JOIN users abm ON abm.id=p.reporting_abm_user_id
                LEFT JOIN collection_team ct ON ct.branch_id=p.branch_id
                  AND BINARY LOWER(TRIM(ct.full_name)) = BINARY LOWER(TRIM(COALESCE(NULLIF(p.collection_person_name,''), cp.full_name, '')))
                WHERE COALESCE(p.bill_date, DATE(p.paid_at)) BETWEEN ? AND ?";
$paymentParams = [$from, $to];
if ($isBranchHead || $isDirector) { $paymentsSql .= ' AND p.branch_id'.$branchScope; } elseif (!$isAdmin) { $paymentsSql .= " AND p.branch_id=?"; $paymentParams[] = $branchId; }
if (($isAdmin || $isBranchHead || $isDirector) && $selectedBranchId > 0) { $paymentsSql .= ' AND p.branch_id=?'; $paymentParams[] = $selectedBranchId; }
if ($selectedSchemeId > 0) { $paymentsSql .= ' AND p.scheme_id=?'; $paymentParams[] = $selectedSchemeId; }
$paymentsSql .= " ORDER BY COALESCE(p.bill_date, DATE(p.paid_at)) DESC,p.paid_at DESC";
$stmt = $pdo->prepare($paymentsSql);
$stmt->execute($paymentParams);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Land Scheme manual incentive does not create a second collection/report row.
// Branch Head report results are gated until a specific assigned branch is selected.
$total = array_sum(array_map(static fn($r) => (float)$r['amount'], $rows));
$title = 'Reports';
require 'header.php';
?>
<style>
.report-status{display:inline-block;padding:5px 10px;border-radius:14px;font-size:11px;font-weight:800;letter-spacing:.25px;white-space:nowrap}
.report-status-approved{color:#166534;background:#dcfce7;border:1px solid #86efac}
.report-status-pending{color:#991b1b;background:#fee2e2;border:1px solid #fca5a5}
.report-status-ongoing{color:#92400e;background:#fef3c7;border:1px solid #fcd34d}
.report-status-manual{color:#334155;background:#e2e8f0;border:1px solid #cbd5e1}
.report-status-rejected{color:#7f1d1d;background:#fecaca;border:1px solid #f87171}
@media print{.report-status{print-color-adjust:exact;-webkit-print-color-adjust:exact}}
</style>
<h1>Collection Reports</h1>
<section class="card">
  <form class="filters" method="get">
    <label>From<input type="date" name="from" value="<?=e($from)?>"></label>
    <label>To<input type="date" name="to" value="<?=e($to)?>"></label>
    <label>Branch
      <select name="branch_id" onchange="this.form.submit()">
        <?php if ($isAdmin): ?><option value="0" <?= $selectedBranchId < 1 ? 'selected' : '' ?>>All branches</option><?php elseif ($isBranchHead): ?><option value="0" <?= $selectedBranchId < 1 ? 'selected' : '' ?> disabled>Select your branch</option><?php elseif (!$isAdmin && $selectedBranchId < 1): ?><option value="0" selected disabled>Select your branch</option><?php endif; ?>
        <?php foreach ($reportBranches as $branchOption): ?>
          <option value="<?= (int)$branchOption['id'] ?>" <?= $selectedBranchId === (int)$branchOption['id'] ? 'selected' : '' ?>><?=e($branchOption['branch_name'])?> (<?=e($branchOption['branch_code'])?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
    <label>Scheme
      <select name="scheme_id" onchange="this.form.submit()">
        <option value="0">All schemes</option>
        <?php foreach ($reportSchemes as $schemeOption): ?>
          <option value="<?= (int)$schemeOption['id'] ?>" <?= $selectedSchemeId === (int)$schemeOption['id'] ? 'selected' : '' ?>><?=e($schemeOption['scheme_name'])?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <button type="submit">Run Report</button>
    <button type="button" onclick="window.print()">Print / PDF</button>
  </form>

  <?php if ($branchSelectionRequired): ?>
    <div class="hint" style="margin:16px 0;padding:14px 16px;border:1px solid #bfdbfe;border-radius:10px;background:#eff6ff;color:#1e40af;font-weight:700">
      Showing billing details only for branches assigned to this Branch Head. Choose a branch above to narrow the report.
    </div>
  <?php else: ?>
  <h2>Complete Billing Details<?= $isAdmin && $selectedBranchId < 1 ? ' — All Branches' : '' ?></h2>
  <p class="hint"><?= $isAdmin && $selectedBranchId < 1 ? 'Showing billing entries from every branch for the selected date range.' : 'Showing billing entries for the selected branch and date range.' ?> Total collection is calculated from the entries listed below.</p>
  <button type="button" onclick="downloadCSV()">Export CSV for Excel</button>
  <div class="scroll">
    <table id="report">
      <tr>
        <th>Receipt / Entry</th><th>Date</th><th>Branch Name (Code)</th><th>Customer</th><th>Customer Phone</th><th>Scheme</th>
        <th>Collection Person (SO / Staff)</th><th>Position</th><th>Reporting ABM</th>
        <th>Collection Reference</th><th>Method</th><th>Status</th><th>Amount (₹)</th>
        <th>Account Holder</th><th>Bank Name</th><th>Account Number</th><th>IFSC Code</th><th>Bank Branch</th>
      </tr>
      <?php foreach ($rows as $r):
        $collector = trim((string)($r['collection_person_name'] ?? ''));
        if ($collector === '') $collector = trim((string)($r['current_collection_person'] ?? ''));
        if ($collector === '') $collector = '-';
        $abmName = trim((string)(($r['reporting_abm_name'] ?? '') ?: ($r['current_abm_name'] ?? '')));
        if ($abmName === '') $abmName = '-';
      ?>
      <tr>
        <td><?=e($r['receipt_no'] ?? '-')?></td>
        <td><?=e($r['bill_date'] ?? $r['paid_at'] ?? '')?></td>
        <td><strong><?=e($r['branch_name'] ?? '-')?></strong> <span class="hint">(<?=e($r['branch_code'] ?? '-')?>)</span></td>
        <td><?=e($r['customer_name'] ?? '-')?></td>
        <td><?=e($r['customer_phone'] ?? '-')?></td>
        <td><?=e($r['scheme_name'] ?? '-')?><?=($r['record_type'] ?? '') === 'manual' ? ' (Manual)' : ''?></td>
        <td><?=e($collector)?></td>
        <td><?=e($r['collection_position'] ?? '-')?></td>
        <td><?=e($abmName)?></td>
        <td><?=e($r['collection_reference'] ?? '-')?></td>
        <td><?=e($r['method'] ?? '-')?></td>
        <td><?php
          $reportStatus = strtolower(trim((string)($r['payment_status'] ?? '')));
          if (($r['record_type'] ?? '') === 'manual' || $reportStatus === 'manual') {
              $reportStatusLabel = 'MANUAL ENTRY';
              $reportStatusClass = 'manual';
          } elseif ($reportStatus === 'approved') {
              $reportStatusLabel = 'APPROVED';
              $reportStatusClass = 'approved';
          } elseif ($reportStatus === 'verified' || $reportStatus === 'ongoing') {
              // Cashier verified; waiting for Main Admin final approval.
              $reportStatusLabel = 'ONGOING';
              $reportStatusClass = 'ongoing';
          } elseif ($reportStatus === 'rejected') {
              $reportStatusLabel = 'REJECTED';
              $reportStatusClass = 'rejected';
          } elseif ($reportStatus === 'pending' || $reportStatus === '') {
              $reportStatusLabel = (strcasecmp((string)($r['method'] ?? ''), 'Cash') === 0) ? 'PENDING' : 'APPROVED';
              $reportStatusClass = $reportStatusLabel === 'PENDING' ? 'pending' : 'approved';
          } else {
              $reportStatusLabel = strtoupper($reportStatus);
              $reportStatusClass = 'pending';
          }
          echo '<span class="report-status report-status-' . e($reportStatusClass) . '">' . e($reportStatusLabel) . '</span>';
        ?></td>
        <td><?=e(number_format((float)$r['amount'], 2, '.', ''))?></td>
        <td><?=e($r['collector_account_holder'] ?? '-') ?: '-'?></td>
        <td><?=e($r['collector_bank_name'] ?? '-') ?: '-'?></td>
        <td><?=e($r['collector_account_number'] ?? '-') ?: '-'?></td>
        <td><?=e($r['collector_ifsc_code'] ?? '-') ?: '-'?></td>
        <td><?=e($r['collector_bank_branch'] ?? '-') ?: '-'?></td>
      </tr>
      <?php endforeach; ?>
    </table>
  </div>
  <h2>Total: <?=money($total)?></h2>
  <?php endif; ?>
</section>
<script>
function downloadCSV() {
  const table = document.getElementById('report');
  const csv = [...table.rows].map(row =>
    [...row.cells].map(cell => '"' + cell.innerText.replace(/"/g, '""') + '"').join(',')
  ).join('\r\n');
  const blob = new Blob(['\ufeff' + csv], {type: 'text/csv;charset=utf-8;'});
  const url = URL.createObjectURL(blob);
  const a = document.createElement('a');
  a.href = url;
  a.download = 'agilavetri-billing-report.csv';
  document.body.appendChild(a);
  a.click();
  a.remove();
  URL.revokeObjectURL(url);
}
</script>
<?php require 'footer.php'; ?>
