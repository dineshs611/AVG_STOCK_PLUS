<?php
require_once __DIR__.'/product_common.php';
if(!product_can_sell()){http_response_code(403);exit('Product Sales access is not available for this account.');}

$id=(int)($_GET['id']??0);
if($id<1){http_response_code(400);exit('Invalid product bill.');}

$q=$pdo->prepare(
    'SELECT ps.*, p.sku,p.product_name,p.category,p.unit,p.purchase_price,p.sale_price,
            b.branch_name,b.branch_code
     FROM product_sales ps
     JOIN products p ON p.id=ps.product_id
     JOIN branches b ON b.id=ps.branch_id
     WHERE ps.id=? LIMIT 1'
);
$q->execute([$id]);
$sale=$q->fetch();
if(!$sale){http_response_code(404);exit('Product bill not found.');}

// Enforce the same branch access rules used by Product Sales.
$scope=product_branch_scope($pdo);
if(!is_main_admin() && !in_array((int)$sale['branch_id'],$scope,true)){
    http_response_code(403);exit('You do not have access to this product bill.');
}

$invoice=$sale['invoice_no'] ?: ($sale['sale_ref'] ?: ('PS/'.$sale['branch_code'].'/'.str_pad((string)$sale['id'],5,'0',STR_PAD_LEFT)));
$qty=(float)$sale['qty'];
$unitPrice=(float)$sale['unit_price'];
$total=(float)$sale['total_amount'];
$logo='assets/agilavetri-logo.png';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?=e($invoice)?> - Product Bill</title>
<style>
*{box-sizing:border-box}
body{margin:0;background:#eef3fb;color:#17233b;font-family:Arial,Helvetica,sans-serif}
.toolbar{max-width:900px;margin:18px auto 0;display:flex;gap:10px;justify-content:flex-end}
.btn{border:0;border-radius:8px;padding:10px 16px;font-weight:700;cursor:pointer;text-decoration:none;display:inline-block;background:#1476d4;color:#fff}
.btn.secondary{background:#334155}
.bill{width:210mm;min-height:297mm;margin:14px auto 30px;background:#fff;padding:18mm 16mm;box-shadow:0 8px 30px rgba(15,23,42,.12)}
.header{position:relative;text-align:center;border-bottom:3px solid #1769aa;padding-bottom:18px}.brand{display:flex;flex-direction:column;align-items:center;justify-content:center}.logo{width:105px;height:auto;object-fit:contain;margin-bottom:8px}.company h1{margin:0;font-size:27px;letter-spacing:.6px;color:#123a78}.company p{margin:5px 0 0;color:#64748b;font-size:13px;font-weight:600}.invoice{margin-top:14px;text-align:center}.invoice h2{display:inline-block;margin:0 0 8px;padding:6px 18px;border:1px solid #1769aa;border-radius:20px;font-size:18px;color:#1769aa;letter-spacing:.8px}.invoice div{font-size:12px;margin:3px 0;color:#475569}
.meta{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin:22px 0}.box{border:1px solid #dbe3ef;border-radius:10px;padding:12px 14px;background:#fbfdff}.label{font-size:10px;color:#64748b;text-transform:uppercase;letter-spacing:.7px;font-weight:700}.value{font-weight:700;margin-top:5px;color:#17233b}
table{width:100%;border-collapse:collapse;margin-top:18px;border:1px solid #dbe3ef;border-radius:8px;overflow:hidden}th{background:#123a78;color:#fff;text-align:left;font-size:11px;padding:11px;border-bottom:1px solid #123a78;letter-spacing:.2px}td{padding:12px 11px;border-bottom:1px solid #e2e8f0;font-size:13px}.num{text-align:right}tbody tr:last-child td{border-bottom:0}
.total-wrap{display:flex;justify-content:flex-end;margin-top:20px}.totals{width:330px}.row{display:flex;justify-content:space-between;padding:7px 0;font-size:13px;color:#475569}.grand{border-top:2px solid #1769aa;margin-top:5px;padding-top:11px;font-size:20px;font-weight:800;color:#17233b}
.signature{margin-top:55px;text-align:right;font-size:11px;color:#475569}.signature span{display:inline-block;border-top:1px solid #64748b;padding-top:7px;min-width:180px}.footer{margin-top:48px;padding-top:14px;border-top:1px dashed #cbd5e1;text-align:center;color:#64748b;font-size:11px;line-height:1.6}
@media print{body{background:#fff}.toolbar{display:none}.bill{margin:0;width:210mm;min-height:297mm;box-shadow:none;padding:12mm}.footer{margin-top:35px}}
@media(max-width:700px){.bill{width:100%;margin:0;padding:20px}.meta{grid-template-columns:1fr}.toolbar{padding:0 12px}.toolbar .btn{flex:1;text-align:center}.logo{width:90px}.company h1{font-size:22px}}
</style>
</head>
<body>
<div class="toolbar">
  <button class="btn" onclick="window.print()">Print Bill</button>
  <a class="btn secondary" href="product_sale.php<?=is_main_admin()?'?branch_id='.(int)$sale['branch_id']:''?>">Back to Product Sales</a>
</div>

<div class="bill">
  <div class="header">
    <div class="brand">
      <img class="logo" src="<?=e($logo)?>" alt="AVG STOCK PLUS">
      <div class="company">
        <h1>AVG STOCK PLUS</h1>
        <p>Product Sales &amp; Billing</p>
      </div>
      <div class="invoice">
        <h2>PRODUCT BILL</h2>
        <div><b>Invoice:</b> <?=e($invoice)?> &nbsp;&nbsp; <b>Date:</b> <?=e(date('d-m-Y',strtotime($sale['sale_date'])))?></div>
      </div>
    </div>
  </div>

  <div class="meta">
    <div class="box"><div class="label">Branch</div><div class="value"><?=e($sale['branch_name'])?> (<?=e($sale['branch_code'])?>)</div></div>
    <div class="box"><div class="label">Customer Name</div><div class="value"><?=e($sale['customer_name']?:'Walk-in Customer')?></div></div>
    <div class="box"><div class="label">Customer Phone</div><div class="value"><?=e($sale['customer_phone']?:'-')?></div></div>
    <div class="box"><div class="label">Customer Address</div><div class="value" style="font-weight:600;line-height:1.5;white-space:pre-wrap"><?=e($sale['customer_address']?:'-')?></div></div>
  </div>

  <table>
    <thead><tr><th>#</th><th>Product</th><th>SKU</th><th>Unit</th><th class="num">Qty</th><th class="num">Unit Price</th><th class="num">Amount</th></tr></thead>
    <tbody>
      <tr>
        <td>1</td><td><b><?=e($sale['product_name'])?></b><?=!empty($sale['category'])?'<br><small>'.e($sale['category']).'</small>':''?></td>
        <td><?=e($sale['sku'])?></td><td><?=e($sale['unit'])?></td>
        <td class="num"><?=number_format($qty,3)?></td>
        <td class="num">₹<?=number_format($unitPrice,2)?></td>
        <td class="num"><b>₹<?=number_format($total,2)?></b></td>
      </tr>
    </tbody>
  </table>

  <div class="total-wrap">
    <div class="totals">
      <div class="row"><span>Payment Method</span><b><?=e($sale['payment_method']??'Cash')?></b></div>
      <?php if(!empty($sale['sale_ref'])): ?><div class="row"><span>Customer Ref</span><b><?=e($sale['sale_ref'])?></b></div><?php endif; ?>
      <div class="row grand"><span>Grand Total</span><span>₹<?=number_format($total,2)?></span></div>
    </div>
  </div>

  <div class="signature"><span>Authorized Signature</span></div>
  <div class="footer">Thank you for your purchase.<br>AVG STOCK PLUS • People | Growth | Trust</div>
</div>
</body>
</html>
