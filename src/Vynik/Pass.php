<?php
declare(strict_types=1);

namespace Ramonak\Vynik;

/**
 * The pass the owner's Klučnik gives a person to enter vynik.<domain> of a site, once it has let them in and found that
 * they may see that site's statistics: base64url of JSON {v: 1, site, host, member, name?, state?, exp}, a dot, and the hex
 * HMAC-SHA256 of "ramonak-vynik-v1\n" and that base64url with the site's bridge key (shared/config.php bridge.<site>).
 * It lives two minutes at most and is taken once. state is what the site's login page gave Klučnik, so a pass is taken
 * only by the browser that asked for it; a pass without state (bin/ramonak vynik:pass) is taken by any browser.
 * Klučnik answers the site's own question whether members may still enter (Sessions::recheck) with the same key:
 * POST <klucnik>/git/vynik/check (the door Klučnik's Access lets through), JSON {site, members}, headers X-Ramonak-Time and X-Ramonak-Signature, the hex HMAC-SHA256
 * of "ramonak-vynik-check-v1\n{time}\n{hex SHA-256 of the body}"; it answers {allowed: [members]}.
 */
final class Pass
{
    public const LIFETIME = 120;

    public static function make(string $key, array $claims): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode(['v' => 1] + $claims, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
        return $payload . '.' . hash_hmac('sha256', "ramonak-vynik-v1\n" . $payload, $key);
    }

    /** @return array<string,mixed>|null the claims of a pass signed with the key and still alive, else null */
    public static function read(string $key, string $pass, int $now): ?array
    {
        if (strlen($key) < 32 || strlen($pass) > 4096 || !preg_match('/^([A-Za-z0-9_-]+)\.([0-9a-f]{64})$/D', $pass, $m)
            || !hash_equals(hash_hmac('sha256', "ramonak-vynik-v1\n" . $m[1], $key), $m[2])) {
            return null;
        }
        $claims = json_decode((string) base64_decode(strtr($m[1], '-_', '+/'), true), true);
        if (!is_array($claims) || ($claims['v'] ?? null) !== 1 || !is_int($claims['exp'] ?? null) || $claims['exp'] < $now
            || $claims['exp'] > $now + self::LIFETIME + 30 || !is_string($claims['member'] ?? null) || $claims['member'] === ''
            || !is_string($claims['site'] ?? null) || !is_string($claims['host'] ?? null)) {
            return null;
        }
        return $claims;
    }

    public static function checkSignature(string $key, int $time, string $body): string
    {
        return hash_hmac('sha256', "ramonak-vynik-check-v1\n" . $time . "\n" . hash('sha256', $body), $key);
    }
}
