<?php
declare(strict_types=1);

namespace Ramonak;

use Ramonak\Stats\Matomo;

/**
 * The Content-Security-Policy of the sites: which scripts and styles a browser runs on a page.
 *
 * Two parts. A header the same for every page of a site, sent by the web server for built pages (Htaccess) and by PHP
 * for the rest (Kernel): scripts only from the site's own files and the engine's own inline script (the colour scheme
 * of head.twig, by its hash), no plugins, no framing by others, forms to the site itself. And, when enforced, a meta of
 * the page right after its charset that allows as inline styles only those of the page's own head, by their hashes:
 * the first-paint styles differ by page, so they cannot be in a header. The head is the template's (title and
 * descriptions are escaped, JSON-LD is encoded with its tags escaped): what a page's content holds is in its body and
 * gains no trust. Without the meta a page still keeps the header: scripts stay closed, inline styles stay allowed.
 *
 * The installation chooses the mode (config csp: 'off', 'report-only' or 'enforce', or by site key with '*' for the rest);
 * a site declares what else it uses in site.json csp, by directive, e.g. a map's tiles: {"connect-src":
 * ["https://tiles.example.org"], "worker-src": ["blob:"]}. Nothing opens scripts to the whole of another origin's code
 * by default, and 'unsafe-inline', 'unsafe-eval' or * are refused for scripts.
 *
 * Trusted Types are on by default (config trusted_types: true or false, or by site key with '*'): no script of a page
 * may hand a string to a sink that turns it into markup or code (innerHTML, document.write, eval, a script's src), and
 * no policy may be made to allow it (trusted-types 'none'), so a DOM-based XSS in a script of the site, or of a widget
 * it takes in later, is stopped by the browser. A site whose scripts need a policy names it in site.json csp
 * "trusted-types": ["its-name"]. What the script of a Matomo needs is added by site.json matomo itself (Stats\Matomo).
 */
final class Csp
{
    public const MODES = ['off', 'report-only', 'enforce'];

    /** what a site may add to, and the sources of each before it does */
    private const DIRECTIVES = [
        'script-src' => ["'self'"], 'style-src' => ["'self'", "'unsafe-inline'"], 'img-src' => ["'self'", 'data:'],
        'connect-src' => ["'self'"], 'font-src' => ["'self'"], 'media-src' => ["'self'"], 'manifest-src' => ["'self'"],
        'frame-src' => [], 'worker-src' => [], 'form-action' => ["'self'"],
    ];

    /** @var ?list<string> */
    private static ?array $engineScripts = null;

    /** @param string|array<string,string>|null $mode the configuration's csp */
    /** @param bool|array<string,bool> $trustedTypes the configuration's trusted_types */
    public function __construct(private string|array|null $mode, private string $frameworkDir, private bool|array $trustedTypes = true)
    {
        foreach ((array) ($mode ?? 'off') as $site => $m) {
            if (!in_array($m, self::MODES, true)) {
                throw new \InvalidArgumentException("csp: {$site} => {$m} is not one of " . implode(', ', self::MODES));
            }
        }
    }

    public function mode(Site $site): string
    {
        $mode = $this->mode ?? 'off';
        return is_string($mode) ? $mode : (string) ($mode[$site->key] ?? $mode['*'] ?? 'off');
    }

    public function trustedTypes(Site $site): bool
    {
        $t = $this->trustedTypes;
        return is_bool($t) ? $t : (bool) ($t[$site->key] ?? $t['*'] ?? true);
    }

    /** The header of a site's pages, [name, value]; null when its mode is off. @return ?array{0:string,1:string} */
    public function header(Site $site): ?array
    {
        $mode = $this->mode($site);
        if ($mode === 'off') {
            return null;
        }
        return [$mode === 'enforce' ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only', $this->policy($site)];
    }

    /** The header of each host of every site whose mode is not off, for the web server (Htaccess). @return array<string,array{0:string,1:string}> */
    public function hosts(Sites $sites): array
    {
        $out = [];
        foreach ($sites->keys() as $key) {
            $site = $sites->byKey($key);
            if ($site !== null && ($header = $this->header($site)) !== null) {
                foreach (array_keys($site->domains) as $host) {
                    $out[(string) $host] = $header;
                }
            }
        }
        return $out;
    }

    /** The header's policy: the defaults, the site's own sources added. */
    public function policy(Site $site): string
    {
        $own = array_merge_recursive($this->declared($site), Matomo::sources($site));
        $d = ['default-src' => ["'self'"]];
        foreach (self::DIRECTIVES as $name => $base) {
            $sources = array_merge($base, $name === 'script-src' ? $this->engineScripts() : [], $own[$name] ?? []);
            if ($name === 'frame-src' || $name === 'worker-src') {
                $sources = $sources ?: ["'none'"];
            } elseif (!isset($own[$name]) && in_array($name, ['connect-src', 'font-src', 'media-src', 'manifest-src'], true)) {
                continue; // 'self' of default-src says it already
            }
            if ($name === 'script-src' && preg_grep("~^'sha~", $sources)) {
                // for a browser of CSP 1, which knows no hashes and would block the engine's own inline script: one that
                // knows them ignores 'unsafe-inline' beside a hash, so nothing opens where a hash is read
                $sources[] = "'unsafe-inline'";
            }
            $d[$name] = array_values(array_unique($sources));
            if ($name === 'style-src') {
                $d['style-src-attr'] = ["'none'"];
            }
        }
        $d += ['object-src' => ["'none'"], 'base-uri' => ["'self'"], 'frame-ancestors' => ["'self'"]];
        if ($this->trustedTypes($site)) {
            $d['require-trusted-types-for'] = ["'script'"];
            $d['trusted-types'] = $own['trusted-types'] ?? ["'none'"];
        }
        return implode('; ', array_map(fn ($name, $sources) => $name . ' ' . implode(' ', $sources), array_keys($d), $d));
    }

    /**
     * A page with the meta of its inline styles, when the site's mode is enforce: right after its charset, before any
     * style; style-src-elem, so attributes stay with the header. The hashes are of the styles of the page's head only.
     */
    public function meta(Site $site, string $html): string
    {
        if ($this->mode($site) !== 'enforce' || ($head = stripos($html, '</head>')) === false
            || !preg_match('~<head\b[^>]*>~i', $html, $open, PREG_OFFSET_CAPTURE) || $open[0][1] > $head) {
            return $html;
        }
        preg_match_all('~<style\b[^>]*>(.*?)</style~is', substr($html, 0, $head), $styles);
        $sources = ["'self'", ...($this->declared($site)['style-src'] ?? [])];
        foreach ($styles[1] as $css) {
            $sources[] = self::hash($css);
        }
        $meta = '<meta http-equiv="Content-Security-Policy" content="style-src-elem ' . implode(' ', array_unique($sources)) . '">';
        $at = $open[0][1] + strlen($open[0][0]);
        if (preg_match('~<meta\b[^>]*\bcharset\s*=[^>]*>~i', $html, $charset, PREG_OFFSET_CAPTURE, $at) && $charset[0][1] < $head) {
            $before = substr($html, $at, $charset[0][1] - $at);
            if (!preg_match('~<(style|link|script)\b~i', $before)) {
                $at = $charset[0][1] + strlen($charset[0][0]);
            }
        }
        return substr($html, 0, $at) . "\n" . $meta . substr($html, $at);
    }

    /** What the site's policy depends on, for the fingerprint that tells when built pages are out of date. */
    public function signature(Site $site): string
    {
        $mode = $this->mode($site);
        return $mode === 'off' ? 'off' : $mode . "\n" . $this->policy($site);
    }

    /** The hash a browser gives an inline element's text: line ends as the parser makes them. */
    public static function hash(string $text): string
    {
        return "'sha256-" . base64_encode(hash('sha256', str_replace(["\r\n", "\r"], "\n", $text), true)) . "'";
    }

    /** The hashes of the inline scripts of the engine's own head (head.twig). @return list<string> */
    private function engineScripts(): array
    {
        if (self::$engineScripts === null) {
            $head = (string) @file_get_contents($this->frameworkDir . '/head.twig');
            preg_match_all('~<script>(.*?)</script>~is', $head, $m);
            self::$engineScripts = array_map(self::hash(...), $m[1]);
        }
        return self::$engineScripts;
    }

    /** The site's own sources, checked: by directive, each a scheme, an origin or a hash. @return array<string,list<string>> */
    private function declared(Site $site): array
    {
        $out = [];
        foreach ((array) ($site->declaration['csp'] ?? []) as $name => $sources) {
            if ($name === 'trusted-types' && is_array($sources)) {
                foreach ($sources as $policy) {
                    if (!is_string($policy) || !(preg_match('~^[A-Za-z0-9#=_/@.%-]+$~', $policy) || $policy === "'allow-duplicates'")) {
                        throw new \InvalidArgumentException('site.json csp: trusted-types ' . json_encode($policy) . ' is not a policy name');
                    }
                    $out[$name][] = $policy;
                }
                continue;
            }
            if (!isset(self::DIRECTIVES[$name]) || !is_array($sources)) {
                throw new \InvalidArgumentException("site.json csp: {$name} is not a directive a site may add to");
            }
            foreach ($sources as $source) {
                $ok = is_string($source) && (preg_match('#^(https|wss)://[a-z0-9*.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $source)
                    || in_array($source, ['blob:', 'data:', "'self'"], true) || preg_match("~^'sha(256|384|512)-[A-Za-z0-9+/]+={0,2}'$~", $source));
                if (!$ok || ($name === 'script-src' && (str_contains($source, '*') || in_array($source, ['blob:', 'data:'], true)))) {
                    throw new \InvalidArgumentException("site.json csp: {$name} " . json_encode($source) . ' is not a source a site may add');
                }
                $out[$name][] = $source;
            }
        }
        return $out;
    }
}
