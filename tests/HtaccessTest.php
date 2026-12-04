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
