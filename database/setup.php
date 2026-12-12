<?php
/**
 * database/setup.php - One-time setup: create super admin & seed defaults
 * Usage:  php database/setup.php   (run from CLI)  OR visit in browser
 */

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';

$cli = (PHP_SAPI === 'cli');
function say(string $msg, bool $isCli): void {
    echo $isCli ? $msg . "\n" : $msg . "<br>\n";
}
function abort(string $msg, bool $isCli): void {
    say("ERROR: " . $msg, $isCli);
    exit(1);
}

$pdo = db();

say("=== YMDEP Setup ===", $cli);

// 1. Super admin
$email = getenv('YMDEP_ADMIN_EMAIL') ?: 'admin@ymdep.rw';
$pass  = getenv('YMDEP_ADMIN_PASSWORD') ?: 'Admin@2026#YMDEP';

$stmt = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$stmt->execute([$email]);

if ($stmt->fetch()) {
    // Ensure the admin always has terms & media consent so login is never blocked.
    $pdo->prepare('UPDATE users SET terms_accepted_at = COALESCE(terms_accepted_at, NOW()), media_consent = 1, email_verified = 1, otp_verified_at = COALESCE(otp_verified_at, NOW()), is_active = 1 WHERE email = ?')
        ->execute([$email]);
    say("Super admin already exists: {$email}", $cli);
} else {
    $pdo->prepare('INSERT INTO users (role_id, first_name, last_name, email, password_hash, email_verified, otp_verified_at, terms_accepted_at, media_consent, is_active)
                   VALUES (1, ?, ?, ?, ?, 1, NOW(), NOW(), 1, 1)')
        ->execute(['System', 'Administrator', $email, password_hash($pass, PASSWORD_BCRYPT, ['cost' => 12])]);
    say("Super admin created: {$email} / {$pass}", $cli);
    say("IMPORTANT: Change this password after first login!", $cli);
}

// 2. Default community groups
$groups = [
    ['Digital Literacy Community', 'digital_literacy', 'public', 'Discuss digital skills, AI tools and freelancing.'],
    ['Mental Health Community', 'mental_health', 'public', 'A safe space to talk about wellbeing and growth.'],
    ['Financial Literacy Community', 'financial_literacy', 'public', 'Share saving tips, budgeting and investment ideas.'],
    ['Volunteers & Facilitators', 'general', 'private', 'Coordination for volunteers and facilitators.'],
    ['Announcements', 'general', 'announcement', 'Official YEI announcements channel.'],
];
$adminId = (int)$pdo->query("SELECT id FROM users WHERE email = '$email'")->fetchColumn();

$existingGroups = (int)$pdo->query('SELECT COUNT(*) FROM community_groups')->fetchColumn();
if ($existingGroups === 0) {
    $ins = $pdo->prepare('INSERT INTO community_groups (name, pillar, group_type, created_by, description) VALUES (?,?,?,?,?)');
    foreach ($groups as [$name, $pillar, $type, $desc]) {
        $ins->execute([$name, $pillar, $type, $adminId, $desc]);
        $gid = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT IGNORE INTO community_group_members (group_id, user_id, role) VALUES (?,?,?)')
            ->execute([$gid, $adminId, 'admin']);
    }
    say("Default community groups created (" . count($groups) . ").", $cli);
} else {
    say("Community groups already exist.", $cli);
}

// 3. Sample partner
$pdo->prepare("INSERT IGNORE INTO partners (name, partnership_type, is_active, sort_order) VALUES ('Ministry Partner', 'Government', 1, 1)");
say("Setup complete! Visit " . APP_URL . " to begin.", $cli);