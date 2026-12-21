<?php
declare(strict_types=1);

namespace Ramonak\Tests;

use PHPUnit\Framework\TestCase;

// guards: src/Process.php
final class ProcessTest extends TestCase
{
    /** The functions Hostinger turns off for its PHP. */
    private const OFF = 'system,exec,shell_exec,passthru,popen,symlink,link';

    public function testAProgramRunsLinksAreMadeAndAFailureIsSaidWhereTheHostTurnsExecOff(): void
    {
        $dir = sys_get_temp_dir() . '/ramonak-process-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $script = $dir . '/probe.php';
            file_put_contents($script, '<?php require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';
                use Ramonak\Process;
                $r = Process::run(["sh", "-c", \'printf "%s" "$GREETING"; echo oops >&2; exit 3\'], ["GREETING" => "hello world"]);
                Process::symlink("target", ' . var_export($dir . '/link', true) . ');
                echo json_encode([function_exists("exec"), function_exists("symlink"), $r, readlink(' . var_export($dir . '/link', true) . ')]);');
            $p = proc_open([PHP_BINARY, '-d', 'disable_functions=' . self::OFF, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = stream_get_contents($pipes[1]);
            $err = stream_get_contents($pipes[2]);
            $this->assertSame(0, proc_close($p), $err);
            $this->assertSame([false, false, ['code' => 3, 'out' => 'hello world', 'err' => "oops\n"], 'target'], json_decode((string) $out, true));
        } finally {
            @unlink($dir . '/link');
            @unlink($dir . '/probe.php');
            @rmdir($dir);
        }
    }
}
