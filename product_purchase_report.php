<?php
require_once __DIR__.'/product_common.php';
if(!is_main_admin()){http_response_code(403);exit('Main Admin access required.');}

$from=$_GET['from']??date('Y-m-01');
$to=$_GET['to']??date('Y-m-d');
$productId=(int)($_GET['product_id']??0);
$export=($_GET['export']??'')==='xlsx';

$products=$pdo->query('SELECT id,sku,product_name FROM products ORDER BY product_name')->fetchAll();
$where=['pp.branch_id=0','pp.purchase_date BETWEEN ? AND ?'];
$params=[$from,$to];
if($productId){$where[]='pp.product_id=?';$params[]=$productId;}
$sql="SELECT pp.*,p.sku,p.product_name,p.unit FROM product_purchases pp JOIN products p ON p.id=pp.product_id WHERE ".implode(' AND ',$where).' ORDER BY pp.purchase_date DESC,pp.id DESC';
$q=$pdo->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
$totalQty=0;$totalAmount=0;
foreach($rows as $r){$totalQty+=(float)$r['qty'];$totalAmount+=(float)$r['total_amount'];}

if($export){
  $out=[];
  $out[]=['Report Generated',date('d-m-Y h:i A')];
  $out[]=['Date Range',$from.' to '.$to];
  $out[]=['Total Purchase Quantity',number_format($totalQty,3,'.','')];
  $out[]=['Total Purchase Amount',number_format($totalAmount,2,'.','')];
  $out[]=[];
  $out[]=['Date','SKU','Product','Unit','Quantity','Unit Cost','Total Amount','Supplier','Purchase Reference'];
  foreach($rows as $r){$out[]=[date('d-m-Y',strtotime($r['purchase_date'])),$r['sku'],$r['product_name'],$r['unit'],number_format((float)$r['qty'],3,'.',''),number_format((float)$r['unit_cost'],2,'.',''),number_format((float)$r['total_amount'],2,'.',''),$r['supplier_name']??'',$r['purchase_ref']??''];}
  product_xlsx_download('agilavetri-central-purchases-'.date('Ymd_His'),['Date / Section','SKU','Product','Unit','Quantity','Unit Cost','Total Amount','Supplier','Purchase Reference'],$out,'AVG STOCK PLUS CENTRAL PURCHASE REPORT');
}
$title='Central Purchase Report';require 'header.php';
?>
<div class="page-head"><div><h1>Central Purchase Report</h1><p class="hint">Main Admin report for stock received into Central Godown.</p></div></div>
<section class="panel"><form class="filters" method="get">
<label>From<input type="date" name="from" value="<?=e($from)?>"></label>
<label>To<input type="date" name="to" value="<?=e($to)?>"></label>
<label>Product<select name="product_id"><option value="0">All Products</option><?php foreach($products as $p):?><option value="<?=$p['id']?>" <?=$productId===(int)$p['id']?'selected':''?>><?=e($p['product_name'])?> (<?=e($p['sku'])?>)</option><?php endforeach;?></select></label>
<button type="submit">Run Report</button><button type="submit" name="export" value="xlsx">Download Excel</button>
</form></section>
<div class="stats colorful-stats">
<div class="stat-card stat-blue"><span class="stat-icon">▥</span><div><label>Total Purchase Qty</label><strong><?=number_format($totalQty,3)?></strong></div></div>
<div class="stat-card stat-orange"><span class="stat-icon">₹</span><div><label>Total Purchase Amount</label><strong><?=product_money($totalAmount)?></strong></div></div>
<div class="stat-card stat-green"><span class="stat-icon">▦</span><div><label>Purchase Entries</label><strong><?=count($rows)?></strong></div></div>
</div>
<section class="panel"><h2>Central Purchase History</h2><div class="scroll"><table><tr><th>Date</th><th>SKU</th><th>Product</th><th>Unit</th><th>Qty</th><th>Unit Cost</th><th>Total</th><th>Supplier</th><th>Reference</th></tr>
<?php foreach($rows as $r):?><tr><td><?=e($r['purchase_date'])?></td><td><?=e($r['sku'])?></td><td><b><?=e($r['product_name'])?></b></td><td><?=e($r['unit'])?></td><td><?=number_format((float)$r['qty'],3)?></td><td><?=product_money($r['unit_cost'])?></td><td><?=product_money($r['total_amount'])?></td><td><?=e($r['supplier_name']?:'-')?></td><td><?=e($r['purchase_ref']?:'-')?></td></tr><?php endforeach;?>
<?php if(!$rows):?><tr><td colspan="9">No Central purchases found for the selected period.</td></tr><?php endif;?></table></div></section>
<?php require 'footer.php'; ?>
