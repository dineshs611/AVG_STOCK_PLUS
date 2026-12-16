<?php
require_once __DIR__ . '/config.php';
login_required();

$isAdmin = is_main_admin();
$isBranchHead = is_branch_head();
$isDirector = is_director();
$branchId = current_branch_id();
$assignedIds = $isBranchHead ? assigned_branch_ids() : ($isDirector ? director_assigned_branch_ids() : []);
if (($isBranchHead || $isDirector) && !$assignedIds && $branchId > 0) $assignedIds = [$branchId];

// Keep the return-history table compatible with older installations.
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_return_payments (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        customer_id INT NOT NULL,
        branch_id INT NOT NULL,
        cycle_number INT NOT NULL DEFAULT 1,
        customer_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        additional_return_months INT NOT NULL DEFAULT 0,
        amount DECIMAL(12,2) NOT NULL DEFAULT 0,
        return_date DATE NOT NULL,
        payment_mode VARCHAR(30) NOT NULL DEFAULT 'Bank',
        transaction_id VARCHAR(190) NULL,
        proof_file VARCHAR(255) NULL,
        notes VARCHAR(500) NULL,
        created_by INT NULL,
        confirmed_at TIMESTAMP NULL DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_gold_return_cycle (customer_id, branch_id, cycle_number),
        KEY idx_gold_return_customer (customer_id, branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $cols = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='gold_monthly_return_payments'")->fetchAll(PDO::FETCH_COLUMN);
    if (!in_array('customer_paid_amount', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN customer_paid_amount DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER cycle_number");
    if (!in_array('additional_return_months', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN additional_return_months INT NOT NULL DEFAULT 0 AFTER customer_paid_amount");
    if (!in_array('confirmed_at', $cols, true)) $pdo->exec("ALTER TABLE gold_monthly_return_payments ADD COLUMN confirmed_at TIMESTAMP NULL DEFAULT NULL AFTER created_by");
} catch (Throwable $e) {}
try { ensure_gold_monthly_table($pdo); ensure_gold_card_schema($pdo); } catch(Throwable $e) {}

$from = trim((string)($_GET['from'] ?? ''));
$to = trim((string)($_GET['to'] ?? ''));
$selectedBranch = max(0, (int)($_GET['branch_id'] ?? 0));

$where = ['1=1', 'rp.confirmed_at IS NOT NULL'];
$params = [];
if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) { $where[] = 'rp.return_date >= ?'; $params[] = $from; }
if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $where[] = 'rp.return_date <= ?'; $params[] = $to; }
if ($selectedBranch > 0) { $where[] = 'rp.branch_id = ?'; $params[] = $selectedBranch; }
if ($isBranchHead || $isDirector) {
    $ids = array_values(array_filter(array_map('intval', $assignedIds)));
    if ($ids) $where[] = 'rp.branch_id IN (' . implode(',', $ids) . ')'; else $where[] = 'rp.branch_id IN (0)';
} elseif (!$isAdmin) {
    $where[] = 'rp.branch_id = ?'; $params[] = $branchId;
}

$sql = "SELECT rp.*, c.customer_name, c.customer_code, c.phone AS customer_phone,
               gc.card_number,
               b.branch_name, b.branch_code,
               u.full_name AS created_by_name
        FROM gold_monthly_return_payments rp
        LEFT JOIN customers c ON c.id=rp.customer_id
        LEFT JOIN gold_monthly_cards gc ON gc.id=rp.card_id
        LEFT JOIN branches b ON b.id=rp.branch_id
        LEFT JOIN users u ON u.id=rp.created_by
        WHERE " . implode(' AND ', $where) . "
        ORDER BY rp.return_date DESC, rp.id DESC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$returns = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Collect all month slots used by returned customers. The same combined source
// logic as the tracker is used: real allocations + historical Excel-imported months.
$monthMap = [];
if ($returns) {
    $customerBranchPairs = [];
    foreach ($returns as $r) $customerBranchPairs[(int)$r['customer_id'] . ':' . (int)$r['branch_id'] . ':' . (int)($r['card_id'] ?? 0)] = [(int)$r['customer_id'], (int)$r['branch_id'], (int)($r['card_id'] ?? 0)];
    foreach ($customerBranchPairs as [$cid, $bid, $cardId]) {
        $mapKey=$cid . ':' . $bid . ':' . $cardId;
        $monthMap[$mapKey] = [];
        try {
            $q = $pdo->prepare("SELECT month_start, amount FROM gold_monthly_payment_months WHERE customer_id=? AND branch_id=? ".($cardId>0?" AND card_id=".(int)$cardId:"")." ORDER BY month_start,id");
            $q->execute([$cid, $bid]);
            foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $monthMap[$mapKey][substr((string)$m['month_start'],0,7)] = (float)$m['amount'];
        } catch (Throwable $e) {}
        if($cardId<=0){
            try {
                $q = $pdo->prepare("SELECT month_start, amount FROM gold_monthly_excel_imports WHERE customer_id=? AND branch_id=? ORDER BY month_start,id");
                $q->execute([$cid, $bid]);
                foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $m) $monthMap[$mapKey][substr((string)$m['month_start'],0,7)] = (float)$m['amount'];
            } catch (Throwable $e) {}
        }
    }
}

$monthLabel = static function(string $ym): string {
    $dt = DateTime::createFromFormat('!Y-m-d', $ym . '-01');
    return $dt ? $dt->format('M Y') : $ym;
};
$buildRow = static function(array $r) use (&$monthMap, $monthLabel): array {
    $key = (int)$r['customer_id'] . ':' . (int)$r['branch_id'] . ':' . (int)($r['card_id'] ?? 0);
    $months = $monthMap[$key] ?? [];
    uksort($months, 'strcmp');
    $cycle = max(1, (int)$r['cycle_number']);
    $cycleMonths = array_slice(array_keys($months), ($cycle - 1) * 11, 11);
    $paid = (float)$r['customer_paid_amount'];
    if ($paid <= 0 && $cycleMonths) foreach ($cycleMonths as $ym) $paid += (float)$months[$ym];
    $slots = [];
    for ($i=0; $i<11; $i++) {
        $ym = $cycleMonths[$i] ?? '';
        $slots[] = $ym !== '' ? ($monthLabel($ym) . ' - ₹' . number_format((float)$months[$ym], 2)) : '-';
    }
    $extra = (int)$r['additional_return_months'];
    if ($extra <= 0 && $paid > 0 && (float)$r['amount'] > $paid) {
        $diff = (float)$r['amount'] - $paid;
        $calc = $diff / 5000;
        if (abs($calc - round($calc)) < 0.0001) $extra = (int)round($calc);
    }
    return [$paid, $extra, $slots];
};

if (($_GET['export'] ?? '') === 'xlsx') {
    // Prefer a real XLSX workbook when ZipArchive is available. On XAMPP/hosting
    // where ZipArchive is disabled, automatically fall back to an Excel-compatible
    // .xls HTML workbook instead of showing an error. No existing payment/OCR logic
    // is changed by this export fallback.
    if (!class_exists('ZipArchive')) {
        $h = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $generated = date('d-M-Y h:i A');
        $headers = ['S.No','Return Date','Customer Name','Gold Card Number','Customer Code','Customer Phone','Branch Name','Branch Code','Cycle','Start Month','Customer Paid Amount','Additional Return Months','Return Amount (Company Payout)','Payment Mode','Transaction ID / UTR','Payment Proof','Notes','Recorded By','Recorded At'];
        for ($i=1; $i<=11; $i++) $headers[] = 'Month '.$i;
        $grandPaid = 0.0; $grandReturn = 0.0;
        $html = '<!DOCTYPE html><html><head><meta charset="UTF-8"><style>'
              . 'body{font-family:Arial,sans-serif;font-size:10pt;color:#17365d}'
              . 'table{border-collapse:collapse;width:100%}'
              . 'th{background:#17365d;color:#fff;font-weight:bold;border:1px solid #b7c5d8;padding:7px;text-align:center;white-space:nowrap}'
              . 'td{border:1px solid #b7c5d8;padding:6px;vertical-align:middle}'
              . '.title{background:#0f766e;color:#fff;font-size:17pt;font-weight:bold;text-align:center;padding:12px}'
              . '.meta{background:#eef2f7;font-weight:bold;padding:7px}'
              . '.money{background:#eaf7f5;text-align:right;mso-number-format:"#,##0.00"}'
              . '.total{background:#fff2cc;font-weight:bold}'
              . '</style></head><body>';
        $html .= '<table><tr><td colspan="30" class="title">GOLD MONTHLY CARD - COMPLETED RETURN HISTORY</td></tr>';
        $html .= '<tr><td colspan="30" class="meta">REPORT GENERATED: '.$h($generated).'</td></tr>';
        $html .= '<tr><td colspan="30" class="meta">DATE FILTER: '.$h(($from ?: 'All').' to '.($to ?: 'All')).' | BRANCH: '.($selectedBranch ? 'Selected Branch' : 'All Accessible Branches').'</td></tr><tr>';
        foreach ($headers as $header) $html .= '<th>'.$h($header).'</th>';
        $html .= '</tr>';
        $n = 0;
        foreach ($returns as $r) {
            $n++; [$paid,$extra,$slots] = $buildRow($r);
            $grandPaid += $paid; $grandReturn += (float)$r['amount'];
            $startMonth = $slots[0] !== '-' ? preg_replace('/\s+-\s+₹.*/','',$slots[0]) : '-';
            $vals = [
                $n,$r['return_date'],$r['customer_name'] ?: '-',$r['card_number'] ?: '-',$r['customer_code'] ?: '-',$r['customer_phone'] ?: '-',
                $r['branch_name'] ?: '-',$r['branch_code'] ?: '-',(int)$r['cycle_number'],$startMonth,$paid,$extra,(float)$r['amount'],
                $r['payment_mode'] ?: '-',$r['transaction_id'] ?: '-',$r['proof_file'] ?: '-',$r['notes'] ?: '-',$r['created_by_name'] ?: '-',$r['created_at'] ?: '-',...$slots
            ];
            $html .= '<tr>';
            foreach ($vals as $i=>$v) {
                $cls = in_array($i,[9,11],true) ? ' class="money"' : '';
                $html .= '<td'.$cls.'>'.$h($v).'</td>';
            }
            $html .= '</tr>';
        }
        $html .= '<tr class="total"><td colspan="9">TOTAL</td><td class="money">'.number_format($grandPaid,2).'</td><td></td><td class="money">'.number_format($grandReturn,2).'</td><td colspan="17"></td></tr>';
        $html .= '</table></body></html>';
        $filename='Gold_Monthly_Completed_Returns_'.date('Ymd_His').'.xls';
        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$filename.'"');
        header('Cache-Control: no-store');
        echo $html;
        exit;
    }
    $esc = static fn($v) => htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $colName = static function(int $n): string { $s=''; while($n>0){$n--; $s=chr(65+($n%26)).$s; $n=intdiv($n,26);} return $s; };
    $generated = date('d-M-Y h:i A');
    $headers = ['S.No','Return Date','Customer Name','Customer Code','Customer Phone','Branch Name','Branch Code','Cycle','Start Month','Customer Paid Amount','Additional Return Months','Return Amount (Company Payout)','Payment Mode','Transaction ID / UTR','Payment Proof','Notes','Recorded By','Recorded At'];
    for ($i=1;$i<=11;$i++) $headers[] = 'Month '.$i;
    $excelRows = [
        ['GOLD MONTHLY CARD - COMPLETED RETURN HISTORY'],
        ['REPORT GENERATED: '.$generated],
        ['DATE FILTER: '.(($from ?: 'All').' to '.($to ?: 'All')).' | BRANCH: '.($selectedBranch ? 'Selected Branch' : 'All Accessible Branches')],
        $headers
    ];
    $grandPaid=0.0; $grandReturn=0.0;
    $n=0;
    foreach($returns as $r){
        $n++; [$paid,$extra,$slots]=$buildRow($r);
        $grandPaid += $paid; $grandReturn += (float)$r['amount'];
        $excelRows[] = [
            $n, $r['return_date'], $r['customer_name'] ?: '-', $r['customer_code'] ?: '-', $r['customer_phone'] ?: '-',
            $r['branch_name'] ?: '-', $r['branch_code'] ?: '-', (int)$r['cycle_number'], $slots[0] !== '-' ? preg_replace('/\s+-\s+₹.*/','',$slots[0]) : '-',
            $paid, $extra, (float)$r['amount'], $r['payment_mode'] ?: '-', $r['transaction_id'] ?: '-', $r['proof_file'] ?: '-',
            $r['notes'] ?: '-', $r['created_by_name'] ?: '-', $r['created_at'] ?: '-', ...$slots
        ];
    }
    $totalRow = count($excelRows)+1;
    $excelRows[] = ['TOTAL','','','','','','','','',$grandPaid,'',$grandReturn,'','','','','',''];
    while(count($excelRows[array_key_last($excelRows)]) < count($headers)) $excelRows[array_key_last($excelRows)][]='';

    $sheetRows='';
    foreach($excelRows as $ri=>$row){
        $rn=$ri+1; $sheetRows.='<row r="'.$rn.'" ht="22" customHeight="1">';
        foreach($row as $ci=>$v){
            $ref=$colName($ci+1).$rn;
            if($rn===1){$style=1;} elseif($rn===2||$rn===3){$style=6;} elseif($rn===4){$style=2;} elseif($rn===$totalRow){$style=in_array($ci,[9,11],true)?10:3;} else {$style=in_array($ci,[9,11],true)?4:5;}
            if(is_int($v) || is_float($v)) $sheetRows.='<c r="'.$ref.'" s="'.$style.'" t="n"><v>'.(float)$v.'</v></c>';
            else $sheetRows.='<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.$esc($v).'</t></is></c>';
        }
        $sheetRows.='</row>';
    }
    $lastCol=$colName(count($headers));
    $worksheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
      '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView showGridLines="0" zoomScale="80" workbookViewId="0"><pane ySplit="4" topLeftCell="A5" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'.
      '<cols><col min="1" max="1" width="8" customWidth="1"/><col min="2" max="2" width="13" customWidth="1"/><col min="3" max="3" width="24" customWidth="1"/><col min="4" max="4" width="16" customWidth="1"/><col min="5" max="5" width="16" customWidth="1"/><col min="6" max="6" width="20" customWidth="1"/><col min="7" max="7" width="12" customWidth="1"/><col min="8" max="8" width="8" customWidth="1"/><col min="9" max="9" width="14" customWidth="1"/><col min="10" max="12" width="18" customWidth="1"/><col min="13" max="18" width="20" customWidth="1"/><col min="19" max="29" width="18" customWidth="1"/>'.
      '</cols><sheetData>'.$sheetRows.'</sheetData><autoFilter ref="A4:'.$lastCol.max(4,$totalRow-1).'"/><mergeCells count="3"><mergeCell ref="A1:'.$lastCol.'1"/><mergeCell ref="A2:'.$lastCol.'2"/><mergeCell ref="A3:'.$lastCol.'3"/></mergeCells><pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';
    $styles='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
      '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'.
      '<fonts count="5"><font><name val="Aptos"/><sz val="10"/></font><font><name val="Aptos Display"/><b/><color rgb="FFFFFFFF"/><sz val="17"/></font><font><name val="Aptos"/><b/><color rgb="FFFFFFFF"/><sz val="10"/></font><font><name val="Aptos"/><b/><color rgb="FF17365D"/><sz val="10"/></font><font><name val="Aptos"/><color rgb="FF17365D"/><sz val="10"/></font></fonts>'.
      '<fills count="7"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0F766E"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FF17365D"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF7F5"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF1F7"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/></patternFill></fill></fills>'.
      '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FFB7C5D8"/></left><right style="thin"><color rgb="FFB7C5D8"/></right><top style="thin"><color rgb="FFB7C5D8"/></top><bottom style="thin"><color rgb="FFB7C5D8"/></bottom><diagonal/></border></borders>'.
      '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'.
      '<cellXfs count="11"><xf numFmtId="0" fontId="0" fillId="0" borderId="1"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="3" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="3" fillId="5" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="164" fontId="4" fillId="4" borderId="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf><xf numFmtId="0" fontId="4" fillId="0" borderId="1" applyAlignment="1"><alignment vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="3" fillId="0" borderId="1" applyAlignment="1"><alignment vertical="center"/></xf><xf numFmtId="0" fontId="4" fillId="0" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="4" fillId="4" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="6" borderId="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="164" fontId="3" fillId="6" borderId="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf></cellXfs>'.
      '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';
    $workbook='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Completed Returns" sheetId="1" r:id="rId1"/></sheets></workbook>';
    $rels='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';
    $wbRels='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
    $content='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>';
    $tmp=tempnam(sys_get_temp_dir(),'agret_'); $zip=new ZipArchive();
    if($zip->open($tmp,ZipArchive::OVERWRITE)!==true){http_response_code(500);exit('Unable to create Excel workbook.');}
    $zip->addFromString('[Content_Types].xml',$content); $zip->addFromString('_rels/.rels',$rels); $zip->addFromString('xl/workbook.xml',$workbook); $zip->addFromString('xl/_rels/workbook.xml.rels',$wbRels); $zip->addFromString('xl/worksheets/sheet1.xml',$worksheet); $zip->addFromString('xl/styles.xml',$styles); $zip->close();
    $filename='Gold_Monthly_Completed_Returns_'.date('Ymd_His').'.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="'.$filename.'"'); header('Content-Length: '.filesize($tmp)); header('Cache-Control: no-store'); readfile($tmp); @unlink($tmp); exit;
}

$title='Gold Monthly Completed Returns';
require 'header.php';
?>
<style>
.gr-hero{background:linear-gradient(120deg,#0f766e,#0b3a87,#6a28d9);color:#fff;border-radius:16px;padding:22px;margin-bottom:16px}.gr-hero h1{margin:0 0 5px}.gr-hero p{margin:0;opacity:.9}.gr-filter{display:flex;gap:10px;align-items:end;flex-wrap:wrap}.gr-filter label{min-width:190px}.gr-filter input,.gr-filter select{width:100%;box-sizing:border-box;padding:10px 12px;border:1px solid #cbd5e1;border-radius:8px;background:#fff}.gr-table{overflow:auto}.gr-table table{min-width:1500px}.gr-table th,.gr-table td{white-space:nowrap}.gr-total{font-weight:800;background:#f0fdf4}.gr-badge{display:inline-block;padding:4px 8px;border-radius:999px;background:#dcfce7;color:#166534;font-size:11px;font-weight:800}
</style>
<div class="gr-hero"><h1>Gold Monthly Card – Completed Return History</h1><p>Every customer marked Return Paid is permanently listed here and can be exported to a professional Excel workbook.</p></div>
<section class="card">
<form class="gr-filter" method="get">
<label>From<input type="date" name="from" value="<?=e($from)?>"></label>
<label>To<input type="date" name="to" value="<?=e($to)?>"></label>
<?php if($isAdmin || $isBranchHead || $isDirector): ?><label>Branch<select name="branch_id"><option value="0">All Accessible Branches</option><?php
    $bq=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name");
    foreach($bq->fetchAll(PDO::FETCH_ASSOC) as $b):
        if(($isBranchHead||$isDirector) && !in_array((int)$b['id'],array_map('intval',$assignedIds),true)) continue;
?><option value="<?=$b['id']?>" <?=$selectedBranch===(int)$b['id']?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><?php endif; ?>
<button type="submit">View Report</button>
<button type="submit" name="export" value="xlsx" style="background:#0f766e;color:#fff">Download Excel (.xlsx / .xls)</button>
<a href="gold_monthly_tracking.php" style="padding:10px 14px;border-radius:8px;background:#eef2ff;color:#1e3a8a;text-decoration:none;font-weight:700">Back to Gold Monthly</a>
</form>
<div style="margin:16px 0;padding:12px 14px;border-radius:10px;background:#f0fdfa;border:1px solid #99f6e4;color:#115e59;font-weight:700">Records: <?=number_format(count($returns))?> • Total Return Payout: ₹<?=number_format(array_sum(array_map(fn($x)=>(float)$x['amount'],$returns)),2)?></div>
<div class="gr-table"><table><thead><tr><th>Return Date</th><th>Customer</th><th>Gold Card</th><th>Code</th><th>Phone</th><th>Branch</th><th>Cycle</th><th>Customer Paid</th><th>Extra Return Months</th><th>Return Amount</th><th>Payment Mode</th><th>Transaction / UTR</th><th>Proof</th><th>Notes</th><th>Recorded By</th></tr></thead><tbody>
<?php if(!$returns): ?><tr><td colspan="15" style="text-align:center;padding:25px">No completed return records found.</td></tr><?php else: foreach($returns as $r): [$paid,$extra,$slots]=$buildRow($r); ?><tr><td><?=e($r['return_date'])?></td><td><strong><?=e($r['customer_name'] ?: '-')?></strong></td><td><strong style="color:#1d4ed8"><?=e($r['card_number'] ?: '-')?></strong></td><td><?=e($r['customer_code'] ?: '-')?></td><td><?=e($r['customer_phone'] ?: '-')?></td><td><?=e(($r['branch_name'] ?: '-').' ('.($r['branch_code'] ?: '-').')')?></td><td><?=$r['cycle_number']?></td><td>₹<?=number_format($paid,2)?></td><td><?=$extra?></td><td><strong>₹<?=number_format((float)$r['amount'],2)?></strong></td><td><span class="gr-badge"><?=e($r['payment_mode'])?></span></td><td><?=e($r['transaction_id'] ?: '-')?></td><td><?=e($r['proof_file'] ?: '-')?></td><td><?=e($r['notes'] ?: '-')?></td><td><?=e($r['created_by_name'] ?: '-')?></td></tr><?php endforeach; endif; ?>
</tbody></table></div>
</section>
<?php require 'footer.php'; ?>
