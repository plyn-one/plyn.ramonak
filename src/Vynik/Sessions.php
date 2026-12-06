<?php
declare(strict_types=1);

namespace Ramonak\Vynik;

use Ramonak\Db;
use Ramonak\Site;

/**
 * The sessions of vynik: one per browser a pass let in, kept by the hash of its token, with no end of its own. It ends
 * when the person leaves, when Klučnik revokes the member (vynik.revoke), or when the site asks Klučnik again, every few
 * hours, which of its members may still enter and one is no longer among them.
 */
final class Sessions
{
    /** seconds between the site's questions to Klučnik about a session's member */
    public const RECHECK = 6 * 3600;

    public function __construct(private Db $db) {}

    /** @return string the token for the browser */
    public function open(Site $site, string $member, string $name): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->db->now();
        $this->db->insert('INSERT INTO vynik_session (site_id, token, member, name, created_at, seen_at, checked_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$site->id, hash('sha256', $token), mb_substr($member, 0, 191), mb_substr($name, 0, 191), $now, $now, $now]);
        return $token;
    }

    /** @return array<string,mixed>|null the open session of the token on the site; seen_at kept within an hour */
    public function find(Site $site, string $token): ?array
    {
        if (!preg_match('/^[0-9a-f]{64}$/D', $token)) {
            return null;
        }
        $s = $this->db->one('SELECT * FROM vynik_session WHERE token = ? AND site_id = ? AND revoked_at IS NULL', [hash('sha256', $token), $site->id]);
        if ($s !== null && (int) $s['seen_at'] < $this->db->now() - 3600) {
            $this->db->exec('UPDATE vynik_session SET seen_at = ? WHERE id = ?', [$this->db->now(), $s['id']]);
        }
        return $s;
    }

    public function leave(Site $site, string $token): void
    {
        $this->db->exec('UPDATE vynik_session SET revoked_at = ? WHERE token = ? AND site_id = ? AND revoked_at IS NULL',
            [$this->db->now(), hash('sha256', $token), $site->id]);
    }

    /** @return int sessions of the member ended */
    public function revoke(Site $site, string $member): int
    {
        return $this->db->exec('UPDATE vynik_session SET revoked_at = ? WHERE site_id = ? AND member = ? AND revoked_at IS NULL', [$this->db->now(), $site->id, $member]);
    }

    /** @return list<array<string,mixed>> the sessions of the site, open ones first, without their tokens */
    public function list(Site $site): array
    {
        return array_map(fn ($s) => ['member' => $s['member'], 'name' => $s['name'], 'created_at' => (int) $s['created_at'], 'seen_at' => (int) $s['seen_at'],
            'checked_at' => (int) $s['checked_at'], 'revoked_at' => $s['revoked_at'] === null ? null : (int) $s['revoked_at']],
            $this->db->all('SELECT * FROM vynik_session WHERE site_id = ? ORDER BY revoked_at IS NOT NULL, seen_at DESC LIMIT 500', [$site->id]));
    }

    /**
     * Asks Klučnik again which members of the site's open sessions not asked about for RECHECK seconds may still enter,
     * and ends the sessions of the others. Klučnik unreachable or answering otherwise than {allowed: [...]}: nothing ends,
     * the next run asks again.
     * @param callable(list<string>):?list<string> $ask the members Klučnik still allows, or null when it gave no answer
     * @return array{asked:int,revoked:int}|array{error:string}
     */
    public function recheck(Site $site, callable $ask): array
    {
        $members = array_column($this->db->all('SELECT DISTINCT member FROM vynik_session WHERE site_id = ? AND revoked_at IS NULL AND checked_at < ?',
            [$site->id, $this->db->now() - self::RECHECK]), 'member');
        if ($members === []) {
            return ['asked' => 0, 'revoked' => 0];
        }
        $allowed = $ask(array_map('strval', $members));
        if ($allowed === null) {
            return ['error' => 'klucnik_gave_no_answer'];
        }
        $revoked = 0;
        foreach ($members as $member) {
            if (in_array($member, $allowed, true)) {
                $this->db->exec('UPDATE vynik_session SET checked_at = ? WHERE site_id = ? AND member = ? AND revoked_at IS NULL', [$this->db->now(), $site->id, $member]);
            } else {
                $revoked += $this->revoke($site, (string) $member);
            }
        }
        return ['asked' => count($members), 'revoked' => $revoked];
    }
}
