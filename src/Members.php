<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Email capture, nothing more. An address is validated, lowercased and stored once.
 * Nothing is sent to it and nothing is verified: sending mail is a paid-service
 * decision this project has not made.
 */
final class Members
{
    public const MAX_EMAIL = 254;
    public const MAX_SOURCE = 120;
    /** New signups accepted per UTC day, across all visitors. 0 turns the cap off. */
    public const DEFAULT_DAILY_CAP = 2000;

    /** @param (\Closure(): int)|null $clock unix seconds; injectable for tests */
    public function __construct(private readonly \PDO $db, private readonly ?\Closure $clock = null, private readonly int $dailyCap = self::DEFAULT_DAILY_CAP)
    {
    }

    /** The cleaned address, or null when it is not one address in plain mailbox form. */
    public static function normalize(string $raw): ?string
    {
        $email = strtolower(trim($raw));
        if ($email === '' || strlen($email) > self::MAX_EMAIL || preg_match('/[\s,;<>"]/', $email) === 1) {
            return null;
        }
        return filter_var($email, FILTER_VALIDATE_EMAIL) === false ? null : $email;
    }

    /** Where the signup came from: a path-like label, trimmed to something harmless to print or export. */
    public static function cleanSource(string $raw): string
    {
        $s = preg_replace('/[^\x20-\x7E]/', '', trim($raw)) ?? '';
        return substr($s, 0, self::MAX_SOURCE);
    }

    /** Whether today's signups (UTC) have reached the cap, so a new address would be turned away. */
    public function atCap(): bool
    {
        if ($this->dailyCap <= 0) {
            return false;
        }
        $now = ($this->clock ?? static fn(): int => time())();
        $st = $this->db->prepare('SELECT COUNT(*) FROM members WHERE created_at >= ?');
        $st->execute([gmdate('Y-m-d\T00:00:00\Z', $now)]);
        return (int) $st->fetchColumn() >= $this->dailyCap;
    }

    /**
     * Stores the address unless it is already there or today's cap is reached.
     *
     * @return bool|null true when added, false when it was already on the list or the cap stopped it, null when the address is invalid
     */
    public function add(string $rawEmail, string $rawSource, string $ip): ?bool
    {
        $email = self::normalize($rawEmail);
        if ($email === null) {
            return null;
        }
        if ($this->atCap()) {
            return false;
        }
        $now = ($this->clock ?? static fn(): int => time())();
        $st = $this->db->prepare('INSERT OR IGNORE INTO members (email, source, ip, created_at) VALUES (?, ?, ?, ?)');
        $st->execute([$email, self::cleanSource($rawSource), $ip, gmdate(Iso8601::UTC_FORMAT, $now)]);
        return $st->rowCount() > 0;
    }
}
