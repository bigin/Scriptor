<?php

declare(strict_types=1);

namespace Scriptor\Boot\Editor\Auth;

/**
 * Server-side failed-login counter.
 *
 * State lives in the application database, keyed by things the client
 * cannot choose: the connecting address and the account name being
 * tried. A request without a session cookie, or with a fresh one for
 * every guess, hits the same counters.
 *
 * Two buckets are kept per attempt:
 *
 *   - address: locks after `maxAttempts` attempts. IPv6 clients are
 *     grouped by /64, since one client controls that whole range.
 *   - account: locks after `maxAttempts * ACCOUNT_FACTOR` attempts
 *     from any address. The higher ceiling slows a distributed guesser
 *     without letting a single address lock the owner out at once.
 *
 * A lock lasts `lockoutMinutes`; a counter that sees no attempt for
 * that long starts over. Attempts are counted before the password is
 * checked (see {@see registerAttempt()}), so parallel requests cannot
 * overshoot the limit. A successful login clears both buckets.
 */
final readonly class LoginAttempts
{
    private const TABLE = 'scriptor_login_attempts';
    private const ACCOUNT_FACTOR = 4;

    private int $maxAttempts;
    private int $lockoutSeconds;

    public function __construct(
        private \PDO $pdo,
        int $maxAttempts = 5,
        int $lockoutMinutes = 5,
    ) {
        $this->maxAttempts    = max(1, $maxAttempts);
        $this->lockoutSeconds = max(1, $lockoutMinutes) * 60;
    }

    public function isLocked(string $ip, string $username = ''): bool
    {
        foreach ($this->buckets($ip, $username) as $bucket => $limit) {
            if ($this->activeAttempts($bucket) >= $limit) {
                return true;
            }
        }
        return false;
    }

    /**
     * Count one login attempt against both buckets. Returns false when
     * the attempt exceeds a limit and the password must not be checked.
     */
    public function registerAttempt(string $ip, string $username = ''): bool
    {
        $this->ensureTable();
        $now   = time();
        $stale = $now - $this->lockoutSeconds;

        $this->pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE last_attempt <= :stale')
            ->execute(['stale' => $stale]);

        $statement = $this->pdo->prepare(
            'INSERT INTO ' . self::TABLE . ' (bucket, attempts, last_attempt) VALUES (:bucket, 1, :now)
             ON CONFLICT(bucket) DO UPDATE SET attempts = attempts + 1, last_attempt = :now2',
        );

        // The increment is atomic; reading the count back afterwards can
        // only see the same or a higher value, which errs towards locking.
        // (No RETURNING: it needs SQLite 3.35, older hosts ship less.)
        $allowed = true;
        foreach ($this->buckets($ip, $username) as $bucket => $limit) {
            $statement->execute(['bucket' => $bucket, 'now' => $now, 'now2' => $now]);
            if ($this->activeAttempts($bucket) > $limit) {
                $allowed = false;
            }
        }
        return $allowed;
    }

    public function remainingAttempts(string $ip, string $username = ''): int
    {
        $remaining = \PHP_INT_MAX;
        foreach ($this->buckets($ip, $username) as $bucket => $limit) {
            $remaining = min($remaining, $limit - $this->activeAttempts($bucket));
        }
        return max(0, $remaining);
    }

    public function lockoutMinutes(): int
    {
        return intdiv($this->lockoutSeconds, 60);
    }

    public function clear(string $ip, string $username = ''): void
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE bucket = :bucket');
        foreach (array_keys($this->buckets($ip, $username)) as $bucket) {
            $statement->execute(['bucket' => $bucket]);
        }
    }

    /**
     * @return array<string, int> bucket key => attempt limit
     */
    private function buckets(string $ip, string $username): array
    {
        $buckets = ['ip:' . self::addressKey($ip) => $this->maxAttempts];
        $username = mb_strtolower(trim($username));
        if ($username !== '') {
            $buckets['user:' . hash('sha256', $username)] = $this->maxAttempts * self::ACCOUNT_FACTOR;
        }
        return $buckets;
    }

    private function activeAttempts(string $bucket): int
    {
        $this->ensureTable();
        $statement = $this->pdo->prepare(
            'SELECT attempts FROM ' . self::TABLE . ' WHERE bucket = :bucket AND last_attempt > :stale',
        );
        $statement->execute(['bucket' => $bucket, 'stale' => time() - $this->lockoutSeconds]);
        $attempts = $statement->fetchColumn();
        $statement->closeCursor();
        return $attempts === false ? 0 : (int) $attempts;
    }

    private function ensureTable(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                bucket TEXT PRIMARY KEY,
                attempts INTEGER NOT NULL,
                last_attempt INTEGER NOT NULL
            ) WITHOUT ROWID',
        );
    }

    /**
     * IPv4 addresses key as themselves; IPv6 addresses key as their
     * /64 network. Anything unparseable shares one bucket.
     */
    private static function addressKey(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return 'invalid';
        }
        if (\strlen($packed) === 16 && str_starts_with($packed, "\0\0\0\0\0\0\0\0\0\0\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12)); // IPv4-mapped
        }
        if (\strlen($packed) === 16) {
            return bin2hex(substr($packed, 0, 8)) . '/64';
        }
        return $ip;
    }
}
