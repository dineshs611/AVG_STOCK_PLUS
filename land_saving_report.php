<?php
require_once __DIR__ . '/config.php';
login_required();

$title = 'Land Saving Excel Report';

function report_allowed_branch_ids() {
    if (is_main_admin()) {
        return null; // null = all active branches
    }
    if (is_branch_head()) return array_map('intval', assigned_branch_ids());
    if (is_director()) return array_map('intval', director_assigned_branch_ids());
    $id = (int)current_branch_id();
    return $id > 0 ? [$id] : [];
}
function report_branch_condition($column, $ids, &$params) {
    if ($ids === null) return '1=1';
    if (!$ids) return '0=1';
    $ph = implode(',', array_fill(0, count($ids), '?'));
    foreach ($ids as $id) $params[] = $id;
    return "$column IN ($ph)";
}
function xlsx_xml($v) { return htmlspecialchars((string)$v, ENT_XML1 | ENT_COMPAT, 'UTF-8'); }
function xlsx_col($n) {
    $s='';
    while($n>0){$n--; $s=chr(65+($n%26)).$s; $n=intdiv($n,26);} return $s;
}
function xlsx_cell($row,$col,$value,$style=0,$type='s') {
    $ref=xlsx_col($col).$row;
    if ($type==='n') return '<c r="'.$ref.'" s="'.$style.'"><v>'.xlsx_xml($value).'</v></c>';
    return '<c r="'.$ref.'" s="'.$style.'" t="inlineStr"><is><t xml:space="preserve">'.xlsx_xml($value).'</t></is></c>';
}
function xlsx_sheet($title, $headers, $rows, $widths=[]) {
    $out='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
    $out.='<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"/></sheetViews>';
    $out.='<cols>';
    foreach($widths as $i=>$w) $out.='<col min="'.($i+1).'" max="'.($i+1).'" width="'.(float)$w.'" customWidth="1"/>';
    $out.='</cols><sheetData>';
    $r=1;
    $out.='<row r="'.$r.'">'.xlsx_cell($r,1,$title,1,'s').'</row>';
    $r++;
    $out.='<row r="'.$r.'">'; foreach($headers as $c=>$h) $out.=xlsx_cell($r,$c+1,$h,2,'s'); $out.='</row>';
    $r++;
    foreach($rows as $row){
        $out.='<row r="'.$r.'">';
        foreach($headers as $c=>$h){
            $v=$row[$c]??'';
            $style=0; $type='s';
            if(is_array($v)){ $style=(int)($v['style']??0); $type=$v['type']??'s'; $v=$v['value']??''; }
            $out.=xlsx_cell($r,$c+1,$v,$style,$type);
        }
        $out.='</row>'; $r++;
    }
    $out.='</sheetData><autoFilter ref="A2:'.xlsx_col(count($headers)).($r-1).'"/></worksheet>';
    return $out;
}
function zip_time_date() {
    // Use a fixed DOS timestamp so the export works on servers without ZipArchive.
    return [0, 0];
}
function make_zip_store($entries) {
    // Minimal ZIP writer: STORE (no compression), pure PHP, no ZipArchive extension required.
    $local = '';
    $central = '';
    $offset = 0;
    foreach ($entries as $name => $data) {
        $name = (string)$name;
        $data = (string)$data;
        $nameBytes = $name;
        $nameLen = strlen($nameBytes);
        $size = strlen($data);
        $crc = crc32($data);
        if ($crc < 0) $crc += 4294967296;
        [$dosTime, $dosDate] = zip_time_date();
        $local .= pack('VvvvvvVVVvv',
            0x04034b50, 20, 0, 0, $dosTime, $dosDate,
            $crc, $size, $size, $nameLen, 0
        ) . $nameBytes . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV',
            0x02014b50, 20, 20, 0, 0, $dosTime, $dosDate,
            $crc, $size, $size, $nameLen, 0, 0, 0, 0, 0, $offset
        ) . $nameBytes;
        $offset += 30 + $nameLen + $size;
    }
    $count = count($entries);
    $centralSize = strlen($central);
    $localSize = strlen($local);
    $eocd = pack('VvvvvVVv',
        0x06054b50, 0, 0, $count, $count, $centralSize, $localSize, 0
    );
    return $local . $central . $eocd;
}
function make_xlsx($sheets) {
    // Build a valid XLSX package without relying on PHP's ZipArchive extension.
    $entries = [];
    $entries['[Content_Types].xml'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
        '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.
        '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'.
        '<Default Extension="xml" ContentType="application/xml"/>'.
        '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'.
        '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'.
        '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'.
        implode('',array_map(function($i){return '<Override PartName="/xl/worksheets/sheet'.$i.'.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';},range(1,count($sheets)))).
        '</Types>';
    $entries['_rels/.rels'] = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
        '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.
        '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'.
        '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'.
        '</Relationships>';
    $rels='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';
    foreach(range(1,count($sheets)) as $i) $rels.='<Relationship Id="rId'.($i+1).'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet'.$i.'.xml"/>';
    $rels.='</Relationships>';
    $entries['xl/_rels/workbook.xml.rels']=$rels;
    $wb='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
    foreach($sheets as $i=>$sh) $wb.='<sheet name="'.xlsx_xml($sh['name']).'" sheetId="'.($i+1).'" r:id="rId'.($i+2).'"/>';
    $wb.='</sheets></workbook>';
    $entries['xl/workbook.xml']=$wb;
    $entries['xl/styles.xml']='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'.
        '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'.
        '<numFmts count="2"><numFmt numFmtId="164" formatCode="₹#,##0.00"/><numFmt numFmtId="165" formatCode="dd-mmm-yyyy"/></numFmts>'.
        '<fonts count="3"><font><sz val="10"/><name val="Calibri"/></font><font><b/><sz val="14"/><name val="Calibri"/></font><font><b/><sz val="10"/><name val="Calibri"/></font></fonts>'.
        '<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="1F4E78"/><bgColor indexed="64"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="D9EAF7"/><bgColor indexed="64"/></patternFill></fill></fills>'.
        '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"/><right style="thin"/><top style="thin"/><bottom style="thin"/><diagonal/></border></borders>'.
        '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>'.
        '</cellStyleXfs><cellXfs count="6"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" applyFont="1" applyFill="1"/><xf numFmtId="0" fontId="2" fillId="2" borderId="1" applyFont="1" applyFill="1"/><xf numFmtId="164" fontId="0" fillId="0" borderId="1"/><xf numFmtId="165" fontId="0" fillId="0" borderId="1"/><xf numFmtId="0" fontId="0" fillId="3" borderId="1" applyFill="1"/></cellXfs>'.
        '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $entries['docProps/core.xml']='<?xml version="1.0" encoding="UTF-8" standalone="yes"?><cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/"><dc:title>Land Saving Scheme Report</dc:title><dc:creator>AVG STOCK PLUS</dc:creator><cp:lastModifiedBy>AVG STOCK PLUS</cp:lastModifiedBy></cp:coreProperties>';
    foreach($sheets as $i=>$sh) $entries['xl/worksheets/sheet'.$i.'.xml']=$sh['xml'];
    return make_zip_store($entries);
}

$allowedIds=report_allowed_branch_ids();
$branchFilter=(int)($_GET['branch_id']??0);
$month=trim((string)($_GET['month']??''));
if($month!=='' && !preg_match('/^\d{4}-\d{2}$/',$month)) $month='';
if($allowedIds!==null && !in_array($branchFilter,$allowedIds,true)) $branchFilter=0;
if($allowedIds!==null && count($allowedIds)===1) $branchFilter=$allowedIds[0];

$branches=[];
if($allowedIds===null){
    $branches=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_ASSOC);
}else if($allowedIds){
    $in=implode(',',array_fill(0,count($allowedIds),'?')); $q=$pdo->prepare("SELECT id,branch_name,branch_code FROM branches WHERE active=1 AND id IN ($in) ORDER BY branch_name"); $q->execute($allowedIds); $branches=$q->fetchAll(PDO::FETCH_ASSOC);
}

function build_report_data($pdo,$branchFilter,$allowedIds,$month){
    $p=[]; $conds=[];
    if($branchFilter>0){$conds[]='g.branch_id=?';$p[]=$branchFilter;}
    else {$c=report_branch_condition('g.branch_id',$allowedIds,$p);$conds[]=$c;}
    if($month!=='') {$conds[]="g.start_month <= LAST_DAY(CONCAT(?,'-01'))";$p[]=$month;}
    $where=implode(' AND ',$conds);
    $q=$pdo->prepare("SELECT g.*,b.branch_name,b.branch_code,
        (SELECT COUNT(*) FROM land_saving_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') member_count,
        (SELECT COALESCE(SUM(COALESCE(m.contribution_amount,g.monthly_contribution)),0) FROM land_saving_members m WHERE m.group_id=g.id AND m.status<>'REMOVED') member_collection
        FROM land_saving_groups g JOIN branches b ON b.id=g.branch_id WHERE $where AND g.status<>'CANCELLED' ORDER BY b.branch_name,g.id");
    $q->execute($p); $groups=$q->fetchAll(PDO::FETCH_ASSOC);

    $p=[];$conds=[];
    if($branchFilter>0){$conds[]='g.branch_id=?';$p[]=$branchFilter;} else {$conds[]=report_branch_condition('g.branch_id',$allowedIds,$p);}
    if($month!=='') {$conds[]="g.start_month <= LAST_DAY(CONCAT(?,'-01'))";$p[]=$month;}
    $where=implode(' AND ',$conds);
    $q=$pdo->prepare("SELECT g.group_code,g.group_name,b.branch_name,b.branch_code,g.monthly_contribution,
        m.member_no,m.status,m.joined_at,m.exited_at,m.exit_cycle,c.customer_name,c.phone,c.customer_code,
        COALESCE(m.contribution_amount,g.monthly_contribution) contribution_amount
        FROM land_saving_members m JOIN land_saving_groups g ON g.id=m.group_id JOIN branches b ON b.id=g.branch_id
        LEFT JOIN customers c ON c.id=m.customer_id WHERE $where AND m.status<>'REMOVED' ORDER BY b.branch_name,g.id,m.member_no");
    $q->execute($p); $members=$q->fetchAll(PDO::FETCH_ASSOC);

    $p=[];$conds=[];
    if($branchFilter>0){$conds[]='g.branch_id=?';$p[]=$branchFilter;} else {$conds[]=report_branch_condition('g.branch_id',$allowedIds,$p);}
    if($month!=='') {$conds[]="DATE_FORMAT(cyc.cycle_month,'%Y-%m')=?";$p[]=$month;}
    $where=implode(' AND ',$conds);
    $q=$pdo->prepare("SELECT cyc.cycle_no,cyc.cycle_month,cyc.return_amount,cyc.status,cyc.selected_at,cyc.return_paid_at,cyc.return_reference,cyc.notes,
        g.group_code,g.group_name,g.monthly_contribution,b.branch_name,b.branch_code,m.member_no,c.customer_name,c.phone,c.customer_code
        FROM land_saving_cycles cyc JOIN land_saving_groups g ON g.id=cyc.group_id JOIN branches b ON b.id=g.branch_id
        LEFT JOIN land_saving_members m ON m.id=cyc.winner_member_id LEFT JOIN customers c ON c.id=cyc.winner_customer_id
        WHERE $where ORDER BY cyc.cycle_month,b.branch_name,g.id,cyc.cycle_no");
    $q->execute($p); $winners=$q->fetchAll(PDO::FETCH_ASSOC);
    return [$groups,$members,$winners];
}

if(isset($_GET['download']) && $_GET['download']==='1'){
    [$groups,$members,$winners]=build_report_data($pdo,$branchFilter,$allowedIds,$month);
    $selectedBranch='All Branches'; foreach($branches as $b){if((int)$b['id']===$branchFilter){$selectedBranch=$b['branch_name'].' ('.$b['branch_code'].')';break;}}
    $monthLabel=$month!==''?date('M Y',strtotime($month.'-01')):'All Months';
    $totalMemberCollection=0; foreach($members as $m) $totalMemberCollection+=(float)$m['contribution_amount'];
    $totalReturn=0; $paidReturn=0; $pendingReturn=0; foreach($winners as $w){$v=(float)$w['return_amount'];$totalReturn+=$v;if($w['status']==='RETURN_PAID')$paidReturn+=$v;else $pendingReturn+=$v;}
    $summaryRows=[
        ['Report Generated',date('d-m-Y H:i:s')],['Branch',$selectedBranch],['Month',$monthLabel],['Total Groups',count($groups)],['Total Members',count($members)],['Total Member Collection',['value'=>$totalMemberCollection,'style'=>3,'type'=>'n']],['Total Winners',count($winners)],['Total Company Return',['value'=>$totalReturn,'style'=>3,'type'=>'n']],['Paid Return',['value'=>$paidReturn,'style'=>3,'type'=>'n']],['Pending Return',['value'=>$pendingReturn,'style'=>3,'type'=>'n']]
    ];
    $summary=[]; foreach($summaryRows as $r)$summary[]=[$r[0],$r[1]];
    $groupRows=[]; foreach($groups as $g)$groupRows[]=[ $g['group_code'],$g['group_name'],$g['branch_name'].' ('.$g['branch_code'].')',['value'=>(float)$g['monthly_contribution'],'style'=>3,'type'=>'n'],(int)$g['member_count'],['value'=>(float)$g['member_collection'],'style'=>3,'type'=>'n'],$g['status']];
    $memberRows=[]; foreach($members as $m)$memberRows[]=[ $m['group_code'],$m['group_name'],$m['branch_name'].' ('.$m['branch_code'].')',(int)$m['member_no'],$m['customer_name'],$m['phone'],$m['customer_code'],['value'=>(float)$m['contribution_amount'],'style'=>3,'type'=>'n'],$m['status'],$m['joined_at'],$m['exit_cycle']??'',$m['exited_at']??''];
    $winnerRows=[]; foreach($winners as $w)$winnerRows[]=[date('M Y',strtotime($w['cycle_month'])),(int)$w['cycle_no'],$w['group_code'],$w['group_name'],$w['branch_name'].' ('.$w['branch_code'].')',(int)$w['member_no'],$w['customer_name'],$w['phone'],$w['customer_code'],['value'=>(float)$w['monthly_contribution'],'style'=>3,'type'=>'n'],['value'=>(float)$w['return_amount'],'style'=>3,'type'=>'n'],$w['status'],$w['selected_at']??'',$w['return_paid_at']??'',$w['return_reference']??'',$w['notes']??''];
    $sheets=[
        ['name'=>'Summary','xml'=>xlsx_sheet('Land Saving Scheme — Summary',['Item','Value'],$summary,[28,35])],
        ['name'=>'Groups','xml'=>xlsx_sheet('Land Saving Scheme — Groups',['Group Code','Group Name','Branch','Member Bill Amount','Members','Member Collection','Status'],$groupRows,[24,30,28,20,12,20,15])],
        ['name'=>'Members','xml'=>xlsx_sheet('Land Saving Scheme — Members',['Group Code','Group Name','Branch','Member No','Customer Name','Phone','Customer Code','Bill Amount','Status','Joined At','Exit Cycle','Exit Date'],$memberRows,[24,28,28,12,28,16,18,18,16,20,12,20])],
        ['name'=>'Winner History','xml'=>xlsx_sheet('Land Saving Scheme — Winner History',['Month','Cycle','Group Code','Group Name','Branch','Member No','Winner Customer','Phone','Customer Code','Member Bill Amount','Company Return','Status','Selected At','Return Paid At','Return Reference','Notes'],$winnerRows,[14,10,22,28,28,12,28,16,18,20,20,18,20,20,24,32])]
    ];
    $data=make_xlsx($sheets);
    $safeBranch=$branchFilter>0?'branch_'.$branchFilter:'all_branches'; $safeMonth=$month!==''?$month:'all_months';
    $file='Land_Saving_Report_'.$safeBranch.'_'.$safeMonth.'_'.date('Ymd_His').'.xlsx';
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'); header('Content-Disposition: attachment; filename="'.$file.'"'); header('Content-Length: '.strlen($data)); echo $data; exit;
}

require 'header.php';
?>
<style>
.report-wrap{max-width:1500px;margin:18px auto;padding:0 18px}.report-hero{background:linear-gradient(120deg,#1769d5,#6824c7);color:#fff;border-radius:18px;padding:24px 28px;box-shadow:0 12px 30px rgba(30,64,175,.18)}.report-card{background:#fff;border:1px solid #dbe5f2;border-radius:16px;padding:20px;margin-top:18px;box-shadow:0 7px 20px rgba(15,23,42,.06)}.report-form{display:grid;grid-template-columns:1fr 1fr auto;gap:14px;align-items:end}.report-form label{display:block;font-weight:700;margin-bottom:6px}.report-form select,.report-form input{width:100%;box-sizing:border-box;padding:11px 12px;border:1px solid #cbd5e1;border-radius:9px}.report-btn{display:inline-block;border:0;border-radius:9px;padding:11px 16px;font-weight:800;cursor:pointer;text-decoration:none;background:#129447;color:#fff}.report-note{padding:12px;border-radius:10px;background:#f0f7ff;color:#23446c;margin-top:14px}@media(max-width:800px){.report-form{grid-template-columns:1fr}}
</style>
<div class="report-wrap">
<div class="report-hero"><h1 style="margin:0 0 8px">Land Saving Scheme Excel Report</h1><p style="margin:0">Complete group, member and monthly winner history with branch-wise and month-wise filtering.</p></div>
<div class="report-card">
<form class="report-form" method="get">
<div><label>Branch</label><select name="branch_id"><option value="0">All Branches</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=((int)$b['id']===$branchFilter?'selected':'')?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></div>
<div><label>Month</label><input type="month" name="month" value="<?=e($month)?>"></div>
<div><button class="report-btn" type="submit" name="download" value="1">⬇ Download Excel</button></div>
</form>
<div class="report-note"><b>Excel contains:</b> Summary totals, all matching groups, complete member list and monthly winner/return history. Select a branch, a month, or both before downloading.</div>
</div>
<?php [$previewGroups,$previewMembers,$previewWinners]=build_report_data($pdo,$branchFilter,$allowedIds,$month); ?>
<div class="report-card"><h2 style="margin-top:0">Report Preview</h2><div style="overflow:auto"><table style="width:100%;border-collapse:collapse"><tr style="background:#eaf2fb"><th style="padding:10px;text-align:left">Groups</th><th style="padding:10px;text-align:left">Members</th><th style="padding:10px;text-align:left">Winner Records</th><th style="padding:10px;text-align:left">Company Return</th></tr><tr><td style="padding:10px"> <?=count($previewGroups)?></td><td style="padding:10px"> <?=count($previewMembers)?></td><td style="padding:10px"> <?=count($previewWinners)?></td><td style="padding:10px"><b><?=money(array_sum(array_map(fn($w)=>(float)$w['return_amount'],$previewWinners)))?></b></td></tr></table></div></div>
</div>
<?php require 'footer.php'; ?>
