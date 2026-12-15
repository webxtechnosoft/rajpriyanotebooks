<?php
/**
 * Adds per-order-item discounts and carries forward existing quotation discounts.
 */
require_once __DIR__ . '/config/database.php';

$db = getDB();
$existingColumns = $db->query("SHOW COLUMNS FROM `order_items`")->fetchAll(PDO::FETCH_COLUMN, 0);

if (!in_array('discount', $existingColumns, true)) {
    $db->exec("
        ALTER TABLE `order_items`
        ADD COLUMN `discount` DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `total_price`
    ");
    echo "Added order_items.discount.\n";
}

$existingColumns = $db->query("SHOW COLUMNS FROM `order_items`")->fetchAll(PDO::FETCH_COLUMN, 0);
if (!in_array('discount_percent', $existingColumns, true)) {
    $db->exec("
        ALTER TABLE `order_items`
        ADD COLUMN `discount_percent` DECIMAL(12,8) NOT NULL DEFAULT 0.00000000 AFTER `discount`
    ");
    echo "Added order_items.discount_percent.\n";
}

$stmt = $db->prepare("
    UPDATE `order_items`
    SET
        `discount` = ROUND((`price` * `quantity`) - `total_price`, 2),
        `discount_percent` = ROUND(
            (((`price` * `quantity`) - `total_price`) / (`price` * `quantity`)) * 100,
            8
        )
    WHERE `price` * `quantity` > `total_price`
      AND `discount` = 0
      AND `discount_percent` = 0
");
$stmt->execute();

echo "Order item discount columns verified; carried forward " . $stmt->rowCount() . " existing discounted line(s).\n";
