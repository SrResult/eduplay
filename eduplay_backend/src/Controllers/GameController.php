<?php
declare(strict_types=1);

namespace EduPlay\Controllers;

use EduPlay\Auth;
use EduPlay\Database;
use EduPlay\Env;
use EduPlay\GameEngine;
use EduPlay\Response;
use EduPlay\Router;
use EduPlay\Security;
use EduPlay\TokenEngine;
use PDO;

final class GameController
{
    public static function startSolo(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $stageId = (int)($params['stageId'] ?? 0);

        $access = GameEngine::canAccessStage($userId, $stageId);
        if (!$access['allowed']) {
            Response::error((string)$access['reason'], 403, 'STAGE_LOCKED');
        }
        $stage = $access['stage'];
        if ($stage['mode'] !== 'solo') {
            Response::error('This stage is a multiplayer stage. Please join or create a multiplayer room.', 400, 'MULTIPLAYER_STAGE');
        }

        $questions = GameEngine::selectQuestionsForStage($stageId, (int)$stage['question_count']);
        if ($questions === []) {
            Response::error('No published questions available for this stage yet.', 503, 'NO_QUESTIONS');
        }

        // Accessibility extended timer accommodation (1.5x if enabled)
        $userPayload = AuthController::buildUserPayload($userId);
        $extended = !empty($userPayload['accessibility']['extended_timer']);
        $timeLimit = (int)$stage['time_per_question_sec'];
        if ($extended) {
            $timeLimit = (int)ceil($timeLimit * 1.5);
        }

        $now = Database::nowSql();
        $matchData = Database::transaction(function (PDO $pdo) use ($stageId, $userId, $questions, $timeLimit, $now): array {
            $mStmt = $pdo->prepare("INSERT INTO matches (room_id, stage_id, created_by_user_id, mode, status, current_question_idx, question_started_at, started_at, server_seed) VALUES (NULL, ?, ?, 'solo', 'in_progress', 0, ?, ?, ?)");
            $mStmt->execute([$stageId, $userId, $now, $now, Security::randomToken(16)]);
            $matchId = (int)$pdo->lastInsertId();

            $clientQuestions = [];
            $mqStmt = $pdo->prepare('INSERT INTO match_questions (match_id, question_id, question_order, max_points, time_limit_sec, revealed_at) VALUES (?, ?, ?, 100, ?, ?)');
            foreach ($questions as $idx => $q) {
                $mqStmt->execute([$matchId, $q['id'], $idx + 1, $timeLimit, $idx === 0 ? $now : null]);
                $mqId = (int)$pdo->lastInsertId();
                $clientQuestions[] = GameEngine::sanitizeQuestionForClient($q, $mqId, $idx + 1, $timeLimit);
            }

            return ['match_id' => $matchId, 'questions' => $clientQuestions];
        });

        Response::ok([
            'match_id' => $matchData['match_id'],
            'stage' => $stage,
            'questions' => $matchData['questions'],
        ], [], 201);
    }

    public static function submitAnswer(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $matchId = (int)($params['matchId'] ?? 0);
        $body = Router::jsonBody();

        $mqId = (int)($body['match_question_id'] ?? 0);
        $submitted = $body['answer'] ?? null;
        $clientTimeMs = max(0, (int)($body['response_time_ms'] ?? 0));

        $pdo = Database::pdo();
        $mStmt = $pdo->prepare('SELECT * FROM matches WHERE id = ?');
        $mStmt->execute([$matchId]);
        $match = $mStmt->fetch();
        if (!$match || $match['status'] !== 'in_progress') {
            Response::error('Match is not active.', 400, 'MATCH_NOT_ACTIVE');
        }

        // Verify ownership / participant membership (IDOR protection)
        if ($match['mode'] === 'solo') {
            if ((int)$match['created_by_user_id'] !== $userId) {
                Response::error('You do not have access to this solo match.', 403, 'FORBIDDEN');
            }
        } elseif ($match['mode'] === 'multiplayer') {
            $pChk = $pdo->prepare("SELECT 1 FROM participants WHERE room_id = ? AND user_id = ? AND connection_status != 'left'");
            $pChk->execute([$match['room_id'], $userId]);
            if (!$pChk->fetchColumn()) {
                Response::error('You are not a participant in this match.', 403, 'NOT_PARTICIPANT');
            }
        }

        $mqStmt = $pdo->prepare('SELECT * FROM match_questions WHERE id = ? AND match_id = ?');
        $mqStmt->execute([$mqId, $matchId]);
        $mq = $mqStmt->fetch();
        if (!$mq) {
            Response::error('Question does not belong to this match.', 404, 'QUESTION_NOT_FOUND');
        }

        // Prevent duplicate submission
        $dupStmt = $pdo->prepare('SELECT id FROM answers WHERE match_question_id = ? AND user_id = ?');
        $dupStmt->execute([$mqId, $userId]);
        if ($dupStmt->fetchColumn()) {
            Response::error('Answer already submitted for this question.', 409, 'DUPLICATE_ANSWER');
        }

        $eval = GameEngine::evaluateAnswer((int)$mq['question_id'], $submitted, (int)$mq['max_points']);
        $now = Database::nowSql();

        $ins = $pdo->prepare(
            'INSERT INTO answers (match_id, match_question_id, user_id, selected_option_json, is_correct, points_awarded, response_time_ms, submitted_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([
            $matchId,
            $mqId,
            $userId,
            json_encode($submitted, JSON_UNESCAPED_UNICODE),
            $eval['is_correct'] ? 1 : 0,
            $eval['points_awarded'],
            $clientTimeMs,
            $now,
        ]);

        Response::ok([
            'is_correct' => $eval['is_correct'],
            'points_awarded' => $eval['points_awarded'],
            'correct_key' => $eval['correct_key'],
            'explanation' => $eval['explanation'],
        ]);
    }

    public static function finishSolo(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $matchId = (int)($params['matchId'] ?? 0);

        $pdo = Database::pdo();
        $result = Database::transaction(function (PDO $pdo) use ($matchId, $userId): array {
            $forUpdate = Database::forUpdateClause();
            $mStmt = $pdo->prepare("SELECT * FROM matches WHERE id = ?{$forUpdate}");
            $mStmt->execute([$matchId]);
            $match = $mStmt->fetch();
            if (!$match || $match['mode'] !== 'solo') {
                Response::error('Solo match not found.', 404, 'NOT_FOUND');
            }
            if ((int)$match['created_by_user_id'] !== $userId) {
                Response::error('You do not have access to this solo match.', 403, 'FORBIDDEN');
            }

            // Idempotent return if already completed
            if ($match['status'] === 'completed') {
                $rStmt = $pdo->prepare('SELECT * FROM results WHERE match_id = ? AND user_id = ?');
                $rStmt->execute([$matchId, $userId]);
                $existingRes = $rStmt->fetch();
                if ($existingRes) {
                    return [
                        'already_settled' => true,
                        'total_score' => (int)$existingRes['total_score'],
                        'correct_count' => (int)$existingRes['correct_count'],
                        'total_questions' => (int)$existingRes['total_questions'],
                        'accuracy_pct' => (float)$existingRes['accuracy_pct'],
                        'stage_qualified' => (int)$existingRes['stage_qualified'] === 1,
                        'tokens_awarded' => TokenEngine::formatTokens((int)$existingRes['tokens_awarded_micro']),
                        'balance' => TokenEngine::formatTokens(TokenEngine::getBalanceMicro($userId)),
                    ];
                }
            }

            $stageStmt = $pdo->prepare('SELECT * FROM stages WHERE id = ?');
            $stageStmt->execute([$match['stage_id']]);
            $stage = $stageStmt->fetch();

            $qCntStmt = $pdo->prepare('SELECT COUNT(*) FROM match_questions WHERE match_id = ?');
            $qCntStmt->execute([$matchId]);
            $totalQuestions = max(1, (int)$qCntStmt->fetchColumn());

            $aStmt = $pdo->prepare('SELECT COALESCE(SUM(points_awarded), 0) AS score, COALESCE(SUM(is_correct), 0) AS correct FROM answers WHERE match_id = ? AND user_id = ?');
            $aStmt->execute([$matchId, $userId]);
            $agg = $aStmt->fetch();

            $totalScore = (int)$agg['score'];
            $correctCount = (int)$agg['correct'];
            $accuracyPct = round(($correctCount / $totalQuestions) * 100, 2);

            $prog = GameEngine::recordStageProgress($userId, (int)$stage['id'], $accuracyPct, (int)$stage['passing_score_pct']);

            $tokensMicro = 0;
            if ($prog['stage_qualified']) {
                $tokensMicro = TokenEngine::grantSoloStageReward($userId, (int)$stage['id'], $matchId);
            }

            $now = Database::nowSql();
            $pdo->prepare("UPDATE matches SET status = 'completed', ended_at = ? WHERE id = ?")->execute([$now, $matchId]);
            $pdo->prepare(
                'INSERT INTO results (match_id, user_id, total_score, correct_count, total_questions, accuracy_pct, is_winner, rank_position, stage_qualified, reward_eligible, tokens_awarded_micro, settled_at)
                 VALUES (?, ?, ?, ?, ?, ?, 1, 1, ?, ?, ?, ?)'
            )->execute([
                $matchId,
                $userId,
                $totalScore,
                $correctCount,
                $totalQuestions,
                $accuracyPct,
                $prog['stage_qualified'] ? 1 : 0,
                $tokensMicro > 0 ? 1 : 0,
                $tokensMicro,
                $now,
            ]);

            return [
                'already_settled' => false,
                'total_score' => $totalScore,
                'correct_count' => $correctCount,
                'total_questions' => $totalQuestions,
                'accuracy_pct' => $accuracyPct,
                'stage_qualified' => $prog['stage_qualified'],
                'tokens_awarded' => TokenEngine::formatTokens($tokensMicro),
                'tokens_awarded_micro' => $tokensMicro,
                'stages_completed' => $prog['stages_completed'],
                'balance' => TokenEngine::formatTokens(TokenEngine::getBalanceMicro($userId)),
            ];
        });

        Response::ok($result);
    }

    public static function listRooms(): void
    {
        Auth::requireUser();
        $stageId = isset($_GET['stage_id']) ? (int)$_GET['stage_id'] : 0;
        $pdo = Database::pdo();

        $sql = "SELECT r.id, r.room_code, r.stage_id, r.visibility, r.status, r.min_players, r.max_players, r.created_at,
                       s.stage_number, s.title AS stage_title, s.world_name,
                       (SELECT COUNT(*) FROM participants p WHERE p.room_id = r.id AND p.connection_status != 'left') AS player_count
                FROM rooms r
                JOIN stages s ON s.id = r.stage_id
                WHERE r.status IN ('waiting', 'countdown') AND r.visibility = 'public'";
        $params = [];
        if ($stageId > 0) {
            $sql .= ' AND r.stage_id = ?';
            $params[] = $stageId;
        }
        $sql .= ' ORDER BY r.id DESC LIMIT 20';

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        Response::ok($stmt->fetchAll());
    }

    public static function createRoom(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();

        $stageId = (int)($body['stage_id'] ?? 0);
        $visibility = in_array($body['visibility'] ?? 'public', ['public', 'private'], true) ? $body['visibility'] : 'public';

        $access = GameEngine::canAccessStage($userId, $stageId);
        if (!$access['allowed']) {
            Response::error((string)$access['reason'], 403, 'STAGE_LOCKED');
        }
        $stage = $access['stage'];
        if ($stage['mode'] !== 'multiplayer') {
            Response::error('Multiplayer rooms are only available for Stages 6-50.', 400, 'SOLO_STAGE');
        }

        $roomCode = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $now = Database::nowSql();

        $roomId = Database::transaction(function (PDO $pdo) use ($roomCode, $stageId, $userId, $visibility, $stage, $now): int {
            $rStmt = $pdo->prepare(
                "INSERT INTO rooms (room_code, stage_id, host_user_id, visibility, status, min_players, max_players, question_count, created_at)
                 VALUES (?, ?, ?, ?, 'waiting', ?, ?, ?, ?)"
            );
            $rStmt->execute([
                $roomCode,
                $stageId,
                $userId,
                $visibility,
                (int)$stage['min_players'],
                (int)$stage['max_players'],
                (int)$stage['question_count'],
                $now,
            ]);
            $rid = (int)$pdo->lastInsertId();

            $pStmt = $pdo->prepare("INSERT INTO participants (room_id, user_id, is_ready, connection_status, last_heartbeat_at, joined_at) VALUES (?, ?, 1, 'connected', ?, ?)");
            $pStmt->execute([$rid, $userId, $now, $now]);
            return $rid;
        });

        Response::ok(['room_id' => $roomId, 'room_code' => $roomCode, 'stage_id' => $stageId], [], 201);
    }

    public static function joinRoom(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();

        $roomCode = strtoupper(trim((string)($body['room_code'] ?? '')));
        $roomId = (int)($body['room_id'] ?? 0);

        $pdo = Database::pdo();
        $stmt = $roomCode !== ''
            ? $pdo->prepare('SELECT * FROM rooms WHERE room_code = ? LIMIT 1')
            : $pdo->prepare('SELECT * FROM rooms WHERE id = ? LIMIT 1');
        $stmt->execute([$roomCode !== '' ? $roomCode : $roomId]);
        $room = $stmt->fetch();

        if (!$room) {
            Response::error('Multiplayer room not found.', 404, 'ROOM_NOT_FOUND');
        }

        $access = GameEngine::canAccessStage($userId, (int)$room['stage_id']);
        if (!$access['allowed']) {
            Response::error((string)$access['reason'], 403, 'STAGE_LOCKED');
        }

        Database::transaction(function (PDO $pdo) use ($room, $userId): void {
            $forUpdate = Database::forUpdateClause();
            $rStmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?{$forUpdate}");
            $rStmt->execute([$room['id']]);
            $lockedRoom = $rStmt->fetch();

            // Allow reconnect if already a participant
            $existStmt = $pdo->prepare('SELECT id FROM participants WHERE room_id = ? AND user_id = ?');
            $existStmt->execute([$lockedRoom['id'], $userId]);
            $existingId = $existStmt->fetchColumn();
            $now = Database::nowSql();

            if ($existingId) {
                $pdo->prepare("UPDATE participants SET connection_status = 'connected', last_heartbeat_at = ? WHERE id = ?")
                    ->execute([$now, $existingId]);
                return;
            }

            if (!in_array($lockedRoom['status'], ['waiting', 'countdown'], true)) {
                Response::error('This match has already started.', 409, 'MATCH_ALREADY_STARTED');
            }

            $cntStmt = $pdo->prepare("SELECT COUNT(*) FROM participants WHERE room_id = ? AND connection_status != 'left'");
            $cntStmt->execute([$lockedRoom['id']]);
            if ((int)$cntStmt->fetchColumn() >= (int)$lockedRoom['max_players']) {
                Response::error('This room is full (maximum 4 players).', 409, 'ROOM_FULL');
            }

            $pdo->prepare("INSERT INTO participants (room_id, user_id, is_ready, connection_status, last_heartbeat_at, joined_at) VALUES (?, ?, 0, 'connected', ?, ?)")
                ->execute([$lockedRoom['id'], $userId, $now, $now]);
        });

        Response::ok(['room_id' => (int)$room['id'], 'room_code' => $room['room_code'], 'stage_id' => (int)$room['stage_id']]);
    }

    public static function matchmake(): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();
        $stageId = (int)($body['stage_id'] ?? 0);

        $access = GameEngine::canAccessStage($userId, $stageId);
        if (!$access['allowed']) {
            Response::error((string)$access['reason'], 403, 'STAGE_LOCKED');
        }
        $stage = $access['stage'];
        if ($stage['mode'] !== 'multiplayer') {
            Response::error('Matchmaking is only for multiplayer stages (6-50).', 400, 'SOLO_STAGE');
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT r.id, r.room_code
             FROM rooms r
             WHERE r.stage_id = ? AND r.visibility = 'public' AND r.status = 'waiting'
               AND (SELECT COUNT(*) FROM participants p WHERE p.room_id = r.id AND p.connection_status != 'left') < r.max_players
             ORDER BY r.id ASC
             LIMIT 1"
        );
        $stmt->execute([$stageId]);
        $openRoom = $stmt->fetch();

        if ($openRoom) {
            // Join existing room
            $now = Database::nowSql();
            $chk = $pdo->prepare('SELECT id FROM participants WHERE room_id = ? AND user_id = ?');
            $chk->execute([$openRoom['id'], $userId]);
            if ($chk->fetchColumn()) {
                $pdo->prepare("UPDATE participants SET connection_status = 'connected', last_heartbeat_at = ? WHERE room_id = ? AND user_id = ?")
                    ->execute([$now, $openRoom['id'], $userId]);
            } else {
                $pdo->prepare("INSERT INTO participants (room_id, user_id, is_ready, connection_status, last_heartbeat_at, joined_at) VALUES (?, ?, 1, 'connected', ?, ?)")
                    ->execute([$openRoom['id'], $userId, $now, $now]);
            }
            Response::ok(['room_id' => (int)$openRoom['id'], 'room_code' => $openRoom['room_code'], 'created' => false]);
        }

        // Otherwise create a new public room
        $roomCode = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
        $now = Database::nowSql();
        $roomId = Database::transaction(function (PDO $pdo) use ($roomCode, $stageId, $userId, $stage, $now): int {
            $rStmt = $pdo->prepare(
                "INSERT INTO rooms (room_code, stage_id, host_user_id, visibility, status, min_players, max_players, question_count, created_at)
                 VALUES (?, ?, ?, 'public', 'waiting', ?, ?, ?, ?)"
            );
            $rStmt->execute([$roomCode, $stageId, $userId, (int)$stage['min_players'], (int)$stage['max_players'], (int)$stage['question_count'], $now]);
            $rid = (int)$pdo->lastInsertId();
            $pdo->prepare("INSERT INTO participants (room_id, user_id, is_ready, connection_status, last_heartbeat_at, joined_at) VALUES (?, ?, 1, 'connected', ?, ?)")
                ->execute([$rid, $userId, $now, $now]);
            return $rid;
        });

        Response::ok(['room_id' => $roomId, 'room_code' => $roomCode, 'created' => true], [], 201);
    }

    public static function toggleReady(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $roomId = (int)($params['roomId'] ?? 0);
        $userId = (int)$session['user_id'];
        $body = Router::jsonBody();
        $ready = isset($body['is_ready']) ? ((bool)$body['is_ready'] ? 1 : 0) : 1;

        Database::pdo()->prepare('UPDATE participants SET is_ready = ?, last_heartbeat_at = ? WHERE room_id = ? AND user_id = ?')
            ->execute([$ready, Database::nowSql(), $roomId, $userId]);

        Response::ok(['is_ready' => $ready === 1]);
    }

    public static function startRoomMatch(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $roomId = (int)($params['roomId'] ?? 0);
        $userId = (int)$session['user_id'];

        $matchId = Database::transaction(function (PDO $pdo) use ($roomId, $userId): int {
            $forUpdate = Database::forUpdateClause();
            $rStmt = $pdo->prepare("SELECT * FROM rooms WHERE id = ?{$forUpdate}");
            $rStmt->execute([$roomId]);
            $room = $rStmt->fetch();
            if (!$room) {
                Response::error('Room not found.', 404, 'ROOM_NOT_FOUND');
            }
            if ((int)$room['host_user_id'] !== $userId) {
                Response::error('Only the room host can start the match.', 403, 'NOT_HOST');
            }
            if ($room['status'] === 'in_progress') {
                $mStmt = $pdo->prepare('SELECT id FROM matches WHERE room_id = ? ORDER BY id DESC LIMIT 1');
                $mStmt->execute([$roomId]);
                return (int)$mStmt->fetchColumn();
            }

            $pStmt = $pdo->prepare("SELECT COUNT(*) FROM participants WHERE room_id = ? AND connection_status != 'left' AND is_ready = 1");
            $pStmt->execute([$roomId]);
            $readyCount = (int)$pStmt->fetchColumn();
            if ($readyCount < (int)$room['min_players']) {
                Response::error("At least {$room['min_players']} ready players are required to start.", 400, 'NOT_ENOUGH_PLAYERS');
            }

            $stageStmt = $pdo->prepare('SELECT * FROM stages WHERE id = ?');
            $stageStmt->execute([$room['stage_id']]);
            $stage = $stageStmt->fetch();

            $questions = GameEngine::selectQuestionsForStage((int)$room['stage_id'], (int)$room['question_count']);
            $now = Database::nowSql();

            $pdo->prepare("UPDATE rooms SET status = 'in_progress', started_at = ? WHERE id = ?")->execute([$now, $roomId]);

            $mStmt = $pdo->prepare("INSERT INTO matches (room_id, stage_id, mode, status, current_question_idx, question_started_at, started_at, server_seed) VALUES (?, ?, 'multiplayer', 'in_progress', 0, ?, ?, ?)");
            $mStmt->execute([$roomId, $room['stage_id'], $now, $now, Security::randomToken(16)]);
            $mid = (int)$pdo->lastInsertId();

            $mqStmt = $pdo->prepare('INSERT INTO match_questions (match_id, question_id, question_order, max_points, time_limit_sec, revealed_at) VALUES (?, ?, ?, 100, ?, ?)');
            foreach ($questions as $idx => $q) {
                $mqStmt->execute([$mid, $q['id'], $idx + 1, (int)$stage['time_per_question_sec'], $idx === 0 ? $now : null]);
            }

            return $mid;
        });

        Response::ok(['match_id' => $matchId, 'status' => 'in_progress']);
    }

    /**
     * HTTP Polling endpoint for multiplayer room & active match state (Hostinger shared-hosting compatible).
     */
    public static function roomState(array $params): void
    {
        $session = Auth::requireUser();
        $roomId = (int)($params['roomId'] ?? 0);
        $userId = (int)$session['user_id'];
        $pdo = Database::pdo();

        // Verify caller is a participant in this room (IDOR protection)
        $partChk = $pdo->prepare("SELECT 1 FROM participants WHERE room_id = ? AND user_id = ? AND connection_status != 'left'");
        $partChk->execute([$roomId, $userId]);
        if (!$partChk->fetchColumn()) {
            Response::error('You are not a participant in this room.', 403, 'FORBIDDEN');
        }

        // Update heartbeat for caller
        $now = Database::nowSql();
        $pdo->prepare("UPDATE participants SET last_heartbeat_at = ?, connection_status = 'connected' WHERE room_id = ? AND user_id = ?")
            ->execute([$now, $roomId, $userId]);

        // Mark stale players as disconnected (not 'left', so they can reconnect)
        $timeoutSec = max(10, Env::int('MULTIPLAYER_HEARTBEAT_TIMEOUT_SEC', 25));
        $cutoff = gmdate('Y-m-d H:i:s', time() - $timeoutSec);
        $pdo->prepare("UPDATE participants SET connection_status = 'disconnected' WHERE room_id = ? AND connection_status = 'connected' AND last_heartbeat_at < ?")
            ->execute([$roomId, $cutoff]);

        $rStmt = $pdo->prepare(
            'SELECT r.*, s.stage_number, s.title AS stage_title, s.world_name, s.time_per_question_sec, s.passing_score_pct
             FROM rooms r
             JOIN stages s ON s.id = r.stage_id
             WHERE r.id = ?'
        );
        $rStmt->execute([$roomId]);
        $room = $rStmt->fetch();
        if (!$room) {
            Response::error('Room not found.', 404, 'ROOM_NOT_FOUND');
        }

        $pStmt = $pdo->prepare(
            "SELECT p.user_id, p.is_ready, p.connection_status, pr.display_name, pr.alias_code, pr.avatar_id
             FROM participants p
             JOIN profiles pr ON pr.user_id = p.user_id
             WHERE p.room_id = ? AND p.connection_status != 'left'
             ORDER BY p.joined_at ASC"
        );
        $pStmt->execute([$roomId]);
        $participants = $pStmt->fetchAll();

        $matchPayload = null;
        if (in_array($room['status'], ['in_progress', 'completed'], true)) {
            $mStmt = $pdo->prepare('SELECT * FROM matches WHERE room_id = ? ORDER BY id DESC LIMIT 1');
            $mStmt->execute([$roomId]);
            $match = $mStmt->fetch();
            if ($match) {
                $mqStmt = $pdo->prepare(
                    'SELECT mq.id AS mq_id, mq.question_order, mq.time_limit_sec, q.*
                     FROM match_questions mq
                     JOIN questions q ON q.id = mq.question_id
                     WHERE mq.match_id = ?
                     ORDER BY mq.question_order ASC'
                );
                $mqStmt->execute([$match['id']]);
                $mqRows = $mqStmt->fetchAll();
                $questions = array_map(
                    static fn(array $row): array => GameEngine::sanitizeQuestionForClient($row, (int)$row['mq_id'], (int)$row['question_order'], (int)$row['time_limit_sec']),
                    $mqRows
                );

                // Live scoreboard
                $scStmt = $pdo->prepare(
                    'SELECT user_id, COALESCE(SUM(points_awarded), 0) AS score, COUNT(id) AS answered
                     FROM answers WHERE match_id = ? GROUP BY user_id'
                );
                $scStmt->execute([$match['id']]);
                $scores = $scStmt->fetchAll();

                $resStmt = $pdo->prepare(
                    'SELECT r.*, pr.display_name, pr.alias_code
                     FROM results r
                     JOIN profiles pr ON pr.user_id = r.user_id
                     WHERE r.match_id = ?
                     ORDER BY r.rank_position ASC, r.user_id ASC'
                );
                $resStmt->execute([$match['id']]);
                $results = $resStmt->fetchAll();

                $matchPayload = [
                    'match_id' => (int)$match['id'],
                    'status' => $match['status'],
                    'current_question_idx' => (int)$match['current_question_idx'],
                    'questions' => $questions,
                    'scores' => $scores,
                    'results' => $results,
                ];
            }
        }

        Response::ok([
            'room' => $room,
            'participants' => $participants,
            'match' => $matchPayload,
            'server_time_utc' => gmdate('Y-m-d\TH:i:s\Z'),
        ]);
    }

    public static function finishMatch(array $params): void
    {
        $session = Auth::requireUser();
        Auth::verifyCsrf($session);
        $matchId = (int)($params['matchId'] ?? 0);

        $settled = Database::transaction(function (PDO $pdo) use ($matchId): array {
            $forUpdate = Database::forUpdateClause();
            $mStmt = $pdo->prepare("SELECT * FROM matches WHERE id = ?{$forUpdate}");
            $mStmt->execute([$matchId]);
            $match = $mStmt->fetch();
            if (!$match || $match['mode'] !== 'multiplayer') {
                Response::error('Multiplayer match not found.', 404, 'NOT_FOUND');
            }

            // Idempotent return if already settled
            if ($match['status'] === 'completed') {
                $rStmt = $pdo->prepare(
                    'SELECT r.*, pr.display_name, pr.alias_code
                     FROM results r
                     JOIN profiles pr ON pr.user_id = r.user_id
                     WHERE r.match_id = ?
                     ORDER BY r.rank_position ASC, r.user_id ASC'
                );
                $rStmt->execute([$matchId]);
                return ['already_settled' => true, 'results' => $rStmt->fetchAll()];
            }

            $stageStmt = $pdo->prepare('SELECT * FROM stages WHERE id = ?');
            $stageStmt->execute([$match['stage_id']]);
            $stage = $stageStmt->fetch();

            $qCntStmt = $pdo->prepare('SELECT COUNT(*) FROM match_questions WHERE match_id = ?');
            $qCntStmt->execute([$matchId]);
            $totalQuestions = max(1, (int)$qCntStmt->fetchColumn());

            $pStmt = $pdo->prepare("SELECT user_id FROM participants WHERE room_id = ? AND connection_status != 'left'");
            $pStmt->execute([$match['room_id']]);
            $playerIds = array_map('intval', array_column($pStmt->fetchAll(), 'user_id'));

            $participantSummaries = [];
            foreach ($playerIds as $uid) {
                $aStmt = $pdo->prepare('SELECT COALESCE(SUM(points_awarded), 0) AS score, COALESCE(SUM(is_correct), 0) AS correct FROM answers WHERE match_id = ? AND user_id = ?');
                $aStmt->execute([$matchId, $uid]);
                $agg = $aStmt->fetch();

                $totalScore = (int)$agg['score'];
                $correctCount = (int)$agg['correct'];
                $accuracyPct = round(($correctCount / $totalQuestions) * 100, 2);

                // Check if user already claimed first reward for this stage
                $progChk = $pdo->prepare('SELECT first_reward_claimed FROM progress WHERE user_id = ? AND stage_id = ?');
                $progChk->execute([$uid, $stage['id']]);
                $alreadyClaimed = (int)$progChk->fetchColumn() === 1;

                $prog = GameEngine::recordStageProgress($uid, (int)$stage['id'], $accuracyPct, (int)$stage['passing_score_pct']);

                $participantSummaries[$uid] = [
                    'user_id' => $uid,
                    'total_score' => $totalScore,
                    'correct_count' => $correctCount,
                    'total_questions' => $totalQuestions,
                    'accuracy_pct' => $accuracyPct,
                    'stage_qualified' => $prog['stage_qualified'],
                    'reward_eligible' => !$alreadyClaimed,
                ];
            }

            $settlement = TokenEngine::settleMultiplayerMatch($matchId, (int)$stage['id'], array_values($participantSummaries));
            $now = Database::nowSql();

            $resIns = $pdo->prepare(
                'INSERT INTO results (match_id, user_id, total_score, correct_count, total_questions, accuracy_pct, is_winner, rank_position, stage_qualified, reward_eligible, tokens_awarded_micro, settled_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );

            foreach ($settlement as $s) {
                $uid = $s['user_id'];
                $ps = $participantSummaries[$uid];
                $resIns->execute([
                    $matchId,
                    $uid,
                    $ps['total_score'],
                    $ps['correct_count'],
                    $ps['total_questions'],
                    $ps['accuracy_pct'],
                    $s['is_winner'] ? 1 : 0,
                    $s['rank_position'],
                    $ps['stage_qualified'] ? 1 : 0,
                    $ps['reward_eligible'] ? 1 : 0,
                    $s['tokens_awarded_micro'],
                    $now,
                ]);
            }

            $pdo->prepare("UPDATE matches SET status = 'completed', ended_at = ? WHERE id = ?")->execute([$now, $matchId]);
            $pdo->prepare("UPDATE rooms SET status = 'completed', ended_at = ? WHERE id = ?")->execute([$now, $match['room_id']]);

            $rStmt = $pdo->prepare(
                'SELECT r.*, pr.display_name, pr.alias_code
                 FROM results r
                 JOIN profiles pr ON pr.user_id = r.user_id
                 WHERE r.match_id = ?
                 ORDER BY r.rank_position ASC, r.user_id ASC'
            );
            $rStmt->execute([$matchId]);

            return ['already_settled' => false, 'results' => $rStmt->fetchAll()];
        });

        Response::ok($settled);
    }
}
