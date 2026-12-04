<?php
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/TallyXml.php';

// Ensure admin is logged in
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
if (empty($_SESSION['admin_id'])) {
    header("Location: login.php");
    exit();
}

$db = getDB();

$order_id = isset($_GET['order_id']) ? (int)$_GET['order_id'] : 0;
$export_all = isset($_GET['export_all']) ? (int)$_GET['export_all'] : 0;
$status_filter = isset($_GET['status']) ? sanitize($_GET['status']) : '';
$search = isset($_GET['search']) ? sanitize($_GET['search']) : '';
$date_from = isset($_GET['date_from']) ? sanitize($_GET['date_from']) : '';
$date_to = isset($_GET['date_to']) ? sanitize($_GET['date_to']) : '';
$tally_export = isset($_GET['format']) && $_GET['format'] === 'tally';

$sql = "SELECT o.*, u.id as registered_user_id 
        FROM orders o 
        LEFT JOIN users u ON o.user_id = u.id 
        WHERE 1=1";
$params = [];

if ($order_id > 0) {
    $sql .= " AND o.id = ?";
    $params[] = $order_id;
} elseif (!$export_all) {
    if ($status_filter) {
        $sql .= " AND o.order_status = ?";
        $params[] = $status_filter;
    }
    if ($search) {
        $sql .= " AND (o.order_number LIKE ? OR o.customer_name LIKE ? OR o.customer_email LIKE ? OR o.customer_phone LIKE ?)";
        $term = "%$search%";
        $params[] = $term; $params[] = $term; $params[] = $term; $params[] = $term;
    }
    if ($date_from) {
        $sql .= " AND DATE(o.created_at) >= ?";
        $params[] = $date_from;
    }
    if ($date_to) {
        $sql .= " AND DATE(o.created_at) <= ?";
        $params[] = $date_to;
    }
}

if ($tally_export) {
    $sql .= " AND o.order_status <> ?";
    $params[] = 'Cancelled';
}

$sql .= " ORDER BY o.id DESC";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (empty($orders)) {
    if ($tally_export) {
        TallyXml::fail('no non-cancelled orders were found for the selected voucher export criteria.');
    }
    set_flash('error', 'No orders found for the selected XML export criteria.');
    header("Location: orders.php");
    exit();
}

if ($tally_export) {
    list($dom, $requestData) = TallyXml::createImport('Vouchers');
    $companyGstin = preg_replace('/\s+/', '', get_company_gstin());
    $companyStateCode = preg_match('/^\d{2}/', $companyGstin, $stateMatch) ? $stateMatch[0] : '';
    if ($companyStateCode === '') {
        TallyXml::fail('the company GSTIN is missing a valid state code, so invoice tax type cannot be determined.');
    }

    $itemsStatement = $db->prepare("
        SELECT oi.*,
               p.name AS current_product_name,
               p.sku AS current_product_sku,
               p.pages AS current_product_pages,
               pv.page_count AS current_variant_pages,
               pv.variety AS current_variety_code,
               pv.variety_display AS current_variety_display
        FROM order_items oi
        LEFT JOIN products p ON oi.product_id = p.id
        LEFT JOIN product_variants pv
            ON pv.id = oi.variant_id
            OR (oi.variant_id IS NULL AND pv.product_id = oi.product_id AND pv.product_code = oi.product_code)
        WHERE oi.order_id = ?
        ORDER BY oi.id ASC
    ");

    foreach ($orders as $order) {
        $customerName = trim((string)$order['customer_name']);
        $orderNumber = trim((string)$order['order_number']);
        $stateName = trim((string)($order['state'] ?? ''));
        if ($customerName === '' || $orderNumber === '' || $stateName === '') {
            TallyXml::fail('order ' . ($orderNumber !== '' ? $orderNumber : (string)$order['id']) . ' is missing its invoice number, party name, or state.');
        }

        $createdAt = strtotime((string)$order['created_at']);
        if ($createdAt === false) {
            TallyXml::fail('order ' . $orderNumber . ' has an invalid invoice date.');
        }

        $itemsStatement->execute([(int)$order['id']]);
        $items = $itemsStatement->fetchAll(PDO::FETCH_ASSOC);
        if (empty($items)) {
            TallyXml::fail('order ' . $orderNumber . ' has no stock items and cannot be exported as a sales voucher.');
        }

        $gstSummary = get_order_gst_summary($order, $items);
        $calculatedItems = $gstSummary['items'] ?? [];
        if (count($calculatedItems) !== count($items)) {
            TallyXml::fail('GST totals could not be calculated for every item in order ' . $orderNumber . '.');
        }

        $customerGstin = preg_replace('/\s+/', '', (string)($order['gst_number'] ?? ''));
        if ($customerGstin !== '' && !preg_match('/^\d{2}[A-Z0-9]{13}$/i', $customerGstin)) {
            TallyXml::fail('order ' . $orderNumber . ' has an invalid customer GSTIN.');
        }
        $customerStateCode = preg_match('/^(\d{2})[A-Z0-9]{13}$/i', $customerGstin, $stateMatch)
            ? $stateMatch[1]
            : '';
        if ($customerStateCode !== '') {
            $isInterstate = $customerStateCode !== $companyStateCode;
        } elseif ($companyStateCode === '33') {
            $normalizedState = strtoupper(preg_replace('/\s+/', ' ', $stateName));
            $isInterstate = !in_array($normalizedState, ['TAMIL NADU', 'TAMILNADU'], true);
        } else {
            TallyXml::fail('order ' . $orderNumber . ' needs a valid customer GSTIN to determine whether CGST/SGST or IGST applies.');
        }

        $message = TallyXml::appendMessage($dom, $requestData);
        $voucher = TallyXml::append($dom, $message, 'VOUCHER');
        $voucher->setAttribute('VCHTYPE', 'Sales');
        $voucher->setAttribute('ACTION', 'Create');
        $voucher->setAttribute('OBJVIEW', 'Invoice Voucher View');
        TallyXml::append($dom, $voucher, 'DATE', date('Ymd', $createdAt));
        TallyXml::append($dom, $voucher, 'VOUCHERTYPENAME', 'Sales');
        TallyXml::append($dom, $voucher, 'VOUCHERNUMBER', $orderNumber);
        TallyXml::append($dom, $voucher, 'PERSISTEDVIEW', 'Invoice Voucher View');
        TallyXml::append($dom, $voucher, 'VCHENTRYMODE', 'Item Invoice');
        TallyXml::append($dom, $voucher, 'ISINVOICE', 'Yes');
        TallyXml::append($dom, $voucher, 'PARTYLEDGERNAME', $customerName);
        TallyXml::append($dom, $voucher, 'PARTYNAME', $customerName);
        TallyXml::append($dom, $voucher, 'BASICBUYERNAME', $customerName);
        TallyXml::append($dom, $voucher, 'STATENAME', $stateName);
        TallyXml::append($dom, $voucher, 'PLACEOFSUPPLY', $stateName);
        TallyXml::append($dom, $voucher, 'COUNTRYOFRESIDENCE', 'India');
        TallyXml::append($dom, $voucher, 'GSTREGISTRATIONTYPE', $customerGstin !== '' ? 'Regular' : 'Unregistered');
        if ($customerGstin !== '') {
            TallyXml::append($dom, $voucher, 'PARTYGSTIN', $customerGstin);
        }
        $address = format_display_address($order, false);
        if ($address !== '') {
            $addressList = TallyXml::append($dom, $voucher, 'ADDRESS.LIST');
            TallyXml::append($dom, $addressList, 'ADDRESS', $address);
        }

        $partyEntry = TallyXml::append($dom, $voucher, 'ALLLEDGERENTRIES.LIST');
        TallyXml::append($dom, $partyEntry, 'LEDGERNAME', $customerName);
        TallyXml::append($dom, $partyEntry, 'ISDEEMEDPOSITIVE', 'Yes');
        TallyXml::append($dom, $partyEntry, 'ISPARTYLEDGER', 'Yes');
        TallyXml::append($dom, $partyEntry, 'AMOUNT', '-' . TallyXml::amount($gstSummary['grand_total']));
        $billAllocation = TallyXml::append($dom, $partyEntry, 'BILLALLOCATIONS.LIST');
        TallyXml::append($dom, $billAllocation, 'NAME', $orderNumber);
        TallyXml::append($dom, $billAllocation, 'BILLTYPE', 'New Ref');
        TallyXml::append($dom, $billAllocation, 'AMOUNT', '-' . TallyXml::amount($gstSummary['grand_total']));

        $inventoryTotal = 0.0;
        foreach ($items as $index => $item) {
            $calculatedItem = $calculatedItems[$index];
            $salesLedger = TallyXml::salesLedgerName($calculatedItem['gst_rate'] ?? 0);
            if ($salesLedger === '') {
                TallyXml::fail('order ' . $orderNumber . ' uses an unsupported GST rate; expected 0%, 5%, 12%, 18%, or 28%.');
            }

            $productName = trim((string)($item['current_product_name'] ?? ''));
            if ($productName === '') {
                TallyXml::fail('a product in order ' . $orderNumber . ' no longer has a matching product master.');
            }
            $pages = $item['current_variant_pages'] ?: ($item['current_product_pages'] ?: $item['page_count']);
            $varietyInfo = parse_variety_info($item['ruling_type'] ?? '', $pages);
            $hasCurrentVariant = !empty($item['current_variety_code']) || !empty($item['current_variety_display']);
            if (!$hasCurrentVariant && !empty($item['product_code']) && $item['product_code'] !== $item['current_product_sku']) {
                TallyXml::fail('a product variant in order ' . $orderNumber . ' no longer has a matching stock-item master.');
            }
            $varietyDisplay = $hasCurrentVariant
                ? trim((string)($item['current_variety_display'] ?: $varietyInfo['variety']))
                : '';
            $varietyCode = $hasCurrentVariant ? strtoupper(trim((string)($item['current_variety_code'] ?? ''))) : '';
            if ($hasCurrentVariant && $varietyCode === '' && function_exists('get_variant_code_for_variety')) {
                $varietyCode = get_variant_code_for_variety($varietyDisplay);
            }
            $stockItemName = TallyXml::stockItemName($productName, $pages, $varietyDisplay, $varietyCode);

            $quantity = max(0, (int)($item['total_pieces'] ?? 0));
            if ($quantity === 0) {
                $orderedQuantity = max(0, (int)($item['quantity'] ?? 0));
                $isBundle = stripos((string)($item['order_type'] ?? ''), 'Bundle') !== false
                    || stripos((string)($item['ruling_type'] ?? ''), 'Bundle') !== false;
                $piecesPerBundle = max(0, (int)($item['pieces_per_bundle'] ?? 0));
                if ($isBundle && $piecesPerBundle === 0) {
                    TallyXml::fail('bundle quantity is unavailable for an item in order ' . $orderNumber . '.');
                }
                $quantity = $isBundle ? $orderedQuantity * $piecesPerBundle : $orderedQuantity;
            }
            if ($quantity <= 0) {
                TallyXml::fail('an item in order ' . $orderNumber . ' has no valid quantity.');
            }

            $taxableAmount = (float)($calculatedItem['taxable_amount'] ?? 0);
            $inventoryTotal += $taxableAmount;
            $inventoryEntry = TallyXml::append($dom, $voucher, 'ALLINVENTORYENTRIES.LIST');
            TallyXml::append($dom, $inventoryEntry, 'STOCKITEMNAME', $stockItemName);
            TallyXml::append($dom, $inventoryEntry, 'ISDEEMEDPOSITIVE', 'No');
            TallyXml::append($dom, $inventoryEntry, 'ACTUALQTY', $quantity . ' NOS');
            TallyXml::append($dom, $inventoryEntry, 'BILLEDQTY', $quantity . ' NOS');
            TallyXml::append($dom, $inventoryEntry, 'RATE', number_format($taxableAmount / $quantity, 6, '.', '') . '/NOS');
            TallyXml::append($dom, $inventoryEntry, 'AMOUNT', TallyXml::amount($taxableAmount));
            $accountingAllocation = TallyXml::append($dom, $inventoryEntry, 'ACCOUNTINGALLOCATIONS.LIST');
            TallyXml::append($dom, $accountingAllocation, 'LEDGERNAME', $salesLedger);
            TallyXml::append($dom, $accountingAllocation, 'ISDEEMEDPOSITIVE', 'No');
            TallyXml::append($dom, $accountingAllocation, 'AMOUNT', TallyXml::amount($taxableAmount));
        }

        $rates = $gstSummary['rates_breakdown'] ?? [];
        $cgst = 0.0;
        $sgst = 0.0;
        $igst = 0.0;
        foreach ($rates as $rateDetails) {
            $cgst += (float)($rateDetails['cgst_amount'] ?? 0);
            $sgst += (float)($rateDetails['sgst_amount'] ?? 0);
            $igst += (float)($rateDetails['gst_amount'] ?? 0);
        }

        if ($isInterstate && $igst > 0) {
            $taxEntry = TallyXml::append($dom, $voucher, 'ALLLEDGERENTRIES.LIST');
            TallyXml::append($dom, $taxEntry, 'LEDGERNAME', 'IGST');
            TallyXml::append($dom, $taxEntry, 'ISDEEMEDPOSITIVE', 'No');
            TallyXml::append($dom, $taxEntry, 'AMOUNT', TallyXml::amount($igst));
        } elseif (!$isInterstate) {
            if ($cgst > 0) {
                $taxEntry = TallyXml::append($dom, $voucher, 'ALLLEDGERENTRIES.LIST');
                TallyXml::append($dom, $taxEntry, 'LEDGERNAME', 'CGST');
                TallyXml::append($dom, $taxEntry, 'ISDEEMEDPOSITIVE', 'No');
                TallyXml::append($dom, $taxEntry, 'AMOUNT', TallyXml::amount($cgst));
            }
            if ($sgst > 0) {
                $taxEntry = TallyXml::append($dom, $voucher, 'ALLLEDGERENTRIES.LIST');
                TallyXml::append($dom, $taxEntry, 'LEDGERNAME', 'SGST');
                TallyXml::append($dom, $taxEntry, 'ISDEEMEDPOSITIVE', 'No');
                TallyXml::append($dom, $taxEntry, 'AMOUNT', TallyXml::amount($sgst));
            }
        }

        $deliveryFee = max(0, (float)($order['delivery_fee'] ?? 0));
        $voucherTotal = round($inventoryTotal + ($isInterstate ? $igst : ($cgst + $sgst)) + $deliveryFee, 2);
        if (abs($voucherTotal - (float)$gstSummary['grand_total']) > 0.01) {
            TallyXml::fail('voucher entries do not reconcile with the calculated total for order ' . $orderNumber . '.');
        }
        if ($deliveryFee > 0) {
            $deliveryEntry = TallyXml::append($dom, $voucher, 'ALLLEDGERENTRIES.LIST');
            TallyXml::append($dom, $deliveryEntry, 'LEDGERNAME', TallyXml::salesLedgerName(0));
            TallyXml::append($dom, $deliveryEntry, 'ISDEEMEDPOSITIVE', 'No');
            TallyXml::append($dom, $deliveryEntry, 'AMOUNT', TallyXml::amount($deliveryFee));
        }
    }

    if ($order_id > 0 && isset($orders[0])) {
        $filename = 'order_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $orders[0]['order_number']) . '_tally_voucher.xml';
    } elseif ($export_all) {
        $filename = 'rajpriya_all_orders_tally_vouchers_' . date('Ymd') . '.xml';
    } else {
        $filename = 'rajpriya_orders_tally_vouchers_' . date('Ymd') . '.xml';
    }

    header('Content-Type: application/xml; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');
    header('Expires: 0');
    echo $dom->saveXML();
    exit();
}

// Generate XML Document
$dom = new DOMDocument('1.0', 'UTF-8');
$dom->formatOutput = true;

$ordersNode = $dom->createElement('orders');
$dom->appendChild($ordersNode);

foreach ($orders as $ord) {
    $orderNode = $dom->createElement('order');
    $ordersNode->appendChild($orderNode);

    // 1. Order ID & Date
    $orderIdNode = $dom->createElement('order_id');
    $orderIdNode->appendChild($dom->createTextNode((string)$ord['order_number']));
    $orderNode->appendChild($orderIdNode);

    $orderDateNode = $dom->createElement('order_date');
    $orderDateNode->appendChild($dom->createTextNode((string)$ord['created_at']));
    $orderNode->appendChild($orderDateNode);

    // 2. Customer Information
    $customerNode = $dom->createElement('customer');

    $cName = $dom->createElement('name');
    $cName->appendChild($dom->createTextNode((string)$ord['customer_name']));
    $customerNode->appendChild($cName);

    $cMobile = $dom->createElement('mobile');
    $cMobile->appendChild($dom->createTextNode((string)$ord['customer_phone']));
    $customerNode->appendChild($cMobile);

    $cEmail = $dom->createElement('email');
    $cEmail->appendChild($dom->createTextNode((string)(!empty($ord['customer_email']) ? $ord['customer_email'] : '')));
    $customerNode->appendChild($cEmail);

    $orderNode->appendChild($customerNode);

    // 3. Shipping Address
    $fullAddress = format_display_address($ord, false);
    $shippingNode = $dom->createElement('shipping_address');

    $addrNode = $dom->createElement('address');
    $addrNode->appendChild($dom->createTextNode((string)$fullAddress));
    $shippingNode->appendChild($addrNode);

    $cityNode = $dom->createElement('city');
    $cityNode->appendChild($dom->createTextNode((string)($ord['city'] ?? '')));
    $shippingNode->appendChild($cityNode);

    $districtVal = !empty($ord['district']) ? $ord['district'] : ($ord['city'] ?? '');
    $districtNode = $dom->createElement('district');
    $districtNode->appendChild($dom->createTextNode((string)$districtVal));
    $shippingNode->appendChild($districtNode);

    $stateNode = $dom->createElement('state');
    $stateNode->appendChild($dom->createTextNode((string)($ord['state'] ?? '')));
    $shippingNode->appendChild($stateNode);

    $pincodeNode = $dom->createElement('pincode');
    $pincodeNode->appendChild($dom->createTextNode((string)($ord['pincode'] ?? '')));
    $shippingNode->appendChild($pincodeNode);

    $orderNode->appendChild($shippingNode);

    // 4. Order Items
    $stmt_items = $db->prepare("
        SELECT oi.*, p.sku, p.pages, c.name as category_name 
        FROM order_items oi 
        LEFT JOIN products p ON oi.product_id = p.id 
        LEFT JOIN categories c ON p.category_id = c.id 
        WHERE oi.order_id = ? 
        ORDER BY oi.id ASC
    ");
    $stmt_items->execute([$ord['id']]);
    $items = $stmt_items->fetchAll(PDO::FETCH_ASSOC);
    $ord_gst = get_order_gst_summary($ord, $items);

    $itemsNode = $dom->createElement('items');

    if (!empty($items)) {
        foreach ($items as $itm) {
            $itemNode = $dom->createElement('item');

            $product_code = !empty($itm['product_code']) ? $itm['product_code'] : get_variant_product_code($itm['product_id'], $itm['ruling_type'] ?? '', $itm['pages'] ?? null);
            $sku = !empty($product_code) ? $product_code : (!empty($itm['sku']) ? $itm['sku'] : ('PROD-' . $itm['product_id']));

            $vInfo = parse_variety_info($itm['ruling_type'] ?? '', !empty($itm['pages']) ? $itm['pages'] : '');
            $variant = !empty($itm['ruling_type']) ? $itm['ruling_type'] : 'Standard';
            $pageCount = !empty($vInfo['page_count']) ? $vInfo['page_count'] : (!empty($itm['pages']) ? ($itm['pages'] . ' Pages') : '');
            $variety = !empty($vInfo['variety']) ? $vInfo['variety'] : (!empty($itm['ruling_type']) ? $itm['ruling_type'] : 'Standard');

            $pNameNode = $dom->createElement('product_name');
            $pNameNode->appendChild($dom->createTextNode((string)$itm['product_name']));
            $itemNode->appendChild($pNameNode);

            $skuNode = $dom->createElement('sku');
            $skuNode->appendChild($dom->createTextNode((string)$sku));
            $itemNode->appendChild($skuNode);

            $varNode = $dom->createElement('variant');
            $varNode->appendChild($dom->createTextNode((string)$variant));
            $itemNode->appendChild($varNode);

            $pageNode = $dom->createElement('page_count');
            $pageNode->appendChild($dom->createTextNode((string)$pageCount));
            $itemNode->appendChild($pageNode);

            $varietyNode = $dom->createElement('variety');
            $varietyNode->appendChild($dom->createTextNode((string)$variety));
            $itemNode->appendChild($varietyNode);

            $qtyNode = $dom->createElement('quantity');
            $qtyNode->appendChild($dom->createTextNode((string)$itm['quantity']));
            $itemNode->appendChild($qtyNode);

            $unitPriceNode = $dom->createElement('unit_price');
            $unitPriceNode->appendChild($dom->createTextNode(number_format((float)$itm['price'], 2, '.', '')));
            $itemNode->appendChild($unitPriceNode);

            $totalNode = $dom->createElement('total');
            $totalNode->appendChild($dom->createTextNode(number_format((float)$itm['total_price'], 2, '.', '')));
            $itemNode->appendChild($totalNode);

            $itemsNode->appendChild($itemNode);
        }
    }
    $orderNode->appendChild($itemsNode);

    // 5. Shipping Charge, Grand Total & Statuses
    $shippingChargeNode = $dom->createElement('shipping_charge');
    $shippingChargeNode->appendChild($dom->createTextNode(number_format((float)($ord['delivery_fee'] ?? 0), 2, '.', '')));
    $orderNode->appendChild($shippingChargeNode);

    $orderTotalNode = $dom->createElement('order_total');
    $orderTotalNode->appendChild($dom->createTextNode(number_format($ord_gst['grand_total'], 2, '.', '')));
    $orderNode->appendChild($orderTotalNode);

    $payStatusNode = $dom->createElement('payment_status');
    $payStatusNode->appendChild($dom->createTextNode((string)$ord['payment_status']));
    $orderNode->appendChild($payStatusNode);

    $ordStatusNode = $dom->createElement('order_status');
    $ordStatusNode->appendChild($dom->createTextNode((string)$ord['order_status']));
    $orderNode->appendChild($ordStatusNode);
}

// Generate Filename
if ($order_id > 0 && isset($orders[0])) {
    $filename = 'order_' . preg_replace('/[^A-Za-z0-9_-]/', '_', $orders[0]['order_number']) . '_packing_sheet.xml';
} elseif ($export_all) {
    $filename = 'rajpriya_all_orders_packing_sheet_' . date('Ymd') . '.xml';
} else {
    $filename = 'rajpriya_orders_packing_sheet_' . date('Ymd') . '.xml';
}

header('Content-Type: application/xml; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

echo $dom->saveXML();
exit();
