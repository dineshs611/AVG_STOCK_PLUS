<?php
require_once __DIR__.'/product_common.php';
if(!is_main_admin()){http_response_code(403);exit('Main Admin access required.');}

$id=(int)($_GET['id']??$_POST['id']??0);
if($id<1){http_response_code(400);exit('Invalid sale ID.');}

$msg=''; $err='';
$q=$pdo->prepare('SELECT * FROM product_sales WHERE id=?');
$q->execute([$id]);
$sale=$q->fetch(PDO::FETCH_ASSOC);
if(!$sale){http_response_code(404);exit('Product sale not found.');}

$branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll(PDO::FETCH_ASSOC);
$products=$pdo->query('SELECT id,sku,product_name,sale_price FROM products WHERE active=1 ORDER BY product_name')->fetchAll(PDO::FETCH_ASSOC);

if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        check_csrf();
        $branchId=(int)($_POST['branch_id']??0);
        $productId=(int)($_POST['product_id']??0);
        $qty=(float)($_POST['qty']??0);
        $price=(float)($_POST['unit_price']??0);
        $date=trim((string)($_POST['sale_date']??''));
        $customer=trim((string)($_POST['customer_name']??''));
        $phone=trim((string)($_POST['customer_phone']??''));
        $address=trim((string)($_POST['customer_address']??''));
        $ref=trim((string)($_POST['sale_ref']??''));
        $payment=trim((string)($_POST['payment_method']??'Cash'));

        if($branchId<1 || $productId<1 || $qty<=0) throw new Exception('Select a valid branch/product and quantity.');
        if($date==='') throw new Exception('Sale date is required.');
        if(!in_array($payment,['Cash','UPI','Bank'],true)) $payment='Cash';
        if($phone!=='' && !preg_match('/^[0-9+()\-\s]{7,20}$/',$phone)) throw new Exception('Enter a valid customer phone number.');

        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT * FROM product_sales WHERE id=? FOR UPDATE');
        $lock->execute([$id]);
        $old=$lock->fetch(PDO::FETCH_ASSOC);
        if(!$old) throw new Exception('Sale no longer exists.');

        $pq=$pdo->prepare('SELECT * FROM products WHERE id=? AND active=1 FOR UPDATE');
        $pq->execute([$productId]);
        $prod=$pq->fetch(PDO::FETCH_ASSOC);
        if(!$prod) throw new Exception('Product not found.');
        if($price<=0) $price=(float)$prod['sale_price'];
        $total=round($qty*$price,2);

        // Return the old sale quantity first, then apply the edited sale.
        product_change_stock($pdo,(int)$old['branch_id'],(int)$old['product_id'],(float)$old['qty']);
        $available=product_stock_qty($pdo,$branchId,$productId);
        if($available+0.000001<$qty){
            throw new Exception('Insufficient branch stock for the edited sale. Available: '.number_format($available,3));
        }
        product_change_stock($pdo,$branchId,$productId,-$qty);

        $u=$pdo->prepare('UPDATE product_sales SET product_id=?,branch_id=?,qty=?,unit_price=?,total_amount=?,customer_name=?,customer_phone=?,customer_address=?,sale_ref=?,payment_method=?,sale_date=? WHERE id=?');
        $u->execute([$productId,$branchId,$qty,$price,$total,$customer,$phone,$address,$ref,$payment,$date,$id]);
        $pdo->commit();
        $msg='Product sale updated successfully.';
        $q=$pdo->prepare('SELECT * FROM product_sales WHERE id=?'); $q->execute([$id]); $sale=$q->fetch(PDO::FETCH_ASSOC);
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

$title='Edit Product Sale';
require 'header.php';
?>
<div class="page-head">
  <div><h1>Edit Product Sale</h1><p class="hint">Main Admin only. Editing automatically adjusts branch stock.</p></div>
  <div style="display:flex;gap:8px;flex-wrap:wrap">
    <a class="button" href="product_management.php?sales_branch_id=<?=((int)$sale['branch_id'])?>">Back to Product Sales</a>
    <a class="button secondary" href="product_bill.php?id=<?=((int)$sale['id'])?>">Print Bill</a>
  </div>
</div>
<?php if($msg): ?><div class="alert success"><?=e($msg)?></div><?php endif; ?>
<?php if($err): ?><div class="alert error"><?=e($err)?></div><?php endif; ?>
<section class="panel">
<form method="post" class="form-grid">
  <input type="hidden" name="csrf" value="<?=e(csrf())?>">
  <input type="hidden" name="id" value="<?=((int)$sale['id'])?>">
  <label>Invoice No<input value="<?=e($sale['invoice_no'] ?: ($sale['sale_ref'] ?: '-'))?>" readonly></label>
  <label>Branch<select name="branch_id" required><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)$sale['branch_id']===(int)$b['id']?'selected':'')?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option><?php endforeach; ?></select></label>
  <label>Product<select name="product_id" required><?php foreach($products as $p): ?><option value="<?=$p['id']?>" <?=((int)$sale['product_id']===(int)$p['id']?'selected':'')?>><?=e($p['product_name'])?> (<?=e($p['sku'])?>)</option><?php endforeach; ?></select></label>
  <label>Quantity<input type="number" step="0.001" min="0.001" name="qty" value="<?=e($sale['qty'])?>" required></label>
  <label>Unit Price<input type="number" step="0.01" min="0" name="unit_price" value="<?=e($sale['unit_price'])?>" required></label>
  <label>Sale Date<input type="date" name="sale_date" value="<?=e($sale['sale_date'])?>" required></label>
  <label>Payment Method<select name="payment_method"><option <?=($sale['payment_method']==='Cash'?'selected':'')?>>Cash</option><option <?=($sale['payment_method']==='UPI'?'selected':'')?>>UPI</option><option <?=($sale['payment_method']==='Bank'?'selected':'')?>>Bank</option></select></label>
  <label>Customer Name<input name="customer_name" value="<?=e($sale['customer_name']??'')?>"></label>
  <label>Customer Phone<input name="customer_phone" value="<?=e($sale['customer_phone']??'')?>"></label>
  <label style="grid-column:1/-1">Customer Address<textarea name="customer_address" rows="3"><?=e($sale['customer_address']??'')?></textarea></label>
  <label>Sale Ref / Invoice<input name="sale_ref" value="<?=e($sale['sale_ref']??'')?>"></label>
  <div style="display:flex;align-items:end"><button class="button" type="submit">Save Changes</button></div>
</form>
</section>
