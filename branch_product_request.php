<?php
require 'config.php';
login_required();

if (is_main_admin()) {
    header('Location: product_request_admin.php');
    exit;
}

$branchId = current_branch_id();
if ($branchId < 1) {
    http_response_code(403);
    exit('Your account has no branch assigned. Ask Main Admin to assign a branch.');
}

// Safe migration for deployments where the SQL file has not yet been imported.
$pdo->exec("CREATE TABLE IF NOT EXISTS product_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_no VARCHAR(40) NOT NULL,
    branch_id INT NOT NULL,
    requested_by INT NULL,
    status ENUM('pending','approved','partially_approved','rejected','transferred') NOT NULL DEFAULT 'pending',
    request_note VARCHAR(500) NULL,
    reviewed_by INT NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY uq_product_request_no (request_no),
    KEY idx_pr_branch_status (branch_id,status), KEY idx_pr_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE IF NOT EXISTS product_request_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    request_id BIGINT UNSIGNED NOT NULL,
    product_id INT NOT NULL,
    requested_qty DECIMAL(14,3) NOT NULL,
    approved_qty DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    transferred_qty DECIMAL(14,3) NOT NULL DEFAULT 0.000,
    item_status ENUM('pending','approved','partially_approved','rejected','transferred') NOT NULL DEFAULT 'pending',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id), UNIQUE KEY uq_pr_item_product (request_id,product_id),
    KEY idx_pri_request (request_id), KEY idx_pri_product (product_id),
    CONSTRAINT fk_pri_request FOREIGN KEY (request_id) REFERENCES product_requests(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

$msg=''; $err='';

$branchStmt=$pdo->prepare('SELECT id,branch_name,branch_code FROM branches WHERE id=? LIMIT 1');
$branchStmt->execute([$branchId]);
$branch=$branchStmt->fetch();
if (!$branch) { http_response_code(403); exit('Branch not found.'); }

$products=$pdo->query("SELECT p.id,p.sku,p.product_name,p.category,p.unit,p.purchase_price,p.sale_price,
    COALESCE(NULLIF(p.sale_price,0),p.purchase_price) AS request_price,
    COALESCE((SELECT ps.qty FROM product_stock ps WHERE ps.branch_id=0 AND ps.product_id=p.id),0) AS godown_qty
    FROM products p WHERE p.active=1 ORDER BY p.product_name")->fetchAll();

if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf();
    $action=$_POST['action']??'';
    if ($action==='create_request') {
        $productIds=$_POST['product_id']??[];
        $qtys=$_POST['qty']??[];
        $note=trim((string)($_POST['request_note']??''));
        $items=[];
        foreach ((array)$productIds as $i=>$pid) {
            $pid=(int)$pid;
            $qty=(float)($qtys[$i]??0);
            if ($pid>0 && $qty>0) $items[$pid]=($items[$pid]??0)+$qty;
        }
        if (!$items) {
            $err='Please add at least one product and quantity.';
        } else {
            // Minimum branch product request value is ₹1,25,000.
            // Recalculate from the database so browser-side validation cannot be bypassed.
            $minRequestValue = 125000.00;
            $totalRequestValue = 0.00;
            $priceStmt = $pdo->prepare('SELECT id, COALESCE(NULLIF(sale_price,0), purchase_price) AS request_price FROM products WHERE id=? AND active=1 LIMIT 1');
            foreach ($items as $pid => $qty) {
                $priceStmt->execute([$pid]);
                $priceRow = $priceStmt->fetch();
                if (!$priceRow) {
                    $err='Invalid product selected.';
                    break;
                }
                $totalRequestValue += ((float)$priceRow['request_price']) * $qty;
            }
            if (!$err && $totalRequestValue < $minRequestValue) {
                $err='Minimum Product Request Value is ₹1,25,000. Current request value: ₹'.number_format($totalRequestValue,2).'. Please add more products or quantity.';
            }
        }
        if (!$err) {
            try {
                $pdo->beginTransaction();
                $uid=(int)($_SESSION['uid']??0);
                $pdo->prepare("INSERT INTO product_requests (request_no,branch_id,requested_by,request_note) VALUES ('TEMP',?,?,?)")
                    ->execute([$branchId,$uid,$note ?: null]);
                $requestId=(int)$pdo->lastInsertId();
                $requestNo='PR-'.date('Ymd').'-'.str_pad((string)$requestId,5,'0',STR_PAD_LEFT);
                $pdo->prepare('UPDATE product_requests SET request_no=? WHERE id=?')->execute([$requestNo,$requestId]);
                $check=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1 LIMIT 1');
                $ins=$pdo->prepare('INSERT INTO product_request_items (request_id,product_id,requested_qty) VALUES (?,?,?)');
                foreach($items as $pid=>$qty){
                    $check->execute([$pid]);
                    if (!$check->fetchColumn()) throw new RuntimeException('Invalid product selected.');
                    $ins->execute([$requestId,$pid,$qty]);
                }
                $pdo->commit();
                $msg='Product request '.$requestNo.' submitted successfully.';
            } catch(Throwable $e) {
                if($pdo->inTransaction()) $pdo->rollBack();
                $err='Unable to submit request. Please try again.';
                error_log('[AVG STOCK PLUS] product request create: '.$e->getMessage());
            }
        }
    }
}

$requests=$pdo->prepare("SELECT pr.*,u.full_name AS requested_name,
    (SELECT COUNT(*) FROM product_request_items i WHERE i.request_id=pr.id) item_count
    FROM product_requests pr LEFT JOIN users u ON u.id=pr.requested_by
    WHERE pr.branch_id=? ORDER BY pr.id DESC LIMIT 50");
$requests->execute([$branchId]);
$requests=$requests->fetchAll();

$title='Branch Product Request';
require 'header.php';
?>
<style>
.pr-wrap{max-width:1100px;margin:0 auto}.pr-card{background:#fff;border-radius:18px;padding:20px;margin:16px 0;box-shadow:0 8px 25px rgba(15,23,42,.08)}
.pr-title{font-size:26px;font-weight:800;color:#18233a;margin:0}.pr-sub{color:#64748b;margin:6px 0 18px}.branch-badge{display:inline-flex;gap:8px;padding:9px 13px;border-radius:999px;background:#eef6ff;color:#1267c7;font-weight:700}
.pr-table{width:100%;border-collapse:collapse}.pr-table th,.pr-table td{padding:11px;border-bottom:1px solid #e5e7eb;text-align:left}.pr-table th{font-size:13px;color:#64748b}.pr-select{width:100%;padding:11px;border:1px solid #d7deea;border-radius:10px;background:#fff}.pr-qty{width:120px;padding:11px;border:1px solid #d7deea;border-radius:10px}.pr-remove{border:0;background:#fee2e2;color:#b91c1c;border-radius:9px;padding:8px 10px;font-weight:700}.pr-add,.pr-submit{border:0;border-radius:10px;padding:11px 16px;font-weight:800;color:#fff;background:#0b78df}.pr-submit{background:#16a34a}.pr-submit:disabled{background:#94a3b8;cursor:not-allowed}.price-pill{display:block;font-size:12px;color:#0f766e;font-weight:800;margin-top:3px}.pr-note{width:100%;min-height:80px;padding:11px;border:1px solid #d7deea;border-radius:10px;box-sizing:border-box}.pr-alert{padding:12px 14px;border-radius:10px;margin:12px 0}.pr-ok{background:#dcfce7;color:#166534}.pr-err{background:#fee2e2;color:#991b1b}.stock-pill{font-size:12px;color:#475569}.status{display:inline-block;padding:5px 9px;border-radius:999px;font-size:12px;font-weight:800}.pending{background:#fef3c7;color:#92400e}.approved,.transferred{background:#dcfce7;color:#166534}.partially_approved{background:#dbeafe;color:#1d4ed8}.rejected{background:#fee2e2;color:#991b1b}@media(max-width:700px){.pr-table{font-size:13px}.pr-table th:nth-child(3),.pr-table td:nth-child(3){display:none}.pr-qty{width:90px}.pr-card{padding:14px}}
</style>
<div class="pr-wrap">
  <div class="pr-card">
    <h1 class="pr-title">Branch Product Request</h1>
    <p class="pr-sub">Request products from Central Godown for your branch.</p>
    <span class="branch-badge">🏢 <?=e($branch['branch_name'])?> (<?=e($branch['branch_code'])?>)</span>
  </div>
  <?php if($msg): ?><div class="pr-alert pr-ok"><?=e($msg)?></div><?php endif; ?>
  <?php if($err): ?><div class="pr-alert pr-err"><?=e($err)?></div><?php endif; ?>
  <div class="pr-card">
    <h2>Add Products</h2>
    <form method="post" id="requestForm">
      <input type="hidden" name="csrf" value="<?=e(csrf())?>">
      <input type="hidden" name="action" value="create_request">
      <div id="rows"></div>
      <button type="button" class="pr-add" id="addBtn">+ Add Product</button>
      <div id="requestSummary" style="margin-top:18px;padding:14px 16px;border-radius:12px;background:#f8fafc;border:1px solid #dbe4ef">
        <div style="display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">
          <div><b>Minimum Request Value</b><br><span style="font-size:20px;color:#0f172a">₹1,25,000.00</span></div>
          <div style="text-align:right"><b>Current Request Value</b><br><span id="requestTotal" style="font-size:20px;color:#dc2626">₹0.00</span></div>
        </div>
        <div id="requestMessage" style="margin-top:8px;color:#991b1b;font-weight:700">Add products worth at least ₹1,25,000 to submit the request.</div>
      </div>
      <div style="margin-top:18px"><label><b>Request Note (optional)</b></label><textarea class="pr-note" name="request_note" placeholder="Example: Required for branch counter stock"></textarea></div>
      <div style="margin-top:16px"><button class="pr-submit" id="submitBtn" type="submit" disabled>Submit Product Request</button></div>
    </form>
  </div>
  <div class="pr-card">
    <h2>My Branch Requests</h2>
    <div style="overflow:auto"><table class="pr-table"><thead><tr><th>Request No</th><th>Date</th><th>Items</th><th>Status</th><th>Admin Note</th></tr></thead><tbody>
    <?php foreach($requests as $r): ?><tr>
      <td><b><?=e($r['request_no'])?></b></td><td><?=e(date('d-m-Y H:i',strtotime($r['created_at'])))?></td><td><?=e($r['item_count'])?></td>
      <td><span class="status <?=e($r['status'])?>"><?=e(ucwords(str_replace('_',' ',$r['status'])))?></span></td><td><?=e($r['review_note']?:'-')?></td>
    </tr><?php endforeach; ?>
    <?php if(!$requests): ?><tr><td colspan="5">No requests yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  </div>
</div>
<script>
const MIN_REQUEST_VALUE=125000;
const products=<?=json_encode(array_map(fn($p)=>['id'=>(int)$p['id'],'sku'=>$p['sku'],'name'=>$p['product_name'],'category'=>$p['category'],'unit'=>$p['unit'],'price'=>(float)$p['request_price'],'stock'=>(float)$p['godown_qty']],$products),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)?>;
const rows=document.getElementById('rows');
const totalEl=document.getElementById('requestTotal');
const messageEl=document.getElementById('requestMessage');
const submitBtn=document.getElementById('submitBtn');
function money(v){return '₹'+Number(v||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}
function productOptions(){return '<option value="">Select product</option>'+products.map(p=>`<option value="${p.id}">${escapeHtml(p.sku)} - ${escapeHtml(p.name)} (${escapeHtml(p.unit)}) — ${money(p.price)} / ${escapeHtml(p.unit)}</option>`).join('');}
function escapeHtml(s){return String(s).replace(/[&<>'"]/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));}
function calculateTotal(){
  let total=0;
  document.querySelectorAll('.request-row').forEach(row=>{
    const select=row.querySelector('select');
    const qty=parseFloat(row.querySelector('input[name="qty[]"]').value)||0;
    const p=products.find(x=>x.id===Number(select.value));
    if(p && qty>0) total += p.price*qty;
    const rowTotal=row.querySelector('.row-total');
    if(rowTotal) rowTotal.textContent=p&&qty>0 ? `Value: ${money(p.price*qty)}` : '';
  });
  totalEl.textContent=money(total);
  const ok=total>=MIN_REQUEST_VALUE;
  totalEl.style.color=ok?'#15803d':'#dc2626';
  submitBtn.disabled=!ok;
  messageEl.textContent=ok ? 'Minimum request value reached. You can submit the request.' : `Add products worth at least ${money(MIN_REQUEST_VALUE)} to submit the request. Current value: ${money(total)}.`;
  messageEl.style.color=ok?'#166534':'#991b1b';
  return total;
}
function addRow(){const div=document.createElement('div');div.className='request-row';div.style.cssText='display:grid;grid-template-columns:1fr 130px 170px 70px;gap:10px;align-items:end;margin-bottom:12px';div.innerHTML=`<label style="font-weight:700">Product<select class="pr-select" name="product_id[]" required>${productOptions()}</select><span class="stock-pill">Godown stock: <b class="stock">-</b></span><span class="price-pill price">Price: -</span></label><label style="font-weight:700">Quantity<input class="pr-qty" type="number" name="qty[]" min="0.001" step="0.001" required></label><div class="unit-label" style="padding-bottom:11px;color:#64748b"><span class="row-total"></span></div><button type="button" class="pr-remove">Remove</button>`;div.querySelector('select').addEventListener('change',function(){const p=products.find(x=>x.id===Number(this.value));div.querySelector('.stock').textContent=p?`${p.stock} ${p.unit}`:'-';div.querySelector('.unit-label').innerHTML=p?`Unit: ${escapeHtml(p.unit)}<br><span class="row-total"></span>`:'';div.querySelector('.price').textContent=p?`Price: ${money(p.price)} / ${p.unit}`:'Price: -';calculateTotal();});div.querySelector('input[name="qty[]"]').addEventListener('input',calculateTotal);div.querySelector('.pr-remove').addEventListener('click',()=>{div.remove();calculateTotal();});rows.appendChild(div);}
document.getElementById('addBtn').addEventListener('click',addRow);
addRow();
document.getElementById('requestForm').addEventListener('submit',function(e){
  if(calculateTotal() < MIN_REQUEST_VALUE){
    e.preventDefault();
    alert('Minimum Product Request Value is ₹1,25,000. Please add more products or quantity.');
  }
});
</script>
<?php require 'footer.php'; ?>
