<?php
declare(strict_types=1);

namespace EduPlay;

use PDO;

final class Auth
{
    public const COOKIE_NAME = 'eduplay_session';

    public static function createSession(int $userId, bool $twoFactorVerified = false): array
    {
        $pdo = Database::pdo();
        $sessionId = Security::randomToken(16);
        $rawToken = Security::randomToken(32);
        $tokenHash = Security::hashToken($rawToken);
        $csrfToken = Security::randomToken(32);
        $lifetimeMin = max(15, Env::int('SESSION_LIFETIME_MINUTES', 120));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + ($lifetimeMin * 60));

        $stmt = $pdo->prepare(
            'INSERT INTO sessions (id, user_id, token_hash, csrf_token, ip_hash, user_agent_hash, two_factor_verified, expires_at, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $sessionId,
            $userId,
            $tokenHash,
            $csrfToken,
            Security::clientIpHash(),
            Security::userAgentHash(),
            $twoFactorVerified ? 1 : 0,
            $expiresAt,
            Database::nowSql(),
        ]);

        self::setSessionCookie($rawToken, $lifetimeMin * 60);

        return [
            'session_id' => $sessionId,
            'token' => $rawToken,
            'csrf_token' => $csrfToken,
            'expires_at' => $expiresAt,
        ];
    }

    public static function setSessionCookie(string $rawToken, int $ttlSeconds): void
    {
        if (headers_sent()) {
            return;
        }
        $basePath = rtrim(Env::get('APP_BASE_PATH', '/eduplay'), '/') . '/';
        $secure = Env::bool('COOKIE_SECURE', false);
        $sameSite = Env::get('COOKIE_SAMESITE', 'Lax');
        setcookie(self::COOKIE_NAME, $rawToken, [
            'expires' => $ttlSeconds > 0 ? time() + $ttlSeconds : time() - 3600,
            'path' => $basePath,
            'secure' => $secure,
            'httponly' => true,
            'samesite' => $sameSite,
        ]);
    }

    public static function currentSession(): ?array
    {
        $rawToken = $_COOKIE[self::COOKIE_NAME] ?? '';
        if ($rawToken === '' && isset($_SERVER['HTTP_AUTHORIZATION'])) {
            if (preg_match('/^Bearer\s+(.+)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m)) {
                $rawToken = trim($m[1]);
            }
        }
        if ($rawToken === '') {
            return null;
        }

        $tokenHash = Security::hashToken($rawToken);
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT s.id AS session_id, s.user_id, s.csrf_token, s.two_factor_verified, s.expires_at,
                    u.email, u.role_type, u.status, u.is_minor, u.email_verified_at, u.welcome_reward_granted
             FROM sessions s
             JOIN users u ON u.id = s.user_id
             WHERE s.token_hash = ? AND u.deleted_at IS NULL'
        );
        $stmt->execute([$tokenHash]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }

        if (strtotime((string)$row['expires_at'] . ' UTC') <= time()) {
            $del = $pdo->prepare('DELETE FROM sessions WHERE id = ?');
            $del->execute([$row['session_id']]);
            return null;
        }

        return $row;
    }

    public static function requireUser(bool $allowPendingConsent = false): array
    {
        $session = self::currentSession();
        if (!$session) {
            Response::error('Authentication required.', 401, 'UNAUTHORIZED');
        }
        if ($session['status'] === 'suspended' || $session['status'] === 'deleted') {
            Response::error('Account is not active.', 403, 'ACCOUNT_INACTIVE');
        }
        if (!$allowPendingConsent && $session['status'] !== 'active') {
            $msg = $session['status'] === 'pending_consent'
                ? 'Guardian parental consent must be verified before activating this account.'
                : 'Email verification is required before accessing this feature.';
            Response::error($msg, 403, 'ACCOUNT_NOT_ACTIVATED');
        }
        return $session;
    }

    public static function verifyCsrf(array $session): void
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        $headerToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if ($headerToken === '' || !hash_equals((string)$session['csrf_token'], $headerToken)) {
            self::logSecurityEvent((int)$session['user_id'], 'csrf_mismatch', 'warning', ['method' => $method]);
            Response::error('Invalid or missing CSRF token.', 403, 'CSRF_INVALID');
        }
    }

    public static function requireAdmin(string $permissionSlug = 'overview.view'): array
    {
        $session = self::requireUser();
        if ($session['role_type'] !== 'admin') {
            self::logSecurityEvent((int)$session['user_id'], 'unauthorized_admin_access', 'warning', ['permission' => $permissionSlug]);
            Response::error('Administrator access required.', 403, 'FORBIDDEN');
        }

        $pdo = Database::pdo();
        // Enforce 2FA if enabled for admin
        $tfaStmt = $pdo->prepare('SELECT enabled FROM admin_2fa WHERE user_id = ?');
        $tfaStmt->execute([$session['user_id']]);
        $tfa = $tfaStmt->fetch();
        if ($tfa && (int)$tfa['enabled'] === 1 && (int)$session['two_factor_verified'] !== 1) {
            Response::error('Two-factor authentication verification required.', 403, 'TWO_FACTOR_REQUIRED');
        }

        if (!self::hasPermission((int)$session['user_id'], $permissionSlug)) {
            self::logSecurityEvent((int)$session['user_id'], 'admin_permission_denied', 'warning', ['permission' => $permissionSlug]);
            Response::error('Insufficient administrative permissions.', 403, 'PERMISSION_DENIED');
        }

        return $session;
    }

    public static function hasPermission(int $userId, string $permissionSlug): bool
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT 1
             FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = ? AND p.slug = ?
             LIMIT 1'
        );
        $stmt->execute([$userId, $permissionSlug]);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * @return string[]
     */
    public static function getAdminPermissions(int $userId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT DISTINCT p.slug
             FROM user_roles ur
             JOIN role_permissions rp ON rp.role_id = ur.role_id
             JOIN permissions p ON p.id = rp.permission_id
             WHERE ur.user_id = ?'
        );
        $stmt->execute([$userId]);
        return array_column($stmt->fetchAll(), 'slug');
    }

    public static function destroySession(string $sessionId): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('DELETE FROM sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
        self::setSessionCookie('', 0);
    }

    public static function logAudit(?int $actorUserId, string $action, ?string $targetType = null, ?string $targetId = null, array $details = []): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO audit_logs (actor_user_id, action, target_type, target_id, details_json, ip_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $actorUserId,
            $action,
            $targetType,
            $targetId,
            $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
            Security::clientIpHash(),
            Database::nowSql(),
        ]);
    }

    public static function logSecurityEvent(?int $userId, string $eventType, string $severity = 'info', array $details = []): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'INSERT INTO security_events (user_id, event_type, severity, details_json, ip_hash, created_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $userId,
            $eventType,
            $severity,
            $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
            Security::clientIpHash(),
            Database::nowSql(),
        ]);
    }
}
