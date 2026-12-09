<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this migration from the command line.\n");
}

require_once __DIR__ . '/config/database.php';

$db = getDB();

try {
    $columnExists = static function ($table, $column) use ($db) {
        $stmt = $db->prepare("
            SELECT COUNT(*)
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
        ");
        $stmt->execute([$table, $column]);
        return (int)$stmt->fetchColumn() > 0;
    };

    $newColumns = [];
    $definitions = [
        'stock_unit' => "VARCHAR(16) NOT NULL DEFAULT 'Bundle'",
        'conversion_quantity' => 'DECIMAL(14,3) DEFAULT NULL',
        'unit_stock' => 'DECIMAL(14,3) NOT NULL DEFAULT 0.000',
        'loose_quantity' => 'DECIMAL(14,3) NOT NULL DEFAULT 0.000'
    ];
    foreach ($definitions as $column => $definition) {
        if (!$columnExists('product_variants', $column)) {
            $db->exec("ALTER TABLE product_variants ADD COLUMN `$column` $definition");
            $newColumns[$column] = true;
            echo "Added product_variants.$column.\n";
        }
    }

    if (!empty($newColumns['conversion_quantity'])) {
        $db->exec('UPDATE product_variants SET conversion_quantity = COALESCE(bundle_qty, 1)');
    }
    if (!empty($newColumns['unit_stock'])) {
        $db->exec('UPDATE product_variants SET unit_stock = bundle_stock');
    }
    if (!empty($newColumns['loose_quantity'])) {
        $db->exec('UPDATE product_variants SET loose_quantity = loose_stock');
    }

    foreach (['product_variants', 'products'] as $table) {
        $stockTypeStmt = $db->prepare("
            SELECT DATA_TYPE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'stock'
        ");
        $stockTypeStmt->execute([$table]);
        if (strtolower((string)$stockTypeStmt->fetchColumn()) !== 'decimal') {
            $db->exec("ALTER TABLE `$table` MODIFY stock DECIMAL(14,3) NOT NULL DEFAULT 50.000");
            echo "Changed $table.stock to DECIMAL(14,3) without changing stored values.\n";
        }
    }

    foreach (['previous_stock', 'new_stock', 'change_amount'] as $column) {
        $historyTypeStmt = $db->prepare("
            SELECT DATA_TYPE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stock_history' AND COLUMN_NAME = ?
        ");
        $historyTypeStmt->execute([$column]);
        if (strtolower((string)$historyTypeStmt->fetchColumn()) !== 'decimal') {
            $db->exec("ALTER TABLE stock_history MODIFY `$column` DECIMAL(14,3) NOT NULL");
            echo "Changed stock_history.$column to DECIMAL(14,3) without changing stored values.\n";
        }
    }

    if (!$newColumns) {
        echo "Stock-unit columns already exist; no data was changed.\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'Stock-unit migration failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}