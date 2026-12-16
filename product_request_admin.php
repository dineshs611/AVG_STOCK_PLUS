<?php
require 'config.php';
login_required();
if (!is_main_admin() && !is_warehouse_stock_user()) {
    http_response_code(403);
    exit('Main Admin or Warehouse Stock access required.');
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


/* Genuine Office Open XML .xlsx export. Requires PHP ZipArchive (normally enabled on Hostinger). */
if (!function_exists('avgps_xlsx_download')) {
    function avgps_xlsx_download($filename, array $headers, array $rows, $title='AVG STOCK PLUS REPORT') {
        if (!class_exists('ZipArchive')) {
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            exit('Excel export requires the PHP ZipArchive extension. Please enable ZipArchive in Hostinger PHP Extensions.');
        }

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$filename);
        $safe = preg_replace('/\.xlsx?$/i', '', $safe);
        if ($safe === '') $safe = 'avg-stock-plus-report';
        $safe .= '.xlsx';

        $xml = static function($value) {
            $value = (string)$value;
            $value = preg_replace('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/u', '', $value);
            return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
        };
        $colName = static function($n) {
            $name = '';
            while ($n > 0) {
                $r = ($n - 1) % 26;
                $name = chr(65 + $r) . $name;
                $n = intdiv($n - 1, 26);
            }
            return $name;
        };

        $columnCount = max(1, count($headers));
        $lastCol = $colName($columnCount);
        $allRows = [];
        $allRows[] = [$title];
        $allRows[] = ['Report Generated: '.date('d-m-Y h:i A').' (IST)'];
        $allRows[] = array_values($headers);
        foreach ($rows as $row) {
            $normalized = [];
            foreach ($headers as $i => $unused) {
                $normalized[] = array_key_exists($i, $row) ? (string)$row[$i] : '';
            }
            $allRows[] = $normalized;
        }
        $lastRow = max(3, count($allRows));

        $sheetRows = '';
        foreach ($allRows as $ri => $row) {
            $r = $ri + 1;
            $sheetRows .= '<row r="'.$r.'"'.($r === 1 ? ' ht="30" customHeight="1"' : ($r === 3 ? ' ht="32" customHeight="1"' : '')).'>';
            foreach ($row as $ci => $value) {
                $ref = $colName($ci + 1).$r;
                $style = ($r === 1) ? 1 : (($r === 2) ? 2 : (($r === 3) ? 3 : 4));
                $sheetRows .= '<c r="'.$ref.'" t="inlineStr" s="'.$style.'"><is><t xml:space="preserve">'.$xml($value).'</t></is></c>';
            }
            $sheetRows .= '</row>';
        }

        $widths = [];
        foreach ($headers as $i => $h) {
            $key = strtolower((string)$h);
            $width = 14;
            if (strpos($key, 'address') !== false || strpos($key, 'note') !== false) $width = 34;
            elseif (strpos($key, 'branch') !== false || strpos($key, 'product name') !== false) $width = 24;
            elseif (strpos($key, 'contact') !== false || strpos($key, 'phone') !== false) $width = 18;
            elseif (strpos($key, 'request no') !== false || strpos($key, 'requested by') !== false || strpos($key, 'date') !== false) $width = 22;
            elseif (strpos($key, 'status') !== false || $key === 'sku') $width = 16;
            $widths[] = '<col min="'.($i+1).'" max="'.($i+1).'" width="'.$width.'" customWidth="1"/>';
        }

        $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<dimension ref="A1:'.$lastCol.$lastRow.'"/>'
            .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
            .'<sheetFormatPr defaultRowHeight="18"/>'
            .'<cols>'.implode('', $widths).'</cols>'
            .'<sheetData>'.$sheetRows.'</sheetData>'
            .'<autoFilter ref="A3:'.$lastCol.$lastRow.'"/>'
            .'<pageMargins left="0.25" right="0.25" top="0.5" bottom="0.5" header="0.2" footer="0.2"/>'
            .'<pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/>'
            .'</worksheet>';

        $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            .'<fonts count="4"><font><sz val="10"/><name val="Calibri"/></font>'
            .'<font><b/><color rgb="FFFFFFFF"/><sz val="16"/><name val="Calibri"/></font>'
            .'<font><b/><color rgb="FF17365D"/><sz val="10"/><name val="Calibri"/></font>'
            .'<font><b/><color rgb="FFFFFFFF"/><sz val="10"/><name val="Calibri"/></font></fonts>'
            .'<fills count="4"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF17365D"/><bgColor indexed="64"/></patternFill></fill>'
            .'<fill><patternFill patternType="solid"><fgColor rgb="FF1F4E78"/><bgColor indexed="64"/></patternFill></fill></fills>'
            .'<borders count="2"><border/><border><left style="thin"><color rgb="FFCBD5E1"/></left><right style="thin"><color rgb="FFCBD5E1"/></right><top style="thin"><color rgb="FFCBD5E1"/></top><bottom style="thin"><color rgb="FFCBD5E1"/></bottom></border></borders>'
            .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            .'<cellXfs count="5"><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyFont="1" applyFill="1" applyAlignment="1" applyBorder="1"><alignment horizontal="left" vertical="center"/></xf>'
            .'<xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyFont="1" applyBorder="1"/>'
            .'<xf numFmtId="0" fontId="3" fillId="3" borderId="1" xfId="0" applyFont="1" applyFill="1" applyAlignment="1" applyBorder="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>'
            .'<xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyBorder="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
            .'</cellXfs><cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

        $tmp = tempnam(sys_get_temp_dir(), 'avgxlsx_');
        if ($tmp === false) throw new RuntimeException('Unable to create Excel export file.');
        $zip = new ZipArchive();
        if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmp);
            throw new RuntimeException('Unable to create .xlsx workbook archive.');
        }

        $zip->addFromString('[Content_Types].xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>'
            .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            .'<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            .'<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            .'</Types>');
        $zip->addFromString('_rels/.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/workbook.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            .'<bookViews><workbookView/></bookViews><sheets><sheet name="Branch Requests" sheetId="1" r:id="rId1"/></sheets>'
            .'<calcPr calcId="191029" fullCalcOnLoad="1"/></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
            .'</Relationships>');
        $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
        $zip->addFromString('xl/styles.xml', $styles);
        $zip->addFromString('docProps/core.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/">'
            .'<dc:title>'.$xml($title).'</dc:title><dc:creator>AVG STOCK PLUS</dc:creator></cp:coreProperties>');
        $zip->addFromString('docProps/app.xml',
            '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes"><Application>AVG STOCK PLUS</Application></Properties>');

        if (!$zip->close()) {
            @unlink($tmp);
            throw new RuntimeException('Unable to finish Excel workbook.');
        }

        while (ob_get_level()) { ob_end_clean(); }
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="'.$safe.'"');
        header('Content-Length: '.filesize($tmp));
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');
        readfile($tmp);
        @unlink($tmp);
        exit;
    }
}

/* Self-contained Excel export fallback.
   Some deployments do not load product_xlsx_download() from config.php.
   In that case export a real Excel-compatible .xls workbook without changing
   the existing request/approval logic. */
if (!function_exists('product_xlsx_download')) {
    function product_xlsx_download($filename, array $headers, array $rows, $title='AVG STOCK PLUS REPORT') {
        while (ob_get_level()) { ob_end_clean(); }

        $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', (string)$filename);
        if ($safe === '') $safe = 'avg-stock-plus-report';
        if (substr($safe, -4) !== '.xls') $safe .= '.xls';

        header('Content-Type: application/vnd.ms-excel; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.$safe.'"');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        header('Expires: 0');

        echo "\xEF\xBB\xBF";
        echo '<html><head><meta charset="UTF-8"><style>
        body{font-family:Calibri,Arial,sans-serif;font-size:11pt}
        table{border-collapse:collapse;width:100%}
        th{background:#1f4e78;color:#fff;font-weight:bold;border:1px solid #9fbad0;padding:7px}
        td{border:1px solid #cbd5e1;padding:6px}
        .title{background:#17365d;color:#fff;font-size:16pt;font-weight:bold;text-align:center;padding:10px}
        .meta{background:#eaf2f8;font-weight:bold}
        </style></head><body><table>';

        $colspan = max(1, count($headers));
        echo '<tr><td class="title" colspan="'.$colspan.'">'.htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8').'</td></tr>';
        echo '<tr><td class="meta" colspan="'.$colspan.'">Report Generated: '.htmlspecialchars(date('d-m-Y h:i A'), ENT_QUOTES, 'UTF-8').'</td></tr>';
        echo '<tr>';
        foreach ($headers as $h) {
            echo '<th>'.htmlspecialchars((string)$h, ENT_QUOTES, 'UTF-8').'</th>';
        }
        echo '</tr>';

        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($headers as $i => $unused) {
                $value = array_key_exists($i, $row) ? $row[$i] : '';
                echo '<td>'.htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8').'</td>';
            }
            echo '</tr>';
        }

        echo '</table></body></html>';
        exit;
    }
}

/* Branch-wise Product Request Excel export */
if ($_SERVER['REQUEST_METHOD']==='GET' && ($_GET['download']??'')==='request_excel') {
    $exportBranch=(int)($_GET['branch_id']??0);
    $exportStatus=(string)($_GET['status']??'all');
    $validExportStatuses=['pending','approved','partially_approved','rejected','transferred','all'];
    if(!in_array($exportStatus,$validExportStatuses,true)) $exportStatus='all';

    // Detect the branch table's actual address/contact column names so the export
    // works with existing installations that use slightly different naming.
    $branchColumns=[];
    foreach($pdo->query("SHOW COLUMNS FROM branches")->fetchAll(PDO::FETCH_ASSOC) as $columnMeta){
        $branchColumns[strtolower($columnMeta['Field'])]=$columnMeta['Field'];
    }
    $pickBranchColumn=static function(array $candidates) use ($branchColumns): ?string {
        foreach($candidates as $candidate){
            $key=strtolower($candidate);
            if(isset($branchColumns[$key])) return '`'.$branchColumns[$key].'`';
        }
        return null;
    };
    $branchAddressCol=$pickBranchColumn(['address','branch_address','full_address','branch_full_address','branch_location','location']);
    $branchPhoneCol=$pickBranchColumn(['phone','mobile','contact_number','contact_mobile_number','phone_number','branch_phone','branch_mobile','branch_contact']);
    $branchAltPhoneCol=$pickBranchColumn(['alternate_mobile','alternate_mobile_number','alternate_phone','alternate_contact_number','alt_mobile','alt_mobile_number','alt_phone','secondary_phone','phone2']);

    $branchAddressExpr=$branchAddressCol ? "COALESCE(b.$branchAddressCol,'')" : "''";
    $branchPhoneExpr=$branchPhoneCol ? "COALESCE(b.$branchPhoneCol,'')" : "''";
    $branchAltPhoneExpr=$branchAltPhoneCol ? "COALESCE(b.$branchAltPhoneCol,'')" : "''";

    $sql="SELECT pr.request_no,pr.created_at,pr.status,pr.request_note,pr.review_note,
                 b.branch_name,b.branch_code,
                 $branchAddressExpr AS branch_address,
                 $branchPhoneExpr AS branch_phone,
                 $branchAltPhoneExpr AS branch_alt_phone,
                 COALESCE(u.full_name,u.username,CONCAT('User #',pr.requested_by)) requested_name,
                 p.sku,p.product_name,p.unit,p.sale_price,
                 i.requested_qty,i.approved_qty,i.transferred_qty,i.item_status
          FROM product_requests pr
          JOIN branches b ON b.id=pr.branch_id
          LEFT JOIN users u ON u.id=pr.requested_by
          JOIN product_request_items i ON i.request_id=pr.id
          JOIN products p ON p.id=i.product_id
          WHERE 1=1";
    $params=[];
    if($exportBranch>0){ $sql.=" AND pr.branch_id=?"; $params[]=$exportBranch; }
    if($exportStatus!=='all'){ $sql.=" AND pr.status=?"; $params[]=$exportStatus; }
    $sql.=" ORDER BY b.branch_name,pr.created_at DESC,pr.id DESC,i.id ASC";
    $q=$pdo->prepare($sql);
    $q->execute($params);

    $rows=[];
    while($r=$q->fetch(PDO::FETCH_ASSOC)){
        $requested=(float)$r['requested_qty'];
        $unitPrice=(float)$r['sale_price'];
        $rows[]=[
            $r['branch_name'].' ('.$r['branch_code'].')',
            $r['branch_address'] ?: '-',
            $r['branch_phone'] ?: '-',
            $r['branch_alt_phone'] ?: '-',
            $r['request_no'],
            date('d-m-Y H:i',strtotime($r['created_at'])),
            $r['requested_name'] ?: '-',
            $r['status'],
            $r['sku'],
            $r['product_name'],
            $r['unit'],
            number_format($requested,3,'.',''),
            number_format((float)$r['approved_qty'],3,'.',''),
            number_format((float)$r['transferred_qty'],3,'.',''),
            number_format($unitPrice,2,'.',''),
            number_format($requested*$unitPrice,2,'.',''),
            $r['item_status'],
            $r['request_note'] ?: '-',
            $r['review_note'] ?: '-'
        ];
    }

    $scope=$exportBranch>0?'branch':'all-branches';
    $filename='avg-stock-plus-product-request-'.$scope.'-'.date('Ymd_His');
    avgps_xlsx_download(
        $filename,
        ['Branch','Branch Full Address','Branch Contact Number','Alternate Contact Number',
         'Request No','Request Date & Time','Requested By','Request Status','SKU','Product Name','Unit',
         'Requested Qty','Approved Qty','Transferred Qty','Unit Price (Rs.)','Request Value (Rs.)',
         'Item Status','Branch Request Note','Admin Review Note'],
        $rows,
        $exportBranch>0 ? 'AVG STOCK PLUS BRANCH PRODUCT REQUEST REPORT' : 'AVG STOCK PLUS ALL BRANCH PRODUCT REQUEST REPORT'
    );
}

$msg=''; $err='';
if ($_SERVER['REQUEST_METHOD']==='POST') {
    check_csrf();
    $requestId=(int)($_POST['request_id']??0);
    $action=$_POST['action']??'';
    if($requestId<1){$err='Invalid request.';}
    elseif($action==='reject'){
        $note=trim((string)($_POST['review_note']??''));
        $s=$pdo->prepare("UPDATE product_requests SET status='rejected',reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=? AND status='pending'");
        $s->execute([(int)$_SESSION['uid'],$note?:'Request rejected by Main Admin',$requestId]);
        $msg=$s->rowCount()?'Request rejected successfully.':'Request was already reviewed.';
    } elseif($action==='approve') {
        try {
            $pdo->beginTransaction();
            $rq=$pdo->prepare('SELECT * FROM product_requests WHERE id=? FOR UPDATE');$rq->execute([$requestId]);$request=$rq->fetch();
            if(!$request || $request['status']!=='pending') throw new RuntimeException('This request has already been reviewed.');
            $it=$pdo->prepare('SELECT i.*,p.product_name,p.sku,p.unit,COALESCE(ps.qty,0) godown_qty FROM product_request_items i JOIN products p ON p.id=i.product_id LEFT JOIN product_stock ps ON ps.branch_id=0 AND ps.product_id=i.product_id WHERE i.request_id=? FOR UPDATE');
            $it->execute([$requestId]);$items=$it->fetchAll();
            $anyApproved=false;$allFull=true;$transferRef=$request['request_no'];
            $approvedValues=$_POST['approved_qty']??[];
            $upd=$pdo->prepare('UPDATE product_request_items SET approved_qty=?,transferred_qty=?,item_status=? WHERE id=?');
            $stockLock=$pdo->prepare('SELECT qty FROM product_stock WHERE branch_id=0 AND product_id=? FOR UPDATE');
            $stockUp=$pdo->prepare("INSERT INTO product_stock(branch_id,product_id,qty) VALUES(?,?,?) ON DUPLICATE KEY UPDATE qty=VALUES(qty)");
            $transfer=$pdo->prepare('INSERT INTO product_transfers(product_id,from_branch_id,to_branch_id,qty,transfer_date,transfer_ref,notes,created_by) VALUES(?,?,?,?,?,?,?,?)');
            foreach($items as $item){
                $requested=(float)$item['requested_qty'];
                $entered=(float)($approvedValues[$item['id']]??0);
                if($entered<0)$entered=0;
                if($entered>$requested)$entered=$requested;
                $stockLock->execute([(int)$item['product_id']]);
                $row=$stockLock->fetch();
                $available=(float)($row['qty']??0);
                if($entered>$available)$entered=$available;
                if($entered>0){
                    $anyApproved=true;
                    if($entered+0.000001<$requested)$allFull=false;
                    $stockUp->execute([0,(int)$item['product_id'],$available-$entered]);
                    $branchStock=$pdo->prepare('SELECT qty FROM product_stock WHERE branch_id=? AND product_id=? FOR UPDATE');
                    $branchStock->execute([(int)$request['branch_id'],(int)$item['product_id']]);
                    $brow=$branchStock->fetch();$bqty=(float)($brow['qty']??0)+$entered;
                    $stockUp->execute([(int)$request['branch_id'],(int)$item['product_id'],$bqty]);
                    $transfer->execute([(int)$item['product_id'],0,(int)$request['branch_id'],$entered,date('Y-m-d'),$transferRef,'Branch product request transfer', (int)$_SESSION['uid']]);
                    $status=($entered+0.000001 >= $requested)?'transferred':'partially_approved';
                    $upd->execute([$entered,$entered,$status,(int)$item['id']]);
                } else {
                    $allFull=false;
                    $upd->execute([0,0,'rejected',(int)$item['id']]);
                }
            }
            if(!$anyApproved){
                $newStatus='rejected';
            } elseif($allFull){
                $newStatus='transferred';
            } else {
                $newStatus='partially_approved';
            }
            $note=trim((string)($_POST['review_note']??''));
            $pdo->prepare('UPDATE product_requests SET status=?,reviewed_by=?,reviewed_at=NOW(),review_note=? WHERE id=?')->execute([$newStatus,(int)$_SESSION['uid'],$note?:($newStatus==='rejected'?'No stock available.':'Approved quantities transferred from Central Godown.'),$requestId]);
            $pdo->commit();
            $msg='Request processed successfully. Approved stock has been transferred to the branch.';
        } catch(Throwable $e){
            if($pdo->inTransaction())$pdo->rollBack();
            $err=$e->getMessage();
            error_log('[AVG STOCK PLUS] product request approval: '.$e->getMessage());
        }
    }
}

$selected=(int)($_GET['request_id']??0);
$branches=$pdo->query("SELECT id,branch_name,branch_code FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll();
$filterBranch=(int)($_GET['branch_id']??0);
$statusFilter=(string)($_GET['status']??'pending');
$validStatuses=['pending','approved','partially_approved','rejected','transferred','all'];
if(!in_array($statusFilter,$validStatuses,true))$statusFilter='pending';
$sql="SELECT pr.*,b.branch_name,b.branch_code,u.full_name requested_name,(SELECT COUNT(*) FROM product_request_items i WHERE i.request_id=pr.id) item_count FROM product_requests pr JOIN branches b ON b.id=pr.branch_id LEFT JOIN users u ON u.id=pr.requested_by WHERE 1=1";
$params=[];
if($filterBranch>0){$sql.=' AND pr.branch_id=?';$params[]=$filterBranch;}
if($statusFilter!=='all'){$sql.=' AND pr.status=?';$params[]=$statusFilter;}
$sql.=' ORDER BY pr.id DESC LIMIT 200';
$q=$pdo->prepare($sql);$q->execute($params);$requests=$q->fetchAll();

$detail=null;$items=[];
if($selected>0){
    $q=$pdo->prepare('SELECT pr.*,b.branch_name,b.branch_code FROM product_requests pr JOIN branches b ON b.id=pr.branch_id WHERE pr.id=?');$q->execute([$selected]);$detail=$q->fetch();
    if($detail){$q=$pdo->prepare('SELECT i.*,p.product_name,p.sku,p.unit,COALESCE(ps.qty,0) godown_qty FROM product_request_items i JOIN products p ON p.id=i.product_id LEFT JOIN product_stock ps ON ps.branch_id=0 AND ps.product_id=i.product_id WHERE i.request_id=? ORDER BY i.id');$q->execute([$selected]);$items=$q->fetchAll();}
}
$title='Product Requests';
require 'header.php';
?>
<style>
.ra{max-width:1200px;margin:0 auto}.ra-card{background:#fff;border-radius:18px;padding:18px;margin:16px 0;box-shadow:0 8px 25px rgba(15,23,42,.08)}.ra-title{font-size:25px;font-weight:800;color:#18233a}.ra-filter{display:grid;grid-template-columns:1fr 1fr auto;gap:10px}.ra-input,.ra-select,.ra-qty{width:100%;box-sizing:border-box;padding:10px;border:1px solid #d7deea;border-radius:10px;background:#fff}.ra-table{width:100%;border-collapse:collapse}.ra-table th,.ra-table td{padding:11px;border-bottom:1px solid #e5e7eb;text-align:left}.ra-table th{font-size:12px;color:#64748b}.view-btn{display:inline-block;padding:7px 11px;border-radius:8px;background:#0b78df;color:#fff;text-decoration:none;font-weight:700}.ra-status{padding:5px 9px;border-radius:999px;font-size:12px;font-weight:800}.s-pending{background:#fef3c7;color:#92400e}.s-approved,.s-transferred{background:#dcfce7;color:#166534}.s-partially_approved{background:#dbeafe;color:#1d4ed8}.s-rejected{background:#fee2e2;color:#991b1b}.approve{background:#16a34a;color:#fff;border:0;border-radius:9px;padding:10px 15px;font-weight:800}.reject{background:#dc2626;color:#fff;border:0;border-radius:9px;padding:10px 15px;font-weight:800}.note{width:100%;min-height:70px;box-sizing:border-box;border:1px solid #d7deea;border-radius:10px;padding:10px}@media(max-width:700px){.ra-filter{grid-template-columns:1fr}.ra-card{padding:13px}.ra-table{font-size:13px}}
</style>
<div class="ra">
<div class="ra-card"><h1 class="ra-title">📦 Branch Product Requests</h1><p>Verify branch requests and transfer approved quantities from Central Godown. Access: Main Admin / Warehouse Stock.</p></div>
<?php if($msg): ?><div class="ra-card" style="background:#dcfce7;color:#166534"><?=e($msg)?></div><?php endif; ?>
<?php if($err): ?><div class="ra-card" style="background:#fee2e2;color:#991b1b"><?=e($err)?></div><?php endif; ?>
<div class="ra-card"><form class="ra-filter" method="get"><select class="ra-select" name="branch_id"><option value="0">All Active Branches</option><?php foreach($branches as $b): ?><option value="<?=$b['id']?>" <?=$filterBranch===$b['id']?'selected':''?>><?=e($b['branch_name'])?> (<?=e($b['branch_code'])?>)</option><?php endforeach; ?></select><select class="ra-select" name="status"><option value="pending" <?=$statusFilter==='pending'?'selected':''?>>Pending</option><option value="all" <?=$statusFilter==='all'?'selected':''?>>All Statuses</option><option value="partially_approved" <?=$statusFilter==='partially_approved'?'selected':''?>>Partially Approved</option><option value="transferred" <?=$statusFilter==='transferred'?'selected':''?>>Transferred</option><option value="rejected" <?=$statusFilter==='rejected'?'selected':''?>>Rejected</option></select><button class="approve" type="submit">Filter</button></form><div style="margin-top:12px;display:flex;justify-content:flex-end"><a class="view-btn" style="background:#16a34a" href="?download=request_excel&amp;branch_id=<?=$filterBranch?>&amp;status=<?=e($statusFilter)?>">📊 Download Branch-wise Excel</a></div></div>
<div class="ra-card"><div style="overflow:auto"><table class="ra-table"><thead><tr><th>Request No</th><th>Branch</th><th>Date</th><th>Items</th><th>Status</th><th>Action</th></tr></thead><tbody>
<?php foreach($requests as $r): ?><tr><td><b><?=e($r['request_no'])?></b></td><td><?=e($r['branch_name'])?> (<?=e($r['branch_code'])?>)</td><td><?=e(date('d-m-Y H:i',strtotime($r['created_at'])))?></td><td><?=e($r['item_count'])?></td><td><span class="ra-status s-<?=e($r['status'])?>"><?=e(ucwords(str_replace('_',' ',$r['status'])))?></span></td><td><a class="view-btn" href="?request_id=<?=$r['id']?>&branch_id=<?=$filterBranch?>&status=<?=e($statusFilter)?>">View</a></td></tr><?php endforeach; ?>
<?php if(!$requests): ?><tr><td colspan="6">No requests found.</td></tr><?php endif; ?></tbody></table></div></div>
<?php if($detail): ?>
<div class="ra-card"><h2><?=e($detail['request_no'])?></h2><p><b>Branch:</b> <?=e($detail['branch_name'])?> (<?=e($detail['branch_code'])?>) &nbsp; <b>Requested:</b> <?=e($detail['requested_name']?:'-')?></p><p><b>Note:</b> <?=e($detail['request_note']?:'-')?></p>
<?php if($detail['status']==='pending'): ?><form method="post"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="request_id" value="<?=$detail['id']?>"><input type="hidden" name="action" value="approve"><div style="overflow:auto"><table class="ra-table"><thead><tr><th>Product</th><th>Requested</th><th>Godown Stock</th><th>Approve Qty</th></tr></thead><tbody>
<?php foreach($items as $i): ?><tr><td><?=e($i['sku'])?> - <?=e($i['product_name'])?></td><td><?=e($i['requested_qty'])?> <?=e($i['unit'])?></td><td><?=e($i['godown_qty'])?> <?=e($i['unit'])?></td><td><input class="ra-qty" type="number" min="0" max="<?=e($i['requested_qty'])?>" step="0.001" name="approved_qty[<?=$i['id']?>]" value="<?=min((float)$i['requested_qty'],(float)$i['godown_qty'])?>"></td></tr><?php endforeach; ?></tbody></table></div><div style="margin-top:14px"><label><b>Review Note</b><textarea class="note" name="review_note" placeholder="Optional note"></textarea></label></div><div style="margin-top:14px;display:flex;gap:10px"><button class="approve" type="submit">Verify & Approve → Transfer Stock</button></form><form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?=e(csrf())?>"><input type="hidden" name="request_id" value="<?=$detail['id']?>"><input type="hidden" name="action" value="reject"><input type="text" name="review_note" placeholder="Rejection note" class="ra-input"><button class="reject" type="submit">Reject</button></form></div>
<?php else: ?><div style="overflow:auto"><table class="ra-table"><thead><tr><th>Product</th><th>Requested</th><th>Approved</th><th>Transferred</th><th>Status</th></tr></thead><tbody><?php foreach($items as $i): ?><tr><td><?=e($i['sku'])?> - <?=e($i['product_name'])?></td><td><?=e($i['requested_qty'])?> <?=e($i['unit'])?></td><td><?=e($i['approved_qty'])?></td><td><?=e($i['transferred_qty'])?></td><td><?=e(ucwords(str_replace('_',' ',$i['item_status'])))?></td></tr><?php endforeach; ?></tbody></table></div><p><b>Admin Note:</b> <?=e($detail['review_note']?:'-')?></p><?php endif; ?></div>
<?php endif; ?>
</div>
<?php require 'footer.php'; ?>
