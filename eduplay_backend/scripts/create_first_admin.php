<?php
declare(strict_types=1);

/**
 * Secure CLI-only script to bootstrap the first Super Admin account.
 * Usage: php scripts/create_first_admin.php admin@yourdomain.com "StrongPassword123!" "Platform Admin"
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script may only be executed from CLI.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/vendor/autoload.php';

use EduPlay\Auth;
use EduPlay\Database;
use EduPlay\Env;
use EduPlay\Security;

Env::load(dirname(__DIR__) . '/.env');

$email = strtolower(trim((string)($argv[1] ?? Env::get('BOOTSTRAP_ADMIN_EMAIL', ''))));
$password = (string)($argv[2] ?? Env::get('BOOTSTRAP_ADMIN_PASSWORD', ''));
$name = trim((string)($argv[3] ?? 'Super Admin'));

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 12) {
    fwrite(STDERR, "Usage: php scripts/create_first_admin.php <valid-email> <password-min-12-chars> [display-name]\n");
    exit(1);
}

$pdo = Database::pdo();
$existing = $pdo->prepare('SELECT id FROM users WHERE email = ?');
$existing->execute([$email]);
if ($existing->fetchColumn()) {
    fwrite(STDERR, "User with email {$email} already exists.\n");
    exit(1);
}

$now = Database::nowSql();
$pdo->beginTransaction();
try {
    $uStmt = $pdo->prepare(
        "INSERT INTO users (email, password_hash, role_type, status, is_minor, email_verified_at, welcome_reward_granted, created_at, updated_at)
         VALUES (?, ?, 'admin', 'active', 0, ?, 1, ?, ?)"
    );
    $uStmt->execute([$email, Security::hashPassword($password), $now, $now, $now]);
    $userId = (int)$pdo->lastInsertId();

    $alias = 'ADM-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
    $pdo->prepare('INSERT INTO profiles (user_id, display_name, alias_code, avatar_id, theme_id, preferred_lang, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
        ->execute([$userId, $name, $alias, 'scholar-owl', 'royal-indigo', 'en', $now]);

    // Assign Super Admin role (id = 1)
    $pdo->prepare('INSERT INTO user_roles (user_id, role_id, assigned_by, assigned_at) VALUES (?, 1, ?, ?)')->execute([$userId, $userId, $now]);

    Auth::logAudit($userId, 'admin.bootstrap_created', 'user', (string)$userId);
    $pdo->commit();
    echo "Super Admin created successfully (User ID: {$userId}). Enable 2FA immediately on first login.\n";
} catch (\Throwable $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Failed: " . $e->getMessage() . "\n");
    exit(1);
}
