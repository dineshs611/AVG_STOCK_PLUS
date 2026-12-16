<?php
require_once __DIR__.'/config.php';
require_once __DIR__.'/gold_monthly_helpers.php';
login_required();
if (!is_main_admin() && !is_branch_head() && !is_director()) { http_response_code(403); exit('Access denied.'); }

function xlsx_col_letters_to_num($letters){$n=0; for($i=0,$l=strlen($letters);$i<$l;$i++){$n=$n*26+(ord(strtoupper($letters[$i]))-64);} return $n-1;}

/*
 * Read an XLSX file without requiring PHP's ZipArchive extension.
 * XLSX is a ZIP container, so this small reader supports the ZIP methods
 * normally produced by Excel: stored (0) and deflated (8).
 */
function xlsx_zip_entries($file){
  $data=@file_get_contents($file);
  if($data===false || strlen($data)<22) throw new RuntimeException('Could not read the uploaded Excel file.');
  $len=strlen($data);
  $start=max(0,$len-65557);
  $pos=false;
  for($i=$len-22;$i>=$start;$i--){
    if(substr($data,$i,4)==="PK\x05\x06"){$pos=$i;break;}
  }
  if($pos===false) throw new RuntimeException('Invalid .xlsx file. Please use an Excel .xlsx file.');
  $count=unpack('v',substr($data,$pos+10,2))[1];
  $cdSize=unpack('V',substr($data,$pos+12,4))[1];
  $cdOffset=unpack('V',substr($data,$pos+16,4))[1];
  if($cdOffset+$cdSize>$len) throw new RuntimeException('Invalid Excel ZIP structure.');
  $entries=[]; $p=$cdOffset;
  for($n=0;$n<$count && $p+46<=$len;$n++){
    if(substr($data,$p,4)!=="PK\x01\x02") break;
    $method=unpack('v',substr($data,$p+10,2))[1];
    $csize=unpack('V',substr($data,$p+20,4))[1];
    $usize=unpack('V',substr($data,$p+24,4))[1];
    $fn=unpack('v',substr($data,$p+28,2))[1];
    $extra=unpack('v',substr($data,$p+30,2))[1];
    $comment=unpack('v',substr($data,$p+32,2))[1];
    $local=unpack('V',substr($data,$p+42,4))[1];
    $name=substr($data,$p+46,$fn);
    $entries[$name]=['method'=>$method,'csize'=>$csize,'usize'=>$usize,'local'=>$local];
    $p += 46+$fn+$extra+$comment;
  }
  return [$data,$entries];
}
function xlsx_zip_get($file,$name){
  static $cache=[];
  $key=@realpath($file);
  if(!$key) $key=$file;
  if(!isset($cache[$key])) $cache[$key]=xlsx_zip_entries($file);
  [$data,$entries]=$cache[$key];
  if(!isset($entries[$name])) return false;
  $e=$entries[$name]; $o=$e['local'];
  if(substr($data,$o,4)!=="PK\x03\x04") return false;
  $fn=unpack('v',substr($data,$o+26,2))[1];
  $extra=unpack('v',substr($data,$o+28,2))[1];
  $raw=substr($data,$o+30+$fn+$extra,$e['csize']);
  if($e['method']===0) return $raw;
  if($e['method']===8){$out=@gzinflate($raw); return $out===false?false:$out;}
  throw new RuntimeException('Unsupported compression method in Excel file.');
}
function xlsx_shared_strings($file){
  $out=[]; $xml=xlsx_zip_get($file,'xl/sharedStrings.xml');
  if($xml===false)return $out;
  $sx=@simplexml_load_string($xml); if(!$sx)return $out;
  foreach($sx->si as $si){$txt=''; if(isset($si->t)) $txt=(string)$si->t; else foreach($si->r as $r) $txt.=(string)$r->t; $out[]=$txt;}
  return $out;
}
function xlsx_rows($file){
  $shared=xlsx_shared_strings($file);
  $xml=xlsx_zip_get($file,'xl/worksheets/sheet1.xml');
  if($xml===false){
    // Find the first worksheet if Excel stored it under another worksheet name.
    [$raw,$entries]=xlsx_zip_entries($file);
    $sheetName=''; foreach($entries as $name=>$entry){if(preg_match('~^xl/worksheets/sheet[^/]+\.xml$~',$name)){ $sheetName=$name; break; }}
    if($sheetName!=='') $xml=xlsx_zip_get($file,$sheetName);
  }
  if($xml===false) throw new RuntimeException('First worksheet could not be read.');
  $sx=@simplexml_load_string($xml); if(!$sx)throw new RuntimeException('Excel worksheet XML is invalid.');
  $rows=[];
  foreach($sx->sheetData->row as $row){
    $vals=[];
    foreach($row->c as $c){
      $ref=(string)$c['r']; preg_match('/^([A-Z]+)/',$ref,$m); $idx=xlsx_col_letters_to_num($m[1]??'A');
      $type=(string)$c['t']; $v=(string)$c->v;
      if($type==='s') $v=$shared[(int)$v]??'';
      elseif($type==='inlineStr') $v=(string)$c->is->t;
      elseif($type==='str') $v=(string)$c->v;
      $vals[$idx]=$v;
    }
    if($vals)$rows[]=$vals;
  }
  return $rows;
}
function parse_customer_details($s){$parts=preg_split('/\r?\n/',trim((string)$s)); $parts=array_values(array_filter(array_map('trim',$parts),fn($x)=>$x!=='')); return ['name'=>$parts[0]??'','location'=>$parts[1]??'','phone'=>$parts[2]??''];}
function excel_date_to_ymd($v){$v=trim((string)$v); if($v==='')return date('Y-m-d'); foreach(['d/m/y','d/m/Y','d-m-y','d-m-Y','Y-m-d'] as $f){$d=DateTime::createFromFormat('!'.$f,$v); if($d)return $d->format('Y-m-d');} if(is_numeric($v)){ $base=new DateTime('1899-12-30'); $base->modify('+'.((int)$v).' days'); return $base->format('Y-m-d'); } $ts=strtotime($v); return $ts?date('Y-m-d',$ts):date('Y-m-d'); }
function norm_phone($p){$p=preg_replace('/\D+/','',(string)$p); return strlen($p)>10?substr($p,-10):$p;}
function norm_name($n){$n=preg_replace('/\s+/',' ',trim((string)$n)); return mb_strtolower($n);}

$branches=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
$selectedBranch=is_main_admin()?(int)($_POST['branch_id']??$_GET['branch_id']??0):current_branch_id();
$msg='';$err='';$preview=[];$imported=0;$created=0;$matched=0;$skipped=0;
if($_SERVER['REQUEST_METHOD']==='POST' && isset($_FILES['excel_file'])){
 try{
  if($selectedBranch<1)throw new RuntimeException('Please select the branch for this Excel data.');
  if(($_FILES['excel_file']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_OK)throw new RuntimeException('Please select a valid .xlsx file.');
  $rows=xlsx_rows($_FILES['excel_file']['tmp_name']); if(count($rows)<2)throw new RuntimeException('The Excel file has no data rows.');
  $headers=array_map(fn($x)=>mb_strtolower(trim((string)$x)), $rows[0]);
  $idx=[]; foreach($headers as $i=>$h)$idx[$h]=$i;
  $dateI=$idx['date']??null;$detailsI=$idx['customer details']??null;$amountI=$idx['amount']??null;$monthsI=$idx['paid months']??($idx['months']??null);
  if($detailsI===null||$amountI===null||$monthsI===null)throw new RuntimeException('Excel columns required: Customer Details, Amount and Paid Months.');
  $schemeStmt=$pdo->query("SELECT id FROM schemes WHERE active=1 AND LOWER(TRIM(scheme_name)) LIKE '%monthly gold card renewal%' ORDER BY id LIMIT 1"); $schemeId=(int)$schemeStmt->fetchColumn();
  if($schemeId<1){$schemeStmt=$pdo->query("SELECT id FROM schemes WHERE active=1 AND LOWER(TRIM(scheme_name)) LIKE '%monthly gold card%' ORDER BY id LIMIT 1");$schemeId=(int)$schemeStmt->fetchColumn();}
  if($schemeId<1)throw new RuntimeException('Monthly Gold Card Renewal scheme was not found.');
  $pdo->exec("CREATE TABLE IF NOT EXISTS gold_monthly_excel_imports (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, import_batch VARCHAR(40) NOT NULL, customer_id INT NOT NULL, branch_id INT NOT NULL, scheme_id INT NOT NULL, source_date DATE NOT NULL, month_start DATE NOT NULL, amount DECIMAL(12,2) NOT NULL DEFAULT 0, months_count INT NOT NULL DEFAULT 1, collector_name VARCHAR(190) NULL, source_row INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, UNIQUE KEY uq_excel_customer_month (customer_id,branch_id,month_start), KEY idx_excel_batch(import_batch), KEY idx_excel_customer(customer_id,branch_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
  $batch='EXL'.date('YmdHis').bin2hex(random_bytes(3)); $pdo->beginTransaction();
  $find=$pdo->prepare('SELECT id,customer_name,phone FROM customers WHERE branch_id=?'); $find->execute([$selectedBranch]); $customers=$find->fetchAll(PDO::FETCH_ASSOC);
  $insertCustomer=$pdo->prepare('INSERT INTO customers(customer_code,customer_name,phone,address,branch_id) VALUES(?,?,?,?,?)');
  $updateCode=$pdo->prepare('UPDATE customers SET customer_code=? WHERE id=?');
  $ins=$pdo->prepare('INSERT INTO gold_monthly_excel_imports(import_batch,customer_id,branch_id,scheme_id,source_date,month_start,amount,months_count,collector_name,source_row) VALUES(?,?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE amount=VALUES(amount),months_count=VALUES(months_count),source_date=VALUES(source_date),collector_name=VALUES(collector_name),import_batch=VALUES(import_batch)');
  $branchStmt=$pdo->prepare('SELECT branch_name,branch_code FROM branches WHERE id=?');$branchStmt->execute([$selectedBranch]);$branch=$branchStmt->fetch();
  foreach(array_slice($rows,1) as $ri=>$r){$sourceRow=$ri+2;$d=parse_customer_details($r[$detailsI]??'');$name=trim($d['name']);$phone=norm_phone($d['phone']);$amount=(float)($r[$amountI]??0);$months=max(1,min(11,(int)($r[$monthsI]??1)));$date=excel_date_to_ymd($dateI!==null?($r[$dateI]??''):date('Y-m-d'));$collector=''; if(isset($idx['collector / staff details'])){$cp=preg_split('/\r?\n/',trim((string)($r[$idx['collector / staff details']]??'')));$collector=trim($cp[0]??'');} if($name===''){ $skipped++; continue; }
    $cid=0; foreach($customers as $c){if($phone!==''&&norm_phone($c['phone'])===$phone && norm_name($c['customer_name'])===norm_name($name)){ $cid=(int)$c['id']; break; }}
    if(!$cid && $phone!==''){foreach($customers as $c){if(norm_phone($c['phone'])===$phone){$cid=(int)$c['id'];break;}}}
    if(!$cid){$code='TMP'.bin2hex(random_bytes(8));$insertCustomer->execute([$code,$name,$phone,$d['location'],$selectedBranch]);$cid=(int)$pdo->lastInsertId();$updateCode->execute([function_exists('customer_display_code')?customer_display_code($cid):$code,$cid]);$customers[]=['id'=>$cid,'customer_name'=>$name,'phone'=>$phone];$created++;}else $matched++;
    $cursor=new DateTime(substr($date,0,7).'-01');
    // Paid Months means how many months this customer has already paid in the Excel history.
    for($m=0;$m<$months;$m++){ $ym=$cursor->format('Y-m-01'); $ins->execute([$batch,$cid,$selectedBranch,$schemeId,$date,$ym,$amount,$months,$collector,$sourceRow]); $cursor->modify('+1 month'); $imported++; }
  }
  $pdo->commit(); $msg="Import completed. $matched existing customers matched, $created customers created, $imported month records updated.";
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();$err=$e->getMessage();}
}
$title='Gold Monthly Excel Import'; require 'header.php';
?>
<style>.imp-hero{background:linear-gradient(120deg,#0b3a87,#1768cf,#6a28d9);color:#fff;border-radius:16px;padding:22px;margin-bottom:16px}.imp-card{background:#fff;border:1px solid #dbe4ef;border-radius:14px;padding:18px;margin-bottom:15px}.imp-card h2{margin-top:0}.imp-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:14px}.imp-grid label{font-weight:700}.imp-grid select,.imp-grid input{display:block;width:100%;margin-top:6px;padding:11px;border:1px solid #cbd5e1;border-radius:8px}.imp-btn{background:#1768cf;color:#fff;border:0;border-radius:9px;padding:12px 18px;font-weight:800;cursor:pointer}.imp-note{background:#eff6ff;border:1px solid #bfdbfe;border-radius:10px;padding:12px;color:#1e3a8a;margin-top:12px}.ok{background:#dcfce7;color:#166534;padding:12px;border-radius:9px}.bad{background:#fee2e2;color:#991b1b;padding:12px;border-radius:9px}@media(max-width:700px){.imp-grid{grid-template-columns:1fr}}</style>
<div class="imp-hero"><h1>Monthly Gold Card – Excel Import</h1><p>Import your existing manual-book customer history without requiring a customer code.</p></div>
<?php if($msg): ?><div class="ok">✓ <?=e($msg)?></div><?php endif; ?><?php if($err): ?><div class="bad">✕ <?=e($err)?></div><?php endif; ?>
<section class="imp-card"><h2>Upload Existing Customer Excel</h2><form method="post" enctype="multipart/form-data"><div class="imp-grid"><label>Branch<select name="branch_id" required><option value="">Select branch</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=$selectedBranch===(int)$b['id']?'selected':''?>><?=e($b['branch_name'].' ('.$b['branch_code'].')')?></option><?php endforeach; ?></select></label><label>Excel File (.xlsx)<input type="file" name="excel_file" accept=".xlsx" required></label></div><button class="imp-btn" type="submit" style="margin-top:15px">Upload & Update Gold Monthly</button></form><div class="imp-note"><b>Expected Excel columns:</b> Date, Customer Details, Collector / Staff Details, Amount, Paid Months.<br>Customer Details can contain 3 lines: <b>Customer Name</b>, <b>Location</b>, <b>Mobile</b>.<br><b>Paid Months</b> means the number of already-paid Gold Monthly months. Customer code is not required.</div></section>
<section class="imp-card"><h2>How your uploaded file is handled</h2><ul><li>Existing customer is matched by mobile + name; mobile-only fallback is used when the name formatting differs.</li><li>If no match exists, a customer record is created and the software generates its customer code automatically.</li><li>Paid months are added sequentially from the Excel row's month.</li><li>Existing paid calendar months are not duplicated.</li><li>This import does not alter OCR, UTR, payment approval or normal billing transactions.</li></ul></section>
<?php require 'footer.php'; ?>
