<?php
require_once __DIR__.'/product_common.php';
if(!is_main_admin()){http_response_code(403);exit('Main Admin access required.');}

$from=$_GET['from']??date('Y-m-01');
$to=$_GET['to']??date('Y-m-d');
$branchId=(int)($_GET['branch_id']??0);
$productId=(int)($_GET['product_id']??0);
$export=($_GET['export']??'')==='xlsx';

/* Main Admin transaction clear: removes exactly one selected product transaction
 * and reverses its stock effect. Existing Billing / Collection / OCR logic is untouched.
 */
$msg=''; $err='';
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='delete_transaction'){
    try{
        check_csrf();
        $type=strtoupper(trim((string)($_POST['txn_type']??'')));
        $id=(int)($_POST['txn_id']??0);
        if($id<1) throw new Exception('Invalid transaction.');
        if(!in_array($type,['PURCHASE','SALE','TRANSFER IN','TRANSFER OUT'],true))
            throw new Exception('Invalid transaction type.');

        $pdo->beginTransaction();
        if($type==='PURCHASE'){
            $q=$pdo->prepare('SELECT * FROM product_purchases WHERE id=? AND branch_id=0 FOR UPDATE');
            $q->execute([$id]); $tx=$q->fetch(PDO::FETCH_ASSOC);
            if(!$tx) throw new Exception('Purchase transaction not found.');
            $current=product_stock_qty($pdo,0,(int)$tx['product_id']);
            if($current + 0.000001 < (float)$tx['qty'])
                throw new Exception('Cannot clear this purchase because some Central Godown stock has already been transferred or used.');
            product_change_stock($pdo,0,(int)$tx['product_id'],-(float)$tx['qty']);
            $pdo->prepare('DELETE FROM product_purchases WHERE id=?')->execute([$id]);
            $msg='Purchase transaction cleared successfully.';
        } elseif($type==='SALE'){
            $q=$pdo->prepare('SELECT * FROM product_sales WHERE id=? FOR UPDATE');
            $q->execute([$id]); $tx=$q->fetch(PDO::FETCH_ASSOC);
            if(!$tx) throw new Exception('Sale transaction not found.');
            product_change_stock($pdo,(int)$tx['branch_id'],(int)$tx['product_id'],(float)$tx['qty']);
            $pdo->prepare('DELETE FROM product_sales WHERE id=?')->execute([$id]);
            $msg='Sale transaction cleared and stock restored.';
        } else {
            $q=$pdo->prepare('SELECT * FROM product_transfers WHERE id=? FOR UPDATE');
            $q->execute([$id]); $tx=$q->fetch(PDO::FETCH_ASSOC);
            if(!$tx) throw new Exception('Transfer transaction not found.');
            $from=(int)$tx['from_branch_id'];
            $to=(int)$tx['to_branch_id'];
            $pid=(int)$tx['product_id'];
            $qty=(float)$tx['qty'];
            $toCurrent=product_stock_qty($pdo,$to,$pid);
            if($toCurrent + 0.000001 < $qty)
                throw new Exception('Cannot clear this transfer because the destination branch stock is lower than the transfer quantity.');
            product_change_stock($pdo,$from,$pid,$qty);
            product_change_stock($pdo,$to,$pid,-$qty);
            $pdo->prepare('DELETE FROM product_transfers WHERE id=?')->execute([$id]);
            $msg='Transfer transaction cleared and stock reversed.';
        }
        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

$branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();
$products=$pdo->query('SELECT id,sku,product_name FROM products WHERE active=1 ORDER BY product_name')->fetchAll();

$where=[]; $params=[];
if($branchId){$where[]='x.branch_id=?';$params[]=$branchId;}
if($productId){$where[]='x.product_id=?';$params[]=$productId;}
$filter=$where?' AND '.implode(' AND ',$where):'';

$sql="
SELECT x.txn_id,x.txn_date,x.txn_type,x.branch_id,x.product_id,x.qty,x.amount,x.reference,x.party,
       COALESCE(b.branch_name,'Central Godown') AS branch_name,
       COALESCE(b.branch_code,'GODOWN') AS branch_code,
       p.sku,p.product_name,p.unit
FROM (
  SELECT id txn_id,purchase_date txn_date,'PURCHASE' txn_type,branch_id,product_id,qty,total_amount amount,purchase_ref reference,supplier_name party
  FROM product_purchases WHERE purchase_date BETWEEN ? AND ?

  UNION ALL

  SELECT id txn_id,transfer_date txn_date,'TRANSFER OUT' txn_type,from_branch_id branch_id,product_id,qty,0 amount,transfer_ref reference,CONCAT('To Branch ID: ',to_branch_id) party
  FROM product_transfers WHERE transfer_date BETWEEN ? AND ?

  UNION ALL

  SELECT id txn_id,transfer_date txn_date,'TRANSFER IN' txn_type,to_branch_id branch_id,product_id,qty,0 amount,transfer_ref reference,CONCAT('From Branch ID: ',from_branch_id) party
  FROM product_transfers WHERE transfer_date BETWEEN ? AND ?

  UNION ALL

  SELECT id txn_id,sale_date txn_date,'SALE' txn_type,branch_id,product_id,qty,total_amount amount,
         COALESCE(NULLIF(invoice_no,''),sale_ref) reference,
         customer_name party
  FROM product_sales WHERE sale_date BETWEEN ? AND ?
) x
LEFT JOIN branches b ON b.id=x.branch_id
JOIN products p ON p.id=x.product_id
WHERE 1=1 $filter
ORDER BY x.txn_date DESC,x.txn_type,x.product_id,branch_name
";

$baseParams=[$from,$to,$from,$to,$from,$to,$from,$to];
$q=$pdo->prepare($sql);
$q->execute(array_merge($baseParams,$params));
$rows=$q->fetchAll(PDO::FETCH_ASSOC);

/* Current stock, including Central Godown. */
$stockSql="
SELECT ps.branch_id,ps.qty,
       COALESCE(b.branch_name,'Central Godown') AS branch_name,
       COALESCE(b.branch_code,'GODOWN') AS branch_code,
       p.sku,p.product_name,p.unit,p.purchase_price,p.sale_price
FROM product_stock ps
LEFT JOIN branches b ON b.id=ps.branch_id
JOIN products p ON p.id=ps.product_id
WHERE ps.qty<>0
";
$sp=[];
if($branchId){$stockSql.=' AND ps.branch_id=?';$sp[]=$branchId;}
if($productId){$stockSql.=' AND ps.product_id=?';$sp[]=$productId;}
$stockSql.=' ORDER BY ps.branch_id,branch_name,p.product_name';
$q=$pdo->prepare($stockSql);$q->execute($sp);$stock=$q->fetchAll(PDO::FETCH_ASSOC);

$totalPurchase=0; $totalSales=0;
foreach($rows as $r){
    if($r['txn_type']==='PURCHASE') $totalPurchase+=(float)$r['amount'];
    if($r['txn_type']==='SALE') $totalSales+=(float)$r['amount'];
}

if($export){
    $out=[];
    $out[]=['Report Generated',date('d-m-Y h:i A')];
    $out[]=['Date Range',$from.' to '.$to];
    $out[]=['Purchase Total',number_format($totalPurchase,2,'.','')];
    $out[]=['Sales Total',number_format($totalSales,2,'.','')];
    $out[]=[];
    $out[]=['Date','Type','Location','SKU','Product','Quantity','Amount','Party / Customer','Reference'];

    foreach($rows as $r){
        $out[]=[
            date('d-m-Y',strtotime($r['txn_date'])),
            $r['txn_type'],
            $r['branch_name'].' ('.$r['branch_code'].')',
            $r['sku'],
            $r['product_name'],
            number_format((float)$r['qty'],3,'.',''),
            number_format((float)$r['amount'],2,'.',''),
            $r['party']??'',
            $r['reference']??''
        ];
    }

    $out[]=[];
    $out[]=['CURRENT STOCK','','','','','Quantity','Sale Price','',''];
    foreach($stock as $s){
        $out[]=[
            '',
            'STOCK',
            $s['branch_name'].' ('.$s['branch_code'].')',
            $s['sku'],
            $s['product_name'],
            number_format((float)$s['qty'],3,'.',''),
            number_format((float)$s['sale_price'],2,'.',''),
            '',
            ''
        ];
    }

    product_xlsx_download(
        'agilavetri-product-statement-'.date('Ymd_His'),
        ['Date / Section','Type','Location','SKU','Product','Quantity','Amount','Party / Customer','Reference'],
        $out,
        'AVG STOCK PLUS PRODUCT STATEMENT'
    );
}

$title='Product Statement';
require 'header.php';
?>

<div class="page-head">
  <div>
    <h1>Product Statement</h1>
    <p class="hint">Main Admin report for Product Purchases, Central Godown, Branch Transfers, Branch Sales and Current Stock. This is separate from Collection Reports.</p>
  </div>
</div>

<?php if($msg): ?><div class="alert success"><?=e($msg)?></div><?php endif; ?>
<?php if($err): ?><div class="alert error"><?=e($err)?></div><?php endif; ?>

<section class="panel">
  <form class="filters" method="get">
    <label>From<input type="date" name="from" value="<?=e($from)?>"></label>
    <label>To<input type="date" name="to" value="<?=e($to)?>"></label>
    <label>Branch
      <select name="branch_id">
        <option value="0">All Locations</option>
        <option value="-1" disabled>Central Godown is included in All Locations</option>
        <?php foreach($branches as $b):?>
          <option value="<?=$b['id']?>" <?=$branchId===(int)$b['id']?'selected':''?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option>
        <?php endforeach;?>
      </select>
    </label>
    <label>Product
      <select name="product_id">
        <option value="0">All Products</option>
        <?php foreach($products as $p):?>
          <option value="<?=$p['id']?>" <?=$productId===(int)$p['id']?'selected':''?>><?=e($p['product_name'])?> (<?=e($p['sku'])?>)</option>
        <?php endforeach;?>
      </select>
    </label>
    <button type="submit">Run Statement</button>
    <button type="submit" name="export" value="xlsx">Download Excel</button>
  </form>
</section>

<div class="stats colorful-stats">
  <div class="stat-card stat-blue"><span class="stat-icon">₹</span><div><label>Purchase Total</label><strong><?=product_money($totalPurchase)?></strong></div></div>
  <div class="stat-card stat-green"><span class="stat-icon">₹</span><div><label>Product Sales Total</label><strong><?=product_money($totalSales)?></strong></div></div>
  <div class="stat-card stat-orange"><span class="stat-icon">▥</span><div><label>Stock Lines</label><strong><?=count($stock)?></strong></div></div>
</div>

<section class="panel">
  <h2>Product Transaction Statement</h2>
  <div class="scroll">
    <table>
      <tr><th>Date</th><th>Type</th><th>Location</th><th>SKU</th><th>Product</th><th>Qty</th><th>Amount</th><th>Party / Customer</th><th>Reference</th><th>Action</th></tr>
      <?php foreach($rows as $r):?>
      <tr>
        <td><?=e($r['txn_date'])?></td>
        <td><b><?=e($r['txn_type'])?></b></td>
        <td><?=e($r['branch_name'])?> (<?=e($r['branch_code'])?>)</td>
        <td><?=e($r['sku'])?></td>
        <td><?=e($r['product_name'])?></td>
        <td><?=number_format((float)$r['qty'],3)?></td>
        <td><?=product_money($r['amount'])?></td>
        <td><?=e($r['party']?:'-')?></td>
        <td><?=e($r['reference']?:'-')?></td>
        <td>
          <form method="post" onsubmit="return confirm('Clear this transaction? The selected transaction will be removed and its stock effect will be reversed.');">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="delete_transaction">
            <input type="hidden" name="txn_type" value="<?=e($r['txn_type'])?>">
            <input type="hidden" name="txn_id" value="<?=((int)$r['txn_id'])?>">
            <button type="submit" class="danger-button">Clear</button>
          </form>
        </td>
      </tr>
      <?php endforeach;?>
      <?php if(!$rows):?><tr><td colspan="10">No product transactions found for the selected filters.</td></tr><?php endif;?>
    </table>
  </div>
</section>

<section class="panel">
  <h2>Current Product Stock</h2>
  <div class="scroll">
    <table>
      <tr><th>Location</th><th>SKU</th><th>Product</th><th>Unit</th><th>Quantity</th><th>Purchase Price</th><th>Sale Price</th></tr>
      <?php foreach($stock as $s):?>
      <tr>
        <td><?=e($s['branch_name'])?> (<?=e($s['branch_code'])?>)</td>
        <td><?=e($s['sku'])?></td>
        <td><?=e($s['product_name'])?></td>
        <td><?=e($s['unit'])?></td>
        <td><b><?=number_format((float)$s['qty'],3)?></b></td>
        <td><?=product_money($s['purchase_price'])?></td>
        <td><?=product_money($s['sale_price'])?></td>
      </tr>
      <?php endforeach;?>
      <?php if(!$stock):?><tr><td colspan="7">No current product stock found.</td></tr><?php endif;?>
    </table>
  </div>
</section>

<?php require 'footer.php'; ?>
