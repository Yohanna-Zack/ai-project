PHP
<?php
require_once 'db_connect.php';

try {
    // Increase script execution time limit for bulk inserts
    set_time_limit(60);

    $pdo->beginTransaction();

    $sql = "INSERT INTO medications (category_id, name, brand, price) VALUES (:cat_id, :name, :brand, :price)";
    $stmt = $pdo->prepare($sql);

    $categories = [1, 2, 3]; // Assuming categories exist
    $drug_names = ['Paracetamol', 'Ibuprofen', 'Amoxicillin', 'Aspirin', 'Ciprofloxacin', 'Metformin', 'Omeprazole', 'Cetirizine'];
    $brands = ['Pfizer', 'Novartis', 'Roche', 'GSK', 'Generic Lab', 'Sanofi'];

    // Loop to generate 1,000 mock records
    for ($i = 1; $i <= 1000; $i++) {
        $random_name = $drug_names[array_rand($drug_names)] . ' ' . $i;
        $random_brand = $brands[array_rand($brands)];
        $random_cat = $categories[array_rand($categories)];
        $random_price = rand(500, 25000) / 100; // Random price between $5.00 and $250.00

        $stmt->execute([
            ':cat_id' => $random_cat,
            ':name'   => $random_name,
            ':brand'  => $random_brand,
            ':price'  => $random_price
        ]);
    }

    $pdo->commit();
    header("Location: index.php?status=seeded");
    exit();

} catch (Exception $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header("Location: index.php?error=" . urlencode("Seeding failed: " . $e->getMessage()));
    exit();
}


