<?php
require_once __DIR__ . '/auth.php';
requireLogin();

header('Location: ' . (($_SESSION['role'] ?? 'staff') === 'admin' ? 'admin_dashboard.php' : 'staff_dashboard.php'));
exit();
