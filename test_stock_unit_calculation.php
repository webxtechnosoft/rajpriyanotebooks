<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/admin/includes/excel_parser.php';

$tests = [
    ['Nos', 400, 25, 99, 25],
    ['Bundle', 400, 3, 7, 1207],
    ['Packs', 12, 4, 2, 50],
    ['Kgs', 2.5, 1.25, 100, 3.125],
    ['Reams', 500, 2, 30, 1030]
];

foreach ($tests as [$unit, $conversion, $unitStock, $loose, $expected]) {
    $actual = calculate_stock_unit_total($unit, $conversion, $unitStock, $loose);
    if (abs($actual - $expected) > 0.000001) {
        fwrite(STDERR, "$unit total mismatch: expected $expected, got $actual\n");
        exit(1);
    }
}

if (map_excel_header_key('Variant Stock Unit') !== 'variant_stock_unit'
    || map_excel_header_key('Variant Conversion Quantity') !== 'variant_conversion_quantity'
    || map_excel_header_key('Variant Unit Stock') !== 'variant_unit_stock') {
    fwrite(STDERR, "Product Excel stock-unit headers were not mapped correctly.\n");
    exit(1);
}

try {
    calculate_stock_unit_total('Invalid', 1, 1, 0);
    fwrite(STDERR, "Invalid stock unit was accepted.\n");
    exit(1);
} catch (InvalidArgumentException $e) {
}

echo "Stock-unit calculations and Excel header mappings passed.\n";