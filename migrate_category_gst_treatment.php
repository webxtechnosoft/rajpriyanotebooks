<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Run this migration from the command line.\n");
}

require_once __DIR__ . '/config/database.php';

$db = getDB();
$stmt = $db->prepare("
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'categories'
      AND COLUMN_NAME = 'gst_treatment'
");
$stmt->execute();

if ((int)$stmt->fetchColumn() === 0) {
    $db->exec("
        ALTER TABLE categories
        ADD COLUMN gst_treatment ENUM('Taxable', 'Exempted') NOT NULL DEFAULT 'Taxable'
        AFTER slug
    ");
    echo "Added categories.gst_treatment; existing categories default to Taxable.\n";
} else {
    echo "categories.gst_treatment already exists; no changes made.\n";
}
