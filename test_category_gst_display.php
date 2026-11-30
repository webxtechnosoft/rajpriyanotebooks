<?php
require_once __DIR__ . '/includes/functions.php';

function assert_category_gst_display($condition, $message) {
    if (!$condition) {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    }
}

$taxableItem = [
    'category_gst_treatment' => 'Taxable',
    'gst_rate' => 18,
    'taxable_amount' => 100,
    'gst_amount' => 18,
    'cgst_amount' => 9,
    'sgst_amount' => 9
];
$exemptItem = [
    'category_gst_treatment' => 'Exempted',
    'gst_rate' => 18,
    'taxable_amount' => 100,
    'gst_amount' => 18,
    'cgst_amount' => 9,
    'sgst_amount' => 9
];
$baseSummary = [
    'subtotal' => 236,
    'discount' => 0,
    'delivery_fee' => 10,
    'taxable_amount' => 200,
    'total_gst' => 36,
    'cgst' => 18,
    'sgst' => 18,
    'grand_total' => 246,
    'items' => [$taxableItem, $exemptItem]
];

$mixed = get_gst_display_summary($baseSummary);
assert_category_gst_display($mixed['has_taxable_items'], 'Mixed order should show taxable breakdown.');
assert_category_gst_display($mixed['taxable_amount'] === 100.0, 'Mixed order should show only taxable-category taxable amount.');
assert_category_gst_display($mixed['total_gst'] === 18.0, 'Mixed order should show only taxable-category GST.');
assert_category_gst_display($mixed['cgst'] === 9.0 && $mixed['sgst'] === 9.0, 'Mixed order should show only taxable-category CGST and SGST.');
assert_category_gst_display($mixed['grand_total'] === 246, 'Mixed order grand total must remain unchanged.');
assert_category_gst_display($mixed['display_items'][1] === null, 'Exempt line should not expose GST details.');

$exemptOnly = get_gst_display_summary(array_merge($baseSummary, [
    'grand_total' => 128,
    'items' => [$exemptItem]
]));
assert_category_gst_display(!$exemptOnly['has_taxable_items'], 'Exempt-only order should hide the GST breakdown.');
assert_category_gst_display($exemptOnly['rates_breakdown'] === [], 'Exempt-only order should have no displayed GST rates.');
assert_category_gst_display($exemptOnly['total_gst'] === 0.0, 'Exempt-only order should not display GST totals.');
assert_category_gst_display($exemptOnly['grand_total'] === 128, 'Exempt-only order grand total must remain unchanged.');

$taxableOnly = get_gst_display_summary(array_merge($baseSummary, [
    'grand_total' => 128,
    'items' => [$taxableItem]
]));
assert_category_gst_display($taxableOnly['has_taxable_items'], 'Taxable-only order should show GST breakdown.');
assert_category_gst_display($taxableOnly['taxable_amount'] === 100.0 && $taxableOnly['total_gst'] === 18.0, 'Taxable-only order should show its existing GST values.');
assert_category_gst_display($taxableOnly['grand_total'] === 128, 'Taxable-only order grand total must remain unchanged.');

echo "Category GST display tests passed." . PHP_EOL;
