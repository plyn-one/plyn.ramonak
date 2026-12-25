<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;
use Ramonak\Config;
use Ramonak\Host;

// guards: src/Host.php
final class HostTest extends TestCase
{
    public function testTheAnswersOfTheHostsTriedAreUnderstood(): void
    {
        $df = "Filesystem Type 1024-blocks Used Available Capacity Mounted on\n";
        $this->assertSame('nfs4', Host::fileSystem($df . "10.0.0.1:/home nfs4 100 1 99 1% /home\n"));
        $this->assertSame('zfs', Host::fileSystem($df . "zroot/home zfs 100 1 99 1% /usr/home\n"));
        $this->assertNull(Host::fileSystem(''));
        $this->assertTrue(Host::crontab(['code' => 0, 'out' => '', 'err' => '']));
        $this->assertTrue(Host::crontab(['code' => 1, 'out' => '', 'err' => "no crontab for anna\n"]));
        $this->assertFalse(Host::crontab(['code' => 1, 'out' => '', 'err' => "You (anna) are not allowed to use this program (crontab)\n"]));
        $this->assertFalse(Host::crontab(['code' => 127, 'out' => '', 'err' => '']));
    }

    public function testAnAccessLogThatCannotBeReadIsLackedAndOneNotNamedIsNotKnown(): void
    {
        $lacks = fn (array $found) => in_array('statistics', array_column($found['lacks'], 'for'), true);
        $named = Host::look(__DIR__, new Config(['stats' => ['log' => __DIR__ . '/no-such.log']]));
        $this->assertFalse($named['access_log']['readable']);
        $this->assertTrue($lacks($named));
        $this->assertTrue(Host::look(__DIR__, new Config(['stats' => ['log' => __DIR__ . '/Host*.php']]))['access_log']['readable']);
        $unnamed = Host::look(__DIR__);
        $this->assertNull($unnamed['access_log']);
        $this->assertFalse($lacks($unnamed));
    }

    public function testAnExtensionThePicturesNeedIsLackedWhereItIsNotThere(): void
    {
        $found = Host::look(__DIR__);
        $lacked = array_column($found['lacks'], 'what');
        foreach (['imagick', 'dom', 'fileinfo'] as $name) {
            $this->assertSame(!extension_loaded($name), in_array($name, $lacked, true), $name);
        }
        $this->assertSame($found['imagick_svg'] === false, in_array('SVG in Imagick', $lacked, true));
        $this->assertSame(extension_loaded('imagick'), $found['imagick_svg'] !== null);
    }

    public function testTheProgramsOfTheBackupAreThoseTheInstallationNames(): void
    {
        $restic = fn (string $path) => Host::look(__DIR__, new Config(['backup' => ['restic' => $path]]))['programs']['restic'];
        $this->assertSame(PHP_BINARY, $restic(PHP_BINARY));
        $this->assertNull($restic(__DIR__ . '/no-such-restic'));
    }

    /** The command answers with no vendor/ and no configuration, and where the host turns running programs off. */
    public function testTheCommandNeedsNoInstallation(): void
    {
        $base = sys_get_temp_dir() . '/ramonak-host-' . bin2hex(random_bytes(4));
        foreach (['', '/engine', '/engine/bin', '/engine/src'] as $dir) {
            mkdir($base . $dir);
        }
        $files = ['bin/ramonak', 'src/Host.php', 'src/Process.php', 'src/Config.php'];
        try {
            foreach ($files as $file) {
                copy(dirname(__DIR__) . '/' . $file, $base . '/engine/' . $file);
            }
            foreach ([[], ['-d', 'disable_functions=proc_open']] as $off) {
                $p = proc_open([PHP_BINARY, ...$off, $base . '/engine/bin/ramonak', 'host:check'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                $found = json_decode((string) stream_get_contents($pipes[1]), true);
                $err = stream_get_contents($pipes[2]);
                $this->assertSame(0, proc_close($p), $err);
                $this->assertSame(PHP_VERSION, $found['php']['version']);
                $this->assertSame($off !== [], in_array('proc_open', array_column($found['lacks'], 'what'), true));
                $this->assertSame($off !== [], $found['crontab'] === null);
            }
        } finally {
            foreach ($files as $file) {
                @unlink($base . '/engine/' . $file);
            }
            foreach (['/engine/src', '/engine/bin', '/engine', ''] as $dir) {
                @rmdir($base . $dir);
            }
        }
    }
}
