<?php
declare(strict_types=1);

namespace EduPlay\Controllers;

use EduPlay\Database;
use EduPlay\Response;
use EduPlay\Security;

final class PublicController
{
    public static function health(): void
    {
        $dbOk = false;
        try {
            Database::pdo()->query('SELECT 1');
            $dbOk = true;
        } catch (\Throwable) {
            $dbOk = false;
        }
        Response::ok([
            'service' => 'EduPlay API',
            'status' => $dbOk ? 'healthy' : 'degraded',
            'utc_time' => gmdate('Y-m-d\TH:i:s\Z'),
        ], [], $dbOk ? 200 : 503);
    }

    public static function legalDocuments(): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->query('SELECT slug, title, version, content_md, requires_legal_review, published_at, updated_at FROM legal_documents WHERE is_published = 1 ORDER BY id ASC');
        Response::ok($stmt->fetchAll());
    }

    public static function ngoProfile(): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->query('SELECT id, name, registration_number, tagline, address, contact_email, website, logo_url, signatory_name, signatory_title FROM ngo_profiles WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        $ngo = $stmt->fetch();
        Response::ok($ngo ?: null);
    }

    public static function announcements(): void
    {
        $pdo = Database::pdo();
        $stmt = $pdo->query("SELECT id, title, body, audience, created_at FROM cms_announcements WHERE is_active = 1 AND audience IN ('all', 'students') ORDER BY id DESC LIMIT 10");
        Response::ok($stmt->fetchAll());
    }

    /**
     * Privacy-preserving public certificate verification (never exposes email, phone, address, or minor DOB).
     */
    public static function verifyCertificate(array $params): void
    {
        if (!Security::checkRateLimit('cert_verify_' . Security::clientIpHash(), 30, 60)) {
            Response::error('Too many verification requests. Please wait a moment.', 429, 'RATE_LIMITED');
        }
        $code = strtoupper(trim((string)($params['code'] ?? '')));
        if ($code === '') {
            Response::error('Certificate code is required.', 400, 'CODE_REQUIRED');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            'SELECT c.certificate_code, c.student_certificate_name, c.achievement_title, c.status,
                    c.approved_at, c.revoked_at, c.revoke_reason, c.issued_at,
                    n.name AS ngo_name, n.registration_number AS ngo_registration, n.signatory_name, n.signatory_title
             FROM certificates c
             JOIN ngo_profiles n ON n.id = c.ngo_profile_id
             WHERE c.certificate_code = ?
             LIMIT 1'
        );
        $stmt->execute([$code]);
        $cert = $stmt->fetch();

        if (!$cert) {
            Response::error('Certificate not found.', 404, 'CERTIFICATE_NOT_FOUND');
        }

        Response::ok([
            'certificate_code' => $cert['certificate_code'],
            'recipient_name' => $cert['student_certificate_name'],
            'achievement_title' => $cert['achievement_title'],
            'status' => $cert['status'],
            'is_valid' => $cert['status'] === 'approved',
            'approved_at' => $cert['approved_at'],
            'revoked_at' => $cert['revoked_at'],
            'revoke_reason' => $cert['status'] === 'revoked' ? $cert['revoke_reason'] : null,
            'ngo' => [
                'name' => $cert['ngo_name'],
                'registration_number' => $cert['ngo_registration'],
                'signatory_name' => $cert['signatory_name'],
                'signatory_title' => $cert['signatory_title'],
            ],
        ]);
    }
}
