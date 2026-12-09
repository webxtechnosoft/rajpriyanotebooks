<?php
/**
 * Admin Stock Excel Action Handler — Wholesale Bundle & Piece Stock Architecture
 * 
 * Formula: Total Piece Stock = (Bundle Stock × Pieces Per Bundle) + Loose Piece Stock
 * 
 * Handles:
 * 1. Download Stock Excel Template (pre-populated with wholesale columns)
 * 2. Download Current Stock (exports real-time bundles, pieces/bundle, loose, and total pieces)
 * 3. Preview Excel Upload (strict row validation, auto-calculates Total Piece Stock, duplicate checks)
 * 4. Commit Stock Update (transactional commit, updates bundle_stock, loose_stock, stock + audit log)
 * 5. Cancel Preview
 */

require_once __DIR__ . '/../includes/functions.php';
require_admin_login();

require_once __DIR__ . '/includes/excel_parser.php';

$db = getDB();
$action = isset($_REQUEST['action']) ? trim($_REQUEST['action']) : '';

// Variety Alias Lookup Helper
function get_variety_candidates($varietyRaw) {
    $cleanVar = trim($varietyRaw);
    $upperVar = strtoupper($cleanVar);
    
    $varAliases = [
        'SR' => ['SR', 'RULED', 'SINGLE RULED', 'SINGLE LINE'],
        'UR' => ['UR', 'UNRULED', 'PLAIN'],
        'AC' => ['AC', 'ACCOUNTANCY', 'ACC'],
        'COM' => ['COM', 'COMMON', 'COMPOSITION & GRAPH', 'COMPOSITION AND GRAPH'],
        'GRA' => ['GRA', 'GR', 'GRAPH'],
        'OSR' => ['OSR', 'ONE SIDE RULED', 'ONE SIDE'],
        'CM' => ['CM', 'CHE', 'CHEMISTRY', 'CHEM'],
        'DR' => ['DR', 'DOUBLE LINE', 'DOUBLE RULED'],
        'FR' => ['FR', 'FOUR LINE'],
        'FS' => ['FS', 'FIVE SUBJECT'],
        'MP' => ['MP', 'MATHS PLAIN', 'MICRO POINT'],
        'MR' => ['MR', 'MATHS RULED', 'MATHS'],
        'SQ' => ['SQ', 'SQUARE'],
        'STD' => ['STD', 'STANDARD']
    ];
    
    $candidates = [$cleanVar, $upperVar];
    foreach ($varAliases as $canonical => $aliases) {
        if ($upperVar === $canonical || in_array($upperVar, $aliases)) {
            $candidates[] = $canonical;
            foreach ($aliases as $al) {
                $candidates[] = $al;
            }
        }
    }
    return array_values(array_unique(array_filter($candidates)));
}

// Find Matching Variant in DB
function find_matching_variant_record($db, $prodCodeRaw, $varietyRaw) {
    $cleanCode = trim($prodCodeRaw);
    $upperCode = strtoupper($cleanCode);
    $candidates = get_variety_candidates($varietyRaw);
    $candPlaceholders = implode(',', array_fill(0, count($candidates), '?'));

    // 1. Match by product_variants.product_code + Variety
    $stmt1 = $db->prepare("
        SELECT pv.*, p.name as product_name, p.sku as product_sku, p.std_qty as prod_std_qty, p.pages as prod_pages 
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        WHERE (pv.product_code = ? OR UPPER(pv.product_code) = ?) 
          AND (UPPER(pv.variety) IN ($candPlaceholders) OR UPPER(pv.variety_display) IN ($candPlaceholders))
        LIMIT 1
    ");
    $params1 = array_merge([$cleanCode, $upperCode], array_map('strtoupper', $candidates), array_map('strtoupper', $candidates));
    $stmt1->execute($params1);
    $row = $stmt1->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;

    // 2. Match by products.sku (or products.id) + Variety
    $isNum = is_numeric($cleanCode);
    $stmt2 = $db->prepare("
        SELECT pv.*, p.name as product_name, p.sku as product_sku, p.std_qty as prod_std_qty, p.pages as prod_pages 
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        WHERE (p.sku = ? OR UPPER(p.sku) = ? OR p.id = ?) 
          AND (UPPER(pv.variety) IN ($candPlaceholders) OR UPPER(pv.variety_display) IN ($candPlaceholders))
        LIMIT 1
    ");
    $params2 = array_merge([$cleanCode, $upperCode, $isNum ? (int)$cleanCode : 0], array_map('strtoupper', $candidates), array_map('strtoupper', $candidates));
    $stmt2->execute($params2);
    $row = $stmt2->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;

    // 3. Match by product_variants.product_code alone (if code uniquely identifies variant)
    $stmt3 = $db->prepare("
        SELECT pv.*, p.name as product_name, p.sku as product_sku, p.std_qty as prod_std_qty, p.pages as prod_pages 
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        WHERE pv.product_code = ? OR UPPER(pv.product_code) = ?
        LIMIT 1
    ");
    $stmt3->execute([$cleanCode, $upperCode]);
    $row = $stmt3->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $varCandidates = array_map('strtoupper', $candidates);
        if (in_array(strtoupper($row['variety']), $varCandidates) || in_array(strtoupper($row['variety_display']), $varCandidates) || empty($varietyRaw)) {
            return $row;
        }
    }

    return null;
}

// ─────────────────────────────────────────────────────────────────────────────
// 1) DOWNLOAD STOCK EXCEL TEMPLATE
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'template') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="rajpriya_wholesale_stock_template.csv"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    // Write UTF-8 BOM so Excel opens with proper character encoding
    fputs($output, "\xEF\xBB\xBF");

    // Import template columns: Product ID/SKU/Code, Product Name, Page Count, Variety, Stock Quantity (Total Pieces)
    fputcsv($output, [
        'HSN-PRODUCT-CODE',
        'Product Name',
        'Page Count',
        'Variety',
        'Stock Quantity',
        'Stock Unit',
        'Conversion Quantity',
        'Unit Stock',
        'Loose Quantity'
    ]);

    // Fetch existing product variants pre-populated with current stock (expressed as total pieces)
    $stmt = $db->query("
        SELECT pv.product_code, p.name as product_name,
               COALESCE(pv.page_count, p.pages) as page_count,
               pv.variety, pv.bundle_stock, pv.bundle_qty, pv.loose_stock, pv.stock,
               pv.stock_unit, pv.conversion_quantity, pv.unit_stock, pv.loose_quantity
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        ORDER BY p.name ASC, pv.variety ASC
    ");
    $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($variants as $v) {
        fputcsv($output, [
            $v['product_code'],
            $v['product_name'],
            $v['page_count'] !== null ? $v['page_count'] : '',
            $v['variety'],
            $v['stock'],
            $v['stock_unit'],
            $v['conversion_quantity'],
            $v['unit_stock'],
            $v['loose_quantity']
        ]);
    }

    fclose($output);
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 2) DOWNLOAD CURRENT STOCK (EXPORT)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'export') {
    $filename = 'rajpriya_current_wholesale_stock_' . date('Y-m-d_His') . '.csv';

    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');

    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");

    fputcsv($output, [
        'HSN-PRODUCT-CODE',
        'Product Name',
        'Page Count',
        'Variety',
        'Order Unit',
        'Bundle Stock',
        'Pieces Per Bundle',
        'Loose Piece Stock',
        'Total Piece Stock (Auto Calculated)',
        'Stock Unit',
        'Conversion Quantity',
        'Unit Stock',
        'Loose Quantity'
    ]);

    $stmt = $db->query("
        SELECT pv.product_code, p.name as product_name,
               COALESCE(pv.page_count, p.pages) as page_count,
               pv.variety, pv.bundle_stock, pv.bundle_qty, pv.loose_stock, pv.stock,
               pv.stock_unit, pv.conversion_quantity, pv.unit_stock, pv.loose_quantity
        FROM product_variants pv 
        JOIN products p ON pv.product_id = p.id 
        ORDER BY p.name ASC, pv.variety ASC
    ");
    $variants = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($variants as $v) {
        fputcsv($output, [
            $v['product_code'],
            $v['product_name'],
            $v['page_count'] !== null ? $v['page_count'] : '',
            $v['variety'],
            $v['stock_unit'] === 'Bundle' ? 'Bundle + Piece' : $v['stock_unit'],
            $v['bundle_stock'],
            $v['conversion_quantity'],
            $v['loose_quantity'],
            $v['stock'],
            $v['stock_unit'],
            $v['conversion_quantity'],
            $v['unit_stock'],
            $v['loose_quantity']
        ]);
    }

    fclose($output);
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 3) PREVIEW UPLOADED EXCEL / CSV
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'preview') {
    header('Content-Type: application/json');

    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_FILES['stock_excel_file'])) {
        echo json_encode(['success' => false, 'message' => 'No Excel or CSV file was uploaded.']);
        exit();
    }

    $file = $_FILES['stock_excel_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        echo json_encode(['success' => false, 'message' => 'File upload error (Code: ' . $file['error'] . ').']);
        exit();
    }

    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['csv', 'xlsx', 'xls', 'txt'])) {
        echo json_encode(['success' => false, 'message' => 'Invalid file format. Please upload an Excel (.xlsx) or CSV (.csv) file.']);
        exit();
    }

    $rawRows = parse_excel_or_csv_data($file['tmp_name']);
    if (empty($rawRows) || count($rawRows) < 2) {
        echo json_encode(['success' => false, 'message' => 'The uploaded file is empty or does not contain any data rows.']);
        exit();
    }

    $headerRow = array_shift($rawRows);
    
    // Column indexes mapping
    $codeIdx = -1;
    $nameIdx = -1;
    $pageCountIdx = -1;
    $varietyIdx = -1;
    $bundleStockIdx = -1;
    $ppbIdx = -1;
    $looseStockIdx = -1;
    $legacyStockIdx = -1;
    $stockUnitIdx = -1;
    $unitStockIdx = -1;
    $conversionQtyIdx = -1;
    $looseQuantityIdx = -1;

    foreach ($headerRow as $idx => $h) {
        $cleanH = strtolower(trim(preg_replace('/[^a-zA-Z0-9]+/', '', $h)));
        if (in_array($cleanH, ['hsnproductcode', 'productcode', 'code', 'sku', 'productsku', 'itemcode', 'productid', 'id'])) {
            $codeIdx = $idx;
        } elseif (in_array($cleanH, ['productname', 'product', 'name', 'itemname', 'notebook'])) {
            $nameIdx = $idx;
        } elseif (in_array($cleanH, ['pagecount', 'pages', 'page', 'pagenos', 'pageno'])) {
            $pageCountIdx = $idx;
        } elseif (in_array($cleanH, ['variety', 'variant', 'ruling', 'rulingtype'])) {
            $varietyIdx = $idx;
        } elseif (in_array($cleanH, ['bundlestock', 'bundles', 'bundleqty', 'bundlequantity', 'bundlesstock'])) {
            $bundleStockIdx = $idx;
        } elseif (in_array($cleanH, ['piecesperbundle', 'piecesbundle', 'ppb', 'packsize', 'pcsperbundle', 'bundlepack'])) {
            $ppbIdx = $idx;
        } elseif (in_array($cleanH, ['loosepiecestock', 'loosepieces', 'loosestock', 'singlepieces', 'loosepiece', 'loose'])) {
            $looseStockIdx = $idx;
        } elseif (in_array($cleanH, ['stock', 'currentstock', 'totalpieces', 'totalpiecestock', 'totalpiecestockautocalculated', 'stockquantity', 'quantity', 'qty', 'totalstock', 'availableqty'])) {
            $legacyStockIdx = $idx;
        } elseif (in_array($cleanH, ['stockunit', 'unit'])) {
            $stockUnitIdx = $idx;
        } elseif (in_array($cleanH, ['unitstock', 'unitquantity', 'stockinunit'])) {
            $unitStockIdx = $idx;
        } elseif (in_array($cleanH, ['conversionquantity', 'conversionqty', 'unitconversionquantity'])) {
            $conversionQtyIdx = $idx;
        } elseif (in_array($cleanH, ['loosequantity', 'looseqty'])) {
            $looseQuantityIdx = $idx;
        }
    }

    // Required columns validation
    $missingCols = [];
    if ($codeIdx === -1) $missingCols[] = 'HSN-PRODUCT-CODE';
    if ($varietyIdx === -1) $missingCols[] = 'Variety';
    // Must have either Bundle Stock OR regular Stock
    if ($bundleStockIdx === -1 && $unitStockIdx === -1 && $legacyStockIdx === -1) {
        $missingCols[] = 'Bundle Stock (or Stock/Stock Quantity)';
    }

    if (!empty($missingCols)) {
        echo json_encode([
            'success' => false,
            'message' => 'Required column(s) missing in Excel header: ' . implode(', ', $missingCols) . '. Header must have "HSN-PRODUCT-CODE", "Variety", and "Bundle Stock".'
        ]);
        exit();
    }

    // Validation Loop
    $errors = [];
    $seenEntries = []; // Duplicate detection
    $validatedRows = [];
    $reportRows = [];

    foreach ($rawRows as $rowIdx => $rowValues) {
        $rowNum = $rowIdx + 2; // 1-based, accounting for header

        // Skip completely empty rows
        $nonEmpty = array_filter($rowValues, fn($v) => trim((string)$v) !== '');
        if (empty($nonEmpty)) {
            continue;
        }

        $prodCode = isset($rowValues[$codeIdx]) ? trim((string)$rowValues[$codeIdx]) : '';
        $prodName = ($nameIdx !== -1 && isset($rowValues[$nameIdx])) ? trim((string)$rowValues[$nameIdx]) : '';
        $pageCountRaw = ($pageCountIdx !== -1 && isset($rowValues[$pageCountIdx])) ? trim((string)$rowValues[$pageCountIdx]) : '';
        $variety = isset($rowValues[$varietyIdx]) ? trim((string)$rowValues[$varietyIdx]) : '';
        
        $bundleStockRaw = ($bundleStockIdx !== -1 && isset($rowValues[$bundleStockIdx])) ? trim((string)$rowValues[$bundleStockIdx]) : '';
        $ppbRaw = ($ppbIdx !== -1 && isset($rowValues[$ppbIdx])) ? trim((string)$rowValues[$ppbIdx]) : '';
        $looseStockRaw = ($looseStockIdx !== -1 && isset($rowValues[$looseStockIdx])) ? trim((string)$rowValues[$looseStockIdx]) : '';
        $legacyStockRaw = ($legacyStockIdx !== -1 && isset($rowValues[$legacyStockIdx])) ? trim((string)$rowValues[$legacyStockIdx]) : '';
        $stockUnitRaw = ($stockUnitIdx !== -1 && isset($rowValues[$stockUnitIdx])) ? trim((string)$rowValues[$stockUnitIdx]) : '';
        $unitStockRaw = ($unitStockIdx !== -1 && isset($rowValues[$unitStockIdx])) ? trim((string)$rowValues[$unitStockIdx]) : '';
        $conversionQtyRaw = ($conversionQtyIdx !== -1 && isset($rowValues[$conversionQtyIdx])) ? trim((string)$rowValues[$conversionQtyIdx]) : '';
        $looseQuantityRaw = ($looseQuantityIdx !== -1 && isset($rowValues[$looseQuantityIdx])) ? trim((string)$rowValues[$looseQuantityIdx]) : '';

        $reportBase = [
            'row' => $rowNum,
            'code' => $prodCode,
            'name' => $prodName,
            'page_count' => $pageCountRaw,
            'variety' => $variety,
            'stock' => ''
        ];

        // 1. Basic empty checks
        if ($prodCode === '') {
            $msg = "Row $rowNum: HSN-PRODUCT-CODE is empty.";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'HSN-PRODUCT-CODE is empty.']);
            continue;
        }
        if ($variety === '') {
            $msg = "Row $rowNum: Variety is empty for HSN-PRODUCT-CODE \"$prodCode\".";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Variety is empty.']);
            continue;
        }

        // Page count validation
        if ($pageCountRaw !== '') {
            if (!is_numeric($pageCountRaw) || floor((float)$pageCountRaw) != (float)$pageCountRaw || (int)$pageCountRaw <= 0) {
                $msg = "Row $rowNum: Page Count must be a valid positive whole number (received \"$pageCountRaw\").";
                $errors[] = $msg;
                $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Page Count.']);
                continue;
            }
        }

        // 2. Duplicate row detection in Excel
        $entryKey = strtoupper($prodCode) . '|||' . strtoupper($variety);
        if (isset($seenEntries[$entryKey])) {
            $prevRowNum = $seenEntries[$entryKey];
            $msg = "Row $rowNum: Duplicate stock entry found for HSN-PRODUCT-CODE \"$prodCode\" + Variety \"$variety\" (previously defined in Row $prevRowNum).";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Duplicate', 'message' => "Duplicate of row $prevRowNum."]);
            continue;
        }
        $seenEntries[$entryKey] = $rowNum;

        // 3. Verify Product Code exists in Database
        $stmtCheckCode = $db->prepare("
            SELECT p.id, p.name 
            FROM products p 
            LEFT JOIN product_variants pv ON pv.product_id = p.id 
            WHERE pv.product_code = ? OR UPPER(pv.product_code) = ? 
               OR p.sku = ? OR UPPER(p.sku) = ? 
               OR p.id = ? 
            LIMIT 1
        ");
        $stmtCheckCode->execute([
            $prodCode, strtoupper($prodCode),
            $prodCode, strtoupper($prodCode),
            is_numeric($prodCode) ? (int)$prodCode : 0
        ]);
        $prodCheck = $stmtCheckCode->fetch(PDO::FETCH_ASSOC);

        if (!$prodCheck) {
            $msg = "Row $rowNum: HSN-PRODUCT-CODE \"$prodCode\" does not exist.";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Unmatched Product', 'message' => 'HSN-PRODUCT-CODE not found.']);
            continue;
        }

        // 4. Verify Variety exists for this Product
        $matchedVariant = find_matching_variant_record($db, $prodCode, $variety);
        if (!$matchedVariant) {
            $prodDisplayName = !empty($prodCheck['name']) ? $prodCheck['name'] : $prodCode;
            $msg = "Row $rowNum: Variety \"$variety\" does not exist for Product \"$prodDisplayName\" (Code: $prodCode).";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Unmatched Variety', 'message' => 'Variety not found for product.']);
            continue;
        }

        // Page count mismatch check
        $matchedPageCount = (int)($matchedVariant['page_count'] ?: ($matchedVariant['prod_pages'] ?? 0));
        if ($pageCountRaw !== '' && $matchedPageCount > 0 && (int)$pageCountRaw !== $matchedPageCount) {
            $msg = "Row $rowNum: Page Count \"$pageCountRaw\" does not match the page count ($matchedPageCount) of the matched product/variety.";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Mismatch', 'message' => "Page count mismatch (expected $matchedPageCount)."]);
            continue;
        }

        try {
            $stockUnit = $stockUnitRaw !== ''
                ? normalize_stock_unit($stockUnitRaw)
                : normalize_stock_unit($matchedVariant['stock_unit'] ?? 'Bundle');
        } catch (InvalidArgumentException $e) {
            $msg = "Row $rowNum: Stock Unit must be Nos, Bundle, Packs, Kgs, or Reams.";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Stock Unit.']);
            continue;
        }
        $defaultConversion = (float)($matchedVariant['conversion_quantity'] ?? $matchedVariant['bundle_qty'] ?? $matchedVariant['prod_std_qty'] ?? 10);
        $conversionQuantity = $conversionQtyRaw !== '' ? $conversionQtyRaw : ($ppbRaw !== '' ? $ppbRaw : $defaultConversion);
        if (!is_numeric($conversionQuantity) || (float)$conversionQuantity <= 0
            || ($stockUnit !== 'Kgs' && floor((float)$conversionQuantity) !== (float)$conversionQuantity)) {
            $msg = "Row $rowNum: Conversion Quantity must be positive and whole-numbered except for Kgs.";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Conversion Quantity.']);
            continue;
        }
        $conversionQuantity = round((float)$conversionQuantity, 3);

        $unitStockRaw = $unitStockRaw !== '' ? $unitStockRaw : $bundleStockRaw;
        $looseQuantityRaw = $looseQuantityRaw !== '' ? $looseQuantityRaw : $looseStockRaw;
        $unitStock = null;
        $looseQuantity = null;
        if ($unitStockRaw !== '') {
            if (!is_numeric($unitStockRaw) || (float)$unitStockRaw < 0
                || ($stockUnit !== 'Kgs' && floor((float)$unitStockRaw) !== (float)$unitStockRaw)) {
                $msg = "Row $rowNum: Unit Stock must be non-negative and whole-numbered except for Kgs.";
                $errors[] = $msg;
                $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Unit Stock.']);
                continue;
            }
            $unitStock = round((float)$unitStockRaw, 3);
        }
        if ($looseQuantityRaw !== '') {
            if (!is_numeric($looseQuantityRaw) || (float)$looseQuantityRaw < 0 || floor((float)$looseQuantityRaw) !== (float)$looseQuantityRaw) {
                $msg = "Row $rowNum: Loose Quantity must be a non-negative whole number.";
                $errors[] = $msg;
                $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Loose Quantity.']);
                continue;
            }
            $looseQuantity = (float)$looseQuantityRaw;
        }

        if ($unitStock === null && $legacyStockRaw !== '') {
            if (!is_numeric($legacyStockRaw) || (float)$legacyStockRaw < 0) {
                $msg = "Row $rowNum: Stock must be a valid non-negative number.";
                $errors[] = $msg;
                $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Invalid Stock Quantity.']);
                continue;
            }
            $totalInput = (float)$legacyStockRaw;
            if ($stockUnit === 'Nos') {
                $unitStock = $totalInput;
            } elseif ($stockUnit === 'Kgs') {
                $unitStock = $totalInput / $conversionQuantity;
            } else {
                $unitStock = floor($totalInput / $conversionQuantity);
                $looseQuantity = $totalInput - ($unitStock * $conversionQuantity);
            }
        }
        if ($unitStock === null) {
            $msg = "Row $rowNum: Stock or Bundle Stock is missing for HSN-PRODUCT-CODE \"$prodCode\" ($variety).";
            $errors[] = $msg;
            $reportRows[] = array_merge($reportBase, ['status' => 'Invalid', 'message' => 'Stock quantity missing.']);
            continue;
        }

        $looseQuantity = $looseQuantity
            ?? (in_array($stockUnit, ['Nos', 'Kgs'], true)
                ? (float)($matchedVariant['loose_quantity'] ?? $matchedVariant['loose_stock'] ?? 0)
                : 0);
        $newTotalPieces = calculate_stock_unit_total($stockUnit, $conversionQuantity, $unitStock, $looseQuantity);
        $newBundleStock = $stockUnit === 'Bundle' ? (int)floor($unitStock) : 0;
        $newLooseStock = in_array($stockUnit, ['Bundle', 'Packs', 'Reams'], true) ? (int)floor($looseQuantity) : 0;
        $oldTotalPieces = (float)$matchedVariant['stock'];

        $validatedRows[] = [
            'row_num' => $rowNum,
            'variant_id' => (int)$matchedVariant['id'],
            'product_id' => (int)$matchedVariant['product_id'],
            'product_code' => $matchedVariant['product_code'],
            'product_name' => $matchedVariant['product_name'],
            'page_count' => $matchedPageCount,
            'variety' => $matchedVariant['variety'],
            'variety_display' => $matchedVariant['variety_display'] ?: $matchedVariant['variety'],
            'stock_unit' => $stockUnit,
            'conversion_quantity' => $conversionQuantity,
            'old_unit_stock' => (float)($matchedVariant['unit_stock'] ?? $matchedVariant['bundle_stock'] ?? 0),
            'new_unit_stock' => $unitStock,
            'old_loose_quantity' => (float)($matchedVariant['loose_quantity'] ?? $matchedVariant['loose_stock'] ?? 0),
            'new_loose_quantity' => $looseQuantity,
            'old_bundle_stock' => (int)$matchedVariant['bundle_stock'],
            'new_bundle_stock' => $newBundleStock,
            'pieces_per_bundle' => $conversionQuantity,
            'old_loose_stock' => (int)$matchedVariant['loose_stock'],
            'new_loose_stock' => $newLooseStock,
            'old_total_pieces' => $oldTotalPieces,
            'new_total_pieces' => $newTotalPieces,
            'change_pieces' => $newTotalPieces - $oldTotalPieces
        ];

        $reportRows[] = array_merge($reportBase, [
            'status' => 'Ready (Validated)',
            'message' => "Total {$stockUnit} stock → $newTotalPieces, change: " . ($newTotalPieces - $oldTotalPieces),
            'stock' => $newTotalPieces
        ]);
    }

    // Store full report in session
    $_SESSION['pending_stock_report'] = [
        'timestamp' => time(),
        'rows' => $reportRows
    ];

    // If ANY row failed validation: DO NOT UPDATE, return all errors
    if (!empty($errors)) {
        echo json_encode([
            'success' => false,
            'message' => 'Excel validation failed with ' . count($errors) . ' error(s). Please review and correct your Excel file.',
            'errors' => $errors,
            'report' => $reportRows
        ]);
        exit();
    }

    if (empty($validatedRows)) {
        echo json_encode([
            'success' => false,
            'message' => 'No valid stock rows were found in the uploaded file.',
            'errors' => $errors,
            'report' => $reportRows
        ]);
        exit();
    }

    // Save validated rows in session for commit step
    $_SESSION['pending_stock_update'] = [
        'timestamp' => time(),
        'items' => $validatedRows
    ];

    echo json_encode([
        'success' => true,
        'count' => count($validatedRows),
        'preview' => $validatedRows,
        'report' => $reportRows,
        'message' => count($validatedRows) . ' products/varieties validated and ready to update.'
    ]);
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 4) COMMIT STOCK UPDATE (CONFIRMED BY ADMIN)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'commit') {
    header('Content-Type: application/json');

    $items = [];
    if (!empty($_POST['items'])) {
        $decoded = is_array($_POST['items']) ? $_POST['items'] : json_decode($_POST['items'], true);
        if (is_array($decoded)) {
            $items = $decoded;
        }
    }
    if (empty($items) && !empty($_SESSION['pending_stock_update']['items'])) {
        $items = $_SESSION['pending_stock_update']['items'];
    }

    if (empty($items)) {
        echo json_encode([
            'success' => false,
            'message' => 'No validated stock update found in session or request. Please upload your Excel file again.'
        ]);
        exit();
    }

    $admin = get_current_admin();
    $adminUser = !empty($admin['username']) ? $admin['username'] : 'admin';

    $db->beginTransaction();
    try {
        $stmtUpVariant = $db->prepare("
            UPDATE product_variants 
            SET stock_unit = ?, conversion_quantity = ?, unit_stock = ?, loose_quantity = ?,
                bundle_qty = ?, bundle_stock = ?, loose_stock = ?, stock = ?, updated_at = NOW()
            WHERE id = ?
        ");
        $stmtLog = $db->prepare("
            INSERT INTO stock_history (product_id, previous_stock, new_stock, change_amount, reason, admin_username) 
            VALUES (?, ?, ?, ?, ?, ?)
        ");
        $affectedProductIds = [];

        foreach ($items as $item) {
            $variantId = (int)$item['variant_id'];
            $productId = (int)$item['product_id'];
            $stockUnit = normalize_stock_unit($item['stock_unit'] ?? 'Bundle');
            $conversionQuantity = max(0.001, (float)$item['conversion_quantity']);
            $unitStock = max(0, (float)$item['new_unit_stock']);
            $looseQuantity = max(0, (float)$item['new_loose_quantity']);
            if ($stockUnit === 'Nos' || $stockUnit === 'Kgs') {
                $looseQuantity = 0;
            }
            $newTotal = calculate_stock_unit_total($stockUnit, $conversionQuantity, $unitStock, $looseQuantity);
            $newB = $stockUnit === 'Bundle' ? (int)floor($unitStock) : 0;
            $newPPB = max(1, (int)round($conversionQuantity));
            $newL = in_array($stockUnit, ['Bundle', 'Packs', 'Reams'], true) ? (int)floor($looseQuantity) : 0;
            $oldTotal = (float)$item['old_total_pieces'];
            $change = $newTotal - $oldTotal;

            // 1. Update the selected unit and its stock fields.
            $stmtUpVariant->execute([
                $stockUnit,
                $conversionQuantity,
                $unitStock,
                $looseQuantity,
                $newPPB,
                $newB,
                $newL,
                $newTotal,
                $variantId
            ]);

            // 2. Record in stock_history audit table
            $logReason = "Excel Stock Update: " . $item['product_code'] . " [" . $item['variety'] . "] ({$stockUnit}: " . $item['old_unit_stock'] . "→" . $unitStock . ", Total: " . $oldTotal . "→" . $newTotal . ")";
            $stmtLog->execute([
                $productId,
                $oldTotal,
                $newTotal,
                $change,
                $logReason,
                $adminUser
            ]);

            $affectedProductIds[$productId] = true;
        }

        // 3. Sync parent products bundle_stock and stock
        $stmtSyncProd = $db->prepare("
            UPDATE products 
            SET bundle_stock = (SELECT COALESCE(SUM(bundle_stock), 0) FROM product_variants WHERE product_id = ?),
                stock = (SELECT COALESCE(SUM(stock), 0) FROM product_variants WHERE product_id = ?) 
            WHERE id = ?
        ");
        foreach (array_keys($affectedProductIds) as $pid) {
            $stmtSyncProd->execute([$pid, $pid, $pid]);
        }

        $db->commit();
        unset($_SESSION['pending_stock_update']);

        unset($_SESSION['pending_stock_report']);
        set_flash('success', "Successfully updated wholesale stock for " . count($items) . " products/varieties via Excel!");

        echo json_encode([
            'success' => true,
            'count' => count($items),
            'message' => 'Wholesale stock updated successfully for ' . count($items) . ' products/varieties.'
        ]);
        exit();
    } catch (Exception $e) {
        $db->rollBack();
        echo json_encode([
            'success' => false,
            'message' => 'Database error during stock update: ' . $e->getMessage()
        ]);
        exit();
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// 5) CANCEL PREVIEW
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'cancel') {
    header('Content-Type: application/json');
    unset($_SESSION['pending_stock_update']);
    unset($_SESSION['pending_stock_report']);
    echo json_encode(['success' => true, 'message' => 'Stock update preview cancelled.']);
    exit();
}

// ─────────────────────────────────────────────────────────────────────────────
// 6) DOWNLOAD IMPORT REPORT (ERROR/SUCCESS SUMMARY)
// ─────────────────────────────────────────────────────────────────────────────
if ($action === 'report') {
    $rows = [];
    if (!empty($_SESSION['pending_stock_report']['rows'])) {
        $rows = $_SESSION['pending_stock_report']['rows'];
    }
    $filename = 'rajpriya_stock_import_report_' . date('Y-m-d_His') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    $output = fopen('php://output', 'w');
    fputs($output, "\xEF\xBB\xBF");
    fputcsv($output, ['Row #', 'HSN-PRODUCT-CODE', 'Product Name', 'Page Count', 'Variety', 'Stock Quantity', 'Status', 'Details']);
    foreach ($rows as $r) {
        fputcsv($output, [
            isset($r['row']) ? $r['row'] : '',
            isset($r['code']) ? $r['code'] : '',
            isset($r['name']) ? $r['name'] : '',
            isset($r['page_count']) ? $r['page_count'] : '',
            isset($r['variety']) ? $r['variety'] : '',
            isset($r['stock']) ? $r['stock'] : '',
            isset($r['status']) ? $r['status'] : '',
            isset($r['message']) ? $r['message'] : ''
        ]);
    }
    fclose($output);
    exit();
}

// Fallback
header('Location: stock.php');
exit();
