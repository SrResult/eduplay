<?php
declare(strict_types=1);

namespace EduPlay;

use PDO;

final class Security
{
    public static function hashPassword(string $password): string
    {
        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        return password_hash($password, $algo);
    }

    public static function verifyPassword(string $password, string $hash): bool
    {
        return password_verify($password, $hash);
    }

    public static function randomToken(int $bytes = 32): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function hashIdentifier(string $value): string
    {
        $key = Env::get('APP_KEY', 'eduplay-dev-key-change-me');
        return hash_hmac('sha256', $value, $key);
    }

    public static function clientIpHash(): string
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        return self::hashIdentifier($ip);
    }

    public static function userAgentHash(): string
    {
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
        return self::hashIdentifier($ua);
    }

    public static function encrypt(string $plaintext): string
    {
        $keyRaw = Env::get('ENCRYPTION_KEY', Env::get('APP_KEY', 'eduplay-default-32-byte-secret!!'));
        $key = hash('sha256', $keyRaw, true);
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed');
        }
        return base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $encoded): string
    {
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) < 28) {
            return '';
        }
        $keyRaw = Env::get('ENCRYPTION_KEY', Env::get('APP_KEY', 'eduplay-default-32-byte-secret!!'));
        $key = hash('sha256', $keyRaw, true);
        $iv = substr($raw, 0, 12);
        $tag = substr($raw, 12, 16);
        $cipher = substr($raw, 28);
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        return $plain === false ? '' : $plain;
    }

    public static function generateTotpSecret(int $length = 20): string
    {
        $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= $chars[random_int(0, 31)];
        }
        return $secret;
    }

    public static function verifyTotp(string $base32Secret, string $code, int $window = 1): bool
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (!preg_match('/^\d{6}$/', $code)) {
            return false;
        }
        $secretBytes = self::base32Decode($base32Secret);
        if ($secretBytes === '') {
            return false;
        }
        $timeSlice = (int)floor(time() / 30);
        for ($i = -$window; $i <= $window; $i++) {
            $calc = self::totpCode($secretBytes, $timeSlice + $i);
            if (hash_equals($calc, $code)) {
                return true;
            }
        }
        return false;
    }

    public static function totpCode(string $secretBytes, int $timeSlice): string
    {
        $time = pack('N*', 0) . pack('N*', $timeSlice);
        $hm = hash_hmac('sha1', $time, $secretBytes, true);
        $offset = ord(substr($hm, -1)) & 0x0F;
        $hashPart = substr($hm, $offset, 4);
        $value = unpack('N', $hashPart)[1] & 0x7FFFFFFF;
        return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
    }

    private static function base32Decode(string $input): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $input = strtoupper(rtrim($input, '='));
        $bits = '';
        for ($i = 0, $len = strlen($input); $i < $len; $i++) {
            $val = strpos($alphabet, $input[$i]);
            if ($val === false) {
                return '';
            }
            $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $out .= chr((int)bindec(substr($bits, $i, 8)));
        }
        return $out;
    }

    public static function checkRateLimit(string $key, int $maxHits, int $windowSeconds): bool
    {
        $pdo = Database::pdo();
        $now = time();
        $stmt = $pdo->prepare('SELECT hits, window_start FROM rate_limits WHERE rate_key = ?');
        $stmt->execute([$key]);
        $row = $stmt->fetch();

        if (!$row) {
            $ins = $pdo->prepare('INSERT INTO rate_limits (rate_key, hits, window_start) VALUES (?, 1, ?)');
            $ins->execute([$key, gmdate('Y-m-d H:i:s', $now)]);
            return true;
        }

        $windowStart = strtotime((string)$row['window_start'] . ' UTC') ?: 0;
        if (($now - $windowStart) >= $windowSeconds) {
            $upd = $pdo->prepare('UPDATE rate_limits SET hits = 1, window_start = ? WHERE rate_key = ?');
            $upd->execute([gmdate('Y-m-d H:i:s', $now), $key]);
            return true;
        }

        if ((int)$row['hits'] >= $maxHits) {
            return false;
        }

        $upd = $pdo->prepare('UPDATE rate_limits SET hits = hits + 1 WHERE rate_key = ?');
        $upd->execute([$key]);
        return true;
    }

    public static function sanitizeText(string $text, int $maxLen = 500): string
    {
        $clean = trim(strip_tags($text));
        if (mb_strlen($clean) > $maxLen) {
            $clean = mb_substr($clean, 0, $maxLen);
        }
        return $clean;
    }
}
