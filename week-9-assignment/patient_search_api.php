<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/db_connect.php';

try {
    $term = trim($_GET['term'] ?? '');

    if ($term === '') {
        echo json_encode([]);
        exit;
    }

    $sql = "
        SELECT
            id,
            full_name,
            student_id,
            date_of_birth
        FROM patients
        WHERE full_name LIKE :name_term
           OR student_id LIKE :id_term
        ORDER BY full_name ASC
        LIMIT 50
    ";

    $stmt = $pdo->prepare($sql);

    $searchTerm = '%' . $term . '%';

    $stmt->execute([
        'name_term' => $searchTerm,
        'id_term' => $searchTerm,
    ]);

    $patients = $stmt->fetchAll();

    echo json_encode(
        $patients,
        JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );

} catch (Throwable $e) {
    error_log('Patient search API error: ' . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        'error' => 'Unable to search patient records at this time.'
    ]);
}