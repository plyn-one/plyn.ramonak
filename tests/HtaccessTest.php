<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Htaccess;

/** The .htaccess of the document root, and the hosts another application answers from a folder of it. */
final class HtaccessTest extends TestCase
{
    public function testNoHostFoldersByDefault(): void
    {
        $ht = Htaccess::render(false);
        $this->assertStringNotContainsString('HTTP_HOST} ^', $ht);
        $this->assertStringContainsString('RewriteRule ^ index.php [L]', $ht);
        // the web server's own 404 is the site's not-found page, and the rule that refused is not applied to it again
        $this->assertStringContainsString("ErrorDocument 404 /index.php\n", $ht);
        $this->assertStringContainsString("  RewriteCond %{ENV:REDIRECT_STATUS} ^\$\n  RewriteCond %{THE_REQUEST}", $ht);
    }

    public function testStableCodeUrlsRevalidateAndVersionedCodeIsImmutable(): void
    {
        $ht = Htaccess::render(false);
        preg_match_all('~<FilesMatch "([^"]+)">(.*?)</FilesMatch>~s', $ht, $blocks, PREG_SET_ORDER);
        foreach (['site.css' => 'must-revalidate', 'app.js' => 'must-revalidate',
            'app-0123456789.js' => 'immutable', 'theme-abcdef0123.css' => 'immutable',
            'photo.webp' => 'immutable', 'page.html' => 'must-revalidate'] as $name => $policy) {
            $matching = array_values(array_filter($blocks, static fn ($b) => preg_match('~' . $b[1] . '~', $name) === 1));
            $this->assertCount(1, $matching, $name);
            $this->assertStringContainsString($policy, $matching[0][2], $name);
        }
    }

    public function testTheHeadersOfSafetyAreTheConfigurations(): void
    {
        $ht = Htaccess::render(false);
        foreach (['X-Content-Type-Options "nosniff"', 'X-Frame-Options "SAMEORIGIN"', 'Referrer-Policy "strict-origin-when-cross-origin"',
            'Cross-Origin-Opener-Policy "same-origin"', 'Strict-Transport-Security "max-age=31536000"'] as $header) {
            $this->assertStringContainsString("  Header always set {$header}\n", $ht);
        }
        $this->assertStringNotContainsString('Strict-Transport-Security', Htaccess::render(true), 'an experimental installation is not held to https');
        $config = new \Ramonak\Config(['experimental' => false, 'security_headers' => [
            'Strict-Transport-Security' => 'max-age=31536000; includeSubDomains', 'Cross-Origin-Opener-Policy' => null]]);
        $ht = Htaccess::render(false, '_cache', [], $config->securityHeaders());
        $this->assertStringContainsString('  Header always set Strict-Transport-Security "max-age=31536000; includeSubDomains"', $ht);
        $this->assertStringNotContainsString('Cross-Origin-Opener-Policy', $ht);
        try {
            (new \Ramonak\Config(['security_headers' => ['X-Evil' => "a\"\nHeader set b"]]))->securityHeaders();
            $this->fail('a value that would write another line of .htaccess is accepted');
        } catch (\InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testAHostIsAnsweredFromItsFolderBeforeTheSite(): void
    {
        $ht = Htaccess::render(false, '_cache', ['stats.example.org' => 'stats']);
        $rule = "  RewriteCond %{HTTP_HOST} ^stats\\.example\\.org\$ [NC]\n  RewriteCond %{REQUEST_URI} !^/stats/\n  RewriteRule ^(.*)\$ stats/\$1 [L]\n";
        $this->assertStringContainsString($rule, $ht);
        // the folder is not reached through the site's own hosts
        $this->assertStringContainsString("  RewriteCond %{HTTP_HOST} !^stats\\.example\\.org\$ [NC]\n  RewriteRule ^stats(/|\$) - [R=404,L]\n", $ht);
        // after the scheme, before the built pages
        $this->assertLessThan(strpos($ht, '# a built page'), strpos($ht, $rule));
        $this->assertGreaterThan(strpos($ht, '# one scheme'), strpos($ht, $rule));
    }

    public function testAHostOrFolderThatCouldEscapeIsRefused(): void
    {
        foreach ([['stats.example.org' => '../stats'], ['stats.example.org' => '_cache'], ['stats.example.org' => 'a/b'], ['bad host' => 'stats'], ['x.org$' => 'stats']] as $hosts) {
            try {
                Htaccess::render(false, '_cache', $hosts);
                $this->fail('accepted ' . json_encode($hosts));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
