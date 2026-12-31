<?php
require_once __DIR__ . '/auth.php';
requireRole(['admin', 'staff']);
requirePermission('inventory');
require_once __DIR__ . '/db_connect.php';

header('Content-Type: application/json; charset=utf-8');

$query = trim($_GET['query'] ?? '');
if ($query === '') {
    echo json_encode([]);
    exit();
}

try {
    $stmt = $pdo->prepare('SELECT id, name, brand, price FROM medications WHERE name LIKE :name_query OR brand LIKE :brand_query ORDER BY name ASC LIMIT 10');
    $stmt->execute([':name_query' => '%' . $query . '%', ':brand_query' => '%' . $query . '%']);
    echo json_encode($stmt->fetchAll());
} catch (Throwable $e) {
    error_log('Medication search failed: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['error' => 'The medication search is temporarily unavailable.']);
}
