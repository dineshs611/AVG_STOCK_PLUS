<?php
require_once __DIR__.'/product_common.php';
if(!is_main_admin()){http_response_code(403);exit('Main Admin access required.');}
$isMainAdmin = is_main_admin();

$msg=''; $err='';

if(empty($_SESSION['product_purchase_token'])) $_SESSION['product_purchase_token']=bin2hex(random_bytes(16));

/* Main Admin only: edit/delete a completed product sale from All Branch Product Sales. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='delete_product_sale'){
    try{
        check_csrf();
        $saleId=(int)($_POST['sale_id']??0);
        if($saleId<1) throw new Exception('Invalid sale transaction.');
        $pdo->beginTransaction();
        $q=$pdo->prepare('SELECT * FROM product_sales WHERE id=? FOR UPDATE');
        $q->execute([$saleId]);
        $sale=$q->fetch(PDO::FETCH_ASSOC);
        if(!$sale) throw new Exception('Product sale not found.');
        /* Restore the sold quantity to the selling branch before deleting the sale. */
        product_change_stock($pdo,(int)$sale['branch_id'],(int)$sale['product_id'],(float)$sale['qty']);
        $pdo->prepare('DELETE FROM product_sales WHERE id=?')->execute([$saleId]);
        $pdo->commit();
        $msg='Product sale deleted successfully and branch stock restored.';
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

/* Excel Product Import helpers (XLSX/CSV). This imports product master data only;
   Central Godown stock remains 0 until a Central Purchase is entered. */
function product_xlsx_col_to_index(string $letters): int {
    $n = 0;
    $letters = strtoupper(preg_replace('/[^A-Z]/', '', $letters));
    for ($i=0; $i < strlen($letters); $i++) {
        $n = $n * 26 + (ord($letters[$i]) - 64);
    }
    return max(0, $n - 1);
}
function product_xlsx_cell_value($cell, array $sharedStrings): string {
    $type = (string)$cell['t'];
    if ($type === 'inlineStr') {
        return trim((string)($cell->is->t ?? ''));
    }
    $v = trim((string)($cell->v ?? ''));
    if ($type === 's') {
        $idx = (int)$v;
        return trim($sharedStrings[$idx] ?? '');
    }
    return $v;
}
function product_read_xlsx(string $file): array {
    if (!class_exists('ZipArchive')) throw new Exception('PHP ZipArchive extension is required for Excel (.xlsx) import.');
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) throw new Exception('Unable to open the Excel file.');
    $shared = [];
    $ss = $zip->getFromName('xl/sharedStrings.xml');
    if ($ss !== false) {
        $xml = @simplexml_load_string($ss);
        if ($xml) {
            foreach ($xml->si as $si) {
                $parts = [];
                foreach ($si->xpath('.//*[local-name()="t"]') as $t) $parts[] = (string)$t;
                $shared[] = implode('', $parts);
            }
        }
    }
    $sheetName = 'xl/worksheets/sheet1.xml';
    $workbook = $zip->getFromName('xl/workbook.xml');
    if ($workbook !== false) {
        $wb = @simplexml_load_string($workbook);
        if ($wb) {
            $rels = $wb->xpath('//*[local-name()="sheet"]');
            if ($rels && isset($rels[0]['r:id'])) {
                $rid = (string)$rels[0]['r:id'];
                $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
                if ($relsXml !== false) {
                    $rx = @simplexml_load_string($relsXml);
                    foreach ($rx->Relationship as $rel) {
                        if ((string)$rel['Id'] === $rid) {
                            $target = ltrim((string)$rel['Target'], '/');
                            $sheetName = (strpos($target, 'xl/') === 0) ? $target : 'xl/'.$target;
                            break;
                        }
                    }
                }
            }
        }
    }
    $sheet = $zip->getFromName($sheetName);
    $zip->close();
    if ($sheet === false) throw new Exception('Excel worksheet could not be read.');
    $sx = @simplexml_load_string($sheet);
    if (!$sx) throw new Exception('Excel worksheet is invalid.');
    $rows = [];
    foreach ($sx->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
        $values = [];
        foreach ($row->xpath('./*[local-name()="c"]') as $cell) {
            $ref = (string)$cell['r'];
            preg_match('/^([A-Z]+)/i', $ref, $m);
            $idx = isset($m[1]) ? product_xlsx_col_to_index($m[1]) : count($values);
            $values[$idx] = product_xlsx_cell_value($cell, $shared);
        }
        if ($values) {
            $max = max(array_keys($values));
            $out = array_fill(0, $max + 1, '');
            foreach ($values as $k => $v) $out[$k] = $v;
            $rows[] = $out;
        }
    }
    return $rows;
}
function product_read_csv(string $file): array {
    $fh = fopen($file, 'rb');
    if (!$fh) throw new Exception('Unable to open the CSV file.');
    $rows = [];
    while (($row = fgetcsv($fh)) !== false) $rows[] = array_map(static fn($v) => trim((string)$v), $row);
    fclose($fh);
    return $rows;
}
function product_xlsx_escape(string $v): string {
    return htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
}
function product_make_template_xls(): void {
    // HTML table saved as .xls: works with Microsoft Excel/LibreOffice and does not require ZipArchive.
    $headers = ['SKU','Product Name','Category','Unit','Purchase Price','Sale Price'];
    $example = ['7860','Thailam','Bioceramic Wellness Kit','Piece','150','200'];
    header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
    header('Content-Disposition: attachment; filename="product_import_template.xls"');
    echo "\xEF\xBB\xBF";
    echo '<html><head><meta charset="UTF-8"><style>th{background:#0b5ed7;color:#fff;font-weight:bold}td,th{border:1px solid #ccc;padding:6px}</style></head><body>';
    echo '<table><tr>';
    foreach($headers as $h) echo '<th>'.htmlspecialchars($h,ENT_QUOTES,'UTF-8').'</th>';
    echo '</tr><tr>';
    foreach($example as $v) echo '<td>'.htmlspecialchars($v,ENT_QUOTES,'UTF-8').'</td>';
    echo '</tr></table>';
    echo '<p>Delete the example row and enter your products. Required columns: SKU and Product Name.</p>';
    echo '</body></html>';
    exit;
}

if($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['action']??'')==='download_product_template'){
    product_make_template_xls();
}

/* Main Admin: branch-wise product sales Excel export. The optional branch_id
   filter matches the branch selector on this page; 0/blank exports all active branches. */
if($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['action']??'')==='download_branch_sales_excel'){
    $branchId=(int)($_GET['branch_id']??0);
    $sql="SELECT ps.invoice_no,ps.sale_date,b.branch_name,b.branch_code,p.sku,p.product_name,
                 ps.qty,ps.unit_price,ps.total_amount,ps.payment_method,ps.customer_name,ps.sale_ref
          FROM product_sales ps
          JOIN products p ON p.id=ps.product_id
          JOIN branches b ON b.id=ps.branch_id
          WHERE b.active=1";
    $params=[];
    if($branchId>0){ $sql.=' AND b.id=?'; $params[]=$branchId; }
    $sql.=' ORDER BY ps.sale_date DESC, ps.id DESC';
    $q=$pdo->prepare($sql); $q->execute($params);
    $rows=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $rows[]=[
            $r['branch_name'].' ('.$r['branch_code'].')',
            $r['invoice_no'] ?: ($r['sale_ref'] ?: '-'),
            $r['sale_date'], $r['sku'], $r['product_name'],
            $r['qty'], $r['unit_price'], $r['total_amount'],
            $r['payment_method'] ?: 'Cash', $r['customer_name'] ?: '-', $r['sale_ref'] ?: '-'
        ];
    }
    $title=$branchId>0 ? 'AVG STOCK PLUS BRANCH PRODUCT SALES REPORT' : 'AVG STOCK PLUS ALL BRANCH PRODUCT SALES REPORT';
    $filename='agilavetri-'.($branchId>0?'branch':'all-branch').'-product-sales-'.date('Ymd_His');
    product_xlsx_download($filename,
        ['Branch','Invoice No','Sale Date','SKU','Product','Quantity','Unit Price','Total Amount','Payment','Customer','Sale Reference'],
        $rows,$title);
}

if($_SERVER['REQUEST_METHOD']==='POST'){
    check_csrf();
    $action=$_POST['action']??'';
    if(in_array($action,['edit_product','delete_product','edit_stock','delete_stock','import_products'],true) && !$isMainAdmin){
        http_response_code(403);
        exit('Only Main Admin can edit or delete products or stock.');
    }
    try{
        $pdo->beginTransaction();

        if($action==='import_products'){
            if(empty($_FILES['product_excel']) || $_FILES['product_excel']['error'] !== UPLOAD_ERR_OK)
                throw new Exception('Please select a valid Excel (.xlsx) or CSV file.');
            $file = $_FILES['product_excel'];
            if((int)$file['size'] > 5 * 1024 * 1024) throw new Exception('Excel file is too large. Maximum size is 5 MB.');
            $ext = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
            if(!in_array($ext,['xlsx','xls','csv'],true)) throw new Exception('Only .xlsx, .xls or .csv files are supported.');
            if($ext === 'csv') {
                $rows = product_read_csv($file['tmp_name']);
            } elseif($ext === 'xls') {
                // The downloadable .xls template is an Excel-compatible HTML table.
                $html = file_get_contents($file['tmp_name']);
                if($html === false) throw new Exception('Unable to read the Excel file.');
                libxml_use_internal_errors(true);
                $dom = new DOMDocument();
                if(!@$dom->loadHTML($html)) throw new Exception('Invalid Excel .xls file.');
                $rows = [];
                foreach($dom->getElementsByTagName('tr') as $tr) {
                    $row=[];
                    foreach($tr->childNodes as $cell) {
                        if($cell->nodeType===XML_ELEMENT_NODE && ($cell->nodeName==='td' || $cell->nodeName==='th')) $row[]=trim(preg_replace('/\s+/',' ',html_entity_decode($cell->textContent, ENT_QUOTES, 'UTF-8')));
                    }
                    if($row) $rows[]=$row;
                }
                libxml_clear_errors();
            } else {
                $rows = product_read_xlsx($file['tmp_name']);
            }
            if(count($rows) < 2) throw new Exception('The Excel file has no product rows.');
            $header = array_map(static fn($v)=>strtolower(trim(preg_replace('/\s+/',' ',(string)$v))), $rows[0]);
            $findCol = static function(array $aliases) use ($header): int {
                foreach($aliases as $alias){
                    $idx = array_search(strtolower($alias), $header, true);
                    if($idx !== false) return (int)$idx;
                }
                return -1;
            };
            /*
             * Supported source formats:
             * 1) Normal import: SKU, Product Name, Category, Unit, Purchase Price, Sale Price
             * 2) AVG product price list: Category, S.No, Product / SKU Name, Pack / Gms,
             *    Units, Unit Value, MRP (₹)
             *
             * For the AVG price list, Product / SKU Name becomes Product Name,
             * MRP (₹) becomes Sale Price, Unit Value becomes Purchase Price and
             * SKU is generated from Category + S.No (for example SM-001).
             */
            $cSku=$findCol(['sku','product sku','code','product code']);
            $cName=$findCol(['product name','product','name','product / sku name','product/sku name']);
            $cCat=$findCol(['category','product category']);
            $cUnit=$findCol(['unit','uom','units']);
            $cBuy=$findCol(['purchase price','purchase','cost price','cost','unit value']);
            $cSell=$findCol(['sale price','selling price','sales price','price','mrp','mrp (₹)','mrp (rs)','mrp (inr)']);
            $cSerial=$findCol(['s.no','s no','serial no','serial number','sl no','sl.no']);
            $cPack=$findCol(['pack / gms','pack/gms','pack','gms','grams']);

            if($cName<0) throw new Exception('Excel headers must contain Product Name or Product / SKU Name.');

            $isAvgPriceList = ($cSku<0 && $cSell>=0 && $cCat>=0 && $cSerial>=0 && $cBuy>=0);
            $insert=$pdo->prepare('INSERT INTO products(sku,product_name,category,unit,purchase_price,sale_price,created_by) VALUES(?,?,?,?,?,?,?)');
            $update=$pdo->prepare('UPDATE products SET product_name=?,category=?,unit=?,purchase_price=?,sale_price=?,active=1 WHERE sku=?');
            $check=$pdo->prepare('SELECT id FROM products WHERE sku=? LIMIT 1');
            $added=0; $updated=0; $duplicates=0; $invalid=0; $errors=[];
            $categoryCounters=[];
            $categoryCodes=[
                'SAVORIES & MIX'=>'SM',
                'SPROUTED FLOURS'=>'SF',
                'FLOURS & MIXES'=>'FM',
                'MASALA POWDERS'=>'MP',
                'PEANUT CHIKKI'=>'PC'
            ];
            foreach(array_slice($rows,1) as $rowNo=>$row){
                $excelRow=$rowNo+2;
                $cat=$cCat>=0 ? trim((string)($row[$cCat]??'')) : '';
                $name=trim((string)($row[$cName]??''));
                if($name==='' && $cat==='') continue;

                $serial=$cSerial>=0 ? trim((string)($row[$cSerial]??'')) : '';
                $sku=$cSku>=0 ? trim((string)($row[$cSku]??'')) : '';
                if($sku==='' && $isAvgPriceList){
                    $code=$categoryCodes[$cat] ?? '';
                    if($code===''){
                        $clean=preg_replace('/[^A-Z0-9]+/','',strtoupper($cat));
                        $code=substr($clean,0,3) ?: 'AVG';
                    }
                    $sku=$code.'-'.str_pad((string)((int)$serial),3,'0',STR_PAD_LEFT);
                    $categoryCounters[$sku]=true;
                }

                $unit=$cUnit>=0 ? trim((string)($row[$cUnit]??'')) : '';
                if($unit==='') $unit='Nos';
                $buy=$cBuy>=0 ? (float)str_replace([',','₹','Rs.','Rs','INR'],'',(string)($row[$cBuy]??0)) : 0;
                $sell=$cSell>=0 ? (float)str_replace([',','₹','Rs.','INR'],'',(string)($row[$cSell]??0)) : 0;

                if($sku==='' || $name===''){
                    $invalid++; if(count($errors)<10) $errors[]="Row {$excelRow}: SKU and Product Name are required (or use the AVG price-list format)."; continue;
                }
                if($buy<0 || $sell<0){
                    $invalid++; if(count($errors)<10) $errors[]="Row {$excelRow}: price cannot be negative."; continue;
                }

                $check->execute([$sku]);
                $existingId=$check->fetchColumn();
                if($existingId){
                    /* Re-importing the same price list updates the product master prices instead of skipping it. */
                    $update->execute([$name,$cat,$unit,$buy,$sell,$sku]);
                    $updated++;
                } else {
                    $insert->execute([$sku,$name,$cat,$unit,$buy,$sell,$_SESSION['uid']??null]);
                    $added++;
                }
            }
            $msg="Excel import completed: {$added} product(s) added, {$updated} existing product(s) updated, {$invalid} invalid row(s) skipped.";
            if($errors) $msg .= ' Details: '.implode(' | ',$errors);

        } elseif($action==='add_product'){
            $sku=trim($_POST['sku']??'');
            $name=trim($_POST['product_name']??'');
            $cat=trim($_POST['category']??'');
            $unit=trim($_POST['unit']??'Nos')?:'Nos';
            $buy=(float)($_POST['purchase_price']??0);
            $sell=(float)($_POST['sale_price']??0);

            if($sku===''||$name==='') throw new Exception('Enter SKU and product name.');

            $q=$pdo->prepare('INSERT INTO products(sku,product_name,category,unit,purchase_price,sale_price,created_by) VALUES(?,?,?,?,?,?,?)');
            $q->execute([$sku,$name,$cat,$unit,$buy,$sell,$_SESSION['uid']??null]);
            $msg='Product created successfully.';

        } elseif($action==='edit_product'){
            $pid=(int)($_POST['product_id']??0);
            $sku=trim($_POST['sku']??'');
            $name=trim($_POST['product_name']??'');
            $cat=trim($_POST['category']??'');
            $unit=trim($_POST['unit']??'Nos')?:'Nos';
            $buy=(float)($_POST['purchase_price']??0);
            $sell=(float)($_POST['sale_price']??0);
            $active=isset($_POST['active']) ? 1 : 0;
            if($pid<1||$sku===''||$name==='') throw new Exception('Enter SKU and product name.');
            $q=$pdo->prepare('UPDATE products SET sku=?,product_name=?,category=?,unit=?,purchase_price=?,sale_price=?,active=? WHERE id=?');
            $q->execute([$sku,$name,$cat,$unit,$buy,$sell,$active,$pid]);
            $msg='Product updated successfully.';

        } elseif($action==='delete_product'){
            $pid=(int)($_POST['product_id']??0);
            if($pid<1) throw new Exception('Invalid product.');
            $q=$pdo->prepare('SELECT product_name FROM products WHERE id=?');
            $q->execute([$pid]);
            $productName=$q->fetchColumn();
            if(!$productName) throw new Exception('Product not found.');

            $checks=[
                'stock'=>'SELECT COALESCE(SUM(ABS(qty)),0) FROM product_stock WHERE product_id=?',
                'purchases'=>'SELECT COUNT(*) FROM product_purchases WHERE product_id=?',
                'transfers'=>'SELECT COUNT(*) FROM product_transfers WHERE product_id=?',
                'sales'=>'SELECT COUNT(*) FROM product_sales WHERE product_id=?'
            ];
            foreach($checks as $label=>$sql){
                $q=$pdo->prepare($sql);
                $q->execute([$pid]);
                $v=$q->fetchColumn();
                if((float)$v>0) throw new Exception('This product cannot be deleted because it already has stock or transaction history. Use Edit and set Active to No instead.');
            }
            $q=$pdo->prepare('DELETE FROM products WHERE id=?');
            $q->execute([$pid]);
            $msg='Product deleted successfully.';

        } elseif($action==='purchase'){
            // Main Admin purchases are received into Central Godown first.
            // One purchase can contain multiple products; all rows are saved atomically.
            $date=$_POST['purchase_date']??date('Y-m-d');
            $supplier=trim($_POST['supplier_name']??'');
            $ref=trim($_POST['purchase_ref']??'');
            $token=(string)($_POST['purchase_token']??'');
            $productIds=$_POST['product_id']??[];
            $qtys=$_POST['qty']??[];
            $costs=$_POST['unit_cost']??[];

            if(!is_array($productIds) || !is_array($qtys) || !is_array($costs))
                throw new Exception('Invalid purchase rows. Please refresh and try again.');
            if(empty($_SESSION['product_purchase_token']) || !hash_equals((string)$_SESSION['product_purchase_token'],$token))
                throw new Exception('This purchase form was already submitted. Please refresh the page before entering another purchase.');

            $rows=[]; $seenProducts=[];
            $rowCount=max(count($productIds),count($qtys),count($costs));
            for($i=0;$i<$rowCount;$i++){
                $pid=(int)($productIds[$i]??0);
                $qty=(float)($qtys[$i]??0);
                $cost=(float)($costs[$i]??0);
                if($pid===0 && $qty<=0 && $cost<=0) continue;
                if($pid<1 || $qty<=0) throw new Exception('Each purchase row must have a product and a valid quantity.');
                if($cost<0) throw new Exception('Unit Cost cannot be negative.');
                if(isset($seenProducts[$pid])) throw new Exception('The same product cannot be added twice in one purchase. Combine its quantity into one row.');
                $seenProducts[$pid]=true;
                $rows[]=['product_id'=>$pid,'qty'=>$qty,'unit_cost'=>$cost,'total'=>round($qty*$cost,2)];
            }
            if(!$rows) throw new Exception('Add at least one product to the purchase.');

            $productCheck=$pdo->prepare('SELECT id FROM products WHERE id=? AND active=1 LIMIT 1');
            foreach($rows as $r){
                $productCheck->execute([$r['product_id']]);
                if(!$productCheck->fetchColumn()) throw new Exception('One of the selected products is invalid or inactive.');
            }

            // If the same non-empty Purchase Ref was used for the same product batch moments ago, block it.
            if($ref!==''){
                $recentQ=$pdo->prepare('SELECT product_id,qty,unit_cost FROM product_purchases WHERE branch_id=0 AND purchase_date=? AND supplier_name=? AND purchase_ref=? AND created_at>=DATE_SUB(NOW(),INTERVAL 15 SECOND) ORDER BY id');
                $recentQ->execute([$date,$supplier,$ref]);
                $recent=[];
                while($rr=$recentQ->fetch(PDO::FETCH_ASSOC)) $recent[]=[(int)$rr['product_id'],(float)$rr['qty'],(float)$rr['unit_cost']];
                $requested=array_map(static fn($r)=>[$r['product_id'],$r['qty'],$r['unit_cost']],$rows);
                usort($recent,static fn($a,$b)=>$a[0]<=>$b[0]);
                usort($requested,static fn($a,$b)=>$a[0]<=>$b[0]);
                if($recent && $recent===$requested) throw new Exception('Duplicate purchase blocked. The same Purchase Ref and product batch was already recorded.');
            }

            $q=$pdo->prepare('INSERT INTO product_purchases(product_id,branch_id,qty,unit_cost,total_amount,supplier_name,purchase_ref,purchase_date,created_by) VALUES(?,?,?,?,?,?,?,?,?)');
            foreach($rows as $r){
                $q->execute([$r['product_id'],0,$r['qty'],$r['unit_cost'],$r['total'],$supplier,$ref,$date,$_SESSION['uid']??null]);
                product_change_stock($pdo,0,$r['product_id'],$r['qty']);
            }
            unset($_SESSION['product_purchase_token']);
            $_SESSION['product_purchase_token']=bin2hex(random_bytes(16));
            $msg=count($rows).' product(s) purchased and added to Central Godown stock. Transfer them to branches when required.';
        } elseif($action==='edit_purchase'){
            $purchaseId=(int)($_POST['purchase_id']??0);
            $qty=(float)($_POST['qty']??0);
            $cost=(float)($_POST['unit_cost']??0);
            $date=$_POST['purchase_date']??date('Y-m-d');
            $supplier=trim($_POST['supplier_name']??'');
            $ref=trim($_POST['purchase_ref']??'');
            if($purchaseId<1||$qty<=0) throw new Exception('Enter a valid purchase quantity.');
            $q=$pdo->prepare('SELECT * FROM product_purchases WHERE id=? AND branch_id=0 FOR UPDATE');
            $q->execute([$purchaseId]); $old=$q->fetch(PDO::FETCH_ASSOC);
            if(!$old) throw new Exception('Central purchase record not found.');
            $delta=$qty-(float)$old['qty'];
            $current=product_stock_qty($pdo,0,(int)$old['product_id']);
            if($delta<0 && $current < abs($delta))
                throw new Exception('Cannot reduce this purchase quantity because the stock has already been transferred. Current Central Stock: '.number_format($current,3));
            if($delta!=0) product_change_stock($pdo,0,(int)$old['product_id'],$delta);
            $q=$pdo->prepare('UPDATE product_purchases SET qty=?,unit_cost=?,total_amount=?,supplier_name=?,purchase_ref=?,purchase_date=? WHERE id=? AND branch_id=0');
            $q->execute([$qty,$cost,round($qty*$cost,2),$supplier,$ref,$date,$purchaseId]);
            $msg='Central purchase updated successfully.';

        } elseif($action==='delete_purchase'){
            $purchaseId=(int)($_POST['purchase_id']??0);
            if($purchaseId<1) throw new Exception('Invalid purchase record.');
            $q=$pdo->prepare('SELECT * FROM product_purchases WHERE id=? AND branch_id=0 FOR UPDATE');
            $q->execute([$purchaseId]); $old=$q->fetch(PDO::FETCH_ASSOC);
            if(!$old) throw new Exception('Central purchase record not found.');
            $current=product_stock_qty($pdo,0,(int)$old['product_id']);
            $purchaseQty=(float)$old['qty'];

            /*
             * Allow Main Admin to delete the purchase even when part of the
             * quantity has already been transferred/used.  We only remove
             * the quantity that is still physically present in Central Godown,
             * so Central stock can never become negative.  Branch stock and
             * existing transfer/sale history are left unchanged and can be
             * cleared separately from Product Statement / Stock & Sales Report.
             */
            $removeFromCentral=min(max($current,0.0),max($purchaseQty,0.0));
            if($removeFromCentral>0){
                product_change_stock($pdo,0,(int)$old['product_id'],-$removeFromCentral);
            }

            $q=$pdo->prepare('DELETE FROM product_purchases WHERE id=? AND branch_id=0');
            $q->execute([$purchaseId]);
            $msg='Central purchase deleted successfully. Remaining Central stock was adjusted without affecting branch stock.';

        } elseif($action==='edit_stock'){
            $branchId=(int)($_POST['stock_branch_id']??0);
            $pid=(int)($_POST['stock_product_id']??0);
            $qty=(float)($_POST['stock_qty']??0);
            if($branchId<1||$pid<1||$qty<0) throw new Exception('Invalid branch stock quantity.');

            $q=$pdo->prepare('SELECT p.product_name,b.branch_name FROM products p JOIN branches b ON b.id=? WHERE p.id=? AND b.active=1');
            $q->execute([$branchId,$pid]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row) throw new Exception('Branch or product not found.');

            $q=$pdo->prepare('INSERT INTO product_stock(branch_id,product_id,qty) VALUES(?,?,?) ON DUPLICATE KEY UPDATE qty=VALUES(qty),updated_at=CURRENT_TIMESTAMP');
            $q->execute([$branchId,$pid,$qty]);
            $msg='Branch stock updated successfully.';

        } elseif($action==='delete_stock'){
            $branchId=(int)($_POST['stock_branch_id']??0);
            $pid=(int)($_POST['stock_product_id']??0);
            if($branchId<1||$pid<1) throw new Exception('Invalid branch stock record.');

            $q=$pdo->prepare('SELECT ps.qty,p.product_name,b.branch_name FROM product_stock ps JOIN products p ON p.id=ps.product_id JOIN branches b ON b.id=ps.branch_id WHERE ps.branch_id=? AND ps.product_id=? AND b.active=1 FOR UPDATE');
            $q->execute([$branchId,$pid]);
            $row=$q->fetch(PDO::FETCH_ASSOC);
            if(!$row) throw new Exception('Branch stock record not found.');

            $q=$pdo->prepare('DELETE FROM product_stock WHERE branch_id=? AND product_id=?');
            $q->execute([$branchId,$pid]);
            $msg='Branch stock deleted successfully.';

        } elseif($action==='transfer'){
            $pid=(int)($_POST['product_id']??0);
            $from=(int)($_POST['from_branch_id']??-1);
            $to=(int)($_POST['to_branch_id']??0);
            $qty=(float)($_POST['qty']??0);
            $date=$_POST['transfer_date']??date('Y-m-d');
            $ref=trim($_POST['transfer_ref']??'');
            $notes=trim($_POST['notes']??'');

            // Main Admin distributes stock only from Central Godown to a branch.
            if($pid<1||$from!==0||$to<1||$qty<=0)
                throw new Exception('Stock can be transferred only from Central Godown to a branch.');

            if(product_stock_qty($pdo,0,$pid)<$qty)
                throw new Exception('Insufficient source stock. Available: '.number_format(product_stock_qty($pdo,$from,$pid),3));

            $q=$pdo->prepare('INSERT INTO product_transfers(product_id,from_branch_id,to_branch_id,qty,transfer_date,transfer_ref,notes,created_by) VALUES(?,?,?,?,?,?,?,?)');
            $q->execute([$pid,$from,$to,$qty,$date,$ref,$notes,$_SESSION['uid']??null]);
            product_change_stock($pdo,0,$pid,-$qty);
            product_change_stock($pdo,$to,$pid,$qty);
            $msg='Stock transferred successfully.';
        }

        $pdo->commit();
    }catch(Throwable $e){
        if($pdo->inTransaction()) $pdo->rollBack();
        $err=$e->getMessage();
    }
}

$products=$pdo->query('SELECT * FROM products ORDER BY active DESC,product_name')->fetchAll();
$branches=$pdo->query('SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name')->fetchAll();

$stock=$pdo->query(
    "SELECT ps.branch_id,ps.product_id,ps.qty,
            b.branch_name,b.branch_code,
            p.sku,p.product_name,p.unit,p.purchase_price,p.sale_price
     FROM product_stock ps
     LEFT JOIN branches b ON b.id=ps.branch_id
     JOIN products p ON p.id=ps.product_id
     WHERE ps.qty<>0
     ORDER BY ps.branch_id,b.branch_name,p.product_name"
)->fetchAll();

$title='Product Management';
require 'header.php';
?>
<div class="page-head product-page-head">
  <div>
    <h1>Product Management</h1>
    <p class="hint">Main Admin controls products, Central Godown purchases, branch-wise stock distribution and transfers. This module is separate from Old Billing / Collection.</p>
  </div>
  <?php if($isMainAdmin): ?>
  <button type="button" class="excel-import-top-btn" onclick="openExcelImport()" title="Import multiple products from Excel / CSV">▣ Excel Import</button>
  <?php endif; ?>
</div>

<?php if($isMainAdmin): ?>
<div id="excelImportModal" class="excel-import-modal" hidden>
  <div class="excel-import-backdrop" onclick="closeExcelImport()"></div>
  <section class="excel-import-dialog" role="dialog" aria-modal="true" aria-labelledby="excelImportTitle">
    <div class="excel-import-dialog-head">
      <div>
        <h2 id="excelImportTitle">Excel Import</h2>
        <p class="hint">Add multiple products from Excel / CSV in one upload.</p>
      </div>
      <button type="button" class="excel-import-close" onclick="closeExcelImport()" aria-label="Close">×</button>
    </div>
    <form method="post" enctype="multipart/form-data" class="excel-import-form">
      <input type="hidden" name="csrf" value="<?=e(csrf())?>">
      <input type="hidden" name="action" value="import_products">
      <label>Excel / CSV File
        <input type="file" name="product_excel" accept=".xlsx,.xls,.csv" required>
      </label>
      <div class="excel-import-actions">
        <button type="submit">Upload &amp; Add Products</button>
        <a class="button" href="?action=download_product_template">Download Excel Template</a>
      </div>
      <div class="hint">Columns: <strong>SKU, Product Name, Category, Unit, Purchase Price, Sale Price</strong>. Existing SKU values are skipped. Product import does not add Central Godown stock.</div>
    </form>
  </section>
</div>
<?php endif; ?>

<?php if($msg):?><div class="alert success"><?=e($msg)?></div><?php endif;?>
<?php if($err):?><div class="alert error"><?=e($err)?></div><?php endif;?>


<?php
$unitOptions = ['Nos','Piece','Box','Packet','Kg','Gram','Litre','Bottle','Set','Pair','Dozen','Meter','Other'];
?>
<div class="stats colorful-stats">
  <div class="stat-card stat-blue"><span class="stat-icon">▦</span><div><label>Products</label><strong><?=count($products)?></strong></div></div>
  <div class="stat-card stat-green"><span class="stat-icon">▥</span><div><label>Stock Lines</label><strong><?=count($stock)?></strong></div></div>
  <div class="stat-card stat-orange"><span class="stat-icon">₹</span><div><label>Branches</label><strong><?=count($branches)?></strong></div></div>
</div>

<div class="dashboard-panels">
<section class="panel">
  <h2>Add Product</h2>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="add_product">
    <label>SKU *<input name="sku" required></label>
    <label>Product Name *<input name="product_name" required></label>
    <label>Category<input name="category" placeholder="Courier / Grocery / Snacks / Other"></label>
    <label>Unit<select name="unit" required><?php foreach($unitOptions as $u):?><option value="<?=e($u)?>"><?=e($u)?></option><?php endforeach;?></select></label>
    <label>Purchase Price<input type="number" step="0.01" min="0" name="purchase_price" value="0"></label>
    <label>Sale Price<input type="number" step="0.01" min="0" name="sale_price" value="0"></label>
    <div><button type="submit">Add Product</button></div>
  </form>
</section>

<section class="panel">
  <h2>Purchase / Receive into Central Godown</h2>
  <p class="hint">All Main Admin purchases first enter <strong>Central Godown</strong>. Use Stock Distribution below to send stock to branches.</p>
  <form method="post" id="centralPurchaseForm">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="purchase">
    <input type="hidden" name="purchase_token" value="<?=e($_SESSION['product_purchase_token']??'')?>">
    <div class="purchase-meta-grid">
      <label>Supplier<input name="supplier_name" placeholder="Supplier name"></label>
      <label>Purchase Ref<input name="purchase_ref" placeholder="Invoice / Purchase Ref"></label>
      <label>Date<input type="date" name="purchase_date" value="<?=date('Y-m-d')?>" required></label>
    </div>
    <div class="purchase-table-wrap">
      <table class="purchase-entry-table" id="purchaseEntryTable">
        <thead><tr><th>#</th><th>Product</th><th>Quantity</th><th>Unit Cost</th><th>Total</th><th></th></tr></thead>
        <tbody id="purchaseRows"></tbody>
        <tfoot><tr><th colspan="4" style="text-align:right">Grand Total</th><th id="purchaseGrandTotal">₹0.00</th><th></th></tr></tfoot>
      </table>
    </div>
    <div class="purchase-actions">
      <button type="button" class="secondary-btn" onclick="addPurchaseRow()">+ Add Product</button>
      <button type="submit" id="saveCentralPurchaseBtn">Add Central Purchase</button>
    </div>
    <p class="hint">You can add multiple products to one purchase. All rows use the same Supplier, Purchase Ref and Date, and each row is added to Central Godown stock.</p>
  </form>
</section>
</div>

<section class="panel">
  <div class="panel-heading">
    <div>
      <h2>Central Godown Stock</h2>
      <p class="hint">This is the Main Admin central stock available for future branch distribution.</p>
    </div>
    <a class="button" href="product_statement.php">Open Product Statement</a>
  </div>
  <?php
    $centralRows=[];
    $centralQtyTotal=0;
    $centralValueTotal=0;
    $cq=$pdo->query("SELECT p.id,p.sku,p.product_name,p.category,p.unit,p.purchase_price,p.sale_price,COALESCE(ps.qty,0) qty
                     FROM products p
                     LEFT JOIN product_stock ps ON ps.product_id=p.id AND ps.branch_id=0
                     WHERE p.active=1
                     ORDER BY p.product_name");
    $centralRows=$cq->fetchAll();
    foreach($centralRows as $cr){
      $centralQtyTotal += (float)$cr['qty'];
      $centralValueTotal += (float)$cr['qty']*(float)$cr['purchase_price'];
    }
  $purchaseHistory=$pdo->query("SELECT pp.*,p.sku,p.product_name,p.unit FROM product_purchases pp JOIN products p ON p.id=pp.product_id WHERE pp.branch_id=0 ORDER BY pp.purchase_date DESC,pp.id DESC LIMIT 100")->fetchAll(PDO::FETCH_ASSOC);
  ?>
  <div class="stats colorful-stats" style="margin-top:12px">
    <div class="stat-card stat-blue"><span class="stat-icon">▦</span><div><label>Central Products</label><strong><?=count($centralRows)?></strong></div></div>
    <div class="stat-card stat-green"><span class="stat-icon">▥</span><div><label>Total Central Qty</label><strong><?=number_format($centralQtyTotal,3)?></strong></div></div>
    <div class="stat-card stat-orange"><span class="stat-icon">₹</span><div><label>Central Stock Value</label><strong><?=product_money($centralValueTotal)?></strong></div></div>
  </div>
  <div class="scroll">
    <table>
      <tr><th>SKU</th><th>Product</th><th>Category</th><th>Unit</th><th>Central Qty</th><th>Purchase Price</th><th>Stock Value</th><th>Status</th></tr>
      <?php foreach($centralRows as $cr): $cq=(float)$cr['qty']; ?>
      <tr>
        <td><?=e($cr['sku'])?></td>
        <td><b><?=e($cr['product_name'])?></b></td>
        <td><?=e($cr['category']??'')?></td>
        <td><?=e($cr['unit'])?></td>
        <td><b><?=number_format($cq,3)?></b></td>
        <td><?=product_money($cr['purchase_price'])?></td>
        <td><?=product_money($cq*(float)$cr['purchase_price'])?></td>
        <td><?= $cq>0 ? '<span class="status-badge">Available</span>' : '<span class="status-badge muted">Out of Stock</span>' ?></td>
      </tr>
      <?php endforeach; ?>
      <?php if(!$centralRows): ?><tr><td colspan="8">No products available.</td></tr><?php endif; ?>
    </table>
  </div>
</section>

<?php
  /* Main Admin: branch-filtered product sales. */
  $selectedSalesBranch=(int)($_GET['sales_branch_id']??0);
  $branchOptions=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_ASSOC);
  $salesSql="SELECT ps.id,ps.invoice_no,ps.sale_date,ps.qty,ps.unit_price,ps.total_amount,ps.customer_name,ps.payment_method,ps.sale_ref,
                    p.sku,p.product_name,p.unit,
                    b.branch_name,b.branch_code
             FROM product_sales ps
             JOIN products p ON p.id=ps.product_id
             JOIN branches b ON b.id=ps.branch_id
             WHERE b.active=1";
  $salesParams=[];
  if($selectedSalesBranch>0){ $salesSql.=" AND b.id=?"; $salesParams[]=$selectedSalesBranch; }
  $salesSql.=" ORDER BY ps.sale_date DESC,ps.id DESC LIMIT 500";
  $salesStmt=$pdo->prepare($salesSql); $salesStmt->execute($salesParams);
  $branchSales=$salesStmt->fetchAll(PDO::FETCH_ASSOC);
  $branchSalesTotal=0; $branchSalesQty=0;
  foreach($branchSales as $bs){ $branchSalesTotal += (float)$bs['total_amount']; $branchSalesQty += (float)$bs['qty']; }
  $selectedBranchLabel='All Active Branches';
  if($selectedSalesBranch>0){
      foreach($branchOptions as $bo){ if((int)$bo['id']===$selectedSalesBranch){ $selectedBranchLabel=$bo['branch_name'].' ('.$bo['branch_code'].')'; break; } }
  }
?>
<section class="panel">
  <div class="panel-heading">
    <div>
      <h2>All Branch Product Sales</h2>
      <p class="hint">Main Admin can select a branch to view its product sales, or view all active branches together.</p>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
      <a class="button" href="product_management.php">All Branches</a>
      <a class="button" href="product_statement.php">Open Full Product Statement</a>
      <a class="button" href="product_management.php?action=download_branch_sales_excel&amp;branch_id=<?=((int)$selectedSalesBranch)?>">Download Excel</a>
    </div>
  </div>
  <form method="get" class="form-grid" style="grid-template-columns:minmax(280px,1fr) auto;align-items:end;margin-top:12px">
    <label>View Branch
      <select name="sales_branch_id">
        <option value="0">All Active Branches</option>
        <?php foreach($branchOptions as $bo): ?>
          <option value="<?=((int)$bo['id'])?>" <?=((int)$bo['id']===$selectedSalesBranch?'selected':'')?> ><?=e($bo['branch_name'])?> (<?=e($bo['branch_code'])?>)</option>
        <?php endforeach; ?>
      </select>
    </label>
    <button class="button" type="submit">View Sales</button>
  </form>
  <p class="hint" style="margin:10px 0 0">Showing: <b><?=e($selectedBranchLabel)?></b><?php if(count($branchSales)>=500): ?> — latest 500 records; use Excel for the complete filtered data.<?php endif; ?></p>
  <div class="stats colorful-stats" style="margin-top:12px">
    <div class="stat-card stat-blue"><span class="stat-icon">▤</span><div><label>Sales Records</label><strong><?=count($branchSales)?></strong></div></div>
    <div class="stat-card stat-green"><span class="stat-icon">▥</span><div><label>Total Sold Qty</label><strong><?=number_format($branchSalesQty,3)?></strong></div></div>
    <div class="stat-card stat-orange"><span class="stat-icon">₹</span><div><label>Total Sales</label><strong><?=product_money($branchSalesTotal)?></strong></div></div>
  </div>
  <div class="scroll">
    <table>
      <tr><th>Branch</th><th>Invoice</th><th>Date</th><th>Product</th><th>SKU</th><th>Qty</th><th>Unit Price</th><th>Total</th><th>Payment</th><th>Customer</th><th>Bill</th><th>Action</th></tr>
      <?php foreach($branchSales as $bs): ?>
      <tr>
        <td><b><?=e($bs['branch_name'])?></b> (<?=e($bs['branch_code'])?>)</td>
        <td><?=e($bs['invoice_no'] ?: ($bs['sale_ref'] ?: '-'))?></td>
        <td><?=e($bs['sale_date'])?></td>
        <td><?=e($bs['product_name'])?></td>
        <td><?=e($bs['sku'])?></td>
        <td><?=number_format((float)$bs['qty'],3)?></td>
        <td><?=product_money($bs['unit_price'])?></td>
        <td><b><?=product_money($bs['total_amount'])?></b></td>
        <td><?=e($bs['payment_method'] ?: 'Cash')?></td>
        <td><?=e($bs['customer_name'] ?: '-')?></td>
        <td><a class="button" href="product_bill.php?id=<?=((int)$bs['id'])?>">Print</a></td>
        <td style="white-space:nowrap">
          <a class="button" href="product_sale_edit.php?id=<?=((int)$bs['id'])?>">Edit</a>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this product sale? The sold quantity will be restored to the branch stock.');">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="delete_product_sale">
            <input type="hidden" name="sale_id" value="<?=((int)$bs['id'])?>">
            <button class="danger-button" type="submit">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(!$branchSales): ?><tr><td colspan="12">No product sales found for the selected branch.</td></tr><?php endif; ?>
    </table>
  </div>
</section>

<section class="panel">
  <div class="panel-heading">
    <div>
      <h2>Central Purchase History</h2>
      <p class="hint">All purchases received into Central Godown. Edit/Delete is allowed only while enough quantity remains in Central Stock.</p>
    </div>
    <a class="button" href="product_purchase_report.php">Purchase Excel Report</a>
  </div>
  <div class="scroll">
    <table>
      <tr><th>Date</th><th>Product</th><th>SKU</th><th>Qty</th><th>Unit</th><th>Unit Cost</th><th>Total</th><th>Supplier</th><th>Purchase Ref</th><th>Action</th></tr>
      <?php foreach($purchaseHistory as $ph): ?>
      <tr>
        <td><?=e($ph['purchase_date'])?></td>
        <td><b><?=e($ph['product_name'])?></b></td>
        <td><?=e($ph['sku'])?></td>
        <td><?=number_format((float)$ph['qty'],3)?></td>
        <td><?=e($ph['unit'])?></td>
        <td><?=product_money($ph['unit_cost'])?></td>
        <td><?=product_money($ph['total_amount'])?></td>
        <td><?=e($ph['supplier_name']?:'-')?></td>
        <td><?=e($ph['purchase_ref']?:'-')?></td>
        <td style="white-space:nowrap">
          <button type="button" class="small-btn" onclick="editPurchase(<?=htmlspecialchars(json_encode($ph,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP),ENT_QUOTES,'UTF-8')?>)">Edit</button>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this central purchase? The quantity will be removed from Central Stock.');">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="delete_purchase">
            <input type="hidden" name="purchase_id" value="<?=$ph['id']?>">
            <button type="submit" class="small-btn danger">Delete</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
      <?php if(!$purchaseHistory): ?><tr><td colspan="10">No Central purchases found.</td></tr><?php endif; ?>
    </table>
  </div>
</section>

<section class="panel" id="editPurchasePanel" style="display:none">
  <h2>Edit Central Purchase</h2>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="edit_purchase">
    <input type="hidden" name="purchase_id" id="edit_purchase_id">
    <label>Product<input id="edit_purchase_product" readonly></label>
    <label>Quantity<input type="number" step="0.001" min="0.001" name="qty" id="edit_purchase_qty" required></label>
    <label>Unit Cost<input type="number" step="0.01" min="0" name="unit_cost" id="edit_purchase_cost"></label>
    <label>Supplier<input name="supplier_name" id="edit_purchase_supplier"></label>
    <label>Purchase Ref<input name="purchase_ref" id="edit_purchase_ref"></label>
    <label>Date<input type="date" name="purchase_date" id="edit_purchase_date" required></label>
    <div><button type="submit">Save Purchase Changes</button> <button type="button" class="secondary-btn" onclick="closePurchaseEdit()">Cancel</button></div>
  </form>
</section>

<section class="panel">
  <h2>Central Godown → Branch Stock Distribution</h2>
  <p class="hint">Main Admin distributes stock only from <strong>Central Godown</strong> to the selected branch. Branch-to-branch transfer is not allowed.</p>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="transfer">
    <label>Product<select name="product_id" required><option value="">Select product</option><?php foreach($products as $p):?><option value="<?=$p['id']?>"><?=e($p['product_name'])?> (<?=e($p['sku'])?>)</option><?php endforeach;?></select></label>
    <label>From Location<input value="Central Godown" readonly><input type="hidden" name="from_branch_id" value="0"></label>
    <label>To Branch<select name="to_branch_id" required><option value="">Select destination</option><?php foreach($branches as $b):?><option value="<?=$b['id']?>"><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option><?php endforeach;?></select></label>
    <label>Quantity<input type="number" step="0.001" min="0.001" name="qty" required></label>
    <label>Transfer Ref<input name="transfer_ref"></label>
    <label>Date<input type="date" name="transfer_date" value="<?=date('Y-m-d')?>"></label>
    <label>Notes<input name="notes"></label>
    <div><button type="submit">Transfer Stock</button></div>
  </form>
</section>

<section class="panel">
  <div class="panel-heading">
    <h2>Product List</h2>
    <a class="button" href="product_statement.php">Open Product Statement</a>
  </div>
  <div class="scroll">
    <table>
      <tr><th>SKU</th><th>Product</th><th>Category</th><th>Unit</th><th>Purchase Price</th><th>Sale Price</th><th>Status</th><th>Action</th></tr>
      <?php foreach($products as $p):?>
      <tr>
        <td><?=e($p['sku'])?></td>
        <td><b><?=e($p['product_name'])?></b></td>
        <td><?=e($p['category']??'')?></td>
        <td><?=e($p['unit'])?></td>
        <td><?=product_money($p['purchase_price'])?></td>
        <td><?=product_money($p['sale_price'])?></td>
        <td><?=((int)$p['active']===1)?'<span class="status-badge">Active</span>':'<span class="status-badge muted">Inactive</span>'?></td>
        <td style="white-space:nowrap">
          <?php if($isMainAdmin): ?>
          <button type="button" class="small-btn" onclick="editProduct(<?=htmlspecialchars(json_encode($p,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP),ENT_QUOTES,'UTF-8')?>)">Edit</button>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this product? If it has stock or transaction history, deletion will be blocked.');">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="delete_product">
            <input type="hidden" name="product_id" value="<?=$p['id']?>">
            <button type="submit" class="small-btn danger">Delete</button>
          </form>
          <?php else: ?>
          <span class="hint">View only</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach;?>
    </table>
  </div>
</section>

<section class="panel" id="editProductPanel" style="display:none">
  <h2>Edit Product</h2>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="edit_product">
    <input type="hidden" name="product_id" id="edit_product_id">
    <label>SKU *<input name="sku" id="edit_sku" required></label>
    <label>Product Name *<input name="product_name" id="edit_product_name" required></label>
    <label>Category<input name="category" id="edit_category"></label>
    <label>Unit<select name="unit" id="edit_unit" required><?php foreach($unitOptions as $u):?><option value="<?=e($u)?>"><?=e($u)?></option><?php endforeach;?></select></label>
    <label>Purchase Price<input type="number" step="0.01" min="0" name="purchase_price" id="edit_purchase_price"></label>
    <label>Sale Price<input type="number" step="0.01" min="0" name="sale_price" id="edit_sale_price"></label>
    <label class="checkbox-label"><input type="checkbox" name="active" id="edit_active" value="1"> Active Product</label>
    <div><button type="submit">Save Changes</button> <button type="button" class="secondary-btn" onclick="closeProductEdit()">Cancel</button></div>
  </form>
</section>

<section class="panel">
  <div class="panel-heading">
    <h2>Current Product Stock</h2>
    <a class="button" href="product_statement.php">Open Product Statement</a>
  </div>
  <div class="scroll">
    <table>
      <tr><th>Location</th><th>SKU</th><th>Product</th><th>Unit</th><th>Qty</th><th>Sale Price</th><?php if($isMainAdmin):?><th>Action</th><?php endif;?></tr>
      <?php foreach($stock as $s):?>
      <tr>
        <td><?=e($s['branch_id']==0?'Central Godown':($s['branch_name'].' ('.$s['branch_code'].')'))?></td>
        <td><?=e($s['sku'])?></td><td><?=e($s['product_name'])?></td><td><?=e($s['unit'])?></td>
        <td><b><?=number_format((float)$s['qty'],3)?></b></td><td><?=product_money($s['sale_price'])?></td>
        <?php if($isMainAdmin):?>
        <td style="white-space:nowrap">
          <?php if((int)$s['branch_id']>0):?>
          <button type="button" class="small-btn" onclick="editStock(<?=htmlspecialchars(json_encode($s,JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP),ENT_QUOTES,'UTF-8')?>)">Edit</button>
          <form method="post" style="display:inline" onsubmit="return confirm('Delete this branch stock record? The current quantity will be removed from this branch stock.');">
            <input type="hidden" name="csrf" value="<?=e(csrf())?>">
            <input type="hidden" name="action" value="delete_stock">
            <input type="hidden" name="stock_branch_id" value="<?=$s['branch_id']?>">
            <input type="hidden" name="stock_product_id" value="<?=$s['product_id']?>">
            <button type="submit" class="small-btn danger">Delete</button>
          </form>
          <?php else:?>
          <span class="hint">Central stock: use Purchase</span>
          <?php endif;?>
        </td>
        <?php endif;?>
      </tr>
      <?php endforeach;?>
    </table>
  </div>
</section>

<?php if($isMainAdmin):?>
<section class="panel" id="editStockPanel" style="display:none">
  <h2>Edit Branch Stock</h2>
  <p class="hint">Main Admin only. This directly changes the current stock quantity for the selected branch/product.</p>
  <form method="post" class="form-grid">
    <input type="hidden" name="csrf" value="<?=e(csrf())?>">
    <input type="hidden" name="action" value="edit_stock">
    <input type="hidden" name="stock_branch_id" id="edit_stock_branch_id">
    <input type="hidden" name="stock_product_id" id="edit_stock_product_id">
    <label>Branch<input id="edit_stock_branch" readonly></label>
    <label>Product<input id="edit_stock_product" readonly></label>
    <label>Current Quantity<input id="edit_stock_current" readonly></label>
    <label>New Quantity<input type="number" step="0.001" min="0" name="stock_qty" id="edit_stock_qty" required></label>
    <div><button type="submit">Save Stock</button> <button type="button" class="secondary-btn" onclick="closeStockEdit()">Cancel</button></div>
  </form>
</section>
<?php endif;?>

<style>
.product-page-head{display:flex;align-items:flex-start;justify-content:space-between;gap:18px}.excel-import-top-btn{border:0;border-radius:9px;padding:10px 15px;background:linear-gradient(135deg,#0b5ed7,#1268e8);color:#fff;font-weight:800;cursor:pointer;box-shadow:0 7px 18px rgba(11,94,215,.22);white-space:nowrap}.excel-import-top-btn:hover{filter:brightness(1.05)}.excel-import-modal{position:fixed;inset:0;z-index:5000;display:flex;align-items:center;justify-content:center;padding:20px}.excel-import-modal[hidden]{display:none}.excel-import-backdrop{position:absolute;inset:0;background:rgba(15,23,42,.48);backdrop-filter:blur(2px)}.excel-import-dialog{position:relative;width:min(560px,calc(100vw - 30px));background:#fff;border-radius:16px;box-shadow:0 25px 70px rgba(15,23,42,.28);padding:22px;border:1px solid #dbe5f2}.excel-import-dialog-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:14px}.excel-import-dialog-head h2{margin:0 0 4px}.excel-import-close{width:34px;height:34px;border:0;border-radius:9px;background:#eef2f7;color:#334155;font-size:24px;line-height:1;cursor:pointer}.excel-import-form{display:grid;gap:14px}.excel-import-form label{display:grid;gap:7px;font-weight:700;color:#1e293b}.excel-import-form input[type=file]{width:100%;box-sizing:border-box;padding:11px;border:1px solid #cbd5e1;border-radius:9px;background:#f8fafc}.excel-import-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap}.excel-import-actions button,.excel-import-actions .button{display:inline-flex;align-items:center;justify-content:center}.excel-import-dialog .hint{line-height:1.5}@media(max-width:700px){.product-page-head{align-items:stretch;flex-direction:column}.excel-import-top-btn{align-self:flex-start}}

.purchase-meta-grid{display:grid;grid-template-columns:repeat(3,minmax(180px,1fr));gap:12px;margin-bottom:14px}.purchase-table-wrap{overflow:auto;border:1px solid #dbe5f2;border-radius:12px}.purchase-entry-table{width:100%;border-collapse:collapse;min-width:760px}.purchase-entry-table th,.purchase-entry-table td{padding:10px;border-bottom:1px solid #e5e7eb;text-align:left;vertical-align:middle}.purchase-entry-table thead th{background:#f1f5f9;font-weight:800}.purchase-entry-table tfoot th{background:#f8fafc}.purchase-entry-table select,.purchase-entry-table input{width:100%;box-sizing:border-box}.purchase-entry-table .row-total{font-weight:800;white-space:nowrap}.purchase-remove{border:0;background:#dc2626;color:#fff;border-radius:7px;padding:7px 10px;cursor:pointer;font-weight:800}.purchase-actions{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-top:14px}@media(max-width:800px){.purchase-meta-grid{grid-template-columns:1fr}}

.small-btn{display:inline-block;border:0;border-radius:7px;padding:7px 11px;background:#1685e5;color:#fff;cursor:pointer;font-weight:700;margin-right:4px}.small-btn.danger{background:#d92d20}.status-badge{display:inline-block;padding:4px 9px;border-radius:999px;background:#dcfce7;color:#166534;font-size:12px;font-weight:700}.status-badge.muted{background:#e5e7eb;color:#4b5563}.secondary-btn{background:#6b7280;color:#fff;border:0;border-radius:7px;padding:10px 14px;cursor:pointer}.checkbox-label{display:flex;align-items:center;gap:8px}.checkbox-label input{width:auto}</style>
<script>
function openExcelImport(){var m=document.getElementById('excelImportModal');if(m){m.hidden=false;document.body.style.overflow='hidden';var f=m.querySelector('input[type=file]');if(f)setTimeout(function(){f.focus();},50);}}
function closeExcelImport(){var m=document.getElementById('excelImportModal');if(m){m.hidden=true;document.body.style.overflow='';}}
document.addEventListener('keydown',function(e){if(e.key==='Escape')closeExcelImport();});

const centralPurchaseProducts = <?=json_encode(array_map(static function($p){return ['id'=>(int)$p['id'],'name'=>(string)$p['product_name'],'sku'=>(string)$p['sku'],'unit'=>(string)$p['unit'],'cost'=>(float)$p['purchase_price']];},$products),JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_HEX_AMP)?>;
function moneyINR(v){return '₹'+Number(v||0).toLocaleString('en-IN',{minimumFractionDigits:2,maximumFractionDigits:2});}
function escapePurchaseHtml(v){return String(v??'').replace(/[&<>"']/g,function(c){return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#039;'}[c];});}
function productOptionsHtml(selected){var html='<option value="">Select product</option>';centralPurchaseProducts.forEach(function(p){html+='<option value="'+p.id+'" data-cost="'+p.cost+'" '+(String(p.id)===String(selected||'')?'selected':'')+'>'+escapePurchaseHtml(p.name)+' ('+escapePurchaseHtml(p.sku)+') - '+escapePurchaseHtml(p.unit)+'</option>';});return html;}
function addPurchaseRow(selected){var tbody=document.getElementById('purchaseRows');if(!tbody)return;var tr=document.createElement('tr');tr.innerHTML='<td class="purchase-row-no"></td><td><select name="product_id[]" class="purchase-product" required>'+productOptionsHtml(selected)+'</select></td><td><input type="number" name="qty[]" class="purchase-qty" step="0.001" min="0.001" placeholder="0" required></td><td><input type="number" name="unit_cost[]" class="purchase-cost" step="0.01" min="0" value="0" required></td><td class="row-total">₹0.00</td><td><button type="button" class="purchase-remove" onclick="removePurchaseRow(this)">Remove</button></td>';tbody.appendChild(tr);var select=tr.querySelector('.purchase-product');select.addEventListener('change',function(){var opt=this.options[this.selectedIndex],cost=Number(opt&&opt.dataset.cost||0),input=tr.querySelector('.purchase-cost');if(input&&(!input.value||Number(input.value)===0))input.value=cost.toFixed(2);updatePurchaseTotals();});tr.querySelector('.purchase-qty').addEventListener('input',updatePurchaseTotals);tr.querySelector('.purchase-cost').addEventListener('input',updatePurchaseTotals);updatePurchaseTotals();}
function removePurchaseRow(btn){var tbody=document.getElementById('purchaseRows');if(tbody&&tbody.children.length>1)btn.closest('tr').remove();updatePurchaseTotals();}
function updatePurchaseTotals(){var rows=document.querySelectorAll('#purchaseRows tr'),grand=0;rows.forEach(function(tr,i){var no=tr.querySelector('.purchase-row-no');if(no)no.textContent=i+1;var qty=Number(tr.querySelector('.purchase-qty')?.value||0),cost=Number(tr.querySelector('.purchase-cost')?.value||0),total=qty*cost;grand+=total;var cell=tr.querySelector('.row-total');if(cell)cell.textContent=moneyINR(total);});var g=document.getElementById('purchaseGrandTotal');if(g)g.textContent=moneyINR(grand);}
document.addEventListener('DOMContentLoaded',function(){if(document.getElementById('purchaseRows')&&!document.getElementById('purchaseRows').children.length)addPurchaseRow();var f=document.getElementById('centralPurchaseForm');if(f)f.addEventListener('submit',function(e){var rows=document.querySelectorAll('#purchaseRows tr'),seen={},valid=true,message='';rows.forEach(function(tr){var pid=tr.querySelector('.purchase-product')?.value||'',qty=Number(tr.querySelector('.purchase-qty')?.value||0),cost=Number(tr.querySelector('.purchase-cost')?.value||0);if(!pid||qty<=0){valid=false;message='Please select a product and enter a valid quantity for every row.';}if(pid&&seen[pid]){valid=false;message='The same product cannot be added twice. Combine its quantity into one row.';}if(pid)seen[pid]=true;if(cost<0){valid=false;message='Unit Cost cannot be negative.';}});if(!valid){e.preventDefault();alert(message);return;}var btn=document.getElementById('saveCentralPurchaseBtn');if(btn){btn.disabled=true;btn.textContent='Saving Purchase...';}});});

function editProduct(p){
  document.getElementById('edit_product_id').value=p.id||'';
  document.getElementById('edit_sku').value=p.sku||'';
  document.getElementById('edit_product_name').value=p.product_name||'';
  document.getElementById('edit_category').value=p.category||'';
  var unitSel=document.getElementById('edit_unit');
  var unitVal=p.unit||'Nos';
  if(!Array.from(unitSel.options).some(function(o){return o.value===unitVal;})){
    var opt=document.createElement('option'); opt.value=unitVal; opt.textContent=unitVal+' (Existing)'; unitSel.appendChild(opt);
  }
  unitSel.value=unitVal;
  document.getElementById('edit_purchase_price').value=p.purchase_price||0;
  document.getElementById('edit_sale_price').value=p.sale_price||0;
  document.getElementById('edit_active').checked=String(p.active)==='1';
  var panel=document.getElementById('editProductPanel'); panel.style.display='block'; panel.scrollIntoView({behavior:'smooth',block:'center'});
}
function closeProductEdit(){document.getElementById('editProductPanel').style.display='none';}
function editPurchase(p){
  document.getElementById('edit_purchase_id').value=p.id||'';
  document.getElementById('edit_purchase_product').value=(p.product_name||'')+' ('+(p.sku||'')+')';
  document.getElementById('edit_purchase_qty').value=p.qty||0;
  document.getElementById('edit_purchase_cost').value=p.unit_cost||0;
  document.getElementById('edit_purchase_supplier').value=p.supplier_name||'';
  document.getElementById('edit_purchase_ref').value=p.purchase_ref||'';
  document.getElementById('edit_purchase_date').value=p.purchase_date||'';
  var panel=document.getElementById('editPurchasePanel'); panel.style.display='block'; panel.scrollIntoView({behavior:'smooth',block:'center'});
}
function closePurchaseEdit(){document.getElementById('editPurchasePanel').style.display='none';}
function editStock(s){
  document.getElementById('edit_stock_branch_id').value=s.branch_id||'';
  document.getElementById('edit_stock_product_id').value=s.product_id||'';
  document.getElementById('edit_stock_branch').value=(s.branch_name||'')+(s.branch_code?' ('+s.branch_code+')':'');
  document.getElementById('edit_stock_product').value=(s.product_name||'')+(s.sku?' ('+s.sku+')':'');
  document.getElementById('edit_stock_current').value=s.qty||0;
  document.getElementById('edit_stock_qty').value=s.qty||0;
  var panel=document.getElementById('editStockPanel'); panel.style.display='block'; panel.scrollIntoView({behavior:'smooth',block:'center'});
}
function closeStockEdit(){document.getElementById('editStockPanel').style.display='none';}
</script>
<?php require 'footer.php'; ?>
