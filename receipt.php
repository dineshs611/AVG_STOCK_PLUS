<?php
require_once __DIR__ . '/config.php'; login_required();
$id=(int)($_GET['id']??0);
$s=$pdo->prepare('SELECT p.*,gc.card_number,cp.full_name AS cp_name,abm.full_name AS abm_name,c.customer_code,c.customer_name,c.phone,sc.scheme_name,u.full_name,b.branch_name,b.branch_code FROM payments p JOIN customers c ON c.id=p.customer_id JOIN schemes sc ON sc.id=p.scheme_id LEFT JOIN users u ON u.id=p.received_by LEFT JOIN users cp ON cp.id=p.collection_person_id LEFT JOIN users abm ON abm.id=p.reporting_abm_user_id JOIN branches b ON b.id=p.branch_id LEFT JOIN gold_monthly_cards gc ON gc.id=p.gold_card_id WHERE p.id=?');
$s->execute([$id]); $r=$s->fetch();
try { $pdo->exec("CREATE TABLE IF NOT EXISTS payment_proofs (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, payment_id INT NOT NULL, amount DECIMAL(12,2) NOT NULL, method VARCHAR(20) NOT NULL, reference_no VARCHAR(120) NULL, proof_path VARCHAR(255) NULL, created_by INT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_payment_proofs_reference (reference_no), KEY idx_payment_proofs_payment (payment_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); $proofStmt=$pdo->prepare('SELECT * FROM payment_proofs WHERE payment_id=? ORDER BY id'); $proofStmt->execute([$id]); $paymentProofs=$proofStmt->fetchAll(PDO::FETCH_ASSOC); } catch(Throwable $proofError) { $paymentProofs=[]; }
if(!$r) exit('Receipt not found');
$isSplitPayment = ((float)($r['cash_component_amount'] ?? 0) > 0 || (float)($r['cash_pending_amount'] ?? 0) > 0 || ((float)($r['total_bill_amount'] ?? 0) > (float)($r['amount'] ?? 0)));
$totalBillDisplay = (float)($r['total_bill_amount'] ?? 0) > 0 ? (float)$r['total_bill_amount'] : (float)$r['amount'];
$cashPendingDisplay = max(0,(float)($r['cash_pending_amount'] ?? 0));
$cashComponentDisplay = max(0,(float)($r['cash_component_amount'] ?? 0));
$electronicComponentDisplay = max(0,(float)($r['electronic_component_amount'] ?? 0));
if($electronicComponentDisplay<=0 && !$isSplitPayment && strtolower(trim((string)($r['method'] ?? '')))!=='cash') $electronicComponentDisplay=(float)$r['amount'];
$paidDisplay = (float)$r['amount'];
$balanceAfterComponents = max(0, $totalBillDisplay - $electronicComponentDisplay - (($isSplitPayment && strtolower((string)($r['cash_status'] ?? 'none'))==='approved') ? $cashComponentDisplay : 0));
$methodDisplay = $isSplitPayment ? ((string)($r['method'] ?? 'Bank').' + Cash') : (string)($r['method'] ?? '');
// A Cash bill is treated as approved only when Main Admin approval metadata exists.
// This prevents legacy/default 'approved' values from falsely showing approval on a new receipt.
$receiptStatus = strtolower(trim((string)($r['payment_status'] ?? 'pending')));
if ($isSplitPayment && $cashPendingDisplay > 0) {
    $receiptStatus = strtolower(trim((string)($r['cash_status'] ?? 'pending')));
    if ($receiptStatus === '' || $receiptStatus === 'none') $receiptStatus = 'pending';
} elseif (strtolower(trim((string)($r['method'] ?? ''))) === 'cash' &&
    ($receiptStatus !== 'approved' || empty($r['approved_by']) || empty($r['approved_at']))) {
    $receiptStatus = 'pending';
}
$isBranchAdmin=(($_SESSION['role']??'')==='branch_admin');
if(!is_main_admin() && (int)$r['branch_id']!==current_branch_id()) { http_response_code(403); exit('Access denied: this receipt belongs to another branch.'); }
$canManageBill=(is_main_admin() || ($isBranchAdmin && (int)$r['branch_id']===current_branch_id()));
// Display the short branch code in receipts (e.g. AVGTPT -> TPT).
$shortBranchCode=preg_replace('/^AVG/i','',(string)$r['branch_code']);
$displayReceiptNo=(string)$r['receipt_no'];
if (preg_match('/^AVG\/[^\/]+\/(\d+)$/',(string)$r['receipt_no'],$receiptMatch)) { $displayReceiptNo='AVG/'.$shortBranchCode.'/'.$receiptMatch[1]; }
// WhatsApp sharing: prepare a message for the customer's registered phone. The PDF itself must be attached by the user after saving it from Print / Save PDF.
$waPhone = preg_replace('/\D+/', '', (string)($r['phone'] ?? ''));
if (strlen($waPhone) === 10) { $waPhone = '91'.$waPhone; }
elseif (strlen($waPhone) === 11 && substr($waPhone, 0, 1) === '0') { $waPhone = '91'.substr($waPhone, 1); }
$waPhoneValid = (strlen($waPhone) >= 10 && strlen($waPhone) <= 15);
$waMessage = "Dear {$r['customer_name']},\nPlease find your payment receipt details from AVG STOCK PLUS.\nReceipt No: {$displayReceiptNo}\nBranch: {$r['branch_name']} ({$r['branch_code']})\nAmount: INR ".number_format((float)$r['amount'], 2, '.', ',')."\nPlease see the attached PDF receipt. Thank you.";
$title='Receipt'; require 'header.php';
?>
<style>
/* Receipt-only refinements: leave the rest of the billing website unchanged. */
.receipt-premium {
    position: relative;
    isolation: isolate;
    overflow: hidden;
    margin: 24px auto;
    width: min(100% - 32px, 820px);
    box-sizing: border-box;
    /* Center the receipt in the usable workspace beside the fixed sidebar. */
    left: clamp(0px, 6vw, 100px);
    background: #fff;
}
.receipt-premium::before {
    content: "";
    position: absolute;
    z-index: -1;
    pointer-events: none;
    inset: 0;
    background-image: url("assets/agilavetri-logo.png");
    background-repeat: no-repeat;
    background-position: center center;
    background-size: 290px auto;
    opacity: .075;
}
.receipt-premium > * {
    position: relative;
    z-index: 1;
}
.receipt-premium .receipt-brandbar {
    align-items: center;
}
.receipt-premium .receipt-brand {
    align-items: center;
}
@media print {
    @page { size: A4 portrait; margin: 6mm; }
    html, body, .app-shell, .app-body, .app-main, main {
        background: #fff !important; color: #000 !important;
        margin: 0 !important; padding: 0 !important; width: 100% !important;
        max-width: none !important; min-height: 0 !important; height: auto !important;
        overflow: visible !important;
    }
    .toolbar, header, nav, aside, footer, .sidebar, .topbar,
    .success, .no-print { display: none !important; }
    .receipt-premium {
        width: 100% !important; max-width: none !important;
        margin: 0 !important; left: 0 !important; padding: 4mm !important;
        box-sizing: border-box !important; border: 1px solid #222 !important;
        border-radius: 0 !important; box-shadow: none !important;
        color: #000 !important; background: #fff !important;
        font-size: 8.5pt !important; line-height: 1.2 !important;
        overflow: visible !important; page-break-inside: avoid !important;
        break-inside: avoid-page !important;
    }
    /* Compact, horizontal brand header saves vertical space for a one-page A4 receipt. */
    .receipt-premium .receipt-brandbar {
        display: flex !important; flex-direction: row !important;
        justify-content: space-between !important; align-items: center !important;
        gap: 5mm !important; margin: 0 -4mm !important;
        padding: 3mm 4mm !important; text-align: left !important;
        background: #fff !important; color: #000 !important;
        border-bottom: 1px solid #444 !important; box-shadow: none !important;
    }
    .receipt-premium .receipt-brand {
        display: flex !important; flex-direction: row !important;
        width: auto !important; gap: 3mm !important; text-align: left !important;
    }
    .receipt-premium .receipt-brand img {
        width: 16mm !important; height: 16mm !important; padding: 1mm !important;
        border: 1px solid #777 !important; border-radius: 2mm !important;
        filter: grayscale(1) contrast(1.15) !important; background: #fff !important;
    }
    .receipt-premium .receipt-brand>div { text-align: left !important; }
    .receipt-premium .receipt-company { font-size: 15pt !important; line-height: 1.1 !important; white-space: normal !important; color: #000 !important; }
    .receipt-premium .receipt-company span, .receipt-premium .receipt-tagline,
    .receipt-premium .receipt-system, .receipt-premium .receipt-type,
    .receipt-premium .receipt-type strong { color: #000 !important; }
    .receipt-premium .receipt-tagline { font-size: 7pt !important; letter-spacing: .7px !important; margin-top: 1mm !important; }
    .receipt-premium .receipt-system { font-size: 7.5pt !important; margin-top: 1mm !important; }
    .receipt-premium .receipt-type { width: auto !important; text-align: right !important; }
    .receipt-premium .receipt-type span { font-size: 6.5pt !important; padding: 1mm 2mm !important; margin-bottom: 1mm !important; color: #000 !important; background: #fff !important; border: 1px solid #555 !important; }
    .receipt-premium .receipt-type strong { font-size: 11pt !important; line-height: 1.1 !important; }
    .receipt-premium .receipt-colorline { height: 0 !important; margin: 0 -4mm !important; border-top: 2px solid #000 !important; background: #fff !important; }
    .receipt-premium .receipt-meta { grid-template-columns: 1fr 1fr 1fr !important; gap: 3mm !important; padding: 3mm 0 !important; }
    .receipt-premium .receipt-meta small, .receipt-premium .receipt-detail-grid small,
    .receipt-premium .receipt-payment-grid small, .receipt-premium .receipt-amount small {
        font-size: 7pt !important; margin-bottom: 1mm !important; color: #333 !important;
    }
    .receipt-premium .receipt-meta strong, .receipt-premium .receipt-detail-grid strong,
    .receipt-premium .receipt-payment-grid strong { font-size: 8pt !important; color: #000 !important; overflow-wrap: anywhere !important; }
    .receipt-premium .receipt-section-title { margin: 3mm 0 1.5mm !important; gap: 2mm !important; font-size: 8.5pt !important; color: #000 !important; }
    .receipt-premium .receipt-section-title span { width: 6mm !important; height: 6mm !important; border: 1px solid #555 !important; border-radius: 1mm !important; font-size: 7pt !important; background: #fff !important; color: #000 !important; }
    .receipt-premium .receipt-detail-grid { grid-template-columns: 1fr 1.5fr 1fr 1.2fr !important; gap: 2mm !important; padding: 3mm !important; border: 1px solid #aaa !important; border-radius: 2mm !important; background: #fff !important; }
    .receipt-premium .receipt-payment-grid { grid-template-columns: 1fr 1fr !important; gap: 2mm 4mm !important; padding: 3mm !important; border: 1px solid #aaa !important; border-radius: 2mm !important; background: #fff !important; }
    .receipt-premium .receipt-amount { margin-top: 3mm !important; padding: 3mm 4mm !important; border: 1px solid #555 !important; border-radius: 2mm !important; background: #fff !important; color: #000 !important; box-shadow: none !important; }
    .receipt-premium .receipt-amount span { font-size: 7pt !important; color: #222 !important; }
    .receipt-premium .receipt-amount>strong { font-size: 16pt !important; color: #000 !important; }
    .receipt-premium .receipt-notes { margin-top: 2mm !important; padding: 2mm 3mm !important; border: 1px solid #aaa !important; border-left: 2px solid #222 !important; border-radius: 1mm !important; background: #fff !important; color: #000 !important; font-size: 8pt !important; }
    .receipt-premium .receipt-signatures { margin-top: 7mm !important; gap: 8mm !important; }
    .receipt-premium .receipt-signatures>div { gap: 1mm !important; font-size: 8pt !important; color: #000 !important; }
    .receipt-premium .receipt-signatures strong { font-size: 8pt !important; color: #000 !important; }
    .receipt-premium .signature-line { width: 45mm !important; margin-top: 4mm !important; margin-bottom: 1mm !important; border-color: #555 !important; }
    .receipt-premium .receipt-thanks { margin-top: 4mm !important; font-size: 9pt !important; color: #000 !important; }
    .receipt-premium .receipt-legal { margin-top: 2mm !important; font-size: 7pt !important; line-height: 1.2 !important; color: #222 !important; }
    .receipt-premium::before { background-size: 55mm auto !important; opacity: .035 !important; filter: grayscale(1) !important; }
    .receipt-premium * { text-shadow: none !important; -webkit-print-color-adjust: economy !important; print-color-adjust: economy !important; }
    a { color: #000 !important; text-decoration: none !important; }
}
</style>
<div class="toolbar"><button onclick="window.print()">Print / Save PDF</button><?php if($waPhoneValid): ?><button type="button" id="whatsappPdfShare" class="whatsapp-share" style="background:#128c7e" data-phone="<?=e($waPhone)?>" data-message="<?=e($waMessage)?>">Share PDF to WhatsApp</button><?php else: ?><button type="button" disabled title="Customer phone number is missing or invalid">WhatsApp PDF Receipt (No valid phone)</button><?php endif; ?><?php if($canManageBill): ?><a class="button" href="edit_payment.php?id=<?=$id?>">Edit Bill</a><form method="post" action="delete_payment.php" class="inline-form" onsubmit="return confirm('Delete receipt <?=e($displayReceiptNo)?> permanently? This cannot be undone.');"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="id" value="<?=$id?>"><button type="submit" style="background:#d92343">Delete Bill</button></form><?php endif; ?><a class="button" href="payment.php">New Payment</a></div>
<p class="no-print" style="max-width:820px;margin:8px auto;color:#53627a;font-size:13px">Tap <strong>Share PDF to WhatsApp</strong> to generate this receipt as a PDF and open your phone's share menu. Choose WhatsApp, then select the customer chat and send the attached PDF. If file sharing is not supported, the PDF will download and WhatsApp will open with the prepared message.</p>
<?php if(isset($_GET['updated'])): ?><p class="success">Bill details updated successfully.</p><?php endif; ?>
<?php if($receiptStatus === 'pending' || $receiptStatus === 'verified'): ?><p class="error" style="max-width:820px;margin:12px auto;background:#fff7d6;border:1px solid #f2cf63;color:#815400;padding:14px;border-radius:10px"><strong>PAYMENT PENDING:</strong> Cash deposit is awaiting Main Admin verification. This receipt is not yet approved.</p><?php elseif($receiptStatus === 'approved' && ($r['method'] ?? '') === 'Cash'): ?><p class="success" style="max-width:820px;margin:12px auto">Cash deposit approved by Main Admin.</p><?php endif; ?>
<section class="receipt receipt-premium">
  <div class="receipt-brandbar">
    <div class="receipt-brand">
      <img src="assets/agilavetri-logo.png" alt="AVG STOCK PLUS logo">
      <div><div class="receipt-company">AVG STOCK PLUS</div><div class="receipt-tagline">PEOPLE&nbsp; | &nbsp;GROWTH&nbsp; | &nbsp;TRUST</div><div class="receipt-system">Branch Billing &amp; Collection System</div></div>
    </div>
    <div class="receipt-type"><span>OFFICIAL</span><strong>PAYMENT<br>RECEIPT</strong></div>
  </div>
  <div class="receipt-colorline"></div>
  <div class="receipt-meta"><div><small>BRANCH</small><strong><?=e($r['branch_name'])?> (<?=e($r['branch_code'])?>)</strong></div><div><small>RECEIPT NUMBER</small><strong><?=e($displayReceiptNo)?></strong></div><div><small>BILL / PAYMENT DATE</small><strong><?=e(!empty($r['bill_date']) ? date('Y-m-d', strtotime($r['bill_date'])) : $r['paid_at'])?></strong></div></div>
  <div class="receipt-section-title"><span>01</span> CUSTOMER DETAILS</div>
  <div class="receipt-detail-grid"><div><small>Customer ID</small><strong><?=e(customer_display_code($r['customer_id']))?></strong></div><div><small>Customer Name</small><strong><?=e($r['customer_name'])?></strong></div><div><small>Phone Number</small><strong><?=e($r['phone'])?></strong></div><div><small>Scheme</small><strong><?=e($r['scheme_name'])?></strong></div><?php if(!empty($r['gold_card_id']) && !empty($r['card_number'])): ?><div><small>Gold Card Number</small><strong style="color:#1d4ed8"><?=e($r['card_number'])?></strong></div><?php endif; ?></div>
  <div class="receipt-section-title"><span>02</span> PAYMENT DETAILS</div>
  <div class="receipt-payment-grid"><div><small>Payment Method</small><strong><?=e($methodDisplay)?></strong></div><div><small>UPI / Bank Reference</small><strong><?=e($r['reference_no']?:'-')?></strong></div><?php if(!empty($r['deposit_proof'])): ?><div class="no-print"><small>Deposit Proof</small><strong><a href="<?=e($r['deposit_proof'])?>" target="_blank" rel="noopener">View uploaded proof</a></strong></div><?php endif; ?></div>
  <?php if(!empty($paymentProofs)): ?><div class="receipt-section-title"><span>02A</span> PAYMENT PROOFS</div><div style="overflow-x:auto"><table style="width:100%;border-collapse:collapse"><thead><tr><th style="text-align:left;padding:8px;border-bottom:1px solid #ddd">#</th><th style="text-align:left;padding:8px;border-bottom:1px solid #ddd">Amount</th><th style="text-align:left;padding:8px;border-bottom:1px solid #ddd">Method</th><th style="text-align:left;padding:8px;border-bottom:1px solid #ddd">UTR / Reference</th><th style="text-align:left;padding:8px;border-bottom:1px solid #ddd">Proof</th></tr></thead><tbody><?php $proofTotal=0; foreach($paymentProofs as $pi=>$pr): $proofTotal+=(float)$pr['amount']; ?><tr><td style="padding:8px;border-bottom:1px solid #eee"><?=$pi+1?></td><td style="padding:8px;border-bottom:1px solid #eee"><?=money($pr['amount'])?></td><td style="padding:8px;border-bottom:1px solid #eee"><?=e($pr['method'])?></td><td style="padding:8px;border-bottom:1px solid #eee"><?=e($pr['reference_no']?:'-')?></td><td style="padding:8px;border-bottom:1px solid #eee"><?php if($pr['proof_path']): ?><a href="<?=e($pr['proof_path'])?>" target="_blank" rel="noopener">View proof</a><?php else: ?>-<?php endif ?></td></tr><?php endforeach ?></tbody></table></div><p><b>Proof total recorded:</b> <?=money($proofTotal)?> &nbsp; <b>Bill balance:</b> <?=money($isSplitPayment ? max(0,$totalBillDisplay-$proofTotal-(strtolower((string)($r['cash_status'] ?? 'none'))==='approved'?$cashComponentDisplay:0)) : max(0,(float)$r['amount']-$proofTotal))?></p><?php endif; ?>
  <!-- Add Payment Proof action hidden on receipt page; proof details remain visible. -->
  <div class="receipt-section-title"><span>03</span> COLLECTION DETAILS</div>
  <div class="receipt-payment-grid"><div><small>Collection Person</small><strong><?=e($r['collection_person_name'] ?: ($r['cp_name'] ?? '-'))?></strong></div><div><small>Position</small><strong><?=e($r['collection_position'] ?: '-')?></strong></div><div><small>Reporting ABM</small><strong><?=e(($r['reporting_abm_name'] ?? '') ?: ($r['abm_name'] ?? '-'))?></strong></div><div><small>Collection Reference</small><strong><?=e($r['collection_reference'] ?: '-')?></strong></div></div>
  <div class="receipt-amount"><div><small><?= $isSplitPayment ? 'TOTAL BILL AMOUNT' : (in_array($receiptStatus, ['pending','verified'], true) ? 'AMOUNT RECORDED — PENDING APPROVAL' : 'AMOUNT RECEIVED') ?></small><span><?php if($isSplitPayment): ?>Bank/UPI received: <?=money($electronicComponentDisplay)?> &nbsp; | &nbsp; Cash <?=strtolower((string)($r['cash_status'] ?? 'pending'))==='approved'?'approved':'pending'?>: <?=money($cashComponentDisplay)?><?php elseif(in_array($receiptStatus, ['pending','verified'], true)): ?><?=($receiptStatus === 'verified') ? 'Verified by Cashier — awaiting Main Admin approval' : 'Awaiting Cashier verification / Main Admin approval'?><?php else: ?>Payment approved / recorded<?php endif; ?></span></div><strong><?=money($totalBillDisplay)?></strong></div>
  <div class="receipt-notes"><strong>Notes:</strong> <?=e($r['notes']?:'-')?></div>
  <div class="receipt-signatures"><div><strong>Received by</strong><span><?=e($r['full_name']??'-')?></span></div><div><span class="signature-line"></span><strong>Authorized signature</strong></div></div>
  <div class="receipt-thanks">Thank you for choosing AVG STOCK PLUS</div>
  <div class="receipt-legal">This receipt confirms that the payment entry has been recorded in the billing system. Please retain it for your records.</div>
</section>
<?php if($waPhoneValid): ?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/html2canvas/1.4.1/html2canvas.min.js" referrerpolicy="no-referrer"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/jspdf/2.5.1/jspdf.umd.min.js" referrerpolicy="no-referrer"></script>
<script>
(function () {
  const button = document.getElementById('whatsappPdfShare');
  if (!button) return;
  const receipt = document.querySelector('.receipt-premium');
  const originalLabel = button.textContent;
  const phone = button.dataset.phone || '';
  const message = button.dataset.message || '';

  function downloadBlob(blob, filename) {
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url; a.download = filename; document.body.appendChild(a); a.click(); a.remove();
    setTimeout(() => URL.revokeObjectURL(url), 30000);
  }

  async function createReceiptPdf() {
    if (!window.html2canvas || !window.jspdf || !window.jspdf.jsPDF) {
      throw new Error('PDF sharing libraries could not load. Please check your internet connection and try again.');
    }
    const canvas = await window.html2canvas(receipt, {
      scale: 2, useCORS: true, backgroundColor: '#ffffff', logging: false,
      scrollX: 0, scrollY: -window.scrollY,
      windowWidth: Math.max(document.documentElement.clientWidth, receipt.scrollWidth)
    });
    const { jsPDF } = window.jspdf;
    const pdf = new jsPDF({ orientation: 'portrait', unit: 'mm', format: 'a4', compress: true });
    const pageWidth = 190, pageHeight = 285, marginX = 10, marginY = 6;
    const sliceHeight = Math.floor(canvas.width * pageHeight / pageWidth);
    let y = 0, page = 0;
    while (y < canvas.height) {
      const h = Math.min(sliceHeight, canvas.height - y);
      const slice = document.createElement('canvas');
      slice.width = canvas.width; slice.height = h;
      slice.getContext('2d').drawImage(canvas, 0, y, canvas.width, h, 0, 0, canvas.width, h);
      if (page > 0) pdf.addPage();
      const img = slice.toDataURL('image/jpeg', 0.92);
      const renderHeight = h * pageWidth / canvas.width;
      pdf.addImage(img, 'JPEG', marginX, marginY, pageWidth, renderHeight, undefined, 'FAST');
      y += h; page++;
    }
    return pdf.output('blob');
  }

  button.addEventListener('click', async function () {
    button.disabled = true; button.textContent = 'Preparing PDF…';
    try {
      const blob = await createReceiptPdf();
      const receiptNo = <?=json_encode(preg_replace('/[^A-Za-z0-9_-]+/', '_', $displayReceiptNo))?>;
      const file = new File([blob], 'AGILAVETRI_Receipt_' + receiptNo + '.pdf', { type: 'application/pdf' });
      const shareText = message.replace('Please see the attached PDF receipt.', 'Please find the attached PDF payment receipt.');
      if (navigator.share && navigator.canShare && navigator.canShare({ files: [file] })) {
        await navigator.share({ files: [file], title: 'AVG STOCK PLUS Payment Receipt', text: shareText });
      } else {
        downloadBlob(blob, file.name);
        const url = 'https://wa.me/' + encodeURIComponent(phone) + '?text=' + encodeURIComponent(shareText + '\nPDF downloaded as ' + file.name + '. Please attach it before sending.');
        window.open(url, '_blank', 'noopener');
        alert('PDF downloaded. WhatsApp is opening with the message. Please attach the downloaded PDF in the chat before sending.');
      }
    } catch (err) {
      if (err && err.name === 'AbortError') return;
      alert((err && err.message) ? err.message : 'Could not prepare the PDF. Please try Print / Save PDF.');
    } finally {
      button.disabled = false; button.textContent = originalLabel;
    }
  });
})();
</script>
<?php endif; ?>
<?php
$postSaveJob = trim((string)($_GET['post_save_job'] ?? ''));
if ($postSaveJob !== '' && preg_match('/^[a-f0-9]{48}$/i', $postSaveJob)):
?>
<script>
(function () {
  var token = <?=json_encode($postSaveJob)?>;
  fetch("payment_post_save.php?job=" + encodeURIComponent(token), {
    method: "GET",
    credentials: "same-origin",
    cache: "no-store",
    keepalive: true
  }).catch(function () {});
})();
</script>
<?php endif; ?>
<?php require 'footer.php'; ?>
