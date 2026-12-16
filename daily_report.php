<?php
require_once __DIR__ . '/config.php';
admin_required(); // Daily Report is available to Main Admin only.

$reportDate = (string)($_GET['date'] ?? date('Y-m-d'));
$parsedDate = DateTime::createFromFormat('!Y-m-d', $reportDate);
if (!$parsedDate || $parsedDate->format('Y-m-d') !== $reportDate) {
    $reportDate = date('Y-m-d');
}

/*
 * Branch-wise total collection report.
 * Amount includes ALL payments assigned to each branch up to the selected date,
 * regardless of collection_position (BM, ABM, SO, etc.).
 * BM name is displayed separately for identification only.
 */
$sql = "SELECT
            b.id AS branch_id,
            COALESCE(b.branch_name, 'Unknown Branch') AS branch_name,
            COALESCE(
                (SELECT u.full_name
                   FROM users u
                  WHERE u.branch_id = b.id
                    AND UPPER(COALESCE(u.position, '')) = 'BM'
                    AND u.active = 1
                  ORDER BY u.id DESC
                  LIMIT 1),
                NULLIF(MAX(CASE
                    WHEN UPPER(COALESCE(p.collection_position, '')) = 'BM'
                    THEN p.collection_person_name
                    ELSE NULL
                END), ''),
                '-'
            ) AS bm_name,
            (COALESCE(SUM(p.amount), 0) + COALESCE(MAX(m.land_amount), 0)) AS bm_value
        FROM branches b
        LEFT JOIN (
            SELECT p.*
            FROM payments p
            INNER JOIN schemes s ON s.id = p.scheme_id
            WHERE s.scheme_name <> 'Land Scheme'
              AND COALESCE(p.bill_date, DATE(p.paid_at)) <= ?
              AND COALESCE(p.payment_status, CASE WHEN p.method='Cash' THEN 'pending' ELSE 'approved' END)='approved'
        ) p ON p.branch_id = b.id
        LEFT JOIN (
            SELECT branch_id, SUM(collection_amount) AS land_amount
            FROM wallet_manual_entries
            WHERE commission_category = 'land_scheme'
              AND DATE(entry_date) <= ?
            GROUP BY branch_id
        ) m ON m.branch_id = b.id
        WHERE b.active = 1
        GROUP BY b.id, b.branch_name
        ORDER BY bm_value DESC, b.branch_name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute([$reportDate, $reportDate]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$grandTotal = 0.0;
foreach ($rows as $r) {
    $grandTotal += (float)$r['bm_value'];
}
// Handle Excel download before header.php emits any HTML.
if (($_GET['export'] ?? '') === 'xlsx') {
    if (!class_exists('ZipArchive')) {
        http_response_code(500);
        exit('XLSX export requires the PHP ZipArchive extension. Please enable it in hosting.');
    }

    $escXml = static function ($v): string {
        return htmlspecialchars((string)$v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    };
    $colName = static function (int $n): string {
        $s = '';
        while ($n > 0) { $n--; $s = chr(65 + ($n % 26)) . $s; $n = intdiv($n, 26); }
        return $s;
    };
    $reportThroughDate = date('d-M-Y', strtotime($reportDate));
    $excelRows = [
        ['BRANCH WISE COLLECTION', '', '', '', ''],
        ['REPORT UP TO: ' . $reportThroughDate . '  |  APPROVED PAYMENTS + MANUAL LAND SCHEME COLLECTION THROUGH THIS DATE', '', '', '', ''],
        ['S.NO', 'BRANCH NAME', "BM'S NAME", 'BRANCH COLLECTION VALUE', 'ORDER WISE']
    ];
    $n = 0;
    foreach ($rows as $r) {
        $n++;
        $rank = $n . ((($n % 100) >= 11 && ($n % 100) <= 13) ? 'th' : ([1=>'st',2=>'nd',3=>'rd'][$n % 10] ?? 'th')) . ' PLACE';
        if ($n === 1) $rank = 'GOLD | ' . $rank;
        elseif ($n === 2) $rank = 'SILVER | ' . $rank;
        elseif ($n === 3) $rank = 'BRONZE | ' . $rank;
        $excelRows[] = [(string)$n, (string)$r['branch_name'], (string)$r['bm_name'], (float)$r['bm_value'], $rank];
    }
    $totalRow = count($excelRows) + 1;
    $excelRows[] = ['TOTAL', '', '', (float)$grandTotal, ''];

    $sheetRows = '';
    foreach ($excelRows as $ri => $r) {
        $rn = $ri + 1;
        $rowHeight = ($rn === 1) ? ' ht="32" customHeight="1"' : (($rn === 2) ? ' ht="25" customHeight="1"' : (($rn === 3) ? ' ht="25" customHeight="1"' : ' ht="22" customHeight="1"'));
        $sheetRows .= '<row r="' . $rn . '"' . $rowHeight . '>';
        foreach ($r as $ci => $v) {
            $ref = $colName($ci + 1) . $rn;

            if ($rn === 1) {
                if ($ci === 0) $sheetRows .= '<c r="A1" s="1" t="inlineStr"><is><t>BRANCH WISE COLLECTION</t></is></c>';
                continue;
            }
            if ($rn === 2) {
                if ($ci === 0) $sheetRows .= '<c r="A2" s="6" t="inlineStr"><is><t xml:space="preserve">' . $escXml($v) . '</t></is></c>';
                continue;
            }

            if ($rn === 3) {
                $style = 2; // dark navy header with white bold text
            } elseif ($rn === $totalRow) {
                $style = ($ci === 3) ? 10 : 3;
            } elseif ($ci === 3) {
                $style = 4;
            } else {
                $style = 5;
                if ($rn === 4) $style = 7;       // gold winner row
                elseif ($rn === 5) $style = 8;   // silver row
                elseif ($rn === 6) $style = 9;   // bronze row
            }

            if ($ci === 3 && is_numeric($v)) {
                $sheetRows .= '<c r="' . $ref . '" s="' . $style . '" t="n"><v>' . (float)$v . '</v></c>';
            } else {
                $sheetRows .= '<c r="' . $ref . '" s="' . $style . '" t="inlineStr"><is><t xml:space="preserve">' . $escXml($v) . '</t></is></c>';
            }
        }
        $sheetRows .= '</row>';
    }
    $worksheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView showGridLines="0" zoomScale="90" workbookViewId="0"><pane ySplit="3" topLeftCell="A4" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
      . '<cols><col min="1" max="1" width="9" customWidth="1"/><col min="2" max="2" width="25" customWidth="1"/><col min="3" max="3" width="24" customWidth="1"/><col min="4" max="4" width="19" customWidth="1"/><col min="5" max="5" width="22" customWidth="1"/></cols>'
      . '<sheetData>' . $sheetRows . '</sheetData><autoFilter ref="A3:E' . max(3, $totalRow - 1) . '"/><mergeCells count="3"><mergeCell ref="A1:E1"/><mergeCell ref="A2:E2"/><mergeCell ref="A' . $totalRow . ':C' . $totalRow . '"/></mergeCells>'
      . '<printOptions horizontalCentered="1"/><pageMargins left="0.25" right="0.25" top="0.4" bottom="0.4" header="0.2" footer="0.2"/><pageSetup orientation="landscape" fitToWidth="1" fitToHeight="0"/></worksheet>';

    $styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
      . '<numFmts count="1"><numFmt numFmtId="164" formatCode="#,##0.00"/></numFmts>'
      . '<fonts count="5"><font><name val="Aptos"/><sz val="10"/></font><font><name val="Aptos Display"/><b/><color rgb="FF17365D"/><sz val="17"/></font><font><name val="Aptos"/><b/><color rgb="FFFFFFFF"/><sz val="10"/></font><font><name val="Aptos"/><b/><color rgb="FF17365D"/><sz val="10"/></font><font><name val="Aptos"/><b/><color rgb="FF17365D"/><sz val="10"/></font></fonts>'
      . '<fills count="8"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE7D5F2"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FF17365D"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFEAF1F7"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFFF2CC"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFE7E6E6"/></patternFill></fill><fill><patternFill patternType="solid"><fgColor rgb="FFFCE4D6"/></patternFill></fill></fills>'
      . '<borders count="2"><border><left/><right/><top/><bottom/><diagonal/></border><border><left style="thin"><color rgb="FF333333"/></left><right style="thin"><color rgb="FF333333"/></right><top style="thin"><color rgb="FF333333"/></top><bottom style="thin"><color rgb="FF333333"/></bottom><diagonal/></border></borders>'
      . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
      . '<cellXfs count="11"><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0"/><xf numFmtId="0" fontId="1" fillId="2" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="2" fillId="3" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf><xf numFmtId="0" fontId="2" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="164" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf><xf numFmtId="0" fontId="0" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="4" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="5" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="6" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="0" fontId="3" fillId="7" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf><xf numFmtId="164" fontId="2" fillId="0" borderId="1" xfId="0" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf></cellXfs>'
      . '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>';

    $tmpFile = tempnam(sys_get_temp_dir(), 'agxl_');
    $zip = new ZipArchive();
    if ($tmpFile === false || $zip->open($tmpFile, ZipArchive::OVERWRITE) !== true) {
        http_response_code(500);
        exit('Could not create the Excel workbook.');
    }
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
      . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Branch Collection" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $worksheet);
    $zip->addFromString('xl/styles.xml', $styles);
    $zip->close();

    while (ob_get_level() > 0) { ob_end_clean(); }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="agilavetri-branch-wise-collection-' . $reportDate . '.xlsx"');
    header('Content-Length: ' . filesize($tmpFile));
    readfile($tmpFile);
    @unlink($tmpFile);
    exit;
}


$title = 'Branch Wise Collection';
require 'header.php';

function collectionOrdinal(int $n): string {
    $mod100 = $n % 100;
    if ($mod100 >= 11 && $mod100 <= 13) return $n . 'th PLACE';
    return $n . ( [1 => 'st', 2 => 'nd', 3 => 'rd'][$n % 10] ?? 'th') . ' PLACE';
}
?>
<style>
.branch-report-wrap{overflow-x:auto}
.branch-report{border-collapse:collapse;width:100%;min-width:760px;background:#fff;font-family:Arial,sans-serif;font-size:13px;color:#111}
.branch-report th,.branch-report td{border:1px solid #555;padding:5px 7px}
.branch-report .report-title{font-size:20px;font-weight:800;text-align:center;background:#efc9e8;letter-spacing:.4px}
.branch-report thead .column-head{background:#f2a078;text-align:center;font-weight:800}
.branch-report tbody td{height:24px}
.branch-report .serial,.branch-report .rank{text-align:center;white-space:nowrap}
.branch-report .branch-name{background:#f1f1f1;text-align:center}
.branch-report .bm-name{text-align:center;font-weight:700}
.branch-report .amount{text-align:right;font-variant-numeric:tabular-nums}
.branch-report .rank{font-weight:700}
.branch-report tfoot td{background:#ed874b;font-weight:800}
.branch-report .total-label{text-align:center}
@media print{.no-print{display:none!important}.branch-report{font-size:11px}}
</style>

<section class="card no-print">
  <h1>Branch Wise Collection</h1>
  <p class="hint">Branches are ranked by approved payment collection plus manual Land Scheme collection through the selected date; branches without collection show zero.</p>
  <form method="get" class="filters">
    <label>Report date<input type="date" name="date" value="<?=e($reportDate)?>" required></label>
    <button type="submit">Show Report</button>
    <a class="button" href="daily_report.php">Today</a>
    <button type="button" onclick="window.print()">Print / PDF</button>
    <a class="button" href="daily_report.php?date=<?=e($reportDate)?>&amp;export=xlsx">Download Excel Report (.xlsx)</a>
  </form>
</section>

<section class="card">
  <div class="branch-report-wrap">
    <table class="branch-report" id="daily-rank-table">
      <thead>
        <tr><th class="report-title" colspan="5">BRANCH WISE COLLECTION</th></tr>
        <tr class="column-head">
          <th>S.NO</th><th>BRANCH NAME</th><th>BM'S NAME</th><th>BRANCH COLLECTION VALUE</th><th>ORDER WISE</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$rows): ?>
        <tr><td colspan="5">No branches found.</td></tr>
      <?php else: $serial = 0; foreach ($rows as $r): $serial++; ?>
        <tr>
          <td class="serial"><?=number_format($serial)?></td>
          <td class="branch-name"><?=e($r['branch_name'])?></td>
          <td class="bm-name"><?=e($r['bm_name'])?></td>
          <td class="amount"><?=number_format((float)$r['bm_value'], 2, '.', '')?></td>
          <td class="rank"><?=($serial===1?'🥇 ':($serial===2?'🥈 ':($serial===3?'🥉 ':'')))?><?=e(collectionOrdinal($serial))?></td>
        </tr>
      <?php endforeach; endif; ?>
      </tbody>
      <tfoot>
        <tr><td colspan="3" class="total-label">TOTAL</td><td class="amount"><?=number_format($grandTotal, 2, '.', '')?></td><td></td></tr>
      </tfoot>
    </table>
  </div>
  <p class="hint">Report date: <?=e(date('d-m-Y', strtotime($reportDate)))?>. Branch collection value includes approved payments and manual Land Scheme entries up to the selected date.</p>
</section>


<?php require 'footer.php'; ?>
