<?php
require_once __DIR__ . '/config.php';
login_required();
if (function_exists('is_warehouse_stock_user') && is_warehouse_stock_user()) {
    http_response_code(403);
    exit('Warehouse Stock users cannot access Product Sales or legacy Product pages.');
}

/*
 * PRODUCT MODULE IS FULLY SEPARATE FROM THE EXISTING BILLING / COLLECTION MODULE.
 * It does not read/write payments, schemes, OCR, UTR, wallet or commission tables.
 */
function product_setup(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS products (
      id INT AUTO_INCREMENT PRIMARY KEY,
      sku VARCHAR(80) NOT NULL UNIQUE,
      product_name VARCHAR(180) NOT NULL,
      category VARCHAR(120) NULL,
      unit VARCHAR(40) NOT NULL DEFAULT 'Nos',
      purchase_price DECIMAL(12,2) NOT NULL DEFAULT 0,
      sale_price DECIMAL(12,2) NOT NULL DEFAULT 0,
      active TINYINT(1) NOT NULL DEFAULT 1,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      updated_at TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
      KEY idx_products_name(product_name), KEY idx_products_active(active)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_stock (
      branch_id INT NOT NULL,
      product_id INT NOT NULL,
      qty DECIMAL(14,3) NOT NULL DEFAULT 0,
      updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY(branch_id,product_id),
      KEY idx_ps_product(product_id), KEY idx_ps_branch(branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_purchases (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      product_id INT NOT NULL,
      branch_id INT NOT NULL DEFAULT 0,
      qty DECIMAL(14,3) NOT NULL,
      unit_cost DECIMAL(12,2) NOT NULL DEFAULT 0,
      total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      supplier_name VARCHAR(180) NULL,
      purchase_ref VARCHAR(120) NULL,
      purchase_date DATE NOT NULL,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_pp_date(purchase_date), KEY idx_pp_product(product_id), KEY idx_pp_branch(branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_transfers (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      product_id INT NOT NULL,
      from_branch_id INT NOT NULL,
      to_branch_id INT NOT NULL,
      qty DECIMAL(14,3) NOT NULL,
      transfer_date DATE NOT NULL,
      transfer_ref VARCHAR(120) NULL,
      notes VARCHAR(255) NULL,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_pt_date(transfer_date), KEY idx_pt_product(product_id), KEY idx_pt_from(from_branch_id), KEY idx_pt_to(from_branch_id,to_branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $pdo->exec("CREATE TABLE IF NOT EXISTS product_sales (
      id BIGINT AUTO_INCREMENT PRIMARY KEY,
      product_id INT NOT NULL,
      branch_id INT NOT NULL,
      qty DECIMAL(14,3) NOT NULL,
      unit_price DECIMAL(12,2) NOT NULL DEFAULT 0,
      total_amount DECIMAL(14,2) NOT NULL DEFAULT 0,
      customer_name VARCHAR(180) NULL,
      sale_ref VARCHAR(120) NULL,
      sale_date DATE NOT NULL,
      created_by INT NULL,
      created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
      KEY idx_psale_date(sale_date), KEY idx_psale_product(product_id), KEY idx_psale_branch(branch_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    // Safe upgrades for databases created by an earlier Product module version.
    try { $pdo->exec("ALTER TABLE product_purchases MODIFY branch_id INT NOT NULL DEFAULT 0"); } catch(Throwable $e) {}
    try { $pdo->exec("ALTER TABLE product_sales ADD COLUMN payment_method VARCHAR(40) NOT NULL DEFAULT 'Cash' AFTER sale_ref"); } catch(Throwable $e) {}
    try { $pdo->exec("ALTER TABLE product_sales ADD COLUMN invoice_no VARCHAR(80) NULL AFTER payment_method"); } catch(Throwable $e) {}
    try { $pdo->exec("ALTER TABLE product_sales ADD COLUMN customer_phone VARCHAR(30) NULL AFTER customer_name"); } catch(Throwable $e) {}
    try { $pdo->exec("ALTER TABLE product_sales ADD COLUMN customer_address TEXT NULL AFTER customer_phone"); } catch(Throwable $e) {}
}

function product_money($n): string { return '₹'.number_format((float)$n,2); }

function product_branch_scope(PDO $pdo): array {
    if (is_main_admin()) {
        return array_map('intval', $pdo->query("SELECT id FROM branches WHERE active=1 ORDER BY branch_name")->fetchAll(PDO::FETCH_COLUMN));
    }
    if (is_branch_head()) return array_map('intval', assigned_branch_ids());
    if (is_director()) return array_map('intval', director_assigned_branch_ids());
    $id=current_branch_id();
    return $id ? [$id] : [];
}

function product_can_manage(): bool { return is_main_admin(); }

function product_can_sell(): bool {
    if (is_main_admin()) return true;
    return current_branch_id()>0 && !in_array(strtolower((string)current_user_role()), ['cashier'], true);
}

function product_branch_name(PDO $pdo, $id): string {
    $id=(int)$id;
    if ($id===0) return 'Central Godown';
    $q=$pdo->prepare('SELECT branch_name,branch_code FROM branches WHERE id=?');
    $q->execute([$id]);
    $r=$q->fetch();
    return $r ? $r['branch_name'].' ('.$r['branch_code'].')' : 'Unknown Branch';
}

function product_change_stock(PDO $pdo,int $branchId,int $productId,float $delta): void {
    $st=$pdo->prepare(
        'INSERT INTO product_stock(branch_id,product_id,qty) VALUES(?,?,?)
         ON DUPLICATE KEY UPDATE qty=qty+VALUES(qty),updated_at=CURRENT_TIMESTAMP'
    );
    $st->execute([$branchId,$productId,$delta]);
}

function product_stock_qty(PDO $pdo,int $branchId,int $productId): float {
    $q=$pdo->prepare('SELECT COALESCE(qty,0) FROM product_stock WHERE branch_id=? AND product_id=?');
    $q->execute([$branchId,$productId]);
    return (float)$q->fetchColumn();
}

function product_xlsx_download(string $filename,array $headers,array $rows,string $title='AVG STOCK PLUS Product Statement'): void {
    if(!class_exists('ZipArchive')) {
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/','_',$filename).'.csv"');
        echo "\xEF\xBB\xBF";
        echo implode(',',array_map(fn($v)=>'"'.str_replace('"','""',(string)$v).'"',$headers))."\r\n";
        foreach($rows as $row) echo implode(',',array_map(fn($v)=>'"'.str_replace('"','""',(string)$v).'"',$row))."\r\n";
        exit;
    }

    $tmp=tempnam(sys_get_temp_dir(),'prod_xlsx_');
    $zip=new ZipArchive();
    $zip->open($tmp,ZipArchive::OVERWRITE);
    $esc=fn($s)=>htmlspecialchars((string)$s,ENT_XML1|ENT_COMPAT,'UTF-8');

    $sheetRows=[];
    $sheetRows[]='<row r="1"><c r="A1" t="inlineStr"><is><t>'.$esc($title).'</t></is></c></row>';
    $r=2;
    $colName=function($n){
        $s='';
        while($n>0){$n--; $s=chr(65+$n%26).$s; $n=intdiv($n,26);}
        return $s;
    };
    $cells=[];
    foreach($headers as $i=>$h){
        $c=$colName($i+1).$r;
        $cells[]='<c r="'.$c.'" t="inlineStr"><is><t>'.$esc($h).'</t></is></c>';
    }
    $sheetRows[]='<row r="'.$r.'">'.implode('',$cells).'</row>';
    $r++;

    foreach($rows as $row){
        $cells=[];
        foreach(array_values($row) as $i=>$v){
            $c=$colName($i+1).$r;
            $v=(string)$v;
            if(is_numeric($v) && preg_match('/^-?\d+(\.\d+)?$/',$v))
                $cells[]='<c r="'.$c.'"><v>'.$esc($v).'</v></c>';
            else
                $cells[]='<c r="'.$c.'" t="inlineStr"><is><t>'.$esc($v).'</t></is></c>';
        }
        $sheetRows[]='<row r="'.$r.'">'.implode('',$cells).'</row>';
        $r++;
    }

    $lastCol=$colName(max(1,count($headers)));
    $sheet='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
          .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
          .'<dimension ref="A1:'.$lastCol.max(1,$r-1).'"/>'
          .'<sheetData>'.implode('',$sheetRows).'</sheetData></worksheet>';

    $workbook='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
             .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
             .'<sheets><sheet name="Product Statement" sheetId="1" r:id="rId1"/></sheets></workbook>';

    $rels='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
         .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
         .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>';

    $wbRels='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
           .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
           .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>';

    $ct='<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
       .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
       .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
       .'<Default Extension="xml" ContentType="application/xml"/>'
       .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
       .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
       .'</Types>';

    $zip->addFromString('[Content_Types].xml',$ct);
    $zip->addFromString('_rels/.rels',$rels);
    $zip->addFromString('xl/workbook.xml',$workbook);
    $zip->addFromString('xl/_rels/workbook.xml.rels',$wbRels);
    $zip->addFromString('xl/worksheets/sheet1.xml',$sheet);
    $zip->close();

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9._-]/','_',$filename).'.xlsx"');
    header('Content-Length: '.filesize($tmp));
    readfile($tmp);
    unlink($tmp);
    exit;
}

product_setup($pdo);
