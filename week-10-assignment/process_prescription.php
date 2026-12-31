<?php
require_once __DIR__ . '/db_connect.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    die("Invalid request.");
}

$patient_id  = filter_input(INPUT_POST, 'patient_id', FILTER_VALIDATE_INT);
$medicine_id = filter_input(INPUT_POST, 'medicine_id', FILTER_VALIDATE_INT);
$quantity    = filter_input(INPUT_POST, 'quantity', FILTER_VALIDATE_INT);

if (!$patient_id || !$medicine_id || !$quantity || $quantity < 1) {
    die("Please provide valid patient, medicine, and quantity details.");
}

try {
    // Start one atomic database transaction.
    $pdo->beginTransaction();

    // Lock the medicine row while this transaction is processing it.
    $stmt = $pdo->prepare("
        SELECT medicine_id, medicine_name, stock_quantity
        FROM medicine
        WHERE medicine_id = ?
        FOR UPDATE
    ");
    $stmt->execute([$medicine_id]);

    $medicine = $stmt->fetch();

    if (!$medicine) {
        throw new Exception("The selected medicine was not found.");
    }

    // Check whether there is enough stock.
    if ((int)$medicine['stock_quantity'] < $quantity) {
        throw new Exception(
            "Insufficient stock. Only {$medicine['stock_quantity']} unit(s) of "
            . $medicine['medicine_name'] . " are available."
        );
    }

    // Deduct the prescribed quantity.
    $update = $pdo->prepare("
        UPDATE medicine
        SET stock_quantity = stock_quantity - ?
        WHERE medicine_id = ?
    ");
    $update->execute([$quantity, $medicine_id]);

    // Record the treatment/prescription.
    $record = $pdo->prepare("
        INSERT INTO medical_records
            (patient_id, medicine_id, quantity, treatment_note, created_at)
        VALUES
            (?, ?, ?, ?, NOW())
    ");

    $note = "Prescribed {$quantity} unit(s) of {$medicine['medicine_name']}.";

    $record->execute([
        $patient_id,
        $medicine_id,
        $quantity,
        $note
    ]);

    // All operations succeeded, so make them permanent.
    $pdo->commit();

    echo "<h3>Prescription processed successfully.</h3>";
    echo "<p>{$quantity} unit(s) of " . htmlspecialchars($medicine['medicine_name']) .
         " have been prescribed and deducted from stock.</p>";

} catch (Exception $e) {
    // If anything failed, undo the stock deduction and record insertion.
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }

    echo "<h3>Prescription not processed.</h3>";
    echo "<p>" . htmlspecialchars($e->getMessage()) . "</p>";
    echo "<p>Please check the prescription details and available stock.</p>";
}
?>
