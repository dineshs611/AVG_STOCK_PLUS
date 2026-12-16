<?php
require_once __DIR__.'/product_common.php';

if(!product_can_sell() && !is_main_admin()){
    http_response_code(403);
    exit('Product report access is not available for this account.');
}

$isAdmin = is_main_admin();
$from = $_GET['from'] ?? date('Y-m-01');
$to   = $_GET['to'] ?? date('Y-m-d');

if($isAdmin){
    $selectedBranch = (int)($_GET['branch_id'] ?? 0);
} else {
    $selectedBranch = (int)current_branch_id();
    if(!$selectedBranch){
        http_response_code(403);
        exit('No branch is assigned to this account.');
    }
}

$branches = $pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll(PDO::FETCH_ASSOC);

/*
 * Main Admin can clear one product transaction from this report.
 * The existing Billing / Collection / OCR module is not touched.
 */
$msg=''; $err='';
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='clear_transaction'){
    if(!$isAdmin){ http_response_code(403); exit('Only Main Admin can clear product transactions.'); }
    try{
        check_csrf();
        $type = strtoupper(trim((string)($_POST['txn_type']??'')));
        $id   = (int)($_POST['txn_id']??0);
        if($id<1) throw new Exception('Invalid transaction.');
        if(!in_array($type,['PURCHASE','SALE','TRANSFER'],true)) throw new Exception('Invalid transaction type.');

        $pdo->beginTransaction();

        if($type==='PURCHASE'){
            $q=$pdo->prepare('SELECT * FROM product_purchases WHERE id=? AND branch_id=0 FOR UPDATE');
            $q->execute([$id]); $tx=$q->fetch(PDO::FETCH_ASSOC);
            if(!$tx) throw new Exception('Purchase transaction not found.');

            /*
             * Clear must work even when part/all of the purchase quantity has
             * already moved out of Central Godown. Only the quantity that is
             * still physically present in Central Godown is reversed here.
             * Existing transfer/sale records are left untouched so they can
             * be cleared separately with their own Clear buttons.
             */
            $current=max(0.0,(float)product_stock_qty($pdo,0,(int)$tx['product_id']));
            $reverse=min($current,(float)$tx['qty']);
            if($reverse > 0){
                product_change_stock($pdo,0,(int)$tx['product_id'],-$reverse);
            }
            $pdo->prepare('DELETE FROM product_purchases WHERE id=? AND branch_id=0')->execute([$id]);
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
            /*
             * Clear must not fail just because some transferred stock has
             * already been sold/used at the destination. Reverse only the
             * quantity that is still physically available there, then remove
             * the transfer record. Any related sale can be cleared separately.
             */
            $toCurrent=max(0.0,(float)product_stock_qty($pdo,$to,$pid));
            $reverse=min($toCurrent,$qty);
            if($reverse > 0){
                product_change_stock($pdo,$from,$pid,$reverse);
                product_change_stock($pdo,$to,$pid,-$reverse);
            }
            $pdo->prepare('DELETE FROM product_transfers WHERE id=?')->execute([$id]);
            $msg='Transfer transaction cleared successfully.';
        }

        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

function br_report_sales(PDO $pdo,int $branch,string $from,string $to): array {
    if($branch>0){
        $q=$pdo->prepare(
            'SELECT ps.*,p.sku,p.product_name,p.unit,b.branch_name,b.branch_code
             FROM product_sales ps
             JOIN products p ON p.id=ps.product_id
             JOIN branches b ON b.id=ps.branch_id
             WHERE ps.branch_id=? AND ps.sale_date BETWEEN ? AND ?
             ORDER BY ps.sale_date DESC,ps.id DESC'
        );
        $q->execute([$branch,$from,$to]);
    }else{
        $q=$pdo->prepare(
            'SELECT ps.*,p.sku,p.product_name,p.unit,b.branch_name,b.branch_code
             FROM product_sales ps
             JOIN products p ON p.id=ps.product_id
             JOIN branches b ON b.id=ps.branch_id
             WHERE b.active=1 AND ps.sale_date BETWEEN ? AND ?
             ORDER BY ps.sale_date DESC,ps.id DESC'
        );
        $q->execute([$from,$to]);
    }
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function br_report_purchases(PDO $pdo,string $from,string $to): array {
    $q=$pdo->prepare(
        'SELECT pp.*,p.sku,p.product_name,p.unit
         FROM product_purchases pp
         JOIN products p ON p.id=pp.product_id
         WHERE pp.branch_id=0 AND pp.purchase_date BETWEEN ? AND ?
         ORDER BY pp.purchase_date DESC,pp.id DESC'
    );
    $q->execute([$from,$to]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function br_report_transfers(PDO $pdo,int $branch,string $from,string $to): array {
    if($branch>0){
        $q=$pdo->prepare(
            'SELECT t.*,p.sku,p.product_name,p.unit,
                    b1.branch_name AS from_name,b1.branch_code AS from_code,
                    b2.branch_name AS to_name,b2.branch_code AS to_code
             FROM product_transfers t
             JOIN products p ON p.id=t.product_id
             LEFT JOIN branches b1 ON b1.id=t.from_branch_id
             LEFT JOIN branches b2 ON b2.id=t.to_branch_id
             WHERE (t.from_branch_id=? OR t.to_branch_id=?)
               AND t.transfer_date BETWEEN ? AND ?
             ORDER BY t.transfer_date DESC,t.id DESC'
        );
        $q->execute([$branch,$branch,$from,$to]);
    }else{
        $q=$pdo->prepare(
            'SELECT t.*,p.sku,p.product_name,p.unit,
                    b1.branch_name AS from_name,b1.branch_code AS from_code,
                    b2.branch_name AS to_name,b2.branch_code AS to_code
             FROM product_transfers t
             JOIN products p ON p.id=t.product_id
             LEFT JOIN branches b1 ON b1.id=t.from_branch_id
             LEFT JOIN branches b2 ON b2.id=t.to_branch_id
             WHERE t.transfer_date BETWEEN ? AND ?
             ORDER BY t.transfer_date DESC,t.id DESC'
        );
        $q->execute([$from,$to]);
    }
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function br_report_stock(PDO $pdo,int $branch): array {
    if($branch>0){
        $q=$pdo->prepare(
            'SELECT st.*,p.sku,p.product_name,p.category,p.unit,p.purchase_price,p.sale_price,
                    b.branch_name,b.branch_code
             FROM product_stock st
             JOIN products p ON p.id=st.product_id
             JOIN branches b ON b.id=st.branch_id
             WHERE st.branch_id=? AND st.qty<>0
             ORDER BY p.product_name'
        );
        $q->execute([$branch]);
    }else{
        $q=$pdo->query(
            'SELECT st.*,p.sku,p.product_name,p.category,p.unit,p.purchase_price,p.sale_price,
                    b.branch_name,b.branch_code
             FROM product_stock st
             JOIN products p ON p.id=st.product_id
             JOIN branches b ON b.id=st.branch_id
             WHERE st.branch_id>0 AND st.qty<>0
             ORDER BY b.branch_name,p.product_name'
        );
    }
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

$sales     = br_report_sales($pdo,$selectedBranch,$from,$to);
$purchases = $isAdmin ? br_report_purchases($pdo,$from,$to) : [];
$transfers = br_report_transfers($pdo,$selectedBranch,$from,$to);
$stock     = br_report_stock($pdo,$selectedBranch);

$salesTotal=0; $salesQty=0;
foreach($sales as $r){ $salesTotal+=(float)$r['total_amount']; $salesQty+=(float)$r['qty']; }

$purchaseTotal=0; $purchaseQty=0;
foreach($purchases as $r){ $purchaseTotal+=(float)$r['total_amount']; $purchaseQty+=(float)$r['qty']; }

$transferQty=0;
foreach($transfers as $r){ $transferQty+=(float)$r['qty']; }

$stockQty=0; $stockSaleValue=0; $stockCostValue=0;
foreach($stock as $r){
    $stockQty+=(float)$r['qty'];
    $stockSaleValue+=(float)$r['qty']*(float)$r['sale_price'];
    $stockCostValue+=(float)$r['qty']*(float)$r['purchase_price'];
}

$branchLabel='All Active Branches';
if($selectedBranch>0){
    $branchLabel=product_branch_name($pdo,$selectedBranch);
}

/* Separate Excel downloads: SALES / PURCHASES / TRANSFERS / STOCK */
$download=$_GET['download']??'';
if($download==='sales'){
    $rows=[];
    foreach($sales as $r){
        $rows[]=[
            $r['sale_date'],
            ($r['branch_name']??'').' ('.($r['branch_code']??'').')',
            $r['invoice_no'] ?: ($r['sale_ref'] ?: '-'),
            $r['sku'],$r['product_name'],
            number_format((float)$r['qty'],3,'.',''),
            number_format((float)$r['unit_price'],2,'.',''),
            number_format((float)$r['total_amount'],2,'.',''),
            $r['payment_method'] ?: 'Cash',
            $r['customer_name'] ?: '-',
            $r['customer_phone'] ?: '-',
            $r['sale_ref'] ?: '-'
        ];
    }
    product_xlsx_download(
        'agilavetri-sales-report-'.date('Ymd_His'),
        ['Date','Branch','Invoice No','SKU','Product','Quantity','Unit Price','Total Amount','Payment','Customer','Phone','Sale Reference'],
        $rows,
        'AVG STOCK PLUS PRODUCT SALES REPORT'
    );
}

if($download==='purchases' && $isAdmin){
    $rows=[];
    foreach($purchases as $r){
        $rows[]=[
            $r['purchase_date'],'Central Godown',
            $r['sku'],$r['product_name'],$r['unit'],
            number_format((float)$r['qty'],3,'.',''),
            number_format((float)$r['unit_cost'],2,'.',''),
            number_format((float)$r['total_amount'],2,'.',''),
            $r['supplier_name'] ?: '-',
            $r['purchase_ref'] ?: '-'
        ];
    }
    product_xlsx_download(
        'agilavetri-purchase-report-'.date('Ymd_His'),
        ['Date','Location','SKU','Product','Unit','Quantity','Unit Cost','Total Amount','Supplier','Purchase Reference'],
        $rows,
        'AVG STOCK PLUS PRODUCT PURCHASE REPORT'
    );
}

if($download==='transfers'){
    $rows=[];
    foreach($transfers as $r){
        $rows[]=[
            $r['transfer_date'],
            $r['transfer_ref'] ?: '-',
            ($r['from_name']??'Central Godown').' ('.($r['from_code']??'GODOWN').')',
            ($r['to_name']??'-').' ('.($r['to_code']??'').')',
            $r['sku'],$r['product_name'],
            number_format((float)$r['qty'],3,'.',''),
            $r['notes'] ?: '-'
        ];
    }
    product_xlsx_download(
        'agilavetri-transfer-report-'.date('Ymd_His'),
        ['Date','Transfer No / Reference','From','To','SKU','Product','Quantity','Notes'],
        $rows,
        'AVG STOCK PLUS PRODUCT TRANSFER REPORT'
    );
}

if($download==='stock'){
    $rows=[];
    foreach($stock as $r){
        $rows[]=[
            ($r['branch_name']??'-').' ('.($r['branch_code']??'').')',
            $r['sku'],$r['product_name'],$r['category']??'-',$r['unit'],
            number_format((float)$r['qty'],3,'.',''),
            number_format((float)$r['purchase_price'],2,'.',''),
            number_format((float)$r['sale_price'],2,'.',''),
            number_format((float)$r['qty']*(float)$r['purchase_price'],2,'.',''),
            number_format((float)$r['qty']*(float)$r['sale_price'],2,'.','')
        ];
    }
    product_xlsx_download(
        'agilavetri-stock-report-'.date('Ymd_His'),
        ['Branch','SKU','Product','Category','Unit','Current Quantity','Purchase Price','Sale Price','Cost Value','Sale Value'],
        $rows,
        'AVG STOCK PLUS CURRENT STOCK REPORT'
    );
}

$title='Stock & Sales Report';
require 'header.php';
?>
<div class="page-head report-head">
  <div>
    <h1>Stock &amp; Sales Report</h1>
    <p class="hint">Sales, purchases, transfers and current stock are shown as separate reports.</p>
  </div>
  <div class="report-head-actions">
    <a class="button" href="product_sale.php<?=($isAdmin && $selectedBranch>0)?'?branch_id='.$selectedBranch:''?>">Back to Product Sales</a>
    <?php if($isAdmin): ?><a class="button secondary" href="product_statement.php">Full Product Statement</a><?php endif; ?>
  </div>
</div>

<?php if($msg): ?><div class="alert success"><?=e($msg)?></div><?php endif; ?>
<?php if($err): ?><div class="alert error"><?=e($err)?></div><?php endif; ?>

<section class="panel filter-panel">
  <form method="get" class="form-grid">
    <?php if($isAdmin): ?>
      <label>Branch
        <select name="branch_id">
          <option value="0">All Active Branches</option>
          <?php foreach($branches as $b): ?>
            <option value="<?=$b['id']?>" <?=$selectedBranch===(int)$b['id']?'selected':''?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option>
          <?php endforeach; ?>
        </select>
      </label>
    <?php else: ?>
      <label>Branch
        <input value="<?=e($branchLabel)?>" readonly>
      </label>
    <?php endif; ?>
    <label>From Date<input type="date" name="from" value="<?=e($from)?>" required></label>
    <label>To Date<input type="date" name="to" value="<?=e($to)?>" required></label>
    <div class="filter-button"><button class="button" type="submit">Run Report</button></div>
  </form>
</section>

<section class="summary-grid">
  <div class="summary-card blue"><span>Sales Records</span><strong><?=number_format(count($sales))?></strong></div>
  <div class="summary-card green"><span>Total Sales</span><strong><?=product_money($salesTotal)?></strong></div>
  <div class="summary-card orange"><span>Purchase Total</span><strong><?=product_money($purchaseTotal)?></strong></div>
  <div class="summary-card purple"><span>Current Stock</span><strong><?=number_format($stockQty,3)?></strong></div>
</section>

<!-- SALES REPORT -->
<section class="panel report-section">
  <div class="report-title-row">
    <div>
      <h2>1. Sales Report</h2>
      <p class="hint">Only completed product sales for the selected branch/date range.</p>
    </div>
    <a class="button excel-button" href="product_branch_report.php?<?=http_build_query(['branch_id'=>$selectedBranch,'from'=>$from,'to'=>$to,'download'=>'sales'])?>">Download Sales Excel</a>
  </div>
  <div class="mini-stats">
    <span><b>Records:</b> <?=number_format(count($sales))?></span>
    <span><b>Sold Qty:</b> <?=number_format($salesQty,3)?></span>
    <span><b>Total Sales:</b> <?=product_money($salesTotal)?></span>
  </div>
  <div class="scroll">
    <table>
      <thead><tr><th>Date</th><th>Branch</th><th>Invoice</th><th>Product</th><th>SKU</th><th>Qty</th><th>Unit Price</th><th>Total</th><th>Payment</th><th>Customer</th><?php if($isAdmin): ?><th>Action</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach($sales as $r): ?>
        <tr>
          <td><?=e($r['sale_date'])?></td>
          <td><?=e(($r['branch_name']??'-').' ('.($r['branch_code']??'').')')?></td>
          <td><?=e($r['invoice_no'] ?: ($r['sale_ref'] ?: '-'))?></td>
          <td><b><?=e($r['product_name'])?></b></td>
          <td><?=e($r['sku'])?></td>
          <td><?=number_format((float)$r['qty'],3)?></td>
          <td><?=product_money($r['unit_price'])?></td>
          <td><b><?=product_money($r['total_amount'])?></b></td>
          <td><?=e($r['payment_method'] ?: 'Cash')?></td>
          <td><?=e($r['customer_name'] ?: '-')?></td>
          <?php if($isAdmin): ?>
          <td>
            <form method="post" onsubmit="return confirm('Clear this SALE transaction? Stock will be restored to the branch.');">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="action" value="clear_transaction">
              <input type="hidden" name="txn_type" value="SALE">
              <input type="hidden" name="txn_id" value="<?=$r['id']?>">
              <button class="small-danger" type="submit">Clear</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if(!$sales): ?><tr><td colspan="<?=$isAdmin?11:10?>">No sales found for the selected filters.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- PURCHASE REPORT -->
<?php if($isAdmin): ?>
<section class="panel report-section">
  <div class="report-title-row">
    <div>
      <h2>2. Purchase Report</h2>
      <p class="hint">Central Godown purchases only. Each purchase is listed once by its transaction ID.</p>
    </div>
    <a class="button excel-button" href="product_branch_report.php?<?=http_build_query(['branch_id'=>$selectedBranch,'from'=>$from,'to'=>$to,'download'=>'purchases'])?>">Download Purchase Excel</a>
  </div>
  <div class="mini-stats">
    <span><b>Purchase Records:</b> <?=number_format(count($purchases))?></span>
    <span><b>Purchased Qty:</b> <?=number_format($purchaseQty,3)?></span>
    <span><b>Purchase Total:</b> <?=product_money($purchaseTotal)?></span>
  </div>
  <div class="scroll">
    <table>
      <thead><tr><th>ID</th><th>Date</th><th>Location</th><th>Product</th><th>SKU</th><th>Qty</th><th>Unit Cost</th><th>Total</th><th>Supplier</th><th>Reference</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach($purchases as $r): ?>
        <tr>
          <td>#<?=((int)$r['id'])?></td>
          <td><?=e($r['purchase_date'])?></td>
          <td>Central Godown</td>
          <td><b><?=e($r['product_name'])?></b></td>
          <td><?=e($r['sku'])?></td>
          <td><?=number_format((float)$r['qty'],3)?></td>
          <td><?=product_money($r['unit_cost'])?></td>
          <td><b><?=product_money($r['total_amount'])?></b></td>
          <td><?=e($r['supplier_name'] ?: '-')?></td>
          <td><?=e($r['purchase_ref'] ?: '-')?></td>
          <td>
            <form method="post" onsubmit="return confirm('Clear purchase #<?=$r['id']?>? The purchased quantity will be removed from Central Godown stock.');">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="action" value="clear_transaction">
              <input type="hidden" name="txn_type" value="PURCHASE">
              <input type="hidden" name="txn_id" value="<?=$r['id']?>">
              <button class="small-danger" type="submit">Clear</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if(!$purchases): ?><tr><td colspan="11">No purchases found for the selected date range.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>
<?php endif; ?>

<!-- TRANSFER REPORT -->
<section class="panel report-section">
  <div class="report-title-row">
    <div>
      <h2>3. Stock Transfer Report</h2>
      <p class="hint">Central-to-branch and branch-to-branch stock transfers for the selected branch.</p>
    </div>
    <a class="button excel-button" href="product_branch_report.php?<?=http_build_query(['branch_id'=>$selectedBranch,'from'=>$from,'to'=>$to,'download'=>'transfers'])?>">Download Transfer Excel</a>
  </div>
  <div class="mini-stats"><span><b>Transfer Records:</b> <?=number_format(count($transfers))?></span><span><b>Total Transfer Qty:</b> <?=number_format($transferQty,3)?></span></div>
  <div class="scroll">
    <table>
      <thead><tr><th>Date</th><th>Transfer Ref</th><th>From</th><th>To</th><th>Product</th><th>SKU</th><th>Qty</th><th>Notes</th><?php if($isAdmin): ?><th>Action</th><?php endif; ?></tr></thead>
      <tbody>
      <?php foreach($transfers as $r): ?>
        <tr>
          <td><?=e($r['transfer_date'])?></td>
          <td><?=e($r['transfer_ref'] ?: '-')?></td>
          <td><?=e(($r['from_name']??'Central Godown').' ('.($r['from_code']??'GODOWN').')')?></td>
          <td><?=e(($r['to_name']??'-').' ('.($r['to_code']??'').')')?></td>
          <td><b><?=e($r['product_name'])?></b></td>
          <td><?=e($r['sku'])?></td>
          <td><?=number_format((float)$r['qty'],3)?></td>
          <td><?=e($r['notes'] ?: '-')?></td>
          <?php if($isAdmin): ?>
          <td>
            <form method="post" onsubmit="return confirm('Clear this TRANSFER? Stock quantities will be reversed.');">
              <input type="hidden" name="csrf" value="<?=e(csrf())?>">
              <input type="hidden" name="action" value="clear_transaction">
              <input type="hidden" name="txn_type" value="TRANSFER">
              <input type="hidden" name="txn_id" value="<?=$r['id']?>">
              <button class="small-danger" type="submit">Clear</button>
            </form>
          </td>
          <?php endif; ?>
        </tr>
      <?php endforeach; ?>
      <?php if(!$transfers): ?><tr><td colspan="<?=$isAdmin?9:8?>">No transfers found for the selected filters.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<!-- STOCK REPORT -->
<section class="panel report-section">
  <div class="report-title-row">
    <div>
      <h2>4. Current Stock Report</h2>
      <p class="hint">Current stock is separate from sales and purchase transactions.</p>
    </div>
    <a class="button excel-button" href="product_branch_report.php?<?=http_build_query(['branch_id'=>$selectedBranch,'from'=>$from,'to'=>$to,'download'=>'stock'])?>">Download Stock Excel</a>
  </div>
  <div class="mini-stats">
    <span><b>Stock Qty:</b> <?=number_format($stockQty,3)?></span>
    <span><b>Cost Value:</b> <?=product_money($stockCostValue)?></span>
    <span><b>Sale Value:</b> <?=product_money($stockSaleValue)?></span>
  </div>
  <div class="scroll">
    <table>
      <thead><tr><th>Branch</th><th>SKU</th><th>Product</th><th>Category</th><th>Unit</th><th>Current Qty</th><th>Purchase Price</th><th>Sale Price</th><th>Cost Value</th><th>Sale Value</th></tr></thead>
      <tbody>
      <?php foreach($stock as $r): ?>
        <tr>
          <td><?=e(($r['branch_name']??'-').' ('.($r['branch_code']??'').')')?></td>
          <td><?=e($r['sku'])?></td>
          <td><b><?=e($r['product_name'])?></b></td>
          <td><?=e($r['category'] ?: '-')?></td>
          <td><?=e($r['unit'])?></td>
          <td><b><?=number_format((float)$r['qty'],3)?></b></td>
          <td><?=product_money($r['purchase_price'])?></td>
          <td><?=product_money($r['sale_price'])?></td>
          <td><?=product_money((float)$r['qty']*(float)$r['purchase_price'])?></td>
          <td><?=product_money((float)$r['qty']*(float)$r['sale_price'])?></td>
        </tr>
      <?php endforeach; ?>
      <?php if(!$stock): ?><tr><td colspan="10">No current stock found for the selected branch.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</section>

<style>
.report-head{display:flex;justify-content:space-between;gap:16px;align-items:flex-start}
.report-head-actions{display:flex;gap:8px;flex-wrap:wrap}
.report-head-actions .secondary{background:#475569}
.filter-panel{margin-bottom:16px}
.filter-button{align-self:end}
.summary-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin:16px 0}
.summary-card{padding:18px;border-radius:14px;border:1px solid #dbe5f2;background:#fff;box-shadow:0 7px 20px rgba(15,23,42,.06)}
.summary-card span{display:block;font-weight:700;color:#64748b;font-size:13px;margin-bottom:7px}
.summary-card strong{font-size:24px;color:#172554}
.summary-card.blue{background:#eff6ff}.summary-card.green{background:#f0fdf4}.summary-card.orange{background:#fff7ed}.summary-card.purple{background:#faf5ff}
.report-section{margin-top:18px}
.report-title-row{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;flex-wrap:wrap}
.report-title-row h2{margin:0 0 5px}
.excel-button{white-space:nowrap}
.mini-stats{display:flex;gap:18px;flex-wrap:wrap;margin:12px 0;padding:11px 13px;border-radius:10px;background:#f8fafc;color:#334155}
.small-danger{border:0;border-radius:7px;padding:7px 10px;background:#dc2626;color:#fff;font-weight:700;cursor:pointer}
.small-danger:hover{background:#b91c1c}
@media(max-width:900px){.summary-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:560px){.summary-grid{grid-template-columns:1fr}.report-head{flex-direction:column}.report-head-actions{width:100%}}
</style>

<?php require 'footer.php'; ?>
