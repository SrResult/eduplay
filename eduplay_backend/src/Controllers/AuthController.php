<?php
declare(strict_types=1);

namespace EduPlay\Controllers;

use EduPlay\Auth;
use EduPlay\Database;
use EduPlay\Env;
use EduPlay\Response;
use EduPlay\Router;
use EduPlay\Security;
use EduPlay\TokenEngine;
use PDO;

final class AuthController
{
    public static function register(): void
    {
        $ipKey = 'reg_' . Security::clientIpHash();
        if (!Security::checkRateLimit($ipKey, 10, 3600)) {
            Response::error('Too many registration attempts. Please try again later.', 429, 'RATE_LIMITED');
        }

        $body = Router::jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $password = (string)($body['password'] ?? '');
        $displayName = Security::sanitizeText((string)($body['display_name'] ?? ''), 60);
        $dob = trim((string)($body['date_of_birth'] ?? ''));
        $stateCode = Security::sanitizeText((string)($body['state_code'] ?? 'IN'), 10);

        $acceptTerms = (bool)($body['accept_terms'] ?? false);
        $acceptPrivacy = (bool)($body['accept_privacy'] ?? false);
        $acceptChildrenPrivacy = (bool)($body['accept_children_privacy'] ?? false);
        $optMarketing = (bool)($body['consent_marketing'] ?? false);
        $optAnalytics = (bool)($body['consent_analytics'] ?? false);

        $errors = [];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = 'Please enter a valid email address.';
        }
        if (strlen($password) < 8) {
            $errors['password'] = 'Password must be at least 8 characters long.';
        }
        if ($displayName === '' || mb_strlen($displayName) < 2) {
            $errors['display_name'] = 'Display name must be at least 2 characters.';
        }
        if (!$acceptTerms || !$acceptPrivacy || !$acceptChildrenPrivacy) {
            $errors['consents'] = 'Mandatory service, privacy, and children\'s privacy acknowledgments are required.';
        }

        // Age screening
        $dobTs = strtotime($dob);
        if ($dob === '' || $dobTs === false || $dobTs > time()) {
            $errors['date_of_birth'] = 'Please enter a valid date of birth for age screening.';
        }

        $ageYears = $dobTs ? (int)floor((time() - $dobTs) / (365.25 * 86400)) : 0;
        $isMinor = $ageYears < 18;

        $guardianName = Security::sanitizeText((string)($body['guardian_name'] ?? ''), 150);
        $guardianEmail = strtolower(trim((string)($body['guardian_email'] ?? '')));
        $guardianRel = Security::sanitizeText((string)($body['guardian_relationship'] ?? 'parent'), 50);

        if ($isMinor) {
            if ($guardianName === '') {
                $errors['guardian_name'] = 'Parent or guardian full name is required for students under 18.';
            }
            if (!filter_var($guardianEmail, FILTER_VALIDATE_EMAIL)) {
                $errors['guardian_email'] = 'Valid parent or guardian email is required for students under 18.';
            }
            if ($guardianEmail === $email) {
                $errors['guardian_email'] = 'Guardian email must be different from the student email.';
            }
        }

        if ($errors !== []) {
            Response::error('Please correct the highlighted registration fields.', 422, 'VALIDATION_ERROR', $errors);
        }

        $pdo = Database::pdo();
        $dupStmt = $pdo->prepare('SELECT id FROM users WHERE email = ? LIMIT 1');
        $dupStmt->execute([$email]);
        if ($dupStmt->fetchColumn()) {
            Response::error('An account with this email already exists.', 409, 'EMAIL_EXISTS');
        }

        $emailToken = Security::randomToken(24);
        $guardianToken = $isMinor ? Security::randomToken(24) : null;
        $aliasCode = 'SCH-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $now = Database::nowSql();

        $result = Database::transaction(function (PDO $pdo) use (
            $email, $password, $dob, $isMinor, $emailToken, $guardianToken,
            $displayName, $aliasCode, $stateCode, $guardianName, $guardianEmail, $guardianRel,
            $optMarketing, $optAnalytics, $now
        ): array {
            $status = 'pending_verification';
            $uStmt = $pdo->prepare(
                'INSERT INTO users (email, password_hash, role_type, status, date_of_birth, is_minor, email_verification_token_hash, registration_ip_hash, welcome_reward_granted, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0, ?, ?)'
            );
            $uStmt->execute([
                $email,
                Security::hashPassword($password),
                'student',
                $status,
                $dob,
                $isMinor ? 1 : 0,
                Security::hashToken($emailToken),
                Security::clientIpHash(),
                $now,
                $now,
            ]);
            $userId = (int)$pdo->lastInsertId();

            $pStmt = $pdo->prepare(
                'INSERT INTO profiles (user_id, display_name, alias_code, avatar_id, theme_id, state_code, preferred_lang, level, total_xp, stages_completed, daily_streak, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, 0, 0, 0, ?)'
            );
            $pStmt->execute([$userId, $displayName, $aliasCode, 'scholar-owl', 'royal-indigo', $stateCode, 'en', $now]);

            TokenEngine::ensureAccount($userId);

            $guardianId = null;
            if ($isMinor && $guardianToken !== null) {
                $gStmt = $pdo->prepare(
                    'INSERT INTO guardians (student_user_id, full_name, email, relationship, verification_status, consent_token_hash, created_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?)'
                );
                $gStmt->execute([
                    $userId,
                    $guardianName,
                    $guardianEmail,
                    $guardianRel,
                    'pending',
                    Security::hashToken($guardianToken),
                    $now,
                ]);
                $guardianId = (int)$pdo->lastInsertId();
            }

            // Record separate mandatory & optional consents
            $consents = [
                ['terms', true],
                ['privacy', true],
                ['children_privacy', true],
                ['marketing', $optMarketing],
                ['analytics', $optAnalytics],
            ];
            $cStmt = $pdo->prepare(
                'INSERT INTO consent_records (user_id, guardian_id, consent_type, policy_version, granted, ip_hash, user_agent_hash, granted_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            foreach ($consents as [$cType, $granted]) {
                $cStmt->execute([
                    $userId,
                    $guardianId,
                    $cType,
                    '1.0',
                    $granted ? 1 : 0,
                    Security::clientIpHash(),
                    Security::userAgentHash(),
                    $now,
                ]);
            }

            return ['user_id' => $userId, 'status' => $status, 'alias_code' => $aliasCode];
        });

        Auth::logAudit($result['user_id'], 'auth.register', 'user', (string)$result['user_id'], [
            'is_minor' => $isMinor,
        ]);

        // In production SMTP sends these; in dev/demo mode we also return verification hints if APP_DEBUG=true
        $response = [
            'user_id' => $result['user_id'],
            'status' => $result['status'],
            'is_minor' => $isMinor,
            'alias_code' => $result['alias_code'],
            'message' => $isMinor
                ? 'Registration received. Please verify your email and have your parent/guardian approve consent before activation.'
                : 'Registration received. Please verify your email to activate your account and claim your 50 welcome learning tokens.',
        ];
        if (Env::bool('APP_DEBUG', false)) {
            $response['debug_email_token'] = $emailToken;
            if ($guardianToken !== null) {
                $response['debug_guardian_token'] = $guardianToken;
            }
        }

        Response::ok($response, [], 201);
    }

    public static function verifyEmail(): void
    {
        $body = Router::jsonBody();
        $token = trim((string)($body['token'] ?? $_GET['token'] ?? ''));
        if ($token === '') {
            Response::error('Verification token is required.', 400, 'TOKEN_REQUIRED');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, status, is_minor FROM users WHERE email_verification_token_hash = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([Security::hashToken($token)]);
        $user = $stmt->fetch();
        if (!$user) {
            Response::error('Invalid or expired verification token.', 400, 'INVALID_TOKEN');
        }

        $userId = (int)$user['id'];
        $isMinor = (int)$user['is_minor'] === 1;
        $now = Database::nowSql();

        // Check if minor already has verified guardian consent
        $newStatus = 'active';
        if ($isMinor) {
            $gStmt = $pdo->prepare("SELECT verification_status FROM guardians WHERE student_user_id = ? AND verification_status = 'verified' LIMIT 1");
            $gStmt->execute([$userId]);
            if (!$gStmt->fetchColumn()) {
                $newStatus = 'pending_consent';
            }
        }

        $upd = $pdo->prepare('UPDATE users SET email_verified_at = ?, email_verification_token_hash = NULL, status = ?, updated_at = ? WHERE id = ?');
        $upd->execute([$now, $newStatus, $now, $userId]);

        $bonusGranted = false;
        if ($newStatus === 'active') {
            $bonusGranted = TokenEngine::grantRegistrationBonus($userId);
        }

        Response::ok([
            'status' => $newStatus,
            'welcome_bonus_granted' => $bonusGranted,
            'message' => $newStatus === 'active'
                ? 'Email verified! Your account is active and 50 welcome learning tokens have been credited.'
                : 'Email verified! Awaiting parent/guardian consent verification to activate your account.',
        ]);
    }

    public static function verifyGuardianConsent(): void
    {
        $body = Router::jsonBody();
        $token = trim((string)($body['token'] ?? $_GET['token'] ?? ''));
        $approved = (bool)($body['approved'] ?? true);

        if ($token === '') {
            Response::error('Guardian consent token is required.', 400, 'TOKEN_REQUIRED');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT g.id AS guardian_id, g.student_user_id, u.email_verified_at, u.status
             FROM guardians g
             JOIN users u ON u.id = g.student_user_id
             WHERE g.consent_token_hash = ? AND u.deleted_at IS NULL
             LIMIT 1'
        );
        $stmt->execute([Security::hashToken($token)]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Invalid or expired guardian consent token.', 400, 'INVALID_TOKEN');
        }

        $now = Database::nowSql();
        $studentId = (int)$row['student_user_id'];
        $guardianId = (int)$row['guardian_id'];

        if (!$approved) {
            $pdo->prepare("UPDATE guardians SET verification_status = 'revoked', consent_token_hash = NULL WHERE id = ?")->execute([$guardianId]);
            $pdo->prepare("UPDATE users SET status = 'suspended', updated_at = ? WHERE id = ?")->execute([$now, $studentId]);
            Response::ok(['status' => 'revoked', 'message' => 'Parental consent declined. Child account will remain inactive.']);
        }

        $pdo->prepare("UPDATE guardians SET verification_status = 'verified', consent_verified_at = ?, consent_token_hash = NULL WHERE id = ?")
            ->execute([$now, $guardianId]);

        $pdo->prepare(
            'INSERT INTO consent_records (user_id, guardian_id, consent_type, policy_version, granted, ip_hash, user_agent_hash, granted_at)
             VALUES (?, ?, ?, ?, 1, ?, ?, ?)'
        )->execute([$studentId, $guardianId, 'parental_consent', '1.0', Security::clientIpHash(), Security::userAgentHash(), $now]);

        $activated = false;
        $bonusGranted = false;
        if ($row['email_verified_at'] !== null) {
            $pdo->prepare("UPDATE users SET status = 'active', updated_at = ? WHERE id = ?")->execute([$now, $studentId]);
            $activated = true;
            $bonusGranted = TokenEngine::grantRegistrationBonus($studentId);
        }

        Auth::logAudit($studentId, 'auth.guardian_consent_verified', 'guardian', (string)$guardianId);

        Response::ok([
            'guardian_verified' => true,
            'account_activated' => $activated,
            'welcome_bonus_granted' => $bonusGranted,
            'message' => $activated
                ? 'Guardian consent verified and student account activated with 50 welcome learning tokens!'
                : 'Guardian consent verified. Account will activate as soon as the student verifies their email.',
        ]);
    }

    public static function login(): void
    {
        $ipKey = 'login_' . Security::clientIpHash();
        if (!Security::checkRateLimit($ipKey, 15, 300)) {
            Response::error('Too many login attempts. Please wait a few minutes.', 429, 'RATE_LIMITED');
        }

        $body = Router::jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        $password = (string)($body['password'] ?? '');
        $totpCode = trim((string)($body['totp_code'] ?? ''));

        if ($email === '' || $password === '') {
            Response::error('Email and password are required.', 400, 'MISSING_CREDENTIALS');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if (!$user || !Security::verifyPassword($password, (string)$user['password_hash'])) {
            Auth::logSecurityEvent($user ? (int)$user['id'] : null, 'login_failed', 'warning', ['email_hash' => Security::hashIdentifier($email)]);
            Response::error('Invalid email or password.', 401, 'INVALID_CREDENTIALS');
        }

        if ($user['status'] === 'suspended') {
            Response::error('This account has been suspended. Please contact support.', 403, 'ACCOUNT_SUSPENDED');
        }

        if ($user['status'] === 'pending_verification') {
            Response::error('Please verify your email address before signing in.', 403, 'EMAIL_NOT_VERIFIED');
        }

        if ($user['status'] === 'pending_consent') {
            Response::error('Parent or guardian consent verification is still pending for this account.', 403, 'PARENTAL_CONSENT_PENDING');
        }

        $userId = (int)$user['id'];
        $twoFactorVerified = true;

        if ($user['role_type'] === 'admin') {
            $tfaStmt = $pdo->prepare('SELECT totp_secret_encrypted, enabled FROM admin_2fa WHERE user_id = ?');
            $tfaStmt->execute([$userId]);
            $tfa = $tfaStmt->fetch();
            if ($tfa && (int)$tfa['enabled'] === 1) {
                $twoFactorVerified = false;
                if ($totpCode === '') {
                    Response::error('Two-factor authentication code is required for administrator login.', 401, 'TWO_FACTOR_REQUIRED');
                }
                $secret = Security::decrypt((string)$tfa['totp_secret_encrypted']);
                if (!Security::verifyTotp($secret, $totpCode)) {
                    Auth::logSecurityEvent($userId, 'admin_2fa_failed', 'warning');
                    Response::error('Invalid two-factor authentication code.', 401, 'INVALID_2FA_CODE');
                }
                $twoFactorVerified = true;
            }
        }

        $session = Auth::createSession($userId, $twoFactorVerified);
        Auth::logAudit($userId, 'auth.login', 'user', (string)$userId);

        Response::ok([
            'csrf_token' => $session['csrf_token'],
            'token' => $session['token'],
            'user' => self::buildUserPayload($userId),
        ]);
    }

    public static function logout(): void
    {
        $session = Auth::currentSession();
        if ($session) {
            Auth::destroySession((string)$session['session_id']);
        }
        Response::ok(['logged_out' => true]);
    }

    public static function me(): void
    {
        $session = Auth::requireUser(true);
        Response::ok([
            'csrf_token' => $session['csrf_token'],
            'user' => self::buildUserPayload((int)$session['user_id']),
        ]);
    }

    public static function requestPasswordReset(): void
    {
        if (!Security::checkRateLimit('pwreset_' . Security::clientIpHash(), 5, 900)) {
            Response::error('Too many password reset requests. Please try again later.', 429, 'RATE_LIMITED');
        }
        $body = Router::jsonBody();
        $email = strtolower(trim((string)($body['email'] ?? '')));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            Response::error('Please provide a valid email address.', 422, 'INVALID_EMAIL');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id FROM users WHERE email = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([$email]);
        $userId = $stmt->fetchColumn();

        $debugToken = null;
        if ($userId) {
            $token = Security::randomToken(24);
            $expires = gmdate('Y-m-d H:i:s', time() + 3600);
            $pdo->prepare('UPDATE users SET password_reset_token_hash = ?, password_reset_expires_at = ? WHERE id = ?')
                ->execute([Security::hashToken($token), $expires, $userId]);
            Auth::logAudit((int)$userId, 'auth.password_reset_requested');
            if (Env::bool('APP_DEBUG', false)) {
                $debugToken = $token;
            }
        }

        $data = ['message' => 'If an account matches that email, password reset instructions have been issued.'];
        if ($debugToken !== null) {
            $data['debug_reset_token'] = $debugToken;
        }
        Response::ok($data);
    }

    public static function confirmPasswordReset(): void
    {
        $body = Router::jsonBody();
        $token = trim((string)($body['token'] ?? ''));
        $newPass = (string)($body['password'] ?? '');
        if ($token === '' || strlen($newPass) < 8) {
            Response::error('Valid reset token and a new password (min 8 chars) are required.', 422, 'VALIDATION_ERROR');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id, password_reset_expires_at FROM users WHERE password_reset_token_hash = ? AND deleted_at IS NULL LIMIT 1');
        $stmt->execute([Security::hashToken($token)]);
        $user = $stmt->fetch();

        if (!$user || strtotime((string)$user['password_reset_expires_at'] . ' UTC') < time()) {
            Response::error('Reset token is invalid or has expired.', 400, 'INVALID_TOKEN');
        }

        $pdo->prepare('UPDATE users SET password_hash = ?, password_reset_token_hash = NULL, password_reset_expires_at = NULL WHERE id = ?')
            ->execute([Security::hashPassword($newPass), $user['id']]);
        // Revoke active sessions
        $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$user['id']]);
        Auth::logAudit((int)$user['id'], 'auth.password_reset_completed');

        Response::ok(['message' => 'Password updated successfully. Please sign in with your new password.']);
    }

    public static function updateConsents(): void
    {
        $session = Auth::requireUser(true);
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();
        $now = Database::nowSql();

        $allowedOptional = ['marketing', 'analytics', 'cookies'];
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO consent_records (user_id, consent_type, policy_version, granted, ip_hash, user_agent_hash, granted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($allowedOptional as $type) {
            if (array_key_exists($type, $body)) {
                $stmt->execute([
                    $userId,
                    $type,
                    '1.0',
                    (bool)$body[$type] ? 1 : 0,
                    Security::clientIpHash(),
                    Security::userAgentHash(),
                    $now,
                ]);
            }
        }

        Response::ok(['updated' => true]);
    }

    public static function deleteAccount(): void
    {
        $session = Auth::requireUser(true);
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();
        $password = (string)($body['password'] ?? '');

        $pdo = Database::pdo();
        $uStmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = ?');
        $uStmt->execute([$userId]);
        $hash = (string)$uStmt->fetchColumn();

        if (!Security::verifyPassword($password, $hash)) {
            Response::error('Password confirmation failed.', 403, 'INVALID_PASSWORD');
        }

        $now = Database::nowSql();
        $anonEmail = 'deleted_' . $userId . '_' . bin2hex(random_bytes(4)) . '@deleted.eduplay.local';

        Database::transaction(function (PDO $pdo) use ($userId, $anonEmail, $now): void {
            $pdo->prepare("UPDATE users SET email = ?, password_hash = 'DELETED', status = 'deleted', deleted_at = ? WHERE id = ?")
                ->execute([$anonEmail, $now, $userId]);
            $pdo->prepare("UPDATE profiles SET display_name = 'Deleted Learner', state_code = NULL WHERE user_id = ?")
                ->execute([$userId]);
            $pdo->prepare('DELETE FROM sessions WHERE user_id = ?')->execute([$userId]);
            $pdo->prepare("INSERT INTO privacy_requests (user_id, request_type, status, notes, created_at, completed_at) VALUES (?, 'deletion', 'completed', 'Self-service account deletion', ?, ?)")
                ->execute([$userId, $now, $now]);
        });

        Auth::setSessionCookie('', 0);
        Auth::logAudit($userId, 'auth.account_deleted', 'user', (string)$userId);
        Response::ok(['deleted' => true, 'message' => 'Your account has been permanently deleted and personal data anonymized.']);
    }

    /**
     * @return array<string, mixed>
     */
    public static function buildUserPayload(int $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT u.id, u.email, u.role_type, u.status, u.is_minor, u.welcome_reward_granted, u.created_at,
                    p.display_name, p.alias_code, p.avatar_id, p.theme_id, p.state_code, p.preferred_lang,
                    p.accessibility_prefs_json, p.level, p.total_xp, p.stages_completed, p.daily_streak
             FROM users u
             LEFT JOIN profiles p ON p.user_id = u.id
             WHERE u.id = ?'
        );
        $stmt->execute([$userId]);
        $row = $stmt->fetch();
        if (!$row) {
            return [];
        }

        $balanceMicro = TokenEngine::getBalanceMicro($userId);
        $perms = $row['role_type'] === 'admin' ? Auth::getAdminPermissions($userId) : [];

        return [
            'id' => (int)$row['id'],
            'email' => $row['email'],
            'role_type' => $row['role_type'],
            'status' => $row['status'],
            'is_minor' => (int)$row['is_minor'] === 1,
            'display_name' => $row['display_name'] ?? 'Learner',
            'alias_code' => $row['alias_code'] ?? '',
            'avatar_id' => $row['avatar_id'] ?? 'scholar-owl',
            'theme_id' => $row['theme_id'] ?? 'royal-indigo',
            'state_code' => $row['state_code'],
            'preferred_lang' => $row['preferred_lang'] ?? 'en',
            'accessibility' => $row['accessibility_prefs_json'] ? json_decode((string)$row['accessibility_prefs_json'], true) : [
                'reduced_motion' => false,
                'high_contrast' => false,
                'extended_timer' => false,
                'font_scale' => 'normal',
            ],
            'level' => (int)$row['level'],
            'total_xp' => (int)$row['total_xp'],
            'stages_completed' => (int)$row['stages_completed'],
            'daily_streak' => (int)$row['daily_streak'],
            'token_balance_micro' => $balanceMicro,
            'token_balance' => TokenEngine::formatTokens($balanceMicro),
            'permissions' => $perms,
        ];
    }
}
