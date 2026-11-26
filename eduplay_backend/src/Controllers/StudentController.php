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

final class StudentController
{
    public static function dashboard(): void
    {
        $session = Auth::requireUser();
        $userId = (int)$session['user_id'];
        $pdo = Database::pdo();

        $userPayload = AuthController::buildUserPayload($userId);

        // Next recommended stage ("Continue learning")
        $nextStageStmt = $pdo->prepare(
            'SELECT s.id, s.stage_number, s.world_number, s.world_name, s.title, s.mode, s.difficulty
             FROM stages s
             LEFT JOIN progress p ON p.stage_id = s.id AND p.user_id = ?
             WHERE s.is_active = 1 AND (p.is_completed IS NULL OR p.is_completed = 0)
             ORDER BY s.stage_number ASC
             LIMIT 1'
        );
        $nextStageStmt->execute([$userId]);
        $nextStage = $nextStageStmt->fetch() ?: null;

        // Subject-wise accuracy
        $accStmt = $pdo->prepare(
            'SELECT sub.id, sub.slug, sub.name, sub.color_hex,
                    COUNT(a.id) AS total_answered,
                    SUM(CASE WHEN a.is_correct = 1 THEN 1 ELSE 0 END) AS total_correct
             FROM answers a
             JOIN match_questions mq ON mq.id = a.match_question_id
             JOIN questions q ON q.id = mq.question_id
             JOIN subjects sub ON sub.id = q.subject_id
             WHERE a.user_id = ?
             GROUP BY sub.id, sub.slug, sub.name, sub.color_hex
             ORDER BY total_answered DESC'
        );
        $accStmt->execute([$userId]);
        $subjectAccuracy = array_map(static function (array $r): array {
            $tot = (int)$r['total_answered'];
            $cor = (int)$r['total_correct'];
            return [
                'subject_id' => (int)$r['id'],
                'slug' => $r['slug'],
                'name' => $r['name'],
                'color_hex' => $r['color_hex'],
                'total_answered' => $tot,
                'total_correct' => $cor,
                'accuracy_pct' => $tot > 0 ? round(($cor / $tot) * 100, 1) : 0.0,
            ];
        }, $accStmt->fetchAll());

        // Recent achievements
        $achStmt = $pdo->prepare(
            'SELECT a.id, a.slug, a.title, a.description, a.icon, ua.earned_at
             FROM achievements a
             LEFT JOIN user_achievements ua ON ua.achievement_id = a.id AND ua.user_id = ?
             WHERE a.is_active = 1
             ORDER BY ua.earned_at DESC, a.id ASC'
        );
        $achStmt->execute([$userId]);
        $achievements = $achStmt->fetchAll();

        // Certificate & medal status
        $certStmt = $pdo->prepare('SELECT id, certificate_code, student_certificate_name, achievement_title, status, approved_at, issued_at FROM certificates WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $certStmt->execute([$userId]);
        $certificate = $certStmt->fetch() ?: null;

        $medalStmt = $pdo->prepare('SELECT id, status, guardian_assisted, notes, updated_at FROM medal_claims WHERE user_id = ? ORDER BY id DESC LIMIT 1');
        $medalStmt->execute([$userId]);
        $medalClaim = $medalStmt->fetch() ?: null;

        // Unread notifications
        $notifCnt = $pdo->prepare('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0');
        $notifCnt->execute([$userId]);

        Response::ok([
            'user' => $userPayload,
            'continue_stage' => $nextStage,
            'subject_accuracy' => $subjectAccuracy,
            'achievements' => $achievements,
            'certificate' => $certificate,
            'medal_claim' => $medalClaim,
            'unread_notifications' => (int)$notifCnt->fetchColumn(),
        ]);
    }

    public static function stages(): void
    {
        $session = Auth::requireUser();
        $userId = (int)$session['user_id'];
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT s.*,
                    COALESCE(p.attempts_count, 0) AS attempts_count,
                    COALESCE(p.best_score_pct, 0) AS best_score_pct,
                    COALESCE(p.is_completed, 0) AS is_completed,
                    COALESCE(p.first_reward_claimed, 0) AS first_reward_claimed
             FROM stages s
             LEFT JOIN progress p ON p.stage_id = s.id AND p.user_id = ?
             WHERE s.is_active = 1
             ORDER BY s.stage_number ASC'
        );
        $stmt->execute([$userId]);
        $rows = $stmt->fetchAll();

        $completedMap = [];
        foreach ($rows as $r) {
            if ((int)$r['is_completed'] === 1) {
                $completedMap[(int)$r['id']] = true;
            }
        }

        $stages = array_map(static function (array $r) use ($completedMap): array {
            $prereqId = $r['prerequisite_stage_id'] !== null ? (int)$r['prerequisite_stage_id'] : null;
            $unlocked = ($prereqId === null) || isset($completedMap[$prereqId]);
            return [
                'id' => (int)$r['id'],
                'stage_number' => (int)$r['stage_number'],
                'world_number' => (int)$r['world_number'],
                'world_name' => $r['world_name'],
                'title' => $r['title'],
                'description' => $r['description'],
                'mode' => $r['mode'],
                'difficulty' => $r['difficulty'],
                'min_players' => (int)$r['min_players'],
                'max_players' => (int)$r['max_players'],
                'question_count' => (int)$r['question_count'],
                'passing_score_pct' => (int)$r['passing_score_pct'],
                'time_per_question_sec' => (int)$r['time_per_question_sec'],
                'reward_tokens' => (float)$r['reward_tokens'],
                'is_upsc_inspired' => (int)$r['is_upsc_inspired'] === 1,
                'unlocked' => $unlocked,
                'is_completed' => (int)$r['is_completed'] === 1,
                'best_score_pct' => (float)$r['best_score_pct'],
                'attempts_count' => (int)$r['attempts_count'],
                'first_reward_claimed' => (int)$r['first_reward_claimed'] === 1,
            ];
        }, $rows);

        Response::ok($stages);
    }

    /**
     * Privacy-safe leaderboard: only exposes alias_code, safe display_name, avatar_id, level, stages_completed, total_xp.
     */
    public static function leaderboard(): void
    {
        Auth::requireUser();
        $pdo = Database::pdo();
        $stmt = $pdo->query(
            "SELECT p.alias_code, p.display_name, p.avatar_id, p.level, p.stages_completed, p.total_xp
             FROM profiles p
             JOIN users u ON u.id = p.user_id
             WHERE u.role_type = 'student' AND u.status = 'active' AND u.deleted_at IS NULL
             ORDER BY p.stages_completed DESC, p.total_xp DESC, p.user_id ASC
             LIMIT 50"
        );
        Response::ok($stmt->fetchAll());
    }

    public static function tokens(): void
    {
        $session = Auth::requireUser();
        $userId = (int)$session['user_id'];
        $pdo = Database::pdo();

        $balanceMicro = TokenEngine::getBalanceMicro($userId);

        $txStmt = $pdo->prepare(
            'SELECT id, tx_type, amount_micro, balance_after_micro, description, created_at
             FROM token_transactions
             WHERE user_id = ?
             ORDER BY id DESC
             LIMIT 50'
        );
        $txStmt->execute([$userId]);
        $txs = array_map(static fn(array $t): array => [
            'id' => (int)$t['id'],
            'tx_type' => $t['tx_type'],
            'amount' => TokenEngine::formatTokens((int)$t['amount_micro']),
            'amount_micro' => (int)$t['amount_micro'],
            'balance_after' => TokenEngine::formatTokens((int)$t['balance_after_micro']),
            'description' => $t['description'],
            'created_at' => $t['created_at'],
        ], $txStmt->fetchAll());

        $cosStmt = $pdo->prepare(
            'SELECT c.*, CASE WHEN uc.user_id IS NOT NULL THEN 1 ELSE 0 END AS owned
             FROM cosmetic_items c
             LEFT JOIN user_cosmetics uc ON uc.cosmetic_id = c.id AND uc.user_id = ?
             WHERE c.is_active = 1
             ORDER BY c.category, c.cost_micro ASC'
        );
        $cosStmt->execute([$userId]);
        $cosmetics = array_map(static fn(array $c): array => [
            'id' => (int)$c['id'],
            'slug' => $c['slug'],
            'category' => $c['category'],
            'name' => $c['name'],
            'description' => $c['description'],
            'cost' => TokenEngine::formatTokens((int)$c['cost_micro']),
            'cost_micro' => (int)$c['cost_micro'],
            'asset_key' => $c['asset_key'],
            'owned' => (int)$c['owned'] === 1,
        ], $cosStmt->fetchAll());

        Response::ok([
            'balance_micro' => $balanceMicro,
            'balance' => TokenEngine::formatTokens($balanceMicro),
            'transactions' => $txs,
            'cosmetics' => $cosmetics,
        ]);
    }

    public static function unlockCosmetic(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $cosmeticId = (int)($params['id'] ?? 0);

        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM cosmetic_items WHERE id = ? AND is_active = 1');
        $stmt->execute([$cosmeticId]);
        $item = $stmt->fetch();
        if (!$item) {
            Response::error('Cosmetic item not found.', 404, 'NOT_FOUND');
        }

        $ok = TokenEngine::unlockCosmetic($userId, $cosmeticId, (int)$item['cost_micro'], (string)$item['name']);
        if (!$ok) {
            Response::error('Insufficient learning tokens to unlock this item.', 400, 'INSUFFICIENT_TOKENS');
        }

        Response::ok([
            'unlocked' => true,
            'balance' => TokenEngine::formatTokens(TokenEngine::getBalanceMicro($userId)),
        ]);
    }

    public static function incorrectReview(): void
    {
        $session = Auth::requireUser();
        $userId = (int)$session['user_id'];
        $pdo = Database::pdo();

        $stmt = $pdo->prepare(
            'SELECT a.id AS answer_id, a.submitted_at, a.selected_option_json,
                    q.id AS question_id, q.prompt_text, q.explanation, q.question_type,
                    sub.name AS subject_name
             FROM answers a
             JOIN match_questions mq ON mq.id = a.match_question_id
             JOIN questions q ON q.id = mq.question_id
             JOIN subjects sub ON sub.id = q.subject_id
             WHERE a.user_id = ? AND a.is_correct = 0
             ORDER BY a.id DESC
             LIMIT 30'
        );
        $stmt->execute([$userId]);
        Response::ok($stmt->fetchAll());
    }

    public static function notifications(): void
    {
        $session = Auth::requireUser();
        $stmt = Database::pdo()->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 30');
        $stmt->execute([$session['user_id']]);
        Response::ok($stmt->fetchAll());
    }

    public static function markNotificationRead(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $id = (int)($params['id'] ?? 0);
        Database::pdo()->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')->execute([$id, $session['user_id']]);
        Response::ok(['read' => true]);
    }

    public static function updateProfile(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();

        $displayName = Security::sanitizeText((string)($body['display_name'] ?? ''), 60);
        $avatarId = Security::sanitizeText((string)($body['avatar_id'] ?? 'scholar-owl'), 40);
        $themeId = Security::sanitizeText((string)($body['theme_id'] ?? 'royal-indigo'), 40);
        $accessibility = $body['accessibility'] ?? null;

        $pdo = Database::pdo();
        if ($displayName !== '') {
            $pdo->prepare('UPDATE profiles SET display_name = ? WHERE user_id = ?')->execute([$displayName, $userId]);
        }
        $pdo->prepare('UPDATE profiles SET avatar_id = ?, theme_id = ? WHERE user_id = ?')->execute([$avatarId, $themeId, $userId]);

        if (is_array($accessibility)) {
            $cleanAcc = [
                'reduced_motion' => (bool)($accessibility['reduced_motion'] ?? false),
                'high_contrast' => (bool)($accessibility['high_contrast'] ?? false),
                'extended_timer' => (bool)($accessibility['extended_timer'] ?? false),
                'font_scale' => in_array($accessibility['font_scale'] ?? 'normal', ['normal', 'large', 'xlarge'], true)
                    ? $accessibility['font_scale']
                    : 'normal',
            ];
            $pdo->prepare('UPDATE profiles SET accessibility_prefs_json = ? WHERE user_id = ?')
                ->execute([json_encode($cleanAcc), $userId]);
        }

        Response::ok(AuthController::buildUserPayload($userId));
    }

    public static function submitMedalAddress(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();

        $pdo = Database::pdo();
        $stmt = $pdo->prepare("SELECT * FROM medal_claims WHERE user_id = ? AND status IN ('approved', 'address_collection') ORDER BY id DESC LIMIT 1");
        $stmt->execute([$userId]);
        $claim = $stmt->fetch();
        if (!$claim) {
            Response::error('No approved medal claim is currently awaiting shipping details.', 400, 'NOT_ELIGIBLE_FOR_ADDRESS');
        }

        $recipient = Security::sanitizeText((string)($body['recipient_name'] ?? ''), 140);
        $guardian = Security::sanitizeText((string)($body['guardian_name'] ?? ''), 140);
        $address = Security::sanitizeText((string)($body['address'] ?? ''), 500);
        $city = Security::sanitizeText((string)($body['city'] ?? ''), 80);
        $state = Security::sanitizeText((string)($body['state'] ?? ''), 80);
        $postal = Security::sanitizeText((string)($body['postal_code'] ?? ''), 16);
        $phone = Security::sanitizeText((string)($body['phone'] ?? ''), 30);

        if ($recipient === '' || $address === '' || $city === '' || $state === '' || $postal === '' || $phone === '') {
            Response::error('All shipping address fields are required.', 422, 'VALIDATION_ERROR');
        }
        if ((int)$session['is_minor'] === 1 && $guardian === '') {
            Response::error('Guardian name is required for minor medal shipments.', 422, 'GUARDIAN_REQUIRED');
        }

        $encAddr = Security::encrypt($address);
        $encPhone = Security::encrypt($phone);

        Database::transaction(function (PDO $pdo) use ($claim, $recipient, $guardian, $encAddr, $city, $state, $postal, $encPhone, $session): void {
            $pdo->prepare(
                'INSERT INTO shipments (medal_claim_id, recipient_name, guardian_name, address_encrypted, city, state, postal_code, phone_encrypted)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([$claim['id'], $recipient, $guardian ?: null, $encAddr, $city, $state, $postal, $encPhone]);

            $pdo->prepare("UPDATE medal_claims SET status = 'address_collection', guardian_assisted = ?, updated_at = ? WHERE id = ?")
                ->execute([(int)$session['is_minor'], Database::nowSql(), $claim['id']]);
        });

        Response::ok(['submitted' => true, 'status' => 'address_collection']);
    }

    public static function supportTickets(): void
    {
        $session = Auth::requireUser();
        $stmt = Database::pdo()->prepare('SELECT * FROM support_tickets WHERE user_id = ? ORDER BY id DESC LIMIT 30');
        $stmt->execute([$session['user_id']]);
        Response::ok($stmt->fetchAll());
    }

    public static function createSupportTicket(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();

        $category = Security::sanitizeText((string)($body['category'] ?? 'general'), 60);
        $subject = Security::sanitizeText((string)($body['subject'] ?? ''), 180);
        $message = Security::sanitizeText((string)($body['message'] ?? ''), 2000);

        if ($subject === '' || $message === '') {
            Response::error('Subject and message are required.', 422, 'VALIDATION_ERROR');
        }

        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO support_tickets (user_id, category, subject, message, status, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$session['user_id'], $category, $subject, $message, 'open', Database::nowSql(), Database::nowSql()]);

        Response::ok(['id' => (int)$pdo->lastInsertId(), 'status' => 'open'], [], 201);
    }

    public static function reportContent(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $body = Router::jsonBody();

        $questionId = (int)($body['question_id'] ?? 0);
        $reason = Security::sanitizeText((string)($body['reason'] ?? ''), 80);
        $details = Security::sanitizeText((string)($body['details'] ?? ''), 1000);

        if ($questionId <= 0 || $reason === '') {
            Response::error('Question ID and reason are required.', 422, 'VALIDATION_ERROR');
        }

        $pdo = Database::pdo();
        $pdo->prepare('INSERT INTO content_reports (question_id, reporter_user_id, reason, details, status, created_at) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$questionId, $session['user_id'], $reason, $details, 'open', Database::nowSql()]);

        Response::ok(['reported' => true], [], 201);
    }
}
