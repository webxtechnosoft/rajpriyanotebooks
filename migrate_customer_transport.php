<?php
/**
 * Adds customer-saved preferred transport details without changing existing records.
 */
require_once __DIR__ . '/config/database.php';

$db = getDB();
$columns = [
    'transport_name' => "VARCHAR(150) DEFAULT NULL AFTER `landmark`",
    'transport_branch' => "VARCHAR(150) DEFAULT NULL AFTER `transport_name`",
    'transport_contact' => "VARCHAR(50) DEFAULT NULL AFTER `transport_branch`",
];

echo "Starting customer transport details migration...\n";

foreach ($columns as $column => $definition) {
    $stmt = $db->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'users'
          AND COLUMN_NAME = ?
    ");
    $stmt->execute([$column]);

    if (!$stmt->fetch()) {
        $db->exec("ALTER TABLE `users` ADD COLUMN `$column` $definition");
        echo "Added '$column' to 'users'.\n";
    } else {
        echo "'$column' already exists in 'users'.\n";
    }
}

echo "Migration finished successfully.\n";
