<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * A program run by its arguments, through proc_open, without a shell: nothing to quote, and it runs where a host turns
 * off exec, shell_exec, system and popen (as Hostinger does for its PHP), which leaves proc_open on.
 */
final class Process
{
    /**
     * @param list<string> $argv            the program and its arguments
     * @param array<string,string> $env     variables added to the environment of this process
     * @return array{code:int, out:string, err:string}
     */
    public static function run(array $argv, array $env = []): array
    {
        $err = tmpfile() ?: throw new \RuntimeException('process: no temporary file for stderr');
        $p = proc_open($argv, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $err], $pipes, null,
            $env ? array_merge(getenv(), $env) : null);
        if (!is_resource($p)) {
            fclose($err);
            throw new \RuntimeException('process: ' . $argv[0] . ' does not start');
        }
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($p);
        rewind($err);
        $e = (string) stream_get_contents($err);
        fclose($err);
        return ['code' => $code, 'out' => $out, 'err' => $e];
    }

    /** A symbolic link, by symlink() where the host leaves it on, else by ln. */
    public static function symlink(string $target, string $link): void
    {
        if (function_exists('symlink') ? @symlink($target, $link) : self::run(['ln', '-s', $target, $link])['code'] === 0) {
            return;
        }
        throw new \RuntimeException("process: cannot link {$link} to {$target}");
    }
}
