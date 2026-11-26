<?php
declare(strict_types=1);

namespace EduPlay\Controllers;

use EduPlay\Auth;
use EduPlay\Database;
use EduPlay\Response;
use EduPlay\TokenEngine;

final class AnalyticsController
{
    public static function summary(): void
    {
        Auth::requireAdmin('analytics.view');
        $pdo = Database::pdo();

        $totalRegistrations = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_type = 'student' AND deleted_at IS NULL")->fetchColumn();
        $activeAccounts = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role_type = 'student' AND status = 'active' AND deleted_at IS NULL")->fetchColumn();
        $today = gmdate('Y-m-d');
        $dauStmt = $pdo->prepare('SELECT COUNT(*) FROM profiles WHERE last_active_date = ?');
        $dauStmt->execute([$today]);
        $dau = (int)$dauStmt->fetchColumn();

        $totalMatches = (int)$pdo->query('SELECT COUNT(*) FROM matches')->fetchColumn();
        $completedMatches = (int)$pdo->query("SELECT COUNT(*) FROM matches WHERE status = 'completed'")->fetchColumn();
        $liveRooms = (int)$pdo->query("SELECT COUNT(*) FROM rooms WHERE status IN ('waiting', 'countdown', 'in_progress')")->fetchColumn();

        $totalIssuedMicro = (int)$pdo->query('SELECT COALESCE(SUM(amount_micro), 0) FROM token_transactions WHERE amount_micro > 0')->fetchColumn();
        $certsApproved = (int)$pdo->query("SELECT COUNT(*) FROM certificates WHERE status = 'approved'")->fetchColumn();
        $medalsDelivered = (int)$pdo->query("SELECT COUNT(*) FROM medal_claims WHERE status = 'delivered'")->fetchColumn();

        // Subject accuracy aggregation
        $subjectAccuracy = $pdo->query(
            'SELECT s.name AS subject, COUNT(a.id) AS attempts,
                    SUM(CASE WHEN a.is_correct = 1 THEN 1 ELSE 0 END) AS correct
             FROM subjects s
             LEFT JOIN questions q ON q.subject_id = s.id
             LEFT JOIN match_questions mq ON mq.question_id = q.id
             LEFT JOIN answers a ON a.match_question_id = mq.id
             GROUP BY s.id, s.name
             ORDER BY s.sort_order ASC'
        )->fetchAll();

        $subjectStats = array_map(static function (array $r): array {
            $att = (int)$r['attempts'];
            $cor = (int)$r['correct'];
            return [
                'subject' => $r['subject'],
                'attempts' => $att,
                'accuracy_pct' => $att > 0 ? round(($cor / $att) * 100, 1) : 0.0,
            ];
        }, $subjectAccuracy);

        // Consent breakdown
        $consentStats = $pdo->query(
            "SELECT consent_type, SUM(CASE WHEN granted = 1 THEN 1 ELSE 0 END) AS granted_count, COUNT(*) AS total_count
             FROM consent_records
             GROUP BY consent_type"
        )->fetchAll();

        // Stage completion distribution (top 10 active stages)
        $stageStats = $pdo->query(
            'SELECT st.stage_number, st.title,
                    COUNT(p.id) AS attempts,
                    SUM(CASE WHEN p.is_completed = 1 THEN 1 ELSE 0 END) AS completions
             FROM stages st
             LEFT JOIN progress p ON p.stage_id = st.id
             GROUP BY st.id, st.stage_number, st.title
             ORDER BY st.stage_number ASC
             LIMIT 15'
        )->fetchAll();

        Response::ok([
            'kpis' => [
                'total_registrations' => $totalRegistrations,
                'eligible_active_accounts' => $activeAccounts,
                'daily_active_users' => $dau,
                'match_completion_rate_pct' => $totalMatches > 0 ? round(($completedMatches / $totalMatches) * 100, 1) : 0.0,
                'live_room_occupancy' => $liveRooms,
                'tokens_issued' => TokenEngine::formatTokens($totalIssuedMicro),
                'certificates_issued' => $certsApproved,
                'medals_delivered' => $medalsDelivered,
            ],
            'subject_accuracy' => $subjectStats,
            'stage_progress' => $stageStats,
            'consent_status' => $consentStats,
            'note' => 'All metrics are computed directly from authorized database records.',
        ]);
    }
}
