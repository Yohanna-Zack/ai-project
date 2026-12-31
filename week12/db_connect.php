<?php
$host = 'localhost';
$db = 'pharmacy_db';
$user = 'root';
$pass = '';
$charset = 'utf8mb4';

$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
];

try {
    $pdo = new PDO("mysql:host=$host;charset=$charset", $user, $pass, $options);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `$db` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("USE `$db`");
} catch (PDOException $e) {
    error_log('Database connection failed: ' . $e->getMessage());
    http_response_code(500);
    die('Database connection failed. Check the database service and configuration.');
}

function synchronizeSchema(PDO $pdo): void
{
    $requiredColumns = [
        'categories.id' => 'ALTER TABLE categories MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'medications.id' => 'ALTER TABLE medications MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'medications.category_id' => 'ALTER TABLE medications MODIFY category_id INT UNSIGNED NOT NULL',
        'stocks.id' => 'ALTER TABLE stocks MODIFY id INT UNSIGNED NOT NULL AUTO_INCREMENT',
        'stocks.medication_id' => 'ALTER TABLE stocks MODIFY medication_id INT UNSIGNED NOT NULL',
        'stocks.quantity' => 'ALTER TABLE stocks MODIFY quantity INT UNSIGNED NOT NULL DEFAULT 0',
        'sale_items.medication_id' => 'ALTER TABLE sale_items MODIFY medication_id INT UNSIGNED NOT NULL',
        'sale_items.quantity' => 'ALTER TABLE sale_items MODIFY quantity INT UNSIGNED NOT NULL',
    ];
    $mismatchedColumns = [];
    $columnQuery = $pdo->prepare('SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column');
    foreach ($requiredColumns as $column => $sql) {
        [$table, $name] = explode('.', $column, 2);
        $columnQuery->execute([':table' => $table, ':column' => $name]);
        $type = strtolower((string) $columnQuery->fetchColumn());
        if ($type !== '' && (strpos($type, 'int') !== 0 || strpos($type, 'unsigned') === false)) {
            $mismatchedColumns[$column] = $sql;
        }
    }

    if (!$mismatchedColumns) {
        return;
    }

    $constraints = [
        'fk_medications_category' => ['medications', ['categories.id', 'medications.category_id']],
        'fk_stocks_medication' => ['stocks', ['medications.id', 'stocks.medication_id']],
    ];
    $droppedConstraints = [];
    foreach ($constraints as $constraint => [$table, $columns]) {
        if (!array_intersect(array_keys($mismatchedColumns), $columns)) {
            continue;
        }
        $exists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = :table AND CONSTRAINT_NAME = :constraint AND CONSTRAINT_TYPE = "FOREIGN KEY"');
        $exists->execute([':table' => $table, ':constraint' => $constraint]);
        if ((int) $exists->fetchColumn() > 0) {
            $pdo->exec('ALTER TABLE `' . $table . '` DROP FOREIGN KEY `' . $constraint . '`');
            $droppedConstraints[$constraint] = $table;
        }
    }

    foreach ($mismatchedColumns as $sql) {
        $pdo->exec($sql);
    }

    $restoreSql = [
        'fk_medications_category' => 'ALTER TABLE medications ADD CONSTRAINT fk_medications_category FOREIGN KEY (category_id) REFERENCES categories(id) ON UPDATE CASCADE ON DELETE RESTRICT',
        'fk_stocks_medication' => 'ALTER TABLE stocks ADD CONSTRAINT fk_stocks_medication FOREIGN KEY (medication_id) REFERENCES medications(id) ON UPDATE CASCADE ON DELETE RESTRICT',
    ];
    foreach ($droppedConstraints as $constraint => $table) {
        $pdo->exec($restoreSql[$constraint]);
    }
}

function tableExists(PDO $pdo, string $tableName): bool
{
    try {
        $stmt = $pdo->query("SELECT 1 FROM `$tableName` LIMIT 1");
        if ($stmt === false) {
            return false;
        }

        return $stmt->fetchColumn() !== false;
    } catch (PDOException $e) {
        $message = $e->getMessage();
        $isBrokenTable = stripos($message, 'doesn\'t exist in engine') !== false
            || stripos($message, 'base table or view not found') !== false
            || stripos($message, '42s02') !== false
            || stripos($message, 'tablespace is missing for a table') !== false
            || stripos($message, 'error 194') !== false
            || stripos($message, 'general error: 1030') !== false;

        return !$isBrokenTable;
    }
}

function ensureTable(PDO $pdo, string $tableName, string $createSql): void
{
    try {
        $stmt = $pdo->query("SELECT 1 FROM `$tableName` LIMIT 1");
        if ($stmt !== false) {
            $stmt->fetchColumn();
        }
        return;
    } catch (PDOException $e) {
        $message = $e->getMessage();
        $isBrokenTable = stripos($message, 'doesn\'t exist in engine') !== false
            || stripos($message, 'tablespace is missing for a table') !== false
            || stripos($message, 'error 194') !== false
            || stripos($message, 'general error: 1030') !== false;

        if ($isBrokenTable) {
            throw new RuntimeException('The existing "' . $tableName . '" table cannot be read. Automatic replacement is disabled to preserve stored data.', 0, $e);
        }

        if ($e->getCode() === '42S02' || stripos($message, 'base table or view not found') !== false) {
            $pdo->exec($createSql);
            return;
        }

        throw $e;
    }
}

function columnExists(PDO $pdo, string $tableName, string $columnName): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column');
    $stmt->execute([':table' => $tableName, ':column' => $columnName]);
    return (int) $stmt->fetchColumn() > 0;
}

function indexExists(PDO $pdo, string $tableName, string $indexName): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND INDEX_NAME = :index_name');
    $stmt->execute([':table' => $tableName, ':index_name' => $indexName]);
    return (int) $stmt->fetchColumn() > 0;
}

function foreignKeyExists(PDO $pdo, string $tableName, string $columnName): bool
{
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column AND REFERENCED_TABLE_NAME IS NOT NULL');
    $stmt->execute([':table' => $tableName, ':column' => $columnName]);
    return (int) $stmt->fetchColumn() > 0;
}

function initializeDatabase(PDO $pdo): void
{
    synchronizeSchema($pdo);

    $tables = [
        'categories' => "CREATE TABLE IF NOT EXISTS categories (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            description TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'medications' => "CREATE TABLE IF NOT EXISTS medications (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            category_id INT UNSIGNED NOT NULL,
            name VARCHAR(150) NOT NULL,
            brand VARCHAR(100) NULL,
            price DECIMAL(10,2) UNSIGNED NOT NULL,
            min_stock_level INT UNSIGNED NOT NULL DEFAULT 10,
            shelf_life_days INT UNSIGNED NOT NULL DEFAULT 180,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (category_id) REFERENCES categories(id) ON UPDATE CASCADE ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stock_locations' => "CREATE TABLE IF NOT EXISTS stock_locations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(100) NOT NULL UNIQUE,
            location_code VARCHAR(30) NOT NULL UNIQUE,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stocks' => "CREATE TABLE IF NOT EXISTS stocks (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            medication_id INT UNSIGNED NOT NULL,
            location_id INT UNSIGNED NOT NULL,
            batch_number VARCHAR(50) NOT NULL UNIQUE,
            quantity INT UNSIGNED NOT NULL DEFAULT 0,
            unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            expiry_date DATE NOT NULL,
            manufactured_date DATE NULL,
            shelf_life_days INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (medication_id) REFERENCES medications(id) ON UPDATE CASCADE ON DELETE RESTRICT,
            FOREIGN KEY (location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'sales' => "CREATE TABLE IF NOT EXISTS sales (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            total_amount DECIMAL(10,2) NOT NULL,
            sale_date TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'sale_items' => "CREATE TABLE IF NOT EXISTS sale_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sale_id INT UNSIGNED NOT NULL,
            medication_id INT UNSIGNED NOT NULL,
            stock_id INT UNSIGNED NULL,
            quantity INT UNSIGNED NOT NULL,
            unit_price DECIMAL(10,2) NOT NULL,
            FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'users' => "CREATE TABLE IF NOT EXISTS users (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(100) NOT NULL,
            email VARCHAR(150) NOT NULL UNIQUE,
            password_hash VARCHAR(255) NOT NULL,
            role ENUM('admin', 'staff') NOT NULL DEFAULT 'staff',
            role_id INT UNSIGNED NULL,
            status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
            must_change_password TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'patients' => "CREATE TABLE IF NOT EXISTS patients (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            full_name VARCHAR(120) NOT NULL,
            phone VARCHAR(30) NULL,
            email VARCHAR(150) NULL,
            dob DATE NULL,
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'suppliers' => "CREATE TABLE IF NOT EXISTS suppliers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL UNIQUE,
            email VARCHAR(150) NULL,
            phone VARCHAR(40) NULL,
            status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'appointments' => "CREATE TABLE IF NOT EXISTS appointments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id INT UNSIGNED NOT NULL,
            staff_id INT UNSIGNED NOT NULL,
            appointment_date DATETIME NOT NULL,
            status ENUM('scheduled', 'completed', 'cancelled') NOT NULL DEFAULT 'scheduled',
            notes TEXT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE,
            FOREIGN KEY (staff_id) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_roles' => "CREATE TABLE IF NOT EXISTS user_roles (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(50) NOT NULL UNIQUE,
            description VARCHAR(255) NULL,
            permissions JSON NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'staff_activity_log' => "CREATE TABLE IF NOT EXISTS staff_activity_log (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            action VARCHAR(120) NOT NULL,
            entity VARCHAR(100) NOT NULL,
            details TEXT NULL,
            target_id INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'customer_wallets' => "CREATE TABLE IF NOT EXISTS customer_wallets (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            patient_id INT UNSIGNED NOT NULL,
            wallet_number VARCHAR(50) NOT NULL UNIQUE,
            balance DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status ENUM('active', 'inactive') NOT NULL DEFAULT 'active',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (patient_id),
            FOREIGN KEY (patient_id) REFERENCES patients(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'wallet_transactions' => "CREATE TABLE IF NOT EXISTS wallet_transactions (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            wallet_id INT UNSIGNED NOT NULL,
            type ENUM('deposit', 'withdrawal', 'refund', 'payment', 'adjustment') NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            reference_number VARCHAR(80) NOT NULL,
            payment_method ENUM('cash', 'card', 'bank_transfer', 'wallet') NULL,
            performed_by INT UNSIGNED NULL,
            balance_after DECIMAL(10,2) NULL,
            notes TEXT NULL,
            related_sale_id INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (wallet_id) REFERENCES customer_wallets(id) ON DELETE CASCADE,
            FOREIGN KEY (related_sale_id) REFERENCES sales(id) ON DELETE SET NULL,
            FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'payment_records' => "CREATE TABLE IF NOT EXISTS payment_records (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sale_id INT UNSIGNED NOT NULL,
            payment_method ENUM('cash', 'card', 'bank_transfer', 'wallet') NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            payment_reference VARCHAR(80) NOT NULL,
            status ENUM('paid', 'partially_paid', 'unpaid') NOT NULL DEFAULT 'paid',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stock_adjustments' => "CREATE TABLE IF NOT EXISTS stock_adjustments (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            stock_id INT UNSIGNED NOT NULL,
            adjustment_quantity INT NOT NULL,
            reason VARCHAR(120) NOT NULL,
            adjusted_by INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE CASCADE,
            FOREIGN KEY (adjusted_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stock_transfers' => "CREATE TABLE IF NOT EXISTS stock_transfers (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reference_number VARCHAR(80) NOT NULL UNIQUE,
            submission_token VARCHAR(64) NOT NULL UNIQUE,
            source_location_id INT UNSIGNED NOT NULL,
            destination_location_id INT UNSIGNED NOT NULL,
            transferred_by INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (source_location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT,
            FOREIGN KEY (destination_location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT,
            FOREIGN KEY (transferred_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stock_transfer_items' => "CREATE TABLE IF NOT EXISTS stock_transfer_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            transfer_id INT UNSIGNED NOT NULL,
            source_stock_id INT UNSIGNED NULL,
            destination_stock_id INT UNSIGNED NULL,
            medication_id INT UNSIGNED NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            FOREIGN KEY (transfer_id) REFERENCES stock_transfers(id) ON DELETE CASCADE,
            FOREIGN KEY (source_stock_id) REFERENCES stocks(id) ON DELETE SET NULL,
            FOREIGN KEY (destination_stock_id) REFERENCES stocks(id) ON DELETE SET NULL,
            FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'purchases' => "CREATE TABLE IF NOT EXISTS purchases (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reference_number VARCHAR(80) NOT NULL UNIQUE,
            submission_token VARCHAR(64) NOT NULL UNIQUE,
            supplier_id INT UNSIGNED NOT NULL,
            location_id INT UNSIGNED NOT NULL,
            received_by INT UNSIGNED NOT NULL,
            total_cost DECIMAL(12,2) NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (supplier_id) REFERENCES suppliers(id) ON DELETE RESTRICT,
            FOREIGN KEY (location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT,
            FOREIGN KEY (received_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'purchase_items' => "CREATE TABLE IF NOT EXISTS purchase_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            purchase_id INT UNSIGNED NOT NULL,
            medication_id INT UNSIGNED NOT NULL,
            stock_id INT UNSIGNED NULL,
            batch_number VARCHAR(50) NOT NULL,
            quantity INT UNSIGNED NOT NULL,
            unit_cost DECIMAL(10,2) NOT NULL,
            line_total DECIMAL(12,2) NOT NULL,
            FOREIGN KEY (purchase_id) REFERENCES purchases(id) ON DELETE CASCADE,
            FOREIGN KEY (medication_id) REFERENCES medications(id) ON DELETE RESTRICT,
            FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'sale_returns' => "CREATE TABLE IF NOT EXISTS sale_returns (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reference_number VARCHAR(80) NOT NULL UNIQUE,
            submission_token VARCHAR(64) NOT NULL UNIQUE,
            sale_id INT UNSIGNED NOT NULL,
            refund_method ENUM('cash', 'card', 'bank_transfer', 'wallet') NOT NULL,
            refund_amount DECIMAL(12,2) NOT NULL,
            processed_by INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (sale_id) REFERENCES sales(id) ON DELETE RESTRICT,
            FOREIGN KEY (processed_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'sale_return_items' => "CREATE TABLE IF NOT EXISTS sale_return_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            sale_return_id INT UNSIGNED NOT NULL,
            sale_item_id INT UNSIGNED NOT NULL,
            stock_id INT UNSIGNED NULL,
            quantity INT UNSIGNED NOT NULL,
            refund_amount DECIMAL(12,2) NOT NULL,
            restocked TINYINT(1) NOT NULL DEFAULT 0,
            FOREIGN KEY (sale_return_id) REFERENCES sale_returns(id) ON DELETE CASCADE,
            FOREIGN KEY (sale_item_id) REFERENCES sale_items(id) ON DELETE RESTRICT,
            FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'operating_expenses' => "CREATE TABLE IF NOT EXISTS operating_expenses (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            reference_number VARCHAR(80) NOT NULL UNIQUE,
            submission_token VARCHAR(64) NOT NULL UNIQUE,
            category VARCHAR(100) NOT NULL,
            amount DECIMAL(12,2) NOT NULL,
            description VARCHAR(255) NOT NULL,
            recorded_by INT UNSIGNED NOT NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($tables as $tableName => $createSql) {
        ensureTable($pdo, $tableName, $createSql);
    }

    $defaultLocation = $pdo->query('SELECT id FROM stock_locations WHERE is_default = 1 ORDER BY id LIMIT 1')->fetchColumn();
    if (!$defaultLocation) {
        $defaultLocation = $pdo->query('SELECT id FROM stock_locations WHERE status = "active" ORDER BY id LIMIT 1')->fetchColumn();
        if ($defaultLocation) {
            $pdo->exec('UPDATE stock_locations SET is_default = 0');
            $setDefaultLocation = $pdo->prepare('UPDATE stock_locations SET is_default = 1 WHERE id = :id');
            $setDefaultLocation->execute([':id' => (int) $defaultLocation]);
        } else {
            $defaultLocationStmt = $pdo->prepare('INSERT INTO stock_locations (name, location_code, is_default) VALUES (:name, :code, 1)');
            $defaultLocationStmt->execute([':name' => 'Main Pharmacy', ':code' => 'MAIN']);
            $defaultLocation = (int) $pdo->lastInsertId();
        }
    }

    foreach ([
        ['stocks', 'location_id', 'ALTER TABLE stocks ADD COLUMN location_id INT UNSIGNED NULL AFTER medication_id'],
        ['stocks', 'unit_cost', 'ALTER TABLE stocks ADD COLUMN unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER quantity'],
        ['sales', 'location_id', 'ALTER TABLE sales ADD COLUMN location_id INT UNSIGNED NULL AFTER staff_id'],
        ['sale_items', 'unit_cost', 'ALTER TABLE sale_items ADD COLUMN unit_cost DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER unit_price'],
    ] as [$tableName, $columnName, $sql]) {
        if (!columnExists($pdo, $tableName, $columnName)) {
            $pdo->exec($sql);
        }
    }
    $assignDefaultLocation = $pdo->prepare('UPDATE stocks SET location_id = :location_id WHERE location_id IS NULL');
    $assignDefaultLocation->execute([':location_id' => (int) $defaultLocation]);
    $assignDefaultSalesLocation = $pdo->prepare('UPDATE sales SET location_id = :location_id WHERE location_id IS NULL');
    $assignDefaultSalesLocation->execute([':location_id' => (int) $defaultLocation]);
    $locationColumn = $pdo->query('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "stocks" AND COLUMN_NAME = "location_id"')->fetchColumn();
    if ($locationColumn === 'YES') {
        $pdo->exec('ALTER TABLE stocks MODIFY location_id INT UNSIGNED NOT NULL');
    }
    $saleLocationColumn = $pdo->query('SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "sales" AND COLUMN_NAME = "location_id"')->fetchColumn();
    if ($saleLocationColumn === 'YES') {
        $pdo->exec('ALTER TABLE sales MODIFY location_id INT UNSIGNED NOT NULL');
    }

    $singleColumnBatchIndexes = $pdo->prepare('SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "stocks" AND NON_UNIQUE = 0 AND COLUMN_NAME = "batch_number" GROUP BY INDEX_NAME HAVING COUNT(*) = 1');
    $singleColumnBatchIndexes->execute();
    foreach ($singleColumnBatchIndexes->fetchAll(PDO::FETCH_COLUMN) as $indexName) {
        $pdo->exec('ALTER TABLE stocks DROP INDEX `' . str_replace('`', '``', (string) $indexName) . '`');
    }

    foreach ([
        ['sales', 'invoice_number', 'ALTER TABLE sales ADD COLUMN invoice_number VARCHAR(80) NULL AFTER id'],
        ['sales', 'customer_id', 'ALTER TABLE sales ADD COLUMN customer_id INT UNSIGNED NULL AFTER total_amount'],
        ['sales', 'payment_status', "ALTER TABLE sales ADD COLUMN payment_status ENUM('paid', 'partially_paid', 'unpaid') NOT NULL DEFAULT 'paid' AFTER customer_id"],
        ['sales', 'staff_id', 'ALTER TABLE sales ADD COLUMN staff_id INT UNSIGNED NULL AFTER payment_status'],
        ['sales', 'created_at', 'ALTER TABLE sales ADD COLUMN created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP AFTER staff_id'],
        ['sale_items', 'subtotal', 'ALTER TABLE sale_items ADD COLUMN subtotal DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER unit_price'],
        ['sale_items', 'tax_amount', 'ALTER TABLE sale_items ADD COLUMN tax_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER subtotal'],
        ['sale_items', 'discount_amount', 'ALTER TABLE sale_items ADD COLUMN discount_amount DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER tax_amount'],
        ['users', 'role_id', 'ALTER TABLE users ADD COLUMN role_id INT UNSIGNED NULL AFTER role'],
        ['users', 'status', "ALTER TABLE users ADD COLUMN status ENUM('active', 'inactive') NOT NULL DEFAULT 'active' AFTER role_id"],
        ['users', 'must_change_password', 'ALTER TABLE users ADD COLUMN must_change_password TINYINT(1) NOT NULL DEFAULT 0 AFTER status'],
        ['sale_items', 'stock_id', 'ALTER TABLE sale_items ADD COLUMN stock_id INT UNSIGNED NULL AFTER medication_id'],
        ['sales', 'submission_token', 'ALTER TABLE sales ADD COLUMN submission_token VARCHAR(64) NULL AFTER invoice_number'],
        ['wallet_transactions', 'payment_method', "ALTER TABLE wallet_transactions ADD COLUMN payment_method ENUM('cash', 'card', 'bank_transfer', 'wallet') NULL AFTER reference_number"],
        ['wallet_transactions', 'performed_by', 'ALTER TABLE wallet_transactions ADD COLUMN performed_by INT UNSIGNED NULL AFTER payment_method'],
        ['wallet_transactions', 'balance_after', 'ALTER TABLE wallet_transactions ADD COLUMN balance_after DECIMAL(10,2) NULL AFTER performed_by'],
    ] as [$tableName, $columnName, $sql]) {
        if (columnExists($pdo, $tableName, $columnName)) {
            continue;
        }
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S21') {
                throw $e;
            }
        }
    }

    $missingInvoiceStmt = $pdo->query("SELECT id FROM sales WHERE invoice_number IS NULL OR invoice_number = ''");
    $assignLegacyInvoice = $pdo->prepare('UPDATE sales SET invoice_number = :invoice_number WHERE id = :id AND (invoice_number IS NULL OR invoice_number = "")');
    foreach ($missingInvoiceStmt->fetchAll(PDO::FETCH_COLUMN) as $saleId) {
        $assignLegacyInvoice->execute([
            ':invoice_number' => 'INV-LEGACY-' . (int) $saleId . '-' . strtoupper(bin2hex(random_bytes(4))),
            ':id' => (int) $saleId,
        ]);
    }

    $indexes = [
        ['sales', 'uq_sales_invoice_number', 'ALTER TABLE sales ADD UNIQUE INDEX uq_sales_invoice_number (invoice_number)'],
        ['sales', 'uq_sales_submission_token', 'ALTER TABLE sales ADD UNIQUE INDEX uq_sales_submission_token (submission_token)'],
        ['sales', 'idx_sales_sale_date', 'ALTER TABLE sales ADD INDEX idx_sales_sale_date (sale_date)'],
        ['sale_items', 'idx_sale_items_stock_id', 'ALTER TABLE sale_items ADD INDEX idx_sale_items_stock_id (stock_id)'],
        ['wallet_transactions', 'uq_wallet_transactions_reference', 'ALTER TABLE wallet_transactions ADD UNIQUE INDEX uq_wallet_transactions_reference (reference_number)'],
        ['wallet_transactions', 'idx_wallet_transactions_created_at', 'ALTER TABLE wallet_transactions ADD INDEX idx_wallet_transactions_created_at (created_at)'],
        ['staff_activity_log', 'idx_staff_activity_created_at', 'ALTER TABLE staff_activity_log ADD INDEX idx_staff_activity_created_at (created_at)'],
        ['stocks', 'uq_stocks_location_batch', 'ALTER TABLE stocks ADD UNIQUE INDEX uq_stocks_location_batch (location_id, batch_number)'],
        ['stocks', 'idx_stocks_location_medication', 'ALTER TABLE stocks ADD INDEX idx_stocks_location_medication (location_id, medication_id)'],
        ['sales', 'idx_sales_location_date', 'ALTER TABLE sales ADD INDEX idx_sales_location_date (location_id, sale_date)'],
        ['suppliers', 'uq_suppliers_name', 'ALTER TABLE suppliers ADD UNIQUE INDEX uq_suppliers_name (name)'],
    ];
    foreach ($indexes as [$tableName, $indexName, $sql]) {
        if (!indexExists($pdo, $tableName, $indexName)) {
            try {
                $pdo->exec($sql);
            } catch (PDOException $e) {
                error_log('Database index migration failed for ' . $tableName . '.' . $indexName . ': ' . $e->getMessage());
            }
        }
    }

    $foreignKeys = [
        ['users', 'role_id', 'ALTER TABLE users ADD CONSTRAINT fk_users_role FOREIGN KEY (role_id) REFERENCES user_roles(id) ON DELETE SET NULL'],
        ['sale_items', 'stock_id', 'ALTER TABLE sale_items ADD CONSTRAINT fk_sale_items_stock FOREIGN KEY (stock_id) REFERENCES stocks(id) ON DELETE SET NULL'],
        ['wallet_transactions', 'performed_by', 'ALTER TABLE wallet_transactions ADD CONSTRAINT fk_wallet_transactions_user FOREIGN KEY (performed_by) REFERENCES users(id) ON DELETE SET NULL'],
        ['sales', 'customer_id', 'ALTER TABLE sales ADD CONSTRAINT fk_sales_customer FOREIGN KEY (customer_id) REFERENCES patients(id) ON DELETE SET NULL'],
        ['sales', 'staff_id', 'ALTER TABLE sales ADD CONSTRAINT fk_sales_staff FOREIGN KEY (staff_id) REFERENCES users(id) ON DELETE SET NULL'],
        ['stocks', 'location_id', 'ALTER TABLE stocks ADD CONSTRAINT fk_stocks_location FOREIGN KEY (location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT'],
        ['sales', 'location_id', 'ALTER TABLE sales ADD CONSTRAINT fk_sales_location FOREIGN KEY (location_id) REFERENCES stock_locations(id) ON DELETE RESTRICT'],
    ];
    foreach ($foreignKeys as [$tableName, $columnName, $sql]) {
        if (!foreignKeyExists($pdo, $tableName, $columnName)) {
            try {
                $pdo->exec($sql);
            } catch (PDOException $e) {
                error_log('Database foreign-key migration failed for ' . $tableName . '.' . $columnName . ': ' . $e->getMessage());
            }
        }
    }

    $defaultCategories = [
        ['Anti-infectives', 'Antibiotics and infection control medicines'],
        ['Pain Relief', 'Analgesics and anti-inflammatory medication'],
        ['Allergy Care', 'Antihistamines and related products'],
        ['Diabetes Care', 'Medication for glucose regulation and support'],
    ];

    foreach ($defaultCategories as [$name, $desc]) {
        $stmt = $pdo->prepare("INSERT INTO categories (name, description) VALUES (:name, :description) ON DUPLICATE KEY UPDATE name = name");
        $stmt->execute([':name' => $name, ':description' => $desc]);
    }

    $roleRows = [
        ['admin', 'Full administrative access to inventory, sales, staff, wallets, and reports', json_encode(['inventory', 'sales', 'staff', 'wallets', 'wallet_adjustments', 'reports', 'audit', 'credit_sales', 'discounts'])],
        ['staff', 'Limited operational access for daily dispensing, patient, and sales tasks', json_encode(['inventory', 'sales', 'patients', 'appointments'])],
        ['pharmacist', 'Pharmacy sales, inventory, patient, and appointment operations', json_encode(['inventory', 'sales', 'patients', 'appointments'])],
        ['pharmacy_technician', 'Sales, inventory, and patient operations', json_encode(['inventory', 'sales', 'patients'])],
    ];
    foreach ($roleRows as [$name, $description, $permissions]) {
        $roleStmt = $pdo->prepare('INSERT IGNORE INTO user_roles (name, description, permissions) VALUES (:name, :description, :permissions)');
        $roleStmt->execute([':name' => $name, ':description' => $description, ':permissions' => $permissions]);
    }

    $pdo->exec("UPDATE users SET role_id = (SELECT id FROM user_roles WHERE name = CASE WHEN users.role = 'admin' THEN 'admin' ELSE 'staff' END LIMIT 1) WHERE role_id IS NULL");

    $legacyCredentials = [
        'admin@pharmacy.local' => 'AdminPassword123!',
        'staff@pharmacy.local' => 'StaffPassword123!',
    ];
    $legacyUserStmt = $pdo->prepare('SELECT id, email, password_hash FROM users WHERE email = :email AND must_change_password = 0');
    $forcePasswordChange = $pdo->prepare('UPDATE users SET must_change_password = 1 WHERE id = :id');
    foreach ($legacyCredentials as $email => $password) {
        $legacyUserStmt->execute([':email' => $email]);
        $legacyUser = $legacyUserStmt->fetch();
        if ($legacyUser && password_verify($password, $legacyUser['password_hash'])) {
            $forcePasswordChange->execute([':id' => (int) $legacyUser['id']]);
        }
    }
}

function logActivity(PDO $pdo, int $userId, string $action, string $entity, string $details = '', ?int $targetId = null): void
{
    $stmt = $pdo->prepare('INSERT INTO staff_activity_log (user_id, action, entity, details, target_id) VALUES (:user_id, :action, :entity, :details, :target_id)');
    $stmt->execute([
        ':user_id' => $userId,
        ':action' => $action,
        ':entity' => $entity,
        ':details' => $details,
        ':target_id' => $targetId,
    ]);
}

function executePrepared(PDO $pdo, string $sql, array $params): PDOStatement
{
    preg_match_all('/:(\w+)/', $sql, $matches);
    $placeholderCounts = [];
    foreach ($matches[1] ?? [] as $name) {
        $placeholderCounts[$name] = ($placeholderCounts[$name] ?? 0) + 1;
    }

    foreach ($placeholderCounts as $name => $count) {
        if ($count > 1) {
            throw new InvalidArgumentException('Prepared statement uses duplicate placeholder : ' . $name . ' in SQL: ' . $sql);
        }
    }

    $expected = [];
    foreach (array_keys($placeholderCounts) as $name) {
        $expected[$name] = true;
    }

    $actual = [];
    foreach (array_keys($params) as $key) {
        $actual[ltrim((string) $key, ':')] = true;
    }

    $missing = array_diff_key($expected, $actual);
    $extra = array_diff_key($actual, $expected);
    if (!empty($missing) || !empty($extra)) {
        throw new InvalidArgumentException('Prepared statement parameter mismatch for SQL: ' . $sql . ' Missing: ' . implode(', ', array_keys($missing)) . ' Extra: ' . implode(', ', array_keys($extra)));
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt;
}

function formatCurrency(float $amount): string
{
    return '$' . number_format($amount, 2);
}

initializeDatabase($pdo);
