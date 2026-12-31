<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Database Seeder & Backup Center</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
</head>
<body class="bg-light py-5">
<div class="container" style="max-width: 600px;">
    <div class="card shadow-sm border-0">
        <div class="card-header bg-dark text-white">
            <h4 class="mb-0">System Maintenance & Seeding</h4>
        </div>
        <div class="card-body p-4">

            <?php if (isset($_GET['status'])): ?>
                <?php if ($_GET['status'] === 'seeded'): ?>
                    <div class="alert alert-success">Successfully generated and inserted 1,000 dummy records!</div>
                <?php elseif ($_GET['status'] === 'backed_up'): ?>
                    <div class="alert alert-info">Database backup generated successfully!</div>
                <?php endif; ?>
            <?php elseif (isset($_GET['error'])): ?>
                <div class="alert alert-danger"><?php echo htmlspecialchars($_GET['error'], ENT_QUOTES, 'UTF-8'); ?></div>
            <?php endif; ?>

            <p class="text-muted">Use the tools below to populate test data or export your system database.</p>

            <div class="d-grid gap-3">
                <a href="seeder.php" class="btn btn-primary btn-lg">Run Data Seeder (1,000 Records)</a>
                <a href="backup.php" class="btn btn-outline-secondary btn-lg">Download Database Backup (.sql)</a>
            </div>
        </div>
    </div>
</div>
</body>
</html>

