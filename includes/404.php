<?php
// includes/404.php - Not found page
require_once __DIR__ . '/../includes/helpers.php';
startSecureSession();
$pageTitle = 'Page Not Found';
$pageDescription = 'The page you are looking for could not be found.';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= e($pageTitle) ?> | YEI Rwanda</title>
<meta name="robots" content="noindex, nofollow">
<link rel="icon" type="image/jpeg" href="<?= e(function_exists('getYeiLogoUrl') ? getYeiLogoUrl() : APP_URL . '/uploads/logo/yei-logo.jpg') ?>?v=yei2">
<link href="<?= APP_URL ?>/assets/css/main.css" rel="stylesheet">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
</head>
<body>
<div class="auth-page">
  <div class="container text-center py-5">
    <div style="font-size:5rem;color:#2E75B6;"><i class="fa-solid fa-circle-question"></i></div>
    <h1 class="mt-3">404 - Page Not Found</h1>
    <p class="lead-muted">The page you are looking for could not be found. It may have been moved or removed.</p>
    <a href="<?= APP_URL ?>" class="btn btn-navy mt-3"><i class="fa fa-house me-2"></i>Back to Home</a>
  </div>
</div>
</body>
</html>