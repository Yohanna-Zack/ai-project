<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/profit_calculator.php';
requirePermission('reports');

function validReportDate(string $value): bool
{
    $date = DateTime::createFromFormat('!Y-m-d', $value);
    return $date !== false && $date->format('Y-m-d') === $value;
}

function reportXml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
}

function writeZipDownload(array $files, string $filename, string $contentType): void
{
    $temporaryFile = tempnam(sys_get_temp_dir(), 'pharmacy-report-');
    if ($temporaryFile === false) {
        throw new RuntimeException('Unable to prepare the report export.');
    }

    try {
        $zip = new ZipArchive();
        if ($zip->open($temporaryFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to generate the report export.');
        }
        foreach ($files as $path => $content) {
            $zip->addFromString($path, $content);
        }
        $zip->close();
        header('Content-Type: ' . $contentType);
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($temporaryFile));
        readfile($temporaryFile);
    } finally {
        if (is_file($temporaryFile)) {
            unlink($temporaryFile);
        }
    }
    exit();
}

function excelColumnName(int $number): string
{
    $name = '';
    while ($number > 0) {
        $number--;
        $name = chr(65 + ($number % 26)) . $name;
        $number = intdiv($number, 26);
    }
    return $name;
}

function exportXlsx(array $headers, array $rows, string $title, string $dateRange): void
{
    $allRows = [[$title], [$dateRange], $headers];
    foreach ($rows as $row) {
        $allRows[] = array_values($row);
    }
    $sheetRows = '';
    foreach ($allRows as $rowIndex => $row) {
        $excelRow = $rowIndex + 1;
        $cells = '';
        foreach (array_values($row) as $columnIndex => $value) {
            $cell = excelColumnName($columnIndex + 1) . $excelRow;
            $style = $rowIndex === 0 ? ' s="2"' : ($rowIndex === 2 ? ' s="1"' : '');
            if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
                $cells .= '<c r="' . $cell . '"' . $style . '><v>' . reportXml((string) $value) . '</v></c>';
            } else {
                $cells .= '<c r="' . $cell . '"' . $style . ' t="inlineStr"><is><t xml:space="preserve">' . reportXml((string) ($value ?? '')) . '</t></is></c>';
            }
        }
        $sheetRows .= '<row r="' . $excelRow . '">' . $cells . '</row>';
    }

    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Report" sheetId="1" r:id="rId1"/></sheets></workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheetRows . '</sheetData></worksheet>',
        'xl/styles.xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts><fills count="1"><fill><patternFill patternType="none"/></fill></fills><borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs><cellXfs count="3"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs></styleSheet>',
    ];
    writeZipDownload($files, 'pharmacy-report.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
}

function exportDocx(array $headers, array $rows, string $title, string $dateRange): void
{
    $columnWidth = (int) floor(15000 / count($headers));
    $tableRows = '<w:tr>' . implode('', array_map(function ($value) use ($columnWidth) {
        return '<w:tc><w:tcPr><w:tcW w:w="' . $columnWidth . '" w:type="dxa"/><w:shd w:fill="D9EAF7"/></w:tcPr><w:p><w:r><w:rPr><w:b/></w:rPr><w:t>' . reportXml((string) $value) . '</w:t></w:r></w:p></w:tc>';
    }, $headers)) . '</w:tr>';
    foreach ($rows as $row) {
        $tableRows .= '<w:tr>' . implode('', array_map(function ($value) use ($columnWidth) {
            return '<w:tc><w:tcPr><w:tcW w:w="' . $columnWidth . '" w:type="dxa"/></w:tcPr><w:p><w:r><w:t xml:space="preserve">' . reportXml((string) ($value ?? '')) . '</w:t></w:r></w:p></w:tc>';
        }, array_values($row))) . '</w:tr>';
    }
    $document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:rPr><w:b/><w:sz w:val="32"/></w:rPr><w:t>' . reportXml($title) . '</w:t></w:r></w:p><w:p><w:r><w:t>' . reportXml($dateRange) . '</w:t></w:r></w:p><w:tbl><w:tblPr><w:tblW w:w="15000" w:type="dxa"/><w:tblLayout w:type="fixed"/><w:tblBorders><w:top w:val="single" w:sz="4"/><w:left w:val="single" w:sz="4"/><w:bottom w:val="single" w:sz="4"/><w:right w:val="single" w:sz="4"/><w:insideH w:val="single" w:sz="4"/><w:insideV w:val="single" w:sz="4"/></w:tblBorders></w:tblPr><w:tblGrid>' . str_repeat('<w:gridCol w:w="' . $columnWidth . '"/>', count($headers)) . '</w:tblGrid>' . $tableRows . '</w:tbl><w:sectPr><w:pgSz w:w="16838" w:h="11906" w:orient="landscape"/><w:pgMar w:top="720" w:right="720" w:bottom="720" w:left="720"/></w:sectPr></w:body></w:document>';
    $files = [
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
        'word/document.xml' => $document,
    ];
    writeZipDownload($files, 'pharmacy-report.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');
}

$reportTypes = [
    'sales' => 'Sales',
    'payments' => 'Transactions and Payments',
    'inventory' => 'Current Inventory Valuation',
    'low_stock' => 'Low Stock',
    'expired' => 'Expired Stock',
    'products' => 'Product Performance',
    'movements' => 'Stock In / Out',
    'transfers' => 'Stock Transfers',
    'purchases' => 'Supplier Receipts',
    'returns' => 'Customer Returns',
    'expenses' => 'Operating Expenses',
    'profit' => 'Profit and Expenditure Summary',
    'wallets' => 'Customer Wallet Ledger',
    'staff' => 'Staff Activity',
    'adjustments' => 'Stock Adjustments',
];
$reportType = (string) ($_GET['report'] ?? 'sales');
if (!isset($reportTypes[$reportType])) {
    $reportType = 'sales';
}
if ($reportType === 'wallets') {
    requirePermission('wallets');
} elseif ($reportType === 'staff') {
    requirePermission('audit');
} elseif (in_array($reportType, ['purchases', 'returns', 'expenses', 'profit'], true)) {
    requirePermission('audit');
} elseif (in_array($reportType, ['inventory', 'low_stock', 'expired', 'movements', 'transfers', 'adjustments'], true)) {
    requirePermission('inventory');
}
$startDate = (string) ($_GET['start_date'] ?? date('Y-m-01'));
$endDate = (string) ($_GET['end_date'] ?? date('Y-m-d'));
if (!validReportDate($startDate) || !validReportDate($endDate) || $startDate > $endDate
    || (strtotime($endDate) - strtotime($startDate)) > 366 * 86400) {
    http_response_code(400);
    exit('Select a valid date range.');
}
$dateRange = 'From ' . $startDate . ' to ' . $endDate;
$dateStart = $startDate . ' 00:00:00';
$dateEnd = $endDate . ' 23:59:59';
$columns = [];
$rows = [];
$summary = [];

switch ($reportType) {
    case 'payments':
        $columns = ['Payment reference', 'Invoice', 'Customer', 'Cashier', 'Method', 'Amount', 'Status', 'Date'];
        $stmt = $pdo->prepare('SELECT pr.payment_reference, s.invoice_number, COALESCE(p.full_name, "Walk-in customer") AS customer, COALESCE(u.full_name, "Unknown") AS cashier, pr.payment_method, pr.amount, pr.status, pr.created_at FROM payment_records pr JOIN sales s ON s.id = pr.sale_id LEFT JOIN patients p ON p.id = s.customer_id LEFT JOIN users u ON u.id = s.staff_id WHERE pr.created_at BETWEEN :start_date AND :end_date ORDER BY pr.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'inventory':
        $columns = ['Product', 'Location', 'Brand', 'Quantity', 'Unit cost', 'Cost valuation', 'Unit price', 'Retail valuation'];
        $rows = $pdo->query('SELECT m.name, l.name, COALESCE(m.brand, ""), COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() THEN s.quantity ELSE 0 END), 0), COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() THEN s.quantity * s.unit_cost ELSE 0 END) / NULLIF(SUM(CASE WHEN s.expiry_date >= CURDATE() THEN s.quantity ELSE 0 END), 0), 0), COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() THEN s.quantity * s.unit_cost ELSE 0 END), 0), m.price, COALESCE(SUM(CASE WHEN s.expiry_date >= CURDATE() THEN s.quantity * m.price ELSE 0 END), 0) FROM medications m CROSS JOIN stock_locations l LEFT JOIN stocks s ON s.medication_id = m.id AND s.location_id = l.id WHERE l.status = "active" GROUP BY m.id, m.name, l.id, l.name, m.brand, m.price ORDER BY l.name, m.name')->fetchAll(PDO::FETCH_NUM);
        break;
    case 'low_stock':
        $columns = ['Product', 'Location', 'Current quantity', 'Minimum level', 'Reorder quantity'];
        $rows = $pdo->query('SELECT m.name, COALESCE(GROUP_CONCAT(DISTINCT l.name ORDER BY l.name SEPARATOR ", "), "—"), COALESCE(SUM(CASE WHEN l.id IS NOT NULL THEN s.quantity ELSE 0 END), 0), m.min_stock_level, GREATEST(m.min_stock_level - COALESCE(SUM(CASE WHEN l.id IS NOT NULL THEN s.quantity ELSE 0 END), 0), 0) FROM medications m LEFT JOIN stocks s ON s.medication_id = m.id AND s.expiry_date >= CURDATE() LEFT JOIN stock_locations l ON l.id = s.location_id AND l.status = "active" GROUP BY m.id, m.name, m.min_stock_level HAVING COALESCE(SUM(CASE WHEN l.id IS NOT NULL THEN s.quantity ELSE 0 END), 0) <= m.min_stock_level ORDER BY m.name')->fetchAll(PDO::FETCH_NUM);
        break;
    case 'expired':
        $columns = ['Product', 'Location', 'Batch', 'Expiry date', 'Quantity'];
        $rows = $pdo->query('SELECT m.name, l.name, s.batch_number, s.expiry_date, s.quantity FROM stocks s JOIN medications m ON m.id = s.medication_id JOIN stock_locations l ON l.id = s.location_id WHERE l.status = "active" AND s.quantity > 0 AND s.expiry_date < CURDATE() ORDER BY s.expiry_date, l.name, m.name')->fetchAll(PDO::FETCH_NUM);
        break;
    case 'products':
        $columns = ['Product', 'Quantity sold', 'Revenue'];
        $stmt = $pdo->prepare('SELECT m.name, SUM(si.quantity), SUM(si.subtotal - si.discount_amount + si.tax_amount) FROM sale_items si JOIN medications m ON m.id = si.medication_id JOIN sales s ON s.id = si.sale_id WHERE s.sale_date BETWEEN :start_date AND :end_date GROUP BY m.id, m.name ORDER BY SUM(si.quantity) DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'movements':
        $columns = ['Date', 'Product', 'Batch', 'Location', 'Movement', 'Quantity', 'Reference / Reason', 'Staff'];
        $stmt = $pdo->prepare('SELECT a.created_at, CONVERT(m.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(s.batch_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(l.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(IF(a.adjustment_quantity > 0, "Stock in (adjustment)", "Stock out (adjustment)") USING utf8mb4) COLLATE utf8mb4_unicode_ci, ABS(a.adjustment_quantity), CONVERT(CONCAT("Adjustment #", a.id, ": ", a.reason) USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(u.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM stock_adjustments a JOIN stocks s ON s.id = a.stock_id JOIN stock_locations l ON l.id = s.location_id JOIN medications m ON m.id = s.medication_id JOIN users u ON u.id = a.adjusted_by WHERE a.created_at BETWEEN :adjustment_start AND :adjustment_end UNION ALL SELECT s.sale_date, CONVERT(m.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(COALESCE(st.batch_number, "Historical batch") USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(l.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT("Stock out (sale)" USING utf8mb4) COLLATE utf8mb4_unicode_ci, si.quantity, CONVERT(s.invoice_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(COALESCE(u.full_name, "Unknown") USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM sale_items si JOIN sales s ON s.id = si.sale_id JOIN medications m ON m.id = si.medication_id LEFT JOIN stocks st ON st.id = si.stock_id JOIN stock_locations l ON l.id = s.location_id LEFT JOIN users u ON u.id = s.staff_id WHERE s.sale_date BETWEEN :sale_start AND :sale_end UNION ALL SELECT t.created_at, CONVERT(m.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(source_stock.batch_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(source_location.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT("Transfer out" USING utf8mb4) COLLATE utf8mb4_unicode_ci, ti.quantity, CONVERT(t.reference_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(u.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM stock_transfer_items ti JOIN stock_transfers t ON t.id = ti.transfer_id JOIN medications m ON m.id = ti.medication_id LEFT JOIN stocks source_stock ON source_stock.id = ti.source_stock_id JOIN stock_locations source_location ON source_location.id = t.source_location_id JOIN users u ON u.id = t.transferred_by WHERE t.created_at BETWEEN :transfer_out_start AND :transfer_out_end UNION ALL SELECT t.created_at, CONVERT(m.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(destination_stock.batch_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(destination_location.name USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT("Transfer in" USING utf8mb4) COLLATE utf8mb4_unicode_ci, ti.quantity, CONVERT(t.reference_number USING utf8mb4) COLLATE utf8mb4_unicode_ci, CONVERT(u.full_name USING utf8mb4) COLLATE utf8mb4_unicode_ci FROM stock_transfer_items ti JOIN stock_transfers t ON t.id = ti.transfer_id JOIN medications m ON m.id = ti.medication_id LEFT JOIN stocks destination_stock ON destination_stock.id = ti.destination_stock_id JOIN stock_locations destination_location ON destination_location.id = t.destination_location_id JOIN users u ON u.id = t.transferred_by WHERE t.created_at BETWEEN :transfer_in_start AND :transfer_in_end ORDER BY 1 DESC');
        $stmt->execute([
            ':adjustment_start' => $dateStart,
            ':adjustment_end' => $dateEnd,
            ':sale_start' => $dateStart,
            ':sale_end' => $dateEnd,
            ':transfer_out_start' => $dateStart,
            ':transfer_out_end' => $dateEnd,
            ':transfer_in_start' => $dateStart,
            ':transfer_in_end' => $dateEnd,
        ]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'transfers':
        $columns = ['Reference', 'Date', 'From', 'To', 'Product', 'Batch', 'Quantity', 'Transferred by'];
        $stmt = $pdo->prepare('SELECT t.reference_number, t.created_at, source.name, destination.name, m.name, COALESCE(destination_stock.batch_number, source_stock.batch_number, ""), ti.quantity, u.full_name FROM stock_transfers t JOIN stock_locations source ON source.id = t.source_location_id JOIN stock_locations destination ON destination.id = t.destination_location_id JOIN stock_transfer_items ti ON ti.transfer_id = t.id JOIN medications m ON m.id = ti.medication_id LEFT JOIN stocks source_stock ON source_stock.id = ti.source_stock_id LEFT JOIN stocks destination_stock ON destination_stock.id = ti.destination_stock_id JOIN users u ON u.id = t.transferred_by WHERE t.created_at BETWEEN :start_date AND :end_date ORDER BY t.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'purchases':
        $columns = ['Receipt', 'Date', 'Supplier', 'Location', 'Product', 'Batch', 'Quantity', 'Unit cost', 'Line total', 'Received by'];
        $stmt = $pdo->prepare('SELECT p.reference_number, p.created_at, supplier.name, location.name, m.name, pi.batch_number, pi.quantity, pi.unit_cost, pi.line_total, u.full_name FROM purchases p JOIN suppliers supplier ON supplier.id = p.supplier_id JOIN stock_locations location ON location.id = p.location_id JOIN purchase_items pi ON pi.purchase_id = p.id JOIN medications m ON m.id = pi.medication_id JOIN users u ON u.id = p.received_by WHERE p.created_at BETWEEN :start_date AND :end_date ORDER BY p.created_at DESC, pi.id');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'returns':
        $columns = ['Return reference', 'Date', 'Invoice', 'Customer', 'Refund method', 'Refund amount', 'Processed by'];
        $stmt = $pdo->prepare('SELECT r.reference_number, r.created_at, s.invoice_number, COALESCE(p.full_name, "Walk-in customer"), r.refund_method, r.refund_amount, u.full_name FROM sale_returns r JOIN sales s ON s.id = r.sale_id LEFT JOIN patients p ON p.id = s.customer_id JOIN users u ON u.id = r.processed_by WHERE r.created_at BETWEEN :start_date AND :end_date ORDER BY r.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'expenses':
        $columns = ['Reference', 'Date', 'Category', 'Description', 'Amount', 'Recorded by'];
        $stmt = $pdo->prepare('SELECT e.reference_number, e.created_at, e.category, e.description, e.amount, u.full_name FROM operating_expenses e JOIN users u ON u.id = e.recorded_by WHERE e.created_at BETWEEN :start_date AND :end_date ORDER BY e.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'profit':
        $columns = ['Period', 'Net sales (ex tax)', 'Refunds (ex tax)', 'Cost of goods sold', 'Restocked cost credit', 'Stock purchases', 'Operating expenses', 'Estimated profit', 'Sales with unknown cost'];
        $profitEndExclusive = (new DateTimeImmutable($endDate))->modify('+1 day')->format('Y-m-d') . ' 00:00:00';
        $profit = calculateProfitForPeriod($pdo, $dateStart, $profitEndExclusive);
        $purchaseStmt = $pdo->prepare('SELECT COALESCE(SUM(total_cost), 0) FROM purchases WHERE created_at BETWEEN :start_date AND :end_date');
        $purchaseStmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $purchaseTotal = (float) $purchaseStmt->fetchColumn();
        $profitValue = $profit['profit'] === null ? 'Unavailable: missing batch costs' : $profit['profit'];
        $rows = [[$dateRange, $profit['net_sales'], $profit['refunds'], $profit['cost_of_goods_sold'], $profit['restocked_cost'], $purchaseTotal, $profit['expenses'], $profitValue, $profit['unknown_cost_quantity']]];
        break;
    case 'wallets':
        $columns = ['Date', 'Customer', 'Wallet', 'Type', 'Amount', 'Balance after', 'Method', 'Reference', 'Staff', 'Notes'];
        $stmt = $pdo->prepare('SELECT wt.created_at, p.full_name, w.wallet_number, wt.type, wt.amount, wt.balance_after, COALESCE(wt.payment_method, ""), wt.reference_number, COALESCE(u.full_name, ""), COALESCE(wt.notes, "") FROM wallet_transactions wt JOIN customer_wallets w ON w.id = wt.wallet_id JOIN patients p ON p.id = w.patient_id LEFT JOIN users u ON u.id = wt.performed_by WHERE wt.created_at BETWEEN :start_date AND :end_date ORDER BY wt.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'staff':
        $columns = ['Date', 'Staff member', 'Action', 'Entity', 'Details', 'Target ID'];
        $stmt = $pdo->prepare('SELECT a.created_at, u.full_name, a.action, a.entity, COALESCE(a.details, ""), COALESCE(a.target_id, "") FROM staff_activity_log a JOIN users u ON u.id = a.user_id WHERE a.created_at BETWEEN :start_date AND :end_date ORDER BY a.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    case 'adjustments':
        $columns = ['Date', 'Product', 'Batch', 'Quantity change', 'Reason', 'Adjusted by'];
        $stmt = $pdo->prepare('SELECT a.created_at, m.name, s.batch_number, a.adjustment_quantity, a.reason, u.full_name FROM stock_adjustments a JOIN stocks s ON s.id = a.stock_id JOIN medications m ON m.id = s.medication_id JOIN users u ON u.id = a.adjusted_by WHERE a.created_at BETWEEN :start_date AND :end_date ORDER BY a.created_at DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        break;
    default:
        $columns = ['Invoice', 'Customer', 'Cashier', 'Total', 'Payment status', 'Date'];
        $stmt = $pdo->prepare('SELECT s.invoice_number, COALESCE(p.full_name, "Walk-in customer"), COALESCE(u.full_name, "Unknown"), s.total_amount, s.payment_status, s.sale_date FROM sales s LEFT JOIN patients p ON p.id = s.customer_id LEFT JOIN users u ON u.id = s.staff_id WHERE s.sale_date BETWEEN :start_date AND :end_date ORDER BY s.sale_date DESC');
        $stmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        $rows = $stmt->fetchAll(PDO::FETCH_NUM);
        $summaryStmt = $pdo->prepare('SELECT COALESCE(SUM(total_amount), 0), COUNT(*) FROM sales WHERE sale_date BETWEEN :start_date AND :end_date');
        $summaryStmt->execute([':start_date' => $dateStart, ':end_date' => $dateEnd]);
        [$summary['revenue'], $summary['transactions']] = $summaryStmt->fetch(PDO::FETCH_NUM);
}

$format = (string) ($_GET['format'] ?? '');
$title = $reportTypes[$reportType] . ' Report';
if ($format === 'xlsx') {
    exportXlsx($columns, $rows, $title, $dateRange);
}
if ($format === 'docx') {
    exportDocx($columns, $rows, $title, $dateRange);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Operational Reports</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <style>@media print { .no-print { display: none !important; } body { background: white !important; } }</style>
    <link href="app.css" rel="stylesheet">
</head>
<body class="bg-light">
<main class="container py-4">
    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-4 no-print">
        <h1 class="h2 mb-0">Operational Reports</h1>
        <div class="btn-group">
            <a class="btn btn-success" href="?report=<?php echo urlencode($reportType); ?>&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>&amp;format=xlsx">Export Excel</a>
            <a class="btn btn-primary" href="?report=<?php echo urlencode($reportType); ?>&amp;start_date=<?php echo urlencode($startDate); ?>&amp;end_date=<?php echo urlencode($endDate); ?>&amp;format=docx">Export Word</a>
            <button type="button" class="btn btn-outline-dark" onclick="window.print()">Print</button>
            <a href="<?php echo ($_SESSION['role'] === 'admin') ? 'admin_dashboard.php' : 'staff_dashboard.php'; ?>" class="btn btn-dark">Dashboard</a>
        </div>
    </div>
    <section class="card shadow-sm mb-4 no-print">
        <div class="card-body">
            <form method="get" class="row g-3">
                <div class="col-md-4"><label class="form-label" for="report">Report</label><select class="form-select" name="report" id="report"><?php foreach ($reportTypes as $key => $label): ?><option value="<?php echo htmlspecialchars($key, ENT_QUOTES, 'UTF-8'); ?>" <?php echo $reportType === $key ? 'selected' : ''; ?>><?php echo htmlspecialchars($label, ENT_QUOTES, 'UTF-8'); ?></option><?php endforeach; ?></select></div>
                <div class="col-md-3"><label class="form-label" for="start_date">From</label><input class="form-control" type="date" id="start_date" name="start_date" value="<?php echo htmlspecialchars($startDate, ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="col-md-3"><label class="form-label" for="end_date">To</label><input class="form-control" type="date" id="end_date" name="end_date" value="<?php echo htmlspecialchars($endDate, ENT_QUOTES, 'UTF-8'); ?>" required></div>
                <div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100" type="submit">Preview</button></div>
            </form>
        </div>
    </section>
    <div class="d-flex justify-content-between align-items-center mb-3"><div><h2 class="h4 mb-1"><?php echo htmlspecialchars($title, ENT_QUOTES, 'UTF-8'); ?></h2><span class="text-muted"><?php echo htmlspecialchars($dateRange, ENT_QUOTES, 'UTF-8'); ?></span></div></div>
    <?php if ($reportType === 'sales'): ?>
        <div class="row g-3 mb-4"><div class="col-md-6"><div class="card border-success"><div class="card-body"><small class="text-muted">Revenue</small><h3><?php echo formatCurrency((float) $summary['revenue']); ?></h3></div></div></div><div class="col-md-6"><div class="card border-primary"><div class="card-body"><small class="text-muted">Transactions</small><h3><?php echo (int) $summary['transactions']; ?></h3></div></div></div></div>
    <?php endif; ?>
    <section class="card shadow-sm"><div class="table-responsive"><table class="table table-striped table-hover align-middle mb-0">
        <thead class="table-dark"><tr><?php foreach ($columns as $column): ?><th><?php echo htmlspecialchars($column, ENT_QUOTES, 'UTF-8'); ?></th><?php endforeach; ?></tr></thead>
        <tbody>
        <?php if (!$rows): ?><tr><td class="text-center text-muted py-4" colspan="<?php echo count($columns); ?>">No records found for this report.</td></tr><?php endif; ?>
        <?php foreach ($rows as $row): ?><tr><?php foreach ($row as $value): ?><td><?php echo htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8'); ?></td><?php endforeach; ?></tr><?php endforeach; ?>
        </tbody>
    </table></div></section>
</main>
</body>
</html>
