<?php
declare(strict_types=1);

namespace EduPlay;

use PDO;

/**
 * Server-authoritative Learning Token Reward Engine.
 * Uses exact integer micro-point accounting: 1 Token = 1000 micro-points.
 * Tokens are non-monetary educational achievement points.
 */
final class TokenEngine
{
    public const MICRO_PER_TOKEN = 1000;
    public const REGISTRATION_BONUS_MICRO = 50000;     // 50.00 tokens
    public const SOLO_STAGE_REWARD_MICRO = 5000;       // 5.00 tokens
    public const MP_POOL_PER_ELIGIBLE_MICRO = 5000;    // 5.00 tokens per eligible player
    public const MP_NON_WINNER_REWARD_MICRO = 2500;    // 2.50 tokens per non-winning eligible player

    public static function formatTokens(int $micro): string
    {
        $val = $micro / self::MICRO_PER_TOKEN;
        return rtrim(rtrim(number_format($val, 3, '.', ''), '0'), '.');
    }

    public static function ensureAccount(int $userId): void
    {
        $pdo = Database::pdo();
        if (Database::isSqlite()) {
            $stmt = $pdo->prepare('INSERT OR IGNORE INTO token_accounts (user_id, balance_micro, lifetime_earned_micro, lifetime_spent_micro) VALUES (?, 0, 0, 0)');
        } else {
            $stmt = $pdo->prepare('INSERT IGNORE INTO token_accounts (user_id, balance_micro, lifetime_earned_micro, lifetime_spent_micro) VALUES (?, 0, 0, 0)');
        }
        $stmt->execute([$userId]);
    }

    public static function getBalanceMicro(int $userId): int
    {
        self::ensureAccount($userId);
        $stmt = Database::pdo()->prepare('SELECT balance_micro FROM token_accounts WHERE user_id = ?');
        $stmt->execute([$userId]);
        return (int)$stmt->fetchColumn();
    }

    /**
     * Grant exactly 50 tokens once when an eligible account is activated.
     */
    public static function grantRegistrationBonus(int $userId): bool
    {
        return Database::transaction(function (PDO $pdo) use ($userId): bool {
            $forUpdate = Database::forUpdateClause();
            $uStmt = $pdo->prepare("SELECT status, welcome_reward_granted FROM users WHERE id = ?{$forUpdate}");
            $uStmt->execute([$userId]);
            $user = $uStmt->fetch();

            if (!$user || $user['status'] !== 'active' || (int)$user['welcome_reward_granted'] === 1) {
                return false;
            }

            $idempotencyKey = "reg_bonus_user_{$userId}";
            if (self::txExists($pdo, $idempotencyKey)) {
                return false;
            }

            self::creditMicro(
                $pdo,
                $userId,
                self::REGISTRATION_BONUS_MICRO,
                'registration_bonus',
                'user',
                (string)$userId,
                $idempotencyKey,
                'Welcome learning reward on account activation (50 tokens)',
                $userId
            );

            $upd = $pdo->prepare('UPDATE users SET welcome_reward_granted = 1 WHERE id = ?');
            $upd->execute([$userId]);
            return true;
        });
    }

    /**
     * Grant exactly 5 tokens on first qualifying completion of a solo stage (Stages 1-5).
     */
    public static function grantSoloStageReward(int $userId, int $stageId, int $matchId): int
    {
        return Database::transaction(function (PDO $pdo) use ($userId, $stageId, $matchId): int {
            $forUpdate = Database::forUpdateClause();
            $pStmt = $pdo->prepare("SELECT first_reward_claimed FROM progress WHERE user_id = ? AND stage_id = ?{$forUpdate}");
            $pStmt->execute([$userId, $stageId]);
            $prog = $pStmt->fetch();

            if ($prog && (int)$prog['first_reward_claimed'] === 1) {
                return 0;
            }

            $idempotencyKey = "solo_stage_{$userId}_{$stageId}";
            if (self::txExists($pdo, $idempotencyKey)) {
                return 0;
            }

            self::creditMicro(
                $pdo,
                $userId,
                self::SOLO_STAGE_REWARD_MICRO,
                'solo_stage_reward',
                'match',
                (string)$matchId,
                $idempotencyKey,
                "First qualifying completion of Stage {$stageId} (5 tokens)",
                $userId
            );

            $upd = $pdo->prepare('UPDATE progress SET first_reward_claimed = 1 WHERE user_id = ? AND stage_id = ?');
            $upd->execute([$userId, $stageId]);
            return self::SOLO_STAGE_REWARD_MICRO;
        });
    }

    /**
     * Server-authoritative multiplayer reward settlement.
     * - Equal-score ties share first place (never broken by answer speed).
     * - Pool = 5 tokens (5000 micro) per eligible participant.
     * - Every non-winning eligible participant gets 2.5 tokens (2500 micro).
     * - Remaining pool is divided equally among all eligible winners (or all winners if eligible).
     * - Exact integer micro-point accounting with deterministic remainder handling.
     *
     * @param array<int, array{user_id: int, total_score: int, stage_qualified: bool, reward_eligible: bool}> $participants
     * @return array<int, array{user_id: int, is_winner: bool, rank_position: int, tokens_awarded_micro: int}>
     */
    public static function settleMultiplayerMatch(int $matchId, int $stageId, array $participants): array
    {
        if ($participants === []) {
            return [];
        }

        // Sort deterministically by total_score DESC, user_id ASC
        usort($participants, static function (array $a, array $b): int {
            if ($a['total_score'] !== $b['total_score']) {
                return $b['total_score'] <=> $a['total_score'];
            }
            return $a['user_id'] <=> $b['user_id'];
        });

        $highestScore = $participants[0]['total_score'];

        // Determine ranks (competition ranking: ties share same rank)
        $currentRank = 1;
        $lastScore = null;
        foreach ($participants as $idx => &$p) {
            if ($lastScore !== null && $p['total_score'] < $lastScore) {
                $currentRank = $idx + 1;
            }
            $p['is_winner'] = ($p['total_score'] === $highestScore);
            $p['rank_position'] = $currentRank;
            $lastScore = $p['total_score'];
        }
        unset($p);

        $eligibleParticipants = array_values(array_filter($participants, static fn(array $p): bool => $p['reward_eligible']));
        $eligibleCount = count($eligibleParticipants);

        $awardsByUser = [];
        foreach ($participants as $p) {
            $awardsByUser[$p['user_id']] = 0;
        }

        if ($eligibleCount > 0) {
            $totalPool = self::MP_POOL_PER_ELIGIBLE_MICRO * $eligibleCount;
            $eligibleWinners = array_values(array_filter($eligibleParticipants, static fn(array $p): bool => $p['is_winner']));
            $eligibleNonWinners = array_values(array_filter($eligibleParticipants, static fn(array $p): bool => !$p['is_winner']));

            // Sort eligibleWinners by user_id ASC for deterministic remainder distribution
            usort($eligibleWinners, static fn(array $a, array $b): int => $a['user_id'] <=> $b['user_id']);

            $nonWinnerTotal = 0;
            foreach ($eligibleNonWinners as $nw) {
                $awardsByUser[$nw['user_id']] = self::MP_NON_WINNER_REWARD_MICRO;
                $nonWinnerTotal += self::MP_NON_WINNER_REWARD_MICRO;
            }

            $winnerCount = count($eligibleWinners);
            if ($winnerCount > 0) {
                $remainingPool = $totalPool - $nonWinnerTotal;
                $baseShare = intdiv($remainingPool, $winnerCount);
                $remainder = $remainingPool % $winnerCount;
                foreach ($eligibleWinners as $idx => $w) {
                    $awardsByUser[$w['user_id']] = $baseShare + ($idx < $remainder ? 1 : 0);
                }
            }
        }

        return Database::transaction(function (PDO $pdo) use ($matchId, $stageId, $participants, $awardsByUser): array {
            $settlement = [];
            foreach ($participants as $p) {
                $uid = (int)$p['user_id'];
                $awardMicro = (int)$awardsByUser[$uid];
                $idempotencyKey = "mp_match_{$matchId}_user_{$uid}";

                if ($awardMicro > 0 && !self::txExists($pdo, $idempotencyKey)) {
                    $roleLabel = $p['is_winner'] ? 'winner share' : 'participation reward';
                    self::creditMicro(
                        $pdo,
                        $uid,
                        $awardMicro,
                        'multiplayer_reward',
                        'match',
                        (string)$matchId,
                        $idempotencyKey,
                        "Stage {$stageId} multiplayer match #{$matchId} ({$roleLabel})",
                        $uid
                    );

                    // Mark first_reward_claimed on progress for this stage
                    $upd = $pdo->prepare('UPDATE progress SET first_reward_claimed = 1 WHERE user_id = ? AND stage_id = ?');
                    $upd->execute([$uid, $stageId]);
                }

                $settlement[] = [
                    'user_id' => $uid,
                    'is_winner' => (bool)$p['is_winner'],
                    'rank_position' => (int)$p['rank_position'],
                    'tokens_awarded_micro' => $awardMicro,
                ];
            }
            return $settlement;
        });
    }

    public static function unlockCosmetic(int $userId, int $cosmeticId, int $costMicro, string $itemName): bool
    {
        return Database::transaction(function (PDO $pdo) use ($userId, $cosmeticId, $costMicro, $itemName): bool {
            self::ensureAccount($userId);
            $forUpdate = Database::forUpdateClause();

            $chk = $pdo->prepare('SELECT 1 FROM user_cosmetics WHERE user_id = ? AND cosmetic_id = ?');
            $chk->execute([$userId, $cosmeticId]);
            if ($chk->fetchColumn()) {
                return true;
            }

            $accStmt = $pdo->prepare("SELECT balance_micro FROM token_accounts WHERE user_id = ?{$forUpdate}");
            $accStmt->execute([$userId]);
            $balance = (int)$accStmt->fetchColumn();

            if ($balance < $costMicro) {
                return false;
            }

            $newBalance = $balance - $costMicro;
            $upd = $pdo->prepare('UPDATE token_accounts SET balance_micro = ?, lifetime_spent_micro = lifetime_spent_micro + ? WHERE user_id = ?');
            $upd->execute([$newBalance, $costMicro, $userId]);

            $idempotencyKey = "cosmetic_{$userId}_{$cosmeticId}";
            $tx = $pdo->prepare(
                'INSERT INTO token_transactions (user_id, tx_type, amount_micro, balance_after_micro, reference_type, reference_id, idempotency_key, description, actor_user_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $tx->execute([
                $userId,
                'cosmetic_unlock',
                -$costMicro,
                $newBalance,
                'cosmetic',
                (string)$cosmeticId,
                $idempotencyKey,
                "Unlocked cosmetic: {$itemName}",
                $userId,
                Database::nowSql(),
            ]);

            $ins = $pdo->prepare('INSERT INTO user_cosmetics (user_id, cosmetic_id, unlocked_at) VALUES (?, ?, ?)');
            $ins->execute([$userId, $cosmeticId, Database::nowSql()]);
            return true;
        });
    }

    public static function adminAdjustment(int $targetUserId, int $deltaMicro, string $reason, int $adminUserId): int
    {
        if (trim($reason) === '') {
            throw new \InvalidArgumentException('Administrative token adjustment requires a reason.');
        }

        return Database::transaction(function (PDO $pdo) use ($targetUserId, $deltaMicro, $reason, $adminUserId): int {
            self::ensureAccount($targetUserId);
            $forUpdate = Database::forUpdateClause();
            $accStmt = $pdo->prepare("SELECT balance_micro FROM token_accounts WHERE user_id = ?{$forUpdate}");
            $accStmt->execute([$targetUserId]);
            $balance = (int)$accStmt->fetchColumn();

            $newBalance = $balance + $deltaMicro;
            if ($newBalance < 0) {
                throw new \RuntimeException('Token balance cannot become negative.');
            }

            if ($deltaMicro >= 0) {
                $upd = $pdo->prepare('UPDATE token_accounts SET balance_micro = ?, lifetime_earned_micro = lifetime_earned_micro + ? WHERE user_id = ?');
                $upd->execute([$newBalance, $deltaMicro, $targetUserId]);
            } else {
                $upd = $pdo->prepare('UPDATE token_accounts SET balance_micro = ? WHERE user_id = ?');
                $upd->execute([$newBalance, $targetUserId]);
            }

            $idempotencyKey = 'admin_adj_' . Security::randomToken(12);
            $tx = $pdo->prepare(
                'INSERT INTO token_transactions (user_id, tx_type, amount_micro, balance_after_micro, reference_type, reference_id, idempotency_key, description, actor_user_id, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $tx->execute([
                $targetUserId,
                'admin_adjustment',
                $deltaMicro,
                $newBalance,
                'admin',
                (string)$adminUserId,
                $idempotencyKey,
                'Admin adjustment: ' . Security::sanitizeText($reason, 200),
                $adminUserId,
                Database::nowSql(),
            ]);

            Auth::logAudit($adminUserId, 'token.admin_adjustment', 'user', (string)$targetUserId, [
                'delta_micro' => $deltaMicro,
                'balance_after_micro' => $newBalance,
                'reason' => $reason,
            ]);

            return $newBalance;
        });
    }

    private static function txExists(PDO $pdo, string $idempotencyKey): bool
    {
        $stmt = $pdo->prepare('SELECT 1 FROM token_transactions WHERE idempotency_key = ? LIMIT 1');
        $stmt->execute([$idempotencyKey]);
        return (bool)$stmt->fetchColumn();
    }

    private static function creditMicro(
        PDO $pdo,
        int $userId,
        int $amountMicro,
        string $txType,
        string $refType,
        string $refId,
        string $idempotencyKey,
        string $description,
        int $actorUserId
    ): void {
        self::ensureAccount($userId);
        $forUpdate = Database::forUpdateClause();
        $accStmt = $pdo->prepare("SELECT balance_micro FROM token_accounts WHERE user_id = ?{$forUpdate}");
        $accStmt->execute([$userId]);
        $balance = (int)$accStmt->fetchColumn();
        $newBalance = $balance + $amountMicro;

        $upd = $pdo->prepare('UPDATE token_accounts SET balance_micro = ?, lifetime_earned_micro = lifetime_earned_micro + ? WHERE user_id = ?');
        $upd->execute([$newBalance, $amountMicro, $userId]);

        $tx = $pdo->prepare(
            'INSERT INTO token_transactions (user_id, tx_type, amount_micro, balance_after_micro, reference_type, reference_id, idempotency_key, description, actor_user_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $tx->execute([
            $userId,
            $txType,
            $amountMicro,
            $newBalance,
            $refType,
            $refId,
            $idempotencyKey,
            $description,
            $actorUserId,
            Database::nowSql(),
        ]);
    }
}
