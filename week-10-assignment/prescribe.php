<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Clinic Prescription</title>
    <style>
        body {
            font-family: Arial, sans-serif;
            max-width: 520px;
            margin: 50px auto;
            padding: 25px;
            background: #f5f7fa;
        }
        form {
            background: white;
            padding: 25px;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0,0,0,.08);
        }
        label {
            display: block;
            margin-top: 15px;
            font-weight: bold;
        }
        input, button {
            width: 100%;
            box-sizing: border-box;
            padding: 10px;
            margin-top: 6px;
        }
        button {
            margin-top: 20px;
            cursor: pointer;
        }
    </style>
</head>
<body>

<form action="process_prescription.php" method="POST">
    <h2>Clinic Prescription</h2>

    <label for="patient_id">Patient ID</label>
    <input type="number" name="patient_id" id="patient_id" required min="1">

    <label for="medicine_id">Medicine ID</label>
    <input type="number" name="medicine_id" id="medicine_id" required min="1">

    <label for="quantity">Quantity</label>
    <input type="number" name="quantity" id="quantity" required min="1">

    <button type="submit">Process Prescription</button>
</form>

</body>
</html>
