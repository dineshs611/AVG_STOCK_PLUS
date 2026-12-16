<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/so_commission_helpers.php';
login_required();
// Completed bill edits are restricted to Main Admin only.
if (!is_main_admin()) { http_response_code(403); exit('Only Main Admin can edit completed bills.'); }
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if ($id < 1) { http_response_code(400); exit('Invalid bill ID.'); }
function load_payment_for_edit(PDO $pdo, int $id): array|false {
    $q=$pdo->prepare('SELECT * FROM payments WHERE id=?'); $q->execute([$id]); return $q->fetch();
}
$p = load_payment_for_edit($pdo,$id);
if ($p) { $q=$pdo->prepare('SELECT branch_code FROM branches WHERE id=?'); $q->execute([(int)$p['branch_id']]); $bc=(string)$q->fetchColumn(); $shortCode=preg_replace('/^AVG/i','',$bc); if (preg_match('/^(?:AGV|AVG)\/[^\/]+\/(\d+)$/',(string)$p['receipt_no'],$rm)) $p['receipt_no']='AVG/'.$shortCode.'/'.$rm[1]; }
if (!$p) { http_response_code(404); exit('Bill not found.'); }

$err='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf();
    $customerId=(int)($_POST['customer_id']??0);
    $schemeId=(int)($_POST['scheme_id']??0);
    $amount=filter_var($_POST['amount']??'',FILTER_VALIDATE_FLOAT);
    $method=$_POST['method']??'';
    $reference=trim($_POST['reference_no']??'');
    $notes=trim($_POST['notes']??'');
    if (!$customerId || !$schemeId || $amount===false || $amount<=0 || !in_array($method,['Cash','UPI','Bank'],true)) {
        $err='Please select a customer and scheme, enter a valid amount and payment method.';
    } else {
        try {
            $q=$pdo->prepare('SELECT id FROM customers WHERE id=?'); $q->execute([$customerId]);
            if (!$q->fetch()) throw new RuntimeException('Invalid customer.');
            $q=$pdo->prepare('SELECT id,scheme_name FROM schemes WHERE id=?'); $q->execute([$schemeId]);
            $selectedScheme=$q->fetch(PDO::FETCH_ASSOC);
            if (!$selectedScheme) throw new RuntimeException('Invalid scheme.');
            $commissionCategory=so_commission_category_from_scheme((string)$selectedScheme['scheme_name']) ?? 'new_business';
            // Receipt number, branch, and payment date are intentionally immutable for audit consistency.
            $q=$pdo->prepare('UPDATE payments SET customer_id=?,scheme_id=?,amount=?,method=?,reference_no=?,notes=?,commission_category=? WHERE id=?');
            $q->execute([$customerId,$schemeId,$amount,$method,$reference,$notes,$commissionCategory,$id]);
            sync_so_commission_ledger($pdo,$id);
            header('Location: receipt.php?id='.$id.'&updated=1'); exit;
        } catch (Throwable $ex) { $err='Could not update the bill. Please check the details and database columns.'; }
    }
    $p['customer_id']=$customerId; $p['scheme_id']=$schemeId; $p['amount']=$amount===false?'':$amount; $p['method']=$method; $p['reference_no']=$reference; $p['notes']=$notes; $p['commission_category']=$commissionCategory;
}
$customers=$pdo->query('SELECT id,customer_code,customer_name,phone FROM customers ORDER BY customer_name')->fetchAll();
$schemes=$pdo->query('SELECT id,scheme_name FROM schemes ORDER BY scheme_name')->fetchAll();
$title='Edit Completed Bill'; require 'header.php';
?>
<section class="card payment-card"><h1>Edit Completed Bill</h1>
<p><b>Receipt No:</b> <?=e($p['receipt_no'])?></p>
<p class="hint">For audit safety, the receipt number, branch and original payment date cannot be changed here.</p>
<?php if($err): ?><p class="error"><?=e($err)?></p><?php endif; ?>
<form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>">
<label>Customer *<select name="customer_id" required><?php foreach($customers as $c): ?><option value="<?=$c['id']?>" <?=((int)$p['customer_id']===(int)$c['id'])?'selected':''?>><?=e(customer_display_code($c['id']).' — '.$c['customer_name'].' — '.$c['phone'])?></option><?php endforeach; ?></select></label>
<label>Scheme *<select name="scheme_id" required><?php foreach($schemes as $s): ?><option value="<?=$s['id']?>" <?=((int)$p['scheme_id']===(int)$s['id'])?'selected':''?>><?=e($s['scheme_name'])?></option><?php endforeach; ?></select></label>

<label>Amount (₹) *<input type="number" name="amount" min="0.01" step="0.01" value="<?=e($p['amount'])?>" required></label>
<label>Payment method<select name="method" required><?php foreach(['Cash','UPI','Bank'] as $m): ?><option value="<?=$m?>" <?=($p['method']===$m)?'selected':''?>><?=$m?></option><?php endforeach; ?></select></label>
<label>UPI / Bank reference<input name="reference_no" value="<?=e($p['reference_no']??'')?>"></label>
<label>Notes<textarea name="notes" rows="3"><?=e($p['notes']??'')?></textarea></label>
<button type="submit">Save Bill Changes</button> <a class="button" href="receipt.php?id=<?=$id?>">Cancel</a>
</form></section>
<?php require 'footer.php'; ?>
