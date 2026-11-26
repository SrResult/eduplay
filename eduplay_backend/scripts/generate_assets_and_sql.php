<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/database/seeds/003_demo_data.php';

use EduPlay\Database;
use EduPlay\Seeds\DemoSeeder;

// 1. Generate valid 192x192 and 512x512 PNG icons for Chrome/Android PWA installability
function makePng(int $size, string $outFile): void
{
    $raw = '';
    $cx = $size / 2;
    $cy = $size / 2;
    $rOuter = $size * 0.42;
    $rInner = $size * 0.22;
    for ($y = 0; $y < $size; $y++) {
        $raw .= "\x00";
        for ($x = 0; $x < $size; $x++) {
            $dx = $x - $cx;
            $dy = $y - $cy;
            $dist = sqrt($dx * $dx + $dy * $dy);
            if ($dist < $rInner) {
                $raw .= "\xF5\xB9\x42\xFF"; // #F5B942 Gold
            } elseif ($dist < $rOuter) {
                $raw .= "\xFF\xFF\xFF\xFF"; // White ring
            } else {
                $raw .= "\x71\x54\xE8\xFF"; // #7154E8 Brand Purple
            }
        }
    }
    $ihdr = pack('NNCCCCC', $size, $size, 8, 6, 0, 0, 0);
    $idat = gzcompress($raw, 9);
    $chunk = static fn(string $t, string $d): string => pack('N', strlen($d)) . $t . $d . pack('N', crc32($t . $d));
    $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr) . $chunk('IDAT', $idat) . $chunk('IEND', '');
    file_put_contents($outFile, $png);
}

$iconsDir = dirname(__DIR__, 2) . '/frontend/public/icons';
makePng(192, $iconsDir . '/icon-192.png');
makePng(512, $iconsDir . '/icon-512.png');
echo "Generated PNG icons.\n";

// 2. Generate MySQL-compatible 003_demo_data.sql for direct phpMyAdmin import
$mysqlSchema = (string)file_get_contents(dirname(__DIR__) . '/database/migrations/001_initial_schema.sql');
$sqliteSchema = preg_replace('/SET NAMES.*?;\s*/i', '', $mysqlSchema);
$sqliteSchema = preg_replace('/SET time_zone.*?;\s*/i', '', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/ENGINE=InnoDB.*?;/i', ';', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/INT UNSIGNED AUTO_INCREMENT PRIMARY KEY/i', 'INTEGER PRIMARY KEY AUTOINCREMENT', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/TINYINT UNSIGNED/i', 'INTEGER', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/SMALLINT UNSIGNED/i', 'INTEGER', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/INT UNSIGNED/i', 'INTEGER', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/BIGINT UNSIGNED/i', 'INTEGER', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/ENUM\([^)]+\)/i', 'TEXT', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/ON UPDATE CURRENT_TIMESTAMP/i', '', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/,\s*INDEX\s+[a-zA-Z0-9_]+\s*\([^)]+\)/i', '', (string)$sqliteSchema);
$sqliteSchema = preg_replace('/,\s*UNIQUE KEY\s+[a-zA-Z0-9_]+\s*\(([^)]+)\)/i', ', UNIQUE($1)', (string)$sqliteSchema);

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON;');
Database::connect($pdo, 'sqlite');

foreach (array_filter(array_map('trim', explode(';', (string)$sqliteSchema))) as $stmt) {
    if ($stmt !== '') {
        $pdo->exec($stmt);
    }
}
$pdo->exec(str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', (string)file_get_contents(dirname(__DIR__) . '/database/seeds/001_roles_permissions.sql')));
$pdo->exec(str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', (string)file_get_contents(dirname(__DIR__) . '/database/seeds/002_subjects_stages.sql')));
DemoSeeder::run($pdo);

$sqlVal = static function (PDO $pdo, mixed $v): string {
    if ($v === null) {
        return 'NULL';
    }
    if (is_int($v) || is_float($v)) {
        return (string)$v;
    }
    return "'" . str_replace(["\\", "'", "\r", "\n"], ["\\\\", "''", "\\r", "\\n"], (string)$v) . "'";
};

$tables = ['ngo_profiles', 'cosmetic_items', 'achievements', 'legal_documents', 'questions', 'question_options'];
$out = "-- Seed 003: Demo NGO Profile, Cosmetics, Achievements, 13 Legal Templates & Demo Questions (is_demo = 1)\n";
$out .= "SET NAMES utf8mb4;\n\n";

foreach ($tables as $tbl) {
    $rows = $pdo->query("SELECT * FROM {$tbl}")->fetchAll();
    if ($rows === []) {
        continue;
    }
    $cols = array_keys($rows[0]);
    $colList = implode(', ', $cols);
    foreach ($rows as $r) {
        $vals = array_map(static fn($c) => $sqlVal($pdo, $r[$c]), $cols);
        $out .= "INSERT IGNORE INTO {$tbl} ({$colList}) VALUES (" . implode(', ', $vals) . ");\n";
    }
    $out .= "\n";
}

$sqlPath = dirname(__DIR__) . '/database/seeds/003_demo_data.sql';
file_put_contents($sqlPath, $out);
echo "Generated 003_demo_data.sql (" . strlen($out) . " bytes).\n";

// 3. Generate 004_admin_user.sql for onlinesu01@gmail.com (Password: Home@#$9090)
$adminEmail = 'onlinesu01@gmail.com';
$adminPass  = 'Home@#$9090';
$adminHash  = \EduPlay\Security::hashPassword($adminPass);
$adminSql = "-- Seed 004: Initial Super Admin User (onlinesu01@gmail.com)\n";
$adminSql .= "-- To change password via SQL later, generate a new bcrypt/argon2id hash or use Password Reset.\n";
$adminSql .= "INSERT INTO users (email, password_hash, role_type, status, is_minor, email_verified_at, welcome_reward_granted, created_at, updated_at)\n";
$adminSql .= "VALUES ('{$adminEmail}', " . $sqlVal($pdo, $adminHash) . ", 'admin', 'active', 0, UTC_TIMESTAMP(), 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())\n";
$adminSql .= "ON DUPLICATE KEY UPDATE password_hash = VALUES(password_hash), role_type = 'admin', status = 'active', updated_at = UTC_TIMESTAMP();\n\n";
$adminSql .= "INSERT IGNORE INTO profiles (user_id, display_name, alias_code, avatar_id, theme_id, preferred_lang, updated_at)\n";
$adminSql .= "SELECT id, 'Platform Admin', 'ADM-MAIN', 'scholar-owl', 'royal-indigo', 'en', UTC_TIMESTAMP() FROM users WHERE email = '{$adminEmail}';\n\n";
$adminSql .= "INSERT IGNORE INTO user_roles (user_id, role_id, assigned_by, assigned_at)\n";
$adminSql .= "SELECT id, 1, id, UTC_TIMESTAMP() FROM users WHERE email = '{$adminEmail}';\n";

$adminSqlPath = dirname(__DIR__) . '/database/seeds/004_admin_user.sql';
file_put_contents($adminSqlPath, $adminSql);
echo "Generated 004_admin_user.sql.\n";

// 4. Combine into single-file eduplay_complete.sql for easy phpMyAdmin import
$combined  = "-- EduPlay Complete Database Setup (Schema + Roles + 50 Stages + Demo Content + Admin User)\n";
$combined .= "-- Import this single file into an empty MySQL/MariaDB database in phpMyAdmin.\n\n";
$combined .= file_get_contents(dirname(__DIR__) . '/database/migrations/001_initial_schema.sql') . "\n\n";
$combined .= file_get_contents(dirname(__DIR__) . '/database/seeds/001_roles_permissions.sql') . "\n\n";
$combined .= file_get_contents(dirname(__DIR__) . '/database/seeds/002_subjects_stages.sql') . "\n\n";
$combined .= $out . "\n\n";
$combined .= $adminSql . "\n";

file_put_contents(dirname(__DIR__) . '/database/eduplay_complete.sql', $combined);
echo "Generated eduplay_complete.sql (" . strlen($combined) . " bytes).\n";
