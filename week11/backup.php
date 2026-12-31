PHP
<?php
require_once 'db_connect.php';

// Simple SQL file backup generator for demonstration
$filename = 'pharmacy_backup_' . date('Y-m-d_H-i-s') . '.sql';

header('Content-Type: application/sql; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');

try {
    // Output a basic SQL header comment
    echo "-- Pharmacy System Database Backup\n";
    echo "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";

    // Fetch tables
    $tables = ['categories', 'medications', 'stocks', 'sales', 'sale_items', 'users'];

    foreach ($tables as $table) {
        // Check if table exists
        $stmt = $pdo->query("SHOW TABLES LIKE '$table'");
        if ($stmt->rowCount() > 0) {
            echo "-- Table structure for `$table`\n";
            $create = $pdo->query("SHOW CREATE TABLE `$table`")->fetch();
            echo $create['Create Table'] . ";\n\n";

            echo "-- Dumping data for table `$table`\n";
            $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll();
            foreach ($rows as $row) {
                $columns = array_keys($row);
                $values = array_values($row);
                
                $escaped_values = array_map(function($val) use ($pdo) {
                    return $val === null ? 'NULL' : $pdo->quote($val);
                }, $values);

                echo "INSERT INTO `$table` (`" . implode('`, `', $columns) . "`) VALUES (" . implode(', ', $escaped_values) . ");\n";
            }
            echo "\n";
        }
    }
} catch (Exception $e) {
    echo "-- Backup generation error: " . $e->getMessage();
}
exit();
