<?php
require_once __DIR__ . '/config.php';
date_default_timezone_set('Asia/Kolkata');
login_required();
if (!is_main_admin()) { http_response_code(403); exit('Main Admin access required.'); }
$title = 'Audit Trail';
$search = trim((string)($_GET['q'] ?? ''));
$module = trim((string)($_GET['module'] ?? ''));
$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$pageNo = max(1, (int)($_GET['page'] ?? 1));
$perPage = 50;
$where = [];
$params = [];
if ($search !== '') { $where[] = '(user_name LIKE ? OR action LIKE ? OR module LIKE ? OR note LIKE ? OR entity_id LIKE ?)'; $v='%'.$search.'%'; array_push($params,$v,$v,$v,$v,$v); }
if ($module !== '') { $where[] = 'module = ?'; $params[] = $module; }
// Date filters are entered in IST but audit_logs.created_at is stored in UTC.
$istToUtc = static function (string $value): string {
    $dt = new DateTimeImmutable($value, new DateTimeZone('Asia/Kolkata'));
    return $dt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
};
if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)) {
    $where[]='created_at >= ?';
    $params[]=$istToUtc($from.' 00:00:00');
}
if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/',$to)) {
    $where[]='created_at <= ?';
    $params[]=$istToUtc($to.' 23:59:59');
}
$whereSql = $where ? ' WHERE '.implode(' AND ',$where) : '';
$totalStmt=$pdo->prepare('SELECT COUNT(*) FROM audit_logs'.$whereSql); $totalStmt->execute($params); $total=(int)$totalStmt->fetchColumn();
$pages=max(1,(int)ceil($total/$perPage)); $offset=($pageNo-1)*$perPage;
if (($_GET['export'] ?? '') === 'csv') {
    $export=$pdo->prepare('SELECT a.*, DATE_ADD(a.created_at, INTERVAL 330 MINUTE) AS created_at_ist, b.branch_name, b.branch_code FROM audit_logs a LEFT JOIN branches b ON b.id=a.branch_id'.$whereSql.' ORDER BY a.id DESC');
    $export->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="avg-stock-plus-audit-trail.csv"');
    $fp=fopen('php://output','w');
    fwrite($fp, "\xEF\xBB\xBF");
    fputcsv($fp,['Audit ID','Date Time','User ID','User','Role','Branch','Module','Action','Before Data','Submitted / After Data','Note','IP']);
    while($row=$export->fetch(PDO::FETCH_ASSOC)) fputcsv($fp,[$row['id'],$row['created_at_ist'],$row['user_id'],$row['user_name'],$row['user_role'],$row['branch_name'] ? $row['branch_name'].' ('.$row['branch_code'].')' : $row['branch_id'],$row['module'],$row['action'],$row['before_data'],$row['after_data'],$row['note'],$row['ip_address']]);
    fclose($fp); exit;
}
$list=$pdo->prepare('SELECT a.*, DATE_ADD(a.created_at, INTERVAL 330 MINUTE) AS created_at_ist, b.branch_name, b.branch_code FROM audit_logs a LEFT JOIN branches b ON b.id=a.branch_id'.$whereSql.' ORDER BY a.id DESC LIMIT '.$perPage.' OFFSET '.$offset); $list->execute($params); $rows=$list->fetchAll(PDO::FETCH_ASSOC);
$modules=$pdo->query('SELECT DISTINCT module FROM audit_logs ORDER BY module')->fetchAll(PDO::FETCH_COLUMN);
require __DIR__ . '/header.php';
?>
<style>
.audit-wrap{max-width:1500px;margin:0 auto}.audit-filters{display:grid;grid-template-columns:2fr 1fr 1fr 1fr auto auto;gap:10px;align-items:end}.audit-filters label{display:block;font-weight:700;font-size:13px}.audit-filters input,.audit-filters select{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d5deeb;border-radius:9px}.audit-table-wrap{width:100%;overflow-x:auto;-webkit-overflow-scrolling:touch;overscroll-behavior-x:contain;touch-action:pan-x pan-y}.audit-table{min-width:1150px;width:100%;border-collapse:collapse}.audit-table th,.audit-table td{padding:11px;border-bottom:1px solid #e5eaf2;text-align:left;vertical-align:top}.audit-table th{background:#eef4ff;white-space:nowrap}.audit-details{max-width:380px;white-space:pre-wrap;overflow-wrap:anywhere;font-size:12px;color:#334155}.audit-pill{display:inline-block;padding:4px 8px;border-radius:20px;background:#e8f1ff;color:#1456a0;font-size:12px}.audit-pager{display:flex;gap:10px;align-items:center;justify-content:flex-end;margin-top:15px}.audit-pager a{padding:8px 12px;background:#1269c7;color:white;border-radius:8px;text-decoration:none}@media(max-width:760px){.audit-filters{grid-template-columns:1fr 1fr}.audit-filters label:first-child{grid-column:1/-1}.audit-card{padding:12px!important}}
</style>
<div class="audit-wrap">
  <section class="card audit-card">
    <h1>Audit Trail</h1>
    <p>Authenticated user actions submitted through the application are recorded here. Sensitive fields such as passwords, tokens and CSRF values are excluded.</p>
    <form method="get" class="audit-filters">
      <label>Search<input name="q" value="<?=e($search)?>" placeholder="User, action, module or record"></label>
      <label>Module<select name="module"><option value="">All Modules</option><?php foreach($modules as $m): ?><option value="<?=e($m)?>" <?=$module===$m?'selected':''?>><?=e($m)?></option><?php endforeach; ?></select></label>
      <label>From<input type="date" name="from" value="<?=e($from)?>"></label>
      <label>To<input type="date" name="to" value="<?=e($to)?>"></label>
      <button class="btn" type="submit">Filter</button><a class="btn" href="audit_trail.php">Clear</a>
    </form>
    <p><strong><?=number_format($total)?></strong> activity records &nbsp; <a class="btn" href="?<?=e(http_build_query(array_merge($_GET,['export'=>'csv'])))?>">Export CSV / Excel</a></p>
    <div class="audit-table-wrap"><table class="audit-table"><thead><tr><th>Audit ID</th><th>Date / Time</th><th>User</th><th>Role</th><th>Branch</th><th>Module</th><th>Action</th><th>Before</th><th>Submitted / After Data</th><th>IP Address</th></tr></thead><tbody>
    <?php if(!$rows): ?><tr><td colspan="10">No audit records found.</td></tr><?php endif; ?>
    <?php foreach($rows as $r): ?>
      <tr><td>#<?= (int)$r['id']?></td><td><?=e($r['created_at_ist'])?></td><td><?=e($r['user_name'])?><br><small>ID: <?= (int)$r['user_id']?></small></td><td><?=e($r['user_role']??'')?></td><td><?=e(!empty($r['branch_name']) ? $r['branch_name'].' ('.($r['branch_code']??'').')' : ($r['branch_id']??'—'))?></td><td><span class="audit-pill"><?=e($r['module'])?></span></td><td><?=e($r['action'])?><br><small><?=e($r['note']??'')?></small></td><td><div class="audit-details"><?=e($r['before_data']??'—')?></div></td><td><div class="audit-details"><?=e($r['after_data']??'—')?></div></td><td><?=e($r['ip_address']??'')?></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div class="audit-pager"><span>Page <?=$pageNo?> of <?=$pages?></span><?php if($pageNo>1): ?><a href="?<?=e(http_build_query(array_merge($_GET,['page'=>$pageNo-1])))?>">Previous</a><?php endif; ?><?php if($pageNo<$pages): ?><a href="?<?=e(http_build_query(array_merge($_GET,['page'=>$pageNo+1])))?>">Next</a><?php endif; ?></div>
  </section>
</div>
<?php require __DIR__ . '/footer.php'; ?>
