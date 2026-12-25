<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * The configuration of one installation: shared/config.php returns an array, outside every release and the document
 * root. Sites, their kinds and templates come from the sites' own directories (sites_dir/<site_key>/site.json).
 */
final class Config
{
    /** @param array<string,mixed> $values */
    public function __construct(private array $values) {}

    public static function load(string $file): self
    {
        if (!is_file($file)) {
            throw new \RuntimeException('Ramonak: no configuration at ' . $file);
        }
        $values = require $file;
        if (!is_array($values)) {
            throw new \RuntimeException('Ramonak: the configuration must return an array');
        }
        return new self($values);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->values;
    }

    public function require(string $key): mixed
    {
        if (!array_key_exists($key, $this->values)) {
            throw new \RuntimeException('Ramonak: the configuration has no ' . $key);
        }
        return $this->values[$key];
    }

    /** An experimental installation answers noindex everywhere, whatever a site says. */
    public function experimental(): bool
    {
        return (bool) ($this->values['experimental'] ?? true);
    }

    /**
     * The headers every answer carries for its safety, from PHP (Kernel) and from the web server for built pages and
     * files (Htaccess): no sniffing, no framing by others, the referrer cut at other origins, a window of its own
     * (Cross-Origin-Opener-Policy) and, outside an experimental installation, https only (HSTS). security_headers of the
     * configuration changes a value or, with null, drops a header, e.g. HSTS with includeSubDomains where every host of
     * the domain has https.
     * @return array<string,string>
     */
    public function securityHeaders(): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];
        if (!$this->experimental()) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000';
        }
        foreach ((array) ($this->values['security_headers'] ?? []) as $name => $value) {
            if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', (string) $name) || ($value !== null && !preg_match('/^[\x20-\x21\x23-\x7E]*$/', (string) $value))) {
                throw new \InvalidArgumentException("security_headers: {$name} is not a header with a plain value");
            }
            if ($value === null) {
                unset($headers[$name]);
            } else {
                $headers[$name] = (string) $value;
            }
        }
        return $headers;
    }
}
