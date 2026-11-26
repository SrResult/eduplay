<?php
declare(strict_types=1);

namespace EduPlay\Controllers;

use EduPlay\Auth;
use EduPlay\Database;
use EduPlay\Response;
use EduPlay\Router;
use EduPlay\Security;
use EduPlay\TokenEngine;
use PDO;

final class AdminController
{
    public static function setup2fa(): void
    {
        $session = Auth::requireAdmin('overview.view');
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $secret = Security::generateTotpSecret();
        $enc = Security::encrypt($secret);

        $pdo = Database::pdo();
        if (Database::isSqlite()) {
            $pdo->prepare('INSERT OR REPLACE INTO admin_2fa (user_id, totp_secret_encrypted, enabled) VALUES (?, ?, 0)')
                ->execute([$userId, $enc]);
        } else {
            $pdo->prepare('INSERT INTO admin_2fa (user_id, totp_secret_encrypted, enabled) VALUES (?, ?, 0) ON DUPLICATE KEY UPDATE totp_secret_encrypted = VALUES(totp_secret_encrypted), enabled = 0')
                ->execute([$userId, $enc]);
        }

        $issuer = rawurlencode('EduPlay Admin');
        $email = rawurlencode((string)$session['email']);
        $otpauth = "otpauth://totp/{$issuer}:{$email}?secret={$secret}&issuer={$issuer}";

        Response::ok(['secret' => $secret, 'otpauth_uri' => $otpauth]);
    }

    public static function confirm2fa(): void
    {
        $session = Auth::requireAdmin('overview.view');
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();
        $code = trim((string)($body['code'] ?? ''));

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT totp_secret_encrypted FROM admin_2fa WHERE user_id = ?');
        $stmt->execute([$userId]);
        $enc = $stmt->fetchColumn();
        if (!$enc) {
            Response::error('2FA setup has not been initiated.', 400, 'NO_2FA_SETUP');
        }

        $secret = Security::decrypt((string)$enc);
        if (!Security::verifyTotp($secret, $code)) {
            Response::error('Invalid authenticator code.', 400, 'INVALID_2FA_CODE');
        }

        $pdo->prepare('UPDATE admin_2fa SET enabled = 1, last_verified_at = ? WHERE user_id = ?')
            ->execute([Database::nowSql(), $userId]);
        $pdo->prepare('UPDATE sessions SET two_factor_verified = 1 WHERE id = ?')
            ->execute([$session['session_id']]);

        Auth::logAudit($userId, 'admin.2fa_enabled');
        Response::ok(['enabled' => true]);
    }

    public static function overview(): void
    {
        Auth::requireAdmin('overview.view');
        $pdo = Database::pdo();

        $counts = [
            'total_students' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_type = 'student' AND deleted_at IS NULL")->fetchColumn(),
            'active_students' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_type = 'student' AND status = 'active' AND deleted_at IS NULL")->fetchColumn(),
            'pending_consents' => (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_type = 'student' AND status = 'pending_consent' AND deleted_at IS NULL")->fetchColumn(),
            'published_questions' => (int)$pdo->query("SELECT COUNT(*) FROM questions WHERE review_status = 'published'")->fetchColumn(),
            'demo_questions' => (int)$pdo->query("SELECT COUNT(*) FROM questions WHERE is_demo = 1")->fetchColumn(),
            'pending_certificates' => (int)$pdo->query("SELECT COUNT(*) FROM certificates WHERE status = 'pending_approval'")->fetchColumn(),
            'open_tickets' => (int)$pdo->query("SELECT COUNT(*) FROM support_tickets WHERE status IN ('open', 'in_progress')")->fetchColumn(),
            'open_reports' => (int)$pdo->query("SELECT COUNT(*) FROM content_reports WHERE status = 'open'")->fetchColumn(),
            'active_rooms' => (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status IN ('waiting', 'countdown', 'in_progress')")->fetchColumn(),
        ];

        Response::ok($counts);
    }

    public static function students(): void
    {
        Auth::requireAdmin('students.manage');
        $pdo = Database::pdo();
        $stmt = $pdo->query(
            "SELECT u.id, u.email, u.status, u.is_minor, u.created_at,
                    p.display_name, p.alias_code, p.stages_completed, p.level,
                    g.full_name AS guardian_name, g.verification_status AS guardian_status,
                    COALESCE(ta.balance_micro, 0) AS balance_micro
             FROM users u
             LEFT JOIN profiles p ON p.user_id = u.id
             LEFT JOIN guardians g ON g.student_user_id = u.id
             LEFT JOIN token_accounts ta ON ta.user_id = u.id
             WHERE u.role_type = 'student' AND u.deleted_at IS NULL
             ORDER BY u.id DESC
             LIMIT 100"
        );
        Response::ok($stmt->fetchAll());
    }

    public static function updateStudentStatus(array $params): void
    {
        $session = Auth::requireAdmin('students.manage');
        Auth::verifyCsrf($session);
        $studentId = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();
        $status = (string)($body['status'] ?? '');

        if (!in_array($status, ['active', 'suspended'], true)) {
            Response::error('Invalid status.', 422, 'VALIDATION_ERROR');
        }

        Database::pdo()->prepare("UPDATE users SET status = ?, updated_at = ? WHERE id = ? AND role_type = 'student'")
            ->execute([$status, Database::nowSql(), $studentId]);
        Auth::logAudit((int)$session['user_id'], 'admin.student_status_updated', 'user', (string)$studentId, ['status' => $status]);
        Response::ok(['updated' => true]);
    }

    public static function roles(): void
    {
        Auth::requireAdmin('roles.manage');
        $pdo = Database::pdo();
        $roles = $pdo->query('SELECT * FROM roles ORDER BY id ASC')->fetchAll();
        $perms = $pdo->query('SELECT * FROM permissions ORDER BY module, id ASC')->fetchAll();
        Response::ok(['roles' => $roles, 'permissions' => $perms]);
    }

    public static function questions(): void
    {
        Auth::requireAdmin('content.edit');
        $pdo = Database::pdo();
        $status = $_GET['status'] ?? '';
        $stageId = isset($_GET['stage_id']) ? (int)$_GET['stage_id'] : 0;

        $sql = 'SELECT q.*, s.name AS subject_name, st.stage_number
                FROM questions q
                JOIN subjects s ON s.id = q.subject_id
                LEFT JOIN stages st ON st.id = q.stage_id
                WHERE 1=1';
        $params = [];
        if ($status !== '') {
            $sql .= ' AND q.review_status = ?';
            $params[] = $status;
        }
        if ($stageId > 0) {
            $sql .= ' AND q.stage_id = ?';
            $params[] = $stageId;
        }
        $sql .= ' ORDER BY q.id DESC LIMIT 100';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        Response::ok($stmt->fetchAll());
    }

    public static function createQuestion(): void
    {
        $session = Auth::requireAdmin('content.edit');
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();

        $subjectId = (int)($body['subject_id'] ?? 1);
        $stageId = !empty($body['stage_id']) ? (int)$body['stage_id'] : null;
        $type = (string)($body['question_type'] ?? 'mcq');
        $difficulty = (string)($body['difficulty'] ?? 'easy');
        $prompt = trim((string)($body['prompt_text'] ?? ''));
        $explanation = trim((string)($body['explanation'] ?? ''));
        $options = is_array($body['options'] ?? null) ? $body['options'] : [];
        $sourceName = Security::sanitizeText((string)($body['source_name'] ?? 'EduPlay Editorial'), 150);
        $isAi = (bool)($body['is_ai_generated'] ?? false);

        if ($prompt === '' || $explanation === '' || count($options) < 2) {
            Response::error('Prompt, explanation, and at least 2 options are required.', 422, 'VALIDATION_ERROR');
        }

        $dupHash = hash('sha256', strtolower(preg_replace('/\s+/', ' ', $prompt) ?? $prompt));
        $pdo = Database::pdo();
        $dupChk = $pdo->prepare('SELECT id FROM questions WHERE duplicate_hash = ? LIMIT 1');
        $dupChk->execute([$dupHash]);
        if ($dupChk->fetchColumn()) {
            Response::error('A duplicate question with this prompt already exists.', 409, 'DUPLICATE_QUESTION');
        }

        $now = Database::nowSql();
        $qId = Database::transaction(function (PDO $pdo) use ($subjectId, $stageId, $type, $difficulty, $prompt, $explanation, $options, $sourceName, $isAi, $dupHash, $session, $now): int {
            $stmt = $pdo->prepare(
                "INSERT INTO questions (subject_id, stage_id, question_type, difficulty, prompt_text, explanation, source_name, review_status, is_ai_generated, is_demo, created_by, duplicate_hash, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 'review', ?, 0, ?, ?, ?, ?)"
            );
            $stmt->execute([$subjectId, $stageId, $type, $difficulty, $prompt, $explanation, $sourceName, $isAi ? 1 : 0, $session['user_id'], $dupHash, $now, $now]);
            $qid = (int)$pdo->lastInsertId();

            $oStmt = $pdo->prepare('INSERT INTO question_options (question_id, option_key, option_text, is_correct, sort_order, meta_json) VALUES (?, ?, ?, ?, ?, ?)');
            foreach ($options as $idx => $opt) {
                $oStmt->execute([
                    $qid,
                    (string)($opt['key'] ?? chr(65 + $idx)),
                    (string)($opt['text'] ?? ''),
                    !empty($opt['is_correct']) ? 1 : 0,
                    $idx + 1,
                    isset($opt['meta']) ? json_encode($opt['meta']) : null,
                ]);
            }
            return $qid;
        });

        Auth::logAudit((int)$session['user_id'], 'question.create', 'question', (string)$qId);
        Response::ok(['id' => $qId, 'review_status' => 'review'], [], 201);
    }

    public static function reviewQuestion(array $params): void
    {
        $session = Auth::requireAdmin('content.review');
        Auth::verifyCsrf($session);
        $qId = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();
        $status = (string)($body['review_status'] ?? '');

        if (!in_array($status, ['draft', 'review', 'approved', 'published', 'archived', 'rejected'], true)) {
            Response::error('Invalid review status.', 422, 'VALIDATION_ERROR');
        }

        Database::pdo()->prepare('UPDATE questions SET review_status = ?, reviewed_by = ?, reviewed_at = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $session['user_id'], Database::nowSql(), Database::nowSql(), $qId]);
        Auth::logAudit((int)$session['user_id'], 'question.review', 'question', (string)$qId, ['review_status' => $status]);
        Response::ok(['id' => $qId, 'review_status' => $status]);
    }

    public static function exportQuestionsCsv(): void
    {
        Auth::requireAdmin('content.edit');
        $pdo = Database::pdo();
        $rows = $pdo->query('SELECT id, subject_id, stage_id, question_type, difficulty, prompt_text, explanation, review_status, is_demo FROM questions ORDER BY id ASC')->fetchAll();

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="eduplay_questions_export.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['id', 'subject_id', 'stage_id', 'question_type', 'difficulty', 'prompt_text', 'explanation', 'review_status', 'is_demo']);
        foreach ($rows as $r) {
            fputcsv($out, $r);
        }
        fclose($out);
        exit;
    }

    public static function stages(): void
    {
        Auth::requireAdmin('content.edit');
        $rows = Database::pdo()->query('SELECT * FROM stages ORDER BY stage_number ASC')->fetchAll();
        Response::ok($rows);
    }

    public static function updateStage(array $params): void
    {
        $session = Auth::requireAdmin('content.edit');
        Auth::verifyCsrf($session);
        $id = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();

        Database::pdo()->prepare(
            'UPDATE stages SET difficulty = ?, question_count = ?, passing_score_pct = ?, time_per_question_sec = ?, is_active = ? WHERE id = ?'
        )->execute([
            (string)($body['difficulty'] ?? 'medium'),
            max(3, min(20, (int)($body['question_count'] ?? 5))),
            max(40, min(100, (int)($body['passing_score_pct'] ?? 60))),
            max(15, min(120, (int)($body['time_per_question_sec'] ?? 35))),
            !empty($body['is_active']) ? 1 : 0,
            $id,
        ]);

        Auth::logAudit((int)$session['user_id'], 'stage.update', 'stage', (string)$id);
        Response::ok(['updated' => true]);
    }

    public static function tokenLedger(): void
    {
        Auth::requireAdmin('tokens.adjust');
        $stmt = Database::pdo()->query(
            'SELECT t.*, p.alias_code, p.display_name
             FROM token_transactions t
             LEFT JOIN profiles p ON p.user_id = t.user_id
             ORDER BY t.id DESC
             LIMIT 100'
        );
        Response::ok($stmt->fetchAll());
    }

    public static function adjustTokens(): void
    {
        $session = Auth::requireAdmin('tokens.adjust');
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();

        $targetUserId = (int)($body['user_id'] ?? 0);
        $deltaTokens = (float)($body['delta_tokens'] ?? 0);
        $reason = trim((string)($body['reason'] ?? ''));

        if ($targetUserId <= 0 || $deltaTokens == 0.0 || $reason === '') {
            Response::error('Target user ID, non-zero token delta, and an audit reason are required.', 422, 'VALIDATION_ERROR');
        }

        $deltaMicro = (int)round($deltaTokens * TokenEngine::MICRO_PER_TOKEN);
        try {
            $newBalance = TokenEngine::adminAdjustment($targetUserId, $deltaMicro, $reason, (int)$session['user_id']);
        } catch (\Throwable $e) {
            Response::error($e->getMessage(), 400, 'ADJUSTMENT_FAILED');
        }

        Response::ok([
            'user_id' => $targetUserId,
            'balance_micro' => $newBalance,
            'balance' => TokenEngine::formatTokens($newBalance),
        ]);
    }

    public static function certificates(): void
    {
        Auth::requireAdmin('certificates.approve');
        $stmt = Database::pdo()->query(
            'SELECT c.*, p.alias_code, u.email
             FROM certificates c
             JOIN users u ON u.id = c.user_id
             LEFT JOIN profiles p ON p.user_id = c.user_id
             ORDER BY c.id DESC
             LIMIT 100'
        );
        Response::ok($stmt->fetchAll());
    }

    public static function decideCertificate(array $params): void
    {
        $session = Auth::requireAdmin('certificates.approve');
        Auth::verifyCsrf($session);
        $certId = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();
        $action = (string)($body['action'] ?? '');
        $reason = Security::sanitizeText((string)($body['reason'] ?? ''), 255);
        $now = Database::nowSql();
        $pdo = Database::pdo();

        if ($action === 'approve') {
            $pdo->prepare("UPDATE certificates SET status = 'approved', approved_by = ?, approved_at = ? WHERE id = ?")
                ->execute([$session['user_id'], $now, $certId]);
            Auth::logAudit((int)$session['user_id'], 'certificate.approved', 'certificate', (string)$certId);
            Response::ok(['status' => 'approved']);
        } elseif ($action === 'revoke') {
            if ($reason === '') {
                Response::error('Revocation reason is required.', 422, 'REASON_REQUIRED');
            }
            $pdo->prepare("UPDATE certificates SET status = 'revoked', revoked_by = ?, revoked_at = ?, revoke_reason = ? WHERE id = ?")
                ->execute([$session['user_id'], $now, $reason, $certId]);
            Auth::logAudit((int)$session['user_id'], 'certificate.revoked', 'certificate', (string)$certId, ['reason' => $reason]);
            Response::ok(['status' => 'revoked']);
        }

        Response::error('Invalid certificate action.', 422, 'VALIDATION_ERROR');
    }

    public static function medals(): void
    {
        Auth::requireAdmin('medals.manage');
        $stmt = Database::pdo()->query(
            'SELECT m.*, p.display_name, p.alias_code, s.city, s.state, s.courier_name, s.tracking_number
             FROM medal_claims m
             LEFT JOIN profiles p ON p.user_id = m.user_id
             LEFT JOIN shipments s ON s.medal_claim_id = m.id
             ORDER BY m.id DESC
             LIMIT 100'
        );
        Response::ok($stmt->fetchAll());
    }

    public static function updateMedal(array $params): void
    {
        $session = Auth::requireAdmin('medals.manage');
        Auth::verifyCsrf($session);
        $id = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();
        $status = (string)($body['status'] ?? '');
        $allowed = ['eligible', 'verification', 'approved', 'address_collection', 'dispatch', 'delivered', 'cancelled'];
        if (!in_array($status, $allowed, true)) {
            Response::error('Invalid medal status.', 422, 'VALIDATION_ERROR');
        }

        $pdo = Database::pdo();
        $now = Database::nowSql();
        $pdo->prepare('UPDATE medal_claims SET status = ?, reviewed_by = ?, notes = ?, updated_at = ? WHERE id = ?')
            ->execute([$status, $session['user_id'], Security::sanitizeText((string)($body['notes'] ?? ''), 500), $now, $id]);

        if ($status === 'dispatch' && (!empty($body['courier_name']) || !empty($body['tracking_number']))) {
            $pdo->prepare('UPDATE shipments SET courier_name = ?, tracking_number = ?, dispatched_at = ? WHERE medal_claim_id = ?')
                ->execute([
                    Security::sanitizeText((string)($body['courier_name'] ?? ''), 100),
                    Security::sanitizeText((string)($body['tracking_number'] ?? ''), 100),
                    $now,
                    $id,
                ]);
        } elseif ($status === 'delivered') {
            $pdo->prepare('UPDATE shipments SET delivered_at = ? WHERE medal_claim_id = ?')->execute([$now, $id]);
        }

        Auth::logAudit((int)$session['user_id'], 'medal.updated', 'medal_claim', (string)$id, ['status' => $status]);
        Response::ok(['status' => $status]);
    }

    public static function updateNgoProfile(): void
    {
        $session = Auth::requireAdmin('ngo.manage');
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();
        $pdo = Database::pdo();

        $pdo->prepare(
            'UPDATE ngo_profiles SET name = ?, registration_number = ?, tagline = ?, address = ?, contact_email = ?, website = ?, signatory_name = ?, signatory_title = ?, updated_at = ? WHERE is_active = 1'
        )->execute([
            Security::sanitizeText((string)($body['name'] ?? ''), 160),
            Security::sanitizeText((string)($body['registration_number'] ?? ''), 100),
            Security::sanitizeText((string)($body['tagline'] ?? ''), 190),
            Security::sanitizeText((string)($body['address'] ?? ''), 500),
            Security::sanitizeText((string)($body['contact_email'] ?? ''), 190),
            Security::sanitizeText((string)($body['website'] ?? ''), 255),
            Security::sanitizeText((string)($body['signatory_name'] ?? ''), 120),
            Security::sanitizeText((string)($body['signatory_title'] ?? ''), 120),
            Database::nowSql(),
        ]);

        Auth::logAudit((int)$session['user_id'], 'ngo.profile_updated');
        Response::ok(['updated' => true]);
    }

    public static function supportTickets(): void
    {
        Auth::requireAdmin('support.manage');
        $stmt = Database::pdo()->query(
            'SELECT t.*, p.alias_code FROM support_tickets t LEFT JOIN profiles p ON p.user_id = t.user_id ORDER BY t.id DESC LIMIT 100'
        );
        Response::ok($stmt->fetchAll());
    }

    public static function replyTicket(array $params): void
    {
        $session = Auth::requireAdmin('support.manage');
        Auth::verifyCsrf($session);
        $id = (int)($params['id'] ?? 0);
        $body = Router::jsonBody();

        Database::pdo()->prepare('UPDATE support_tickets SET status = ?, admin_reply = ?, assigned_to = ?, updated_at = ? WHERE id = ?')
            ->execute([
                (string)($body['status'] ?? 'resolved'),
                Security::sanitizeText((string)($body['admin_reply'] ?? ''), 2000),
                $session['user_id'],
                Database::nowSql(),
                $id,
            ]);

        Auth::logAudit((int)$session['user_id'], 'support.reply', 'ticket', (string)$id);
        Response::ok(['updated' => true]);
    }

    public static function contentReports(): void
    {
        Auth::requireAdmin('content.review');
        $stmt = Database::pdo()->query(
            'SELECT r.*, q.prompt_text FROM content_reports r JOIN questions q ON q.id = r.question_id ORDER BY r.id DESC LIMIT 100'
        );
        Response::ok($stmt->fetchAll());
    }

    public static function auditLogs(): void
    {
        Auth::requireAdmin('security.manage');
        $logs = Database::pdo()->query('SELECT * FROM audit_logs ORDER BY id DESC LIMIT 150')->fetchAll();
        $events = Database::pdo()->query('SELECT * FROM security_events ORDER BY id DESC LIMIT 100')->fetchAll();
        Response::ok(['audit_logs' => $logs, 'security_events' => $events]);
    }

    public static function announcements(): void
    {
        Auth::requireAdmin('cms.manage');
        Response::ok(Database::pdo()->query('SELECT * FROM cms_announcements ORDER BY id DESC LIMIT 50')->fetchAll());
    }

    public static function createAnnouncement(): void
    {
        $session = Auth::requireAdmin('cms.manage');
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();
        $title = Security::sanitizeText((string)($body['title'] ?? ''), 180);
        $msg = Security::sanitizeText((string)($body['body'] ?? ''), 2000);
        if ($title === '' || $msg === '') {
            Response::error('Title and body are required.', 422, 'VALIDATION_ERROR');
        }
        Database::pdo()->prepare('INSERT INTO cms_announcements (title, body, audience, is_active, created_by, created_at) VALUES (?, ?, ?, 1, ?, ?)')
            ->execute([$title, $msg, 'all', $session['user_id'], Database::nowSql()]);
        Response::ok(['created' => true], [], 201);
    }

    public static function updateLegalDoc(array $params): void
    {
        $session = Auth::requireAdmin('privacy.manage');
        Auth::verifyCsrf($session);
        $slug = (string)($params['slug'] ?? '');
        $body = Router::jsonBody();
        Database::pdo()->prepare('UPDATE legal_documents SET title = ?, version = ?, content_md = ?, updated_by = ?, updated_at = ? WHERE slug = ?')
            ->execute([
                Security::sanitizeText((string)($body['title'] ?? ''), 150),
                Security::sanitizeText((string)($body['version'] ?? '1.0'), 32),
                (string)($body['content_md'] ?? ''),
                $session['user_id'],
                Database::nowSql(),
                $slug,
            ]);
        Auth::logAudit((int)$session['user_id'], 'legal.updated', 'legal_document', $slug);
        Response::ok(['updated' => true]);
    }
}
