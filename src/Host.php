<?php
declare(strict_types=1);

namespace Ramonak;

/**
 * What the server this PHP runs on gives the engine, asked of the server itself: nothing is changed on it, and neither
 * vendor/ nor an installation is needed. What a server cannot say of itself is in docs/hosting.md.
 */
final class Host
{
    /** file systems several machines may write at once, on which SQLite loses writes */
    private const SHARED = '/^(nfs\d?|cifs|smb\w*|fuse\.\w+|glusterfs|ceph|lustre|beegfs)$/i';

    /**
     * @param ?Config $config the installation's, where there is one: its access log and the programs of its backup are looked at
     * @return array<string,mixed> what was found, and in lacks each thing missing with what the engine cannot do without it
     */
    public static function look(string $folder, ?Config $config = null): array
    {
        $off = array_values(array_filter(array_map('trim', explode(',', (string) ini_get('disable_functions')))));
        $runs = function_exists('proc_open');
        $extensions = [];
        foreach (['pdo_mysql', 'pdo_sqlite', 'mbstring', 'curl', 'gd', 'imagick', 'dom', 'fileinfo'] as $name) {
            $extensions[$name] = extension_loaded($name);
        }
        // the backup runs its two programs from where the installation names them, such as a restic of the account's own
        $backup = (array) $config?->get('backup');
        $programs = ['curl' => 'curl', 'tar' => 'tar', 'composer' => 'composer', 'restic' => $backup['restic'] ?? 'restic',
            'mariadb-dump' => $backup['mariadb_dump'] ?? 'mariadb-dump'];
        foreach ($programs as $name => $program) {
            $programs[$name] = $runs ? (trim(self::run(['sh', '-c', 'command -v "$1"', 'sh', $program])['out']) ?: null) : null;
        }
        $files = $runs ? self::fileSystem(self::run(['df', '-PT', $folder])['out']) : null;
        $log = $config === null ? null : ($config->get('stats')['log'] ?? null);
        $found = [
            'php' => ['version' => PHP_VERSION, 'binary' => PHP_BINARY, 'functions_off' => $off,
                'open_basedir' => (string) ini_get('open_basedir') ?: null, 'memory_limit' => (string) ini_get('memory_limit')],
            'extensions' => $extensions,
            'avif' => function_exists('imageavif'),
            // Imagick may be there and draw no SVG: null where it is not there at all
            'imagick_svg' => $extensions['imagick'] ? \Imagick::queryFormats('SVG') !== [] : null,
            'programs' => $programs,
            'crontab' => $runs ? self::crontab(self::run(['crontab', '-l'])) : null,
            'files' => ['folder' => $folder, 'system' => $files, 'shared' => $files === null ? null : (bool) preg_match(self::SHARED, $files)],
            // where a host keeps its access log is told by no server: null until the configuration names it
            'access_log' => $log === null ? null : ['log' => $log, 'readable' => self::readable((string) $log)],
        ];
        return $found + ['lacks' => self::lacks($found, $runs)];
    }

    /** @return list<array{what:string, for:string}> */
    private static function lacks(array $found, bool $runs): array
    {
        $extensions = $found['extensions'];
        $programs = $found['programs'];
        $missing = [
            ['PHP 8.2 or later', 'the engine', version_compare($found['php']['version'], '8.2', '<')],
            ['mbstring', 'the engine', !$extensions['mbstring']],
            ['pdo_mysql or pdo_sqlite', 'the engine', !$extensions['pdo_mysql'] && !$extensions['pdo_sqlite']],
            ['proc_open', 'releases and backups; what depends on it was not looked at', !$runs],
            ['curl of PHP', 'machine translation, IndexNow and search by meaning', !$extensions['curl']],
            ['AVIF in GD', 'pictures of the media library', !$found['avif']],
            ['imagick', 'icons of a site made from its SVG, and pictures turned upright by their EXIF', !$extensions['imagick']],
            ['SVG in Imagick', 'icons of a site made from its SVG', $found['imagick_svg'] === false],
            ['dom', 'SVG in the media library, and the styles of the first screen', !$extensions['dom']],
            ['fileinfo', 'files added to the media library', !$extensions['fileinfo']],
            ['curl and tar', 'releases', $runs && (!$programs['curl'] || !$programs['tar'])],
            ['composer', 'a release that changes the libraries', $runs && !$programs['composer']],
            ['restic', 'backups', $runs && !$programs['restic']],
            ['mariadb-dump', 'backups of a MariaDB database', $runs && !$programs['mariadb-dump']],
            ['crontab', 'jobs:run set from the command line: the panel of the hosting may set it', $found['crontab'] === false],
            ['a disk of one machine', 'SQLite: take MariaDB', $found['files']['shared'] === true],
            ['a readable access log', 'statistics', ($found['access_log']['readable'] ?? true) === false],
        ];
        return array_values(array_map(fn ($m) => ['what' => $m[0], 'for' => $m[1]], array_filter($missing, fn ($m) => $m[2])));
    }

    /** The type of the file system, from df -PT, which Linux and FreeBSD both have. */
    public static function fileSystem(string $df): ?string
    {
        $lines = explode("\n", trim($df));
        return count($lines) < 2 ? null : (preg_split('/\s+/', $lines[1])[1] ?? null);
    }

    /** Whether tasks are set with crontab: an empty table is told as an error too, yet it can be written. */
    public static function crontab(array $answer): bool
    {
        return $answer['code'] === 0 || preg_match('/\bno crontab for\b/i', $answer['err']) === 1;
    }

    private static function readable(string $log): bool
    {
        foreach (str_contains($log, '*') ? (glob($log) ?: []) : [$log] as $file) {
            if (@is_readable($file)) {
                return true;
            }
        }
        return false;
    }

    /** A program that is not there answers as a shell tells it: 127. */
    private static function run(array $argv): array
    {
        try {
            return @Process::run($argv);
        } catch (\RuntimeException) {
            return ['code' => 127, 'out' => '', 'err' => ''];
        }
    }
}
