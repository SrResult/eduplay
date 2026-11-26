<?php
declare(strict_types=1);

namespace EduPlay;

use PDO;

final class GameEngine
{
    public static function canAccessStage(int $userId, int $stageId): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT * FROM stages WHERE id = ? AND is_active = 1');
        $stmt->execute([$stageId]);
        $stage = $stmt->fetch();
        if (!$stage) {
            return ['allowed' => false, 'reason' => 'Stage not found or inactive.', 'stage' => null];
        }

        $prereqId = $stage['prerequisite_stage_id'] !== null ? (int)$stage['prerequisite_stage_id'] : null;
        if ($prereqId !== null) {
            $pStmt = $pdo->prepare('SELECT is_completed FROM progress WHERE user_id = ? AND stage_id = ?');
            $pStmt->execute([$userId, $prereqId]);
            $done = (int)$pStmt->fetchColumn();
            if ($done !== 1) {
                return [
                    'allowed' => false,
                    'reason' => "Complete Stage {$prereqId} first to unlock Stage {$stage['stage_number']}.",
                    'stage' => $stage,
                ];
            }
        }

        return ['allowed' => true, 'reason' => null, 'stage' => $stage];
    }

    /**
     * Select equivalent published questions for a stage (or fallback to stage world/difficulty if needed).
     * @return array<int, array<string, mixed>>
     */
    public static function selectQuestionsForStage(int $stageId, int $count): array
    {
        $pdo = Database::pdo();
        $limit = max(1, min(50, $count));
        $randFn = Database::isSqlite() ? 'RANDOM()' : 'RAND()';
        $stmt = $pdo->prepare(
            "SELECT * FROM questions
             WHERE stage_id = ? AND review_status = 'published'
             ORDER BY {$randFn}
             LIMIT {$limit}"
        );
        $stmt->execute([$stageId]);
        $questions = $stmt->fetchAll();

        if (count($questions) < $limit) {
            $haveIds = array_map(static fn(array $q): int => (int)$q['id'], $questions);
            $needed = max(1, $limit - count($questions));
            $placeholders = $haveIds ? implode(',', array_fill(0, count($haveIds), '?')) : '0';
            $sql = "SELECT * FROM questions WHERE review_status = 'published' AND id NOT IN ({$placeholders}) ORDER BY {$randFn} LIMIT {$needed}";
            $fStmt = $pdo->prepare($sql);
            $fStmt->execute($haveIds);
            $questions = array_merge($questions, $fStmt->fetchAll());
        }

        return $questions;
    }

    /**
     * Format a question for client delivery WITHOUT revealing correct answers or explanations.
     * @return array<string, mixed>
     */
    public static function sanitizeQuestionForClient(array $question, int $matchQuestionId, int $order, int $timeLimitSec): array
    {
        $pdo = Database::pdo();
        $oStmt = $pdo->prepare(
            'SELECT id, option_key, option_text, sort_order, meta_json
             FROM question_options
             WHERE question_id = ?
             ORDER BY sort_order ASC, id ASC'
        );
        $oStmt->execute([$question['id']]);
        $options = $oStmt->fetchAll();

        $sanitizedOptions = array_map(static function (array $opt): array {
            $meta = $opt['meta_json'] ? json_decode((string)$opt['meta_json'], true) : null;
            // Never leak answer_order or pair_match key if it reveals answer directly; for memory_match we send card_id & label
            if (is_array($meta)) {
                unset($meta['correct_order'], $meta['expected_value']);
            }
            return [
                'id' => (int)$opt['id'],
                'key' => $opt['option_key'],
                'text' => $opt['option_text'],
                'meta' => $meta,
            ];
        }, $options);

        return [
            'match_question_id' => $matchQuestionId,
            'question_id' => (int)$question['id'],
            'order' => $order,
            'type' => $question['question_type'],
            'difficulty' => $question['difficulty'],
            'prompt' => $question['prompt_text'],
            'media_url' => $question['media_url'],
            'media_alt' => $question['media_alt'],
            'time_limit_sec' => $timeLimitSec,
            'is_demo' => (int)$question['is_demo'] === 1,
            'options' => $sanitizedOptions,
        ];
    }

    /**
     * Server-side answer evaluation across all 12 game formats.
     * @param mixed $submittedPayload
     * @return array{is_correct: bool, points_awarded: int, correct_key: mixed, explanation: string}
     */
    public static function evaluateAnswer(int $questionId, mixed $submittedPayload, int $maxPoints = 100): array
    {
        $pdo = Database::pdo();
        $qStmt = $pdo->prepare('SELECT question_type, explanation FROM questions WHERE id = ?');
        $qStmt->execute([$questionId]);
        $question = $qStmt->fetch();
        if (!$question) {
            return ['is_correct' => false, 'points_awarded' => 0, 'correct_key' => null, 'explanation' => ''];
        }

        $oStmt = $pdo->prepare('SELECT option_key, option_text, is_correct, meta_json FROM question_options WHERE question_id = ? ORDER BY sort_order ASC, id ASC');
        $oStmt->execute([$questionId]);
        $options = $oStmt->fetchAll();

        $type = (string)$question['question_type'];
        $isCorrect = false;
        $correctRef = null;

        switch ($type) {
            case 'timeline':
            case 'accessible_sort':
                // Expect submittedPayload to be an ordered array of option keys
                $expectedOrder = [];
                foreach ($options as $opt) {
                    $meta = $opt['meta_json'] ? json_decode((string)$opt['meta_json'], true) : [];
                    $pos = isset($meta['correct_order']) ? (int)$meta['correct_order'] : 0;
                    $expectedOrder[$pos] = $opt['option_key'];
                }
                ksort($expectedOrder);
                $expectedList = array_values($expectedOrder);
                $correctRef = $expectedList;
                $submittedList = is_array($submittedPayload) ? array_values(array_map('strval', $submittedPayload)) : [];
                $isCorrect = ($submittedList === $expectedList && $expectedList !== []);
                break;

            case 'memory_match':
                // Expect submittedPayload to be array of matched pair keys or {completed: true, pairs: [...]}
                $correctPairs = [];
                foreach ($options as $opt) {
                    $meta = $opt['meta_json'] ? json_decode((string)$opt['meta_json'], true) : [];
                    if (isset($meta['pair_id'])) {
                        $correctPairs[(string)$meta['pair_id']][] = $opt['option_key'];
                    }
                }
                $correctRef = array_values($correctPairs);
                if (is_array($submittedPayload) && isset($submittedPayload['pairs']) && is_array($submittedPayload['pairs'])) {
                    $matchedCount = 0;
                    foreach ($submittedPayload['pairs'] as $pair) {
                        if (is_array($pair) && count($pair) === 2) {
                            foreach ($correctPairs as $cp) {
                                sort($cp);
                                $sp = array_map('strval', $pair);
                                sort($sp);
                                if ($cp === $sp) {
                                    $matchedCount++;
                                    break;
                                }
                            }
                        }
                    }
                    $isCorrect = ($matchedCount === count($correctPairs) && count($correctPairs) > 0);
                }
                break;

            case 'word_build':
            case 'math':
                // Can be selected option_key OR typed text/numeric answer matching the correct option
                $correctOpt = null;
                foreach ($options as $opt) {
                    if ((int)$opt['is_correct'] === 1) {
                        $correctOpt = $opt;
                        break;
                    }
                }
                if ($correctOpt) {
                    $correctRef = $correctOpt['option_key'];
                    $subStr = is_scalar($submittedPayload) ? trim((string)$submittedPayload) : '';
                    $isCorrect = strcasecmp($subStr, (string)$correctOpt['option_key']) === 0
                        || strcasecmp($subStr, trim((string)$correctOpt['option_text'])) === 0;
                }
                break;

            default:
                // mcq, true_false, image_id, pattern, map_quiz, scenario, governance_case
                $correctKeys = [];
                foreach ($options as $opt) {
                    if ((int)$opt['is_correct'] === 1) {
                        $correctKeys[] = (string)$opt['option_key'];
                    }
                }
                $correctRef = $correctKeys[0] ?? null;
                $subStr = is_scalar($submittedPayload) ? trim((string)$submittedPayload) : '';
                $isCorrect = $subStr !== '' && in_array($subStr, $correctKeys, true);
                break;
        }

        return [
            'is_correct' => $isCorrect,
            'points_awarded' => $isCorrect ? $maxPoints : 0,
            'correct_key' => $correctRef,
            'explanation' => (string)$question['explanation'],
        ];
    }

    /**
     * Record stage progress and check achievements & certificate eligibility.
     * @return array<string, mixed>
     */
    public static function recordStageProgress(int $userId, int $stageId, float $accuracyPct, int $passingScorePct): array
    {
        $pdo = Database::pdo();
        $qualified = ($accuracyPct >= $passingScorePct);
        $now = Database::nowSql();

        $pStmt = $pdo->prepare('SELECT * FROM progress WHERE user_id = ? AND stage_id = ?');
        $pStmt->execute([$userId, $stageId]);
        $existing = $pStmt->fetch();

        $isFirstCompletion = false;
        if (!$existing) {
            $ins = $pdo->prepare(
                'INSERT INTO progress (user_id, stage_id, attempts_count, best_score_pct, is_completed, first_completed_at, first_reward_claimed, last_played_at)
                 VALUES (?, ?, 1, ?, ?, ?, 0, ?)'
            );
            $ins->execute([
                $userId,
                $stageId,
                $accuracyPct,
                $qualified ? 1 : 0,
                $qualified ? $now : null,
                $now,
            ]);
            $isFirstCompletion = $qualified;
        } else {
            $best = max((float)$existing['best_score_pct'], $accuracyPct);
            $wasCompleted = (int)$existing['is_completed'] === 1;
            $nowCompleted = $wasCompleted || $qualified;
            $firstAt = $existing['first_completed_at'] ?? ($qualified ? $now : null);
            $isFirstCompletion = (!$wasCompleted && $qualified);

            $upd = $pdo->prepare(
                'UPDATE progress SET attempts_count = attempts_count + 1, best_score_pct = ?, is_completed = ?, first_completed_at = ?, last_played_at = ?
                 WHERE user_id = ? AND stage_id = ?'
            );
            $upd->execute([$best, $nowCompleted ? 1 : 0, $firstAt, $now, $userId, $stageId]);
        }

        // Update profile stages_completed, level, XP, and daily streak
        $cntStmt = $pdo->prepare('SELECT COUNT(*) FROM progress WHERE user_id = ? AND is_completed = 1');
        $cntStmt->execute([$userId]);
        $completedCount = (int)$cntStmt->fetchColumn();

        $xpGain = $qualified ? 50 : 15;
        $newLevel = max(1, (int)floor($completedCount / 5) + 1);
        $today = gmdate('Y-m-d');

        $profStmt = $pdo->prepare('SELECT last_active_date, daily_streak FROM profiles WHERE user_id = ?');
        $profStmt->execute([$userId]);
        $prof = $profStmt->fetch();
        $streak = $prof ? (int)$prof['daily_streak'] : 0;
        $lastDate = $prof['last_active_date'] ?? null;
        if ($lastDate !== $today) {
            $yesterday = gmdate('Y-m-d', strtotime('-1 day'));
            $streak = ($lastDate === $yesterday) ? $streak + 1 : 1;
        }

        $updProf = $pdo->prepare(
            'UPDATE profiles SET stages_completed = ?, level = ?, total_xp = total_xp + ?, daily_streak = ?, last_active_date = ? WHERE user_id = ?'
        );
        $updProf->execute([$completedCount, $newLevel, $xpGain, $streak, $today, $userId]);

        // Check if all 50 stages are completed -> mark eligible for certificate verification
        $certEligible = false;
        if ($completedCount >= 50) {
            $certEligible = self::ensureCertificateEligibility($userId);
        }

        self::evaluateAchievements($userId, $completedCount, $streak);

        return [
            'stage_qualified' => $qualified,
            'is_first_completion' => $isFirstCompletion,
            'stages_completed' => $completedCount,
            'certificate_eligible' => $certEligible,
        ];
    }

    public static function ensureCertificateEligibility(int $userId): bool
    {
        $pdo = Database::pdo();
        $chk = $pdo->prepare('SELECT id FROM certificates WHERE user_id = ? LIMIT 1');
        $chk->execute([$userId]);
        if ($chk->fetchColumn()) {
            return true;
        }

        $ngoStmt = $pdo->query('SELECT id FROM ngo_profiles WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        $ngoId = (int)($ngoStmt->fetchColumn() ?: 1);

        $profStmt = $pdo->prepare('SELECT display_name FROM profiles WHERE user_id = ?');
        $profStmt->execute([$userId]);
        $displayName = (string)($profStmt->fetchColumn() ?: 'EduPlay Scholar');

        $code = 'EDU-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 8)) . '-' . gmdate('Y');
        $verHash = hash('sha256', $code . '|' . $userId . '|' . Env::get('APP_KEY', 'eduplay'));

        $ins = $pdo->prepare(
            'INSERT INTO certificates (certificate_code, user_id, student_certificate_name, ngo_profile_id, achievement_title, status, verification_hash, issued_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $code,
            $userId,
            $displayName,
            $ngoId,
            'Completion of All 50 EduPlay Learning Stages',
            'pending_approval',
            $verHash,
            Database::nowSql(),
        ]);

        // Create medal claim in 'eligible' state
        $certId = (int)$pdo->lastInsertId();
        $mc = $pdo->prepare('INSERT INTO medal_claims (user_id, certificate_id, status, created_at) VALUES (?, ?, ?, ?)');
        $mc->execute([$userId, $certId, 'eligible', Database::nowSql()]);

        $notif = $pdo->prepare('INSERT INTO notifications (user_id, title, body, category, action_url, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        $notif->execute([
            $userId,
            'All 50 Stages Completed — Certificate Pending Verification',
            'Congratulations! You completed all 50 stages. Your NGO appreciation certificate is now queued for verification and approval.',
            'achievement',
            '/profile',
            Database::nowSql(),
        ]);

        return true;
    }

    private static function evaluateAchievements(int $userId, int $completedCount, int $streak): void
    {
        $pdo = Database::pdo();
        $achs = $pdo->query('SELECT * FROM achievements WHERE is_active = 1')->fetchAll();
        foreach ($achs as $a) {
            $earned = false;
            if ($a['criteria_type'] === 'stages_completed' && $completedCount >= (int)$a['criteria_value']) {
                $earned = true;
            } elseif ($a['criteria_type'] === 'daily_streak' && $streak >= (int)$a['criteria_value']) {
                $earned = true;
            }
            if ($earned) {
                if (Database::isSqlite()) {
                    $ins = $pdo->prepare('INSERT OR IGNORE INTO user_achievements (user_id, achievement_id, earned_at) VALUES (?, ?, ?)');
                } else {
                    $ins = $pdo->prepare('INSERT IGNORE INTO user_achievements (user_id, achievement_id, earned_at) VALUES (?, ?, ?)');
                }
                $ins->execute([$userId, $a['id'], Database::nowSql()]);
            }
        }
    }
}
