<?php
require_once __DIR__.'/product_common.php';
if(!product_can_sell()){http_response_code(403);exit('Product Sales access is not available for this account.');}

$msg=''; $err='';
$branchId=is_main_admin() ? (int)($_GET['branch_id']??0) : current_branch_id();

if(!is_main_admin() && !$branchId){
    http_response_code(403);
    exit('No branch is assigned to this account.');
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    check_csrf();
    $action=$_POST['action']??'sale';
    try{
        /* Branch-to-Branch Product Transfer */
        if($action==='transfer'){
            $pdo->beginTransaction();
            $from=is_main_admin() ? (int)($_POST['from_branch_id']??0) : current_branch_id();
            $to=(int)($_POST['to_branch_id']??0);
            $pid=(int)($_POST['transfer_product_id']??0);
            $qty=(float)($_POST['transfer_qty']??0);
            $date=$_POST['transfer_date']??date('Y-m-d');
            $ref=trim($_POST['transfer_ref']??'');
            $note=trim($_POST['transfer_note']??'');

            if($from<1) throw new Exception('A valid source branch is required.');
            if($to<1 || $to===$from) throw new Exception('Choose a different destination branch.');
            if($pid<1 || $qty<=0) throw new Exception('Select a product and enter a valid quantity.');
            if($date==='') $date=date('Y-m-d');

            $b=$pdo->prepare('SELECT id FROM branches WHERE id=? AND active=1');
            $b->execute([$to]);
            if(!$b->fetchColumn()) throw new Exception('Destination branch is not available.');

            $p=$pdo->prepare('SELECT id,sku,product_name FROM products WHERE id=? AND active=1');
            $p->execute([$pid]);
            if(!$p->fetch()) throw new Exception('Product not found.');

            $available=product_stock_qty($pdo,$from,$pid);
            if($available+0.000001<$qty)
                throw new Exception('Insufficient source branch stock. Available: '.number_format($available,3));

            $q=$pdo->prepare('INSERT INTO product_transfers(product_id,from_branch_id,to_branch_id,qty,transfer_date,transfer_ref,notes,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$pid,$from,$to,$qty,$date,$ref?:null,$note?:null,$_SESSION['uid']??null]);
            $tid=(int)$pdo->lastInsertId();
            $transferNo='PT/'.date('Ym',strtotime($date)).'/'.str_pad((string)$tid,5,'0',STR_PAD_LEFT);
            $pdo->prepare("UPDATE product_transfers SET transfer_ref=? WHERE id=? AND (transfer_ref IS NULL OR transfer_ref='')")->execute([$transferNo,$tid]);

            product_change_stock($pdo,$from,$pid,-$qty);
            product_change_stock($pdo,$to,$pid,$qty);
            $pdo->commit();
            $msg='Product transferred successfully. Transfer No: '.$transferNo;
        } else {
            $pdo->beginTransaction();

            $branchId=is_main_admin() ? (int)($_POST['branch_id']??0) : current_branch_id();
            $pid=(int)($_POST['product_id']??0);
        $qty=(float)($_POST['qty']??0);
        $price=(float)($_POST['unit_price']??0);
        $date=$_POST['sale_date']??date('Y-m-d');
        $customer=trim($_POST['customer_name']??'');
        $customerPhone=trim($_POST['customer_phone']??'');
        $customerAddress=trim($_POST['customer_address']??'');
        $ref=trim($_POST['sale_ref']??'');
        $paymentMethod=trim($_POST['payment_method']??'Cash');

        if($branchId<1||$pid<1||$qty<=0) throw new Exception('Select a valid branch/product and enter quantity.');
        if(!in_array($paymentMethod,['Cash','UPI','Bank'],true)) $paymentMethod='Cash';

        $p=$pdo->prepare('SELECT * FROM products WHERE id=? AND active=1');
        $p->execute([$pid]);
        $prod=$p->fetch();
        if(!$prod) throw new Exception('Product not found.');

        $available=product_stock_qty($pdo,$branchId,$pid);
        if($available<$qty) throw new Exception('Insufficient branch stock. Available: '.number_format($available,3));

        if($price<=0) $price=(float)$prod['sale_price'];
        $total=round($qty*$price,2);

        $q=$pdo->prepare(
            'INSERT INTO product_sales(product_id,branch_id,qty,unit_price,total_amount,customer_name,customer_phone,customer_address,sale_ref,payment_method,sale_date,created_by)
             VALUES(?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        if($customerPhone!=='' && !preg_match('/^[0-9+()\-\s]{7,20}$/',$customerPhone)) throw new Exception('Enter a valid customer phone number.');
        $q->execute([$pid,$branchId,$qty,$price,$total,$customer,$customerPhone,$customerAddress,$ref,$paymentMethod,$date,$_SESSION['uid']??null]);

        $saleId=(int)$pdo->lastInsertId();
        $bq=$pdo->prepare('SELECT branch_code FROM branches WHERE id=?');
        $bq->execute([$branchId]);
        $branchCode=(string)($bq->fetchColumn()?:'BR');
        $invoice='PS/'.$branchCode.'/'.date('Ym',strtotime($date)).'/'.str_pad((string)$saleId,5,'0',STR_PAD_LEFT);

        try{
            $uq=$pdo->prepare('UPDATE product_sales SET invoice_no=? WHERE id=?');
            $uq->execute([$invoice,$saleId]);
        }catch(Throwable $e){}

            product_change_stock($pdo,$branchId,$pid,-$qty);
            $pdo->commit();

            header('Location: product_bill.php?id='.$saleId);
            exit;
        }
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

/* Admin chooses a branch first. Branch users are locked to their own branch. */
$branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();

$products=[];
$stock=[];
$sales=[];

if($branchId>0){
    $q=$pdo->prepare(
        'SELECT p.*,COALESCE(ps.qty,0) AS available_qty
         FROM products p
         JOIN product_stock ps ON ps.product_id=p.id AND ps.branch_id=? AND ps.qty>0
         WHERE p.active=1
         ORDER BY p.product_name'
    );
    $q->execute([$branchId]);
    $products=$q->fetchAll();

    $q=$pdo->prepare(
        'SELECT st.*,p.sku,p.product_name,p.unit,p.sale_price,b.branch_name,b.branch_code
         FROM product_stock st
         JOIN products p ON p.id=st.product_id
         JOIN branches b ON b.id=st.branch_id
         WHERE st.branch_id=? AND st.qty>0
         ORDER BY p.product_name'
    );
    $q->execute([$branchId]);
    $stock=$q->fetchAll();

    $q=$pdo->prepare(
        'SELECT ps.*,p.sku,p.product_name,p.unit,b.branch_name,b.branch_code
         FROM product_sales ps
         JOIN products p ON p.id=ps.product_id
         JOIN branches b ON b.id=ps.branch_id
         WHERE ps.branch_id=? ORDER BY ps.id DESC LIMIT 30'
    );
    $q->execute([$branchId]);
    $sales=$q->fetchAll();
}

$transferProducts=[];
$recentTransfers=[];
if($branchId>0){
    $q=$pdo->prepare(
        'SELECT p.id,p.sku,p.product_name,p.unit,ps.qty AS available_qty
         FROM products p
         JOIN product_stock ps ON ps.product_id=p.id AND ps.branch_id=? AND ps.qty>0
         WHERE p.active=1 ORDER BY p.product_name'
    );
    $q->execute([$branchId]);
    $transferProducts=$q->fetchAll();

    $q=$pdo->prepare(
        'SELECT t.*,p.sku,p.product_name,b1.branch_name AS from_name,b1.branch_code AS from_code,b2.branch_name AS to_name,b2.branch_code AS to_code
         FROM product_transfers t
         JOIN products p ON p.id=t.product_id
         LEFT JOIN branches b1 ON b1.id=t.from_branch_id
         LEFT JOIN branches b2 ON b2.id=t.to_branch_id
         WHERE t.from_branch_id=? OR t.to_branch_id=?
         ORDER BY t.id DESC LIMIT 20'
    );
    $q->execute([$branchId,$branchId]);
    $recentTransfers=$q->fetchAll();
}

$title='Product Sales';
require 'header.php';
?>

<div class="page-head">
  <div>
    <h1>Product Sales / Branch Control</h1>
    <p class="hint">Product billing is completely separate from Old Billing / Collection. Only stock available in the selected branch can be sold.</p>
  </div>
  <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
    <a class="button" href="product_branch_report.php">Stock &amp; Sales Report</a>
    <?php if(is_main_admin()):?>
      <a class="button" href="product_management.php">Product Management</a>
    <?php endif;?>
  </div>
</div>

<?php if($msg):?><div class="alert success"><?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert error"><?=e($err)?></div><?php endif;?>

<?php if(is_main_admin()):?>
<section class="panel">
  <h2>Select Branch for Product Billing</h2>
  <form method="get">
    <label>Branch
      <select name="branch_id" onchange="this.form.submit()">
        <option value="0">Select branch</option>
        <?php foreach($branches as $b):?>
          <option value="<?=$b['id']?>" <?=$branchId===(int)$b['id']?'selected':''?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option>
        <?php endforeach;?>
      </select>
    </label>
  </form>
</section>
<?php endif;?>

<?php if($branchId>0):?>
<section class="panel">
  <h2>New Product Sale</h2>
  <p class="hint">Branch: <strong><?=e(product_branch_name($pdo,$branchId))?></strong></p>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="branch_id" value="<?=$branchId?>">

    <label>Product
      <select name="product_id" required>
        <option value="">Select product from branch stock</option>
        <?php foreach($products as $p):?>
          <option value="<?=$p['id']?>" data-price="<?=e($p['sale_price'])?>">
            <?=e($p['product_name'])?> (<?=e($p['sku'])?>) — Stock: <?=number_format((float)$p['available_qty'],3)?>
          </option>
        <?php endforeach;?>
      </select>
    </label>

    <label>Quantity
      <input type="number" step="0.001" min="0.001" name="qty" required>
    </label>

    <label>Unit Price
      <input type="number" step="0.01" min="0" name="unit_price" id="product-unit-price" value="0" required>
    </label>

    <label>Customer Name<input name="customer_name" placeholder="Enter customer name" required></label>
    <label>Customer Phone Number<input name="customer_phone" type="tel" maxlength="20" placeholder="Enter mobile number"></label>
    <label class="full-width">Customer Address<textarea name="customer_address" rows="3" placeholder="Enter customer address"></textarea></label>
    <label>Sale Ref / Invoice (optional)<input name="sale_ref" placeholder="Customer invoice/reference"></label>

    <label>Payment Method
      <select name="payment_method">
        <option value="Cash">Cash</option>
        <option value="UPI">UPI</option>
        <option value="Bank">Bank</option>
      </select>
    </label>

    <label>Sale Date<input type="date" name="sale_date" value="<?=date('Y-m-d')?>"></label>

    <div>
      <button type="submit">Save Product Sale</button>
    </div>
  </form>
</section>

<section class="panel" style="margin-top:16px">
  <h2>Branch-to-Branch Product Transfer</h2>
  <p class="hint">Transfer product stock directly from this branch to another active branch. Stock is deducted from the source branch and added to the destination branch in the same transaction.</p>
  <form method="post" class="form-grid" id="branch-transfer-form">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="transfer">
    <?php if(is_main_admin()):?>
      <label>From Branch
        <select name="from_branch_id" required onchange="if(this.value && this.value !== '<?=$branchId?>') window.location='product_sale.php?branch_id='+encodeURIComponent(this.value)">
          <option value="">Select source branch</option>
          <?php foreach($branches as $b):?>
            <option value="<?=$b['id']?>" <?=$branchId===(int)$b['id']?'selected':''?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option>
          <?php endforeach;?>
        </select>
      </label>
    <?php else:?>
      <input type="hidden" name="from_branch_id" value="<?=$branchId?>">
      <label>From Branch<input value="<?=e(product_branch_name($pdo,$branchId))?>" readonly></label>
    <?php endif;?>

    <label>To Branch
      <select name="to_branch_id" required>
        <option value="">Select destination branch</option>
        <?php foreach($branches as $b): if((int)$b['id']===$branchId) continue;?>
          <option value="<?=$b['id']?>"><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option>
        <?php endforeach;?>
      </select>
    </label>

    <label>Product
      <select name="transfer_product_id" required>
        <option value="">Select product from branch stock</option>
        <?php foreach($transferProducts as $tp):?>
          <option value="<?=$tp['id']?>">
            <?=e($tp['product_name'])?> (<?=e($tp['sku'])?>) — Stock: <?=number_format((float)$tp['available_qty'],3)?> <?=e($tp['unit'])?>
          </option>
        <?php endforeach;?>
      </select>
    </label>

    <label>Transfer Quantity<input type="number" name="transfer_qty" min="0.001" step="0.001" required></label>
    <label>Transfer Date<input type="date" name="transfer_date" value="<?=date('Y-m-d')?>" required></label>
    <label>Transfer Ref / Invoice<input name="transfer_ref" maxlength="120" placeholder="Optional reference"></label>
    <label>Note / Reason<input name="transfer_note" maxlength="255" placeholder="Optional note"></label>
    <div><button type="submit">Transfer Product</button></div>
  </form>
</section>

<section class="panel" style="margin-top:16px">
  <h2>Recent Branch Transfers</h2>
  <div class="scroll">
    <table>
      <tr><th>Transfer Ref</th><th>Date</th><th>From</th><th>To</th><th>Product</th><th>Qty</th><th>Note</th></tr>
      <?php foreach($recentTransfers as $t):?>
      <tr>
        <td><?=e($t['transfer_ref']?:('PT/'.$t['id']))?></td>
        <td><?=e($t['transfer_date'])?></td>
        <td><?=e(($t['from_name']?:'Branch #'.$t['from_branch_id']).' ('.($t['from_code']?:$t['from_branch_id']).')')?></td>
        <td><?=e(($t['to_name']?:'Branch #'.$t['to_branch_id']).' ('.($t['to_code']?:$t['to_branch_id']).')')?></td>
        <td><?=e($t['product_name'])?> (<?=e($t['sku'])?>)</td>
        <td><?=number_format((float)$t['qty'],3)?></td>
        <td><?=e($t['notes']?:'-')?></td>
      </tr>
      <?php endforeach;?>
      <?php if(!$recentTransfers):?><tr><td colspan="7">No branch-to-branch transfers yet.</td></tr><?php endif;?>
    </table>
  </div>
</section>

<div class="dashboard-panels">
<section class="panel">
  <h2>Available Branch Stock</h2>
  <div class="scroll">
    <table>
      <tr><th>SKU</th><th>Product</th><th>Unit</th><th>Available Qty</th><th>Sale Price</th></tr>
      <?php foreach($stock as $s):?>
      <tr>
        <td><?=e($s['sku'])?></td><td><?=e($s['product_name'])?></td><td><?=e($s['unit'])?></td>
        <td><b><?=number_format((float)$s['qty'],3)?></b></td><td><?=product_money($s['sale_price']??0)?></td>
      </tr>
      <?php endforeach;?>
      <?php if(!$stock):?><tr><td colspan="5">No product stock has been distributed to this branch yet.</td></tr><?php endif;?>
    </table>
  </div>
</section>

<section class="panel">
  <h2>Recent Product Sales</h2>
  <div class="scroll">
    <table>
      <tr><th>Invoice</th><th>Date</th><th>Product</th><th>Qty</th><th>Amount</th><th>Payment</th><th>Customer</th><th>Bill</th></tr>
      <?php foreach($sales as $s):?>
      <tr>
        <td><?=e($s['invoice_no']??($s['sale_ref']?:'-'))?></td>
        <td><?=e($s['sale_date'])?></td>
        <td><?=e($s['product_name'])?></td>
        <td><?=number_format((float)$s['qty'],3)?></td>
        <td><?=product_money($s['total_amount'])?></td>
        <td><?=e($s['payment_method']??'Cash')?></td>
        <td><?=e($s['customer_name']?:'-')?></td>
        <td><a class="button" href="product_bill.php?id=<?=((int)$s['id'])?>">Print</a></td>
      </tr>
      <?php endforeach;?>
    </table>
  </div>
</section>
</div>

<script>
document.addEventListener('DOMContentLoaded', function(){
  const product=document.querySelector('select[name="product_id"]');
  const price=document.getElementById('product-unit-price');
  if(!product || !price) return;
  function setPrice(){
    const opt=product.options[product.selectedIndex];
    const value=opt ? opt.getAttribute('data-price') : '';
    if(value!==null && value!=='') price.value=value;
  }
  product.addEventListener('change',setPrice);
});
</script>
<?php else:?>
<section class="panel">
  <div class="empty-state">
    <div class="empty-icon">🛒</div>
    <strong>Select a branch to start Product Billing</strong>
    <p>Main Admin must select the branch before creating a product sale.</p>
  </div>
</section>
<?php endif;?>

<?php require 'footer.php'; ?>
