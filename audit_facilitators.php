<?php
// audit_facilitators.php - Audit existing facilitator accounts
require 'config/config.php';
require 'config/database.php';
$pdo = db();

$stmt = $pdo->query('SELECT u.id, u.first_name, u.last_name, u.email, u.role_id, u.department_id, u.facilitator_field_id, u.approval_status, r.slug AS role_slug 
                       FROM users u 
                       JOIN roles r ON u.role_id = r.id 
                       WHERE r.slug = "facilitator"');
$facilitators = $stmt->fetchAll();

echo 'Total facilitators: ' . count($facilitators) . "\n\n";

foreach ($facilitators as $f) {
    $deptId = $f['department_id'];
    $facDeptId = $f['facilitator_field_id'];
    $status = $f['approval_status'];
    $hasDept = $deptId ? 'YES (id=' . $deptId . ')' : 'NO';
    $hasFacDept = $facDeptId ? 'YES (id=' . $facDeptId . ')' : 'NO';
    echo 'ID=' . $f['id'] . ' Name=' . $f['first_name'] . ' ' . $f['last_name'] . ' Email=' . $f['email'] . '
department_id=' . $hasDept . ' facilitator_field_id=' . $hasFacDept . ' approval_status=' . $status . "\n";
}

// Also check all users with role_id=4 (facilitator) regardless of slug
echo "\n\n---\n\nAll users with role_id=4:\n";
$stmt2 = $pdo->query('SELECT u.id, u.first_name, u.last_name, u.email, u.department_id, u.facilitator_field_id, u.approval_status FROM users u WHERE u.role_id = 4');
$all4 = $stmt2->fetchAll();
echo 'Total users with role_id=4: ' . count($all4) . "\n";
foreach ($all4 as $f) {
    $deptId = $f['department_id'];
    $facDeptId = $f['facilitator_field_id'];
    $status = $f['approval_status'];
    $hasDept = $deptId ? 'YES (id=' . $deptId . ')' : 'NO';
    $hasFacDept = $facDeptId ? 'YES (id=' . $facDeptId . ')' : 'NO';
    echo 'ID=' . $f['id'] . ' Name=' . $f['first_name'] . ' ' . $f['last_name'] . ' Email=' . $f['email'] . '
department_id=' . $hasDept . ' facilitator_field_id=' . $hasFacDept . ' approval_status=' . $status . "\n";
}