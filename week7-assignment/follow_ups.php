<?php
$follow_up_name = 'O\'Reilly <script>alert(1)</script>';
$follow_up_note = 'Patient needs a follow-up visit next week.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Follow Ups</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="container mt-5">
    <h2>Follow Up Details</h2>

    <div class="card">
        <div class="card-body">
            <p><strong>Patient:</strong> <?php echo htmlspecialchars($follow_up_name, ENT_QUOTES, 'UTF-8'); ?></p>
            <p><strong>Note:</strong> <?php echo htmlspecialchars($follow_up_note, ENT_QUOTES, 'UTF-8'); ?></p>
        </div>
    </div>
</body>
</html>
