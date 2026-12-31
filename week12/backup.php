<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin']);
require_once __DIR__ . '/db_connect.php';

$filename = 'pharmacy_backup_' . date('Y-m-d_H-i-s') . '.sql';
ob_start();
header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

$tables = ['categories', 'user_roles', 'users', 'patients', 'stock_locations', 'medications', 'stocks', 'sales', 'sale_items', 'appointments', 'suppliers', 'purchases', 'purchase_items', 'stock_transfers', 'stock_transfer_items', 'sale_returns', 'sale_return_items', 'customer_wallets', 'wallet_transactions', 'payment_records', 'stock_adjustments', 'staff_activity_log', 'operating_expenses'];

try {
    echo "-- Pharmacy Management System Backup\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
    echo "SET FOREIGN_KEY_CHECKS=0;\n\n";

    foreach ($tables as $table) {
        $tableExists = $pdo->query("SHOW TABLES LIKE '$table'")->fetch();
        if ($tableExists) {
            $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
            echo "-- Table: `$table`\n";
            echo $create['Create Table'] . ";\n\n";

            $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll();
            if (!empty($rows)) {
                $columns = array_keys($rows[0]);
                foreach ($rows as $row) {
                    $values = [];
                    foreach ($columns as $column) {
                        $value = $row[$column];
                        $values[] = ($value === null) ? 'NULL' : $pdo->quote($value);
                    }
                    echo 'INSERT INTO `' . $table . '` (`' . implode('`, `', $columns) . '`) VALUES (' . implode(', ', $values) . ');\n';
                }
            }
            echo "\n";
        }
    }
    echo "SET FOREIGN_KEY_CHECKS=1;\n";
} catch (Throwable $e) {
    ob_end_clean();
    error_log('Database backup failed: ' . $e->getMessage());
    http_response_code(500);
    header_remove('Content-Disposition');
    header('Content-Type: text/plain; charset=utf-8');
    echo 'The backup could not be generated.';
}
exit();
