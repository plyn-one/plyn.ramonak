<?php
declare(strict_types=1);

namespace Ramonak;

use PDO;
use PDOStatement;

/**
 * The only way to the database: prepared statements, one transaction helper, and the few places where MariaDB and SQLite
 * speak differently. No module writes SQL outside its own repository class, and no template sees a query.
 */
final class Db
{
    private PDO $pdo;
    public readonly string $driver;
    private int $depth = 0;
    /** @var list<callable(): void> what runs once the outermost transaction commits */
    private array $afterCommit = [];

    public function __construct(string $dsn, ?string $user = null, ?string $password = null, ?string $sslCa = null, bool $persistent = false)
    {
        // PHP keeps the connection for the next request; one left within a transaction it rolls back itself
        $options = $persistent ? [PDO::ATTR_PERSISTENT => true] : [];
        if ($sslCa !== null) {
            if (!is_file($sslCa)) {
                throw new \RuntimeException('Ramonak: no file of certificate authorities at ' . $sslCa);
            }
            // the constant moved in PHP 8.4, the old name is deprecated since 8.5
            $options[class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_SSL_CA : PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
        }
        $this->pdo = new PDO($dsn, $user, $password, $options + [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->driver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        if ($this->driver === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
            $this->pdo->exec('PRAGMA journal_mode = WAL');
            $this->pdo->exec('PRAGMA busy_timeout = 5000');
        } elseif ($this->driver === 'mysql') {
            $this->pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+00:00'");
        }
    }

    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            $statement->bindValue(is_int($key) ? $key + 1 : ':' . ltrim((string) $key, ':'), $value,
                match (true) { is_int($value) => PDO::PARAM_INT, is_bool($value) => PDO::PARAM_BOOL, $value === null => PDO::PARAM_NULL, default => PDO::PARAM_STR });
        }
        $statement->execute();
        return $statement;
    }

    /** @return array<string,mixed>|null */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return $row === false ? null : $row;
    }

    /** @return list<array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        return $this->run($sql, $params)->fetchAll();
    }

    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return $value === false ? null : $value;
    }

    public function exec(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function tx(callable $work): mixed
    {
        if ($this->depth++ === 0) {
            $this->pdo->beginTransaction();
        }
        try {
            $result = $work();
        } catch (\Throwable $error) {
            if (--$this->depth === 0) {
                $this->afterCommit = [];
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
            }
            throw $error;
        }
        if (--$this->depth === 0) {
            // MariaDB commits DDL by itself and ends the transaction: then there is nothing left to commit
            if ($this->pdo->inTransaction()) {
                $this->pdo->commit();
            }
            $then = $this->afterCommit;
            $this->afterCommit = [];
            foreach ($then as $work) {
                $work();
            }
        }
        return $result;
    }

    /** Whether a transaction of tx() is open. */
    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /** Runs $work once the open transaction commits (never, if it rolls back), or at once outside one. */
    public function afterCommit(callable $work): void
    {
        if ($this->depth === 0) {
            $work();
            return;
        }
        $this->afterCommit[] = $work;
    }

    /** A migration's statements in the dialect of this database: {{ID}}, {{TEXT}}, {{JSON}}, {{NOW}} and engine options. */
    public function dialect(string $sql): string
    {
        $mysql = $this->driver === 'mysql';
        // {{FULLTEXT name ON table (column)}}: a full-text index of MariaDB, or for SQLite an FTS5 table of the same name whose
        // rowid is the table's id, kept by the code that writes the table (no triggers: statements are split at semicolons)
        $sql = (string) preg_replace_callback('/\{\{FULLTEXT (\w+) ON (\w+) \((\w+)\)\}\}/', fn (array $m) => $mysql
            ? "CREATE FULLTEXT INDEX {$m[1]} ON {$m[2]} ({$m[3]})"
            : "CREATE VIRTUAL TABLE {$m[1]} USING fts5({$m[3]})", $sql);
        // {{VECTOR n}}: a vector of n numbers, MariaDB's own type where it has one (11.7 and later), else bytes;
        // {{VECTOR_INDEX name ON table (column)}}: its index by cosine distance, nothing without the type
        $sql = (string) preg_replace_callback('/\{\{VECTOR (\d+)\}\}/', fn (array $m) => $this->vectors() ? "VECTOR({$m[1]})" : ($mysql ? 'LONGBLOB' : 'BLOB'), $sql);
        $sql = (string) preg_replace_callback('/\{\{VECTOR_INDEX (\w+) ON (\w+) \((\w+)\)\}\}/', fn (array $m) => $this->vectors()
            ? "ALTER TABLE {$m[2]} ADD VECTOR INDEX IF NOT EXISTS {$m[1]} ({$m[3]}) DISTANCE=cosine" : '', $sql);
        // MySQL, which is not MariaDB, knows no IF NOT EXISTS for an index: there a failed run is not simply repeated
        if ($mysql && !$this->mariadb()) {
            $sql = str_replace('CREATE INDEX IF NOT EXISTS ', 'CREATE INDEX ', $sql);
        }
        return strtr($sql, [
            '{{ID}}' => $mysql ? 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT',
            '{{REF}}' => $mysql ? 'BIGINT UNSIGNED' : 'INTEGER',
            '{{KEY}}' => $mysql ? 'VARCHAR(191)' : 'TEXT',
            '{{TEXT}}' => $mysql ? 'MEDIUMTEXT' : 'TEXT',
            '{{JSON}}' => $mysql ? 'LONGTEXT' : 'TEXT',
            '{{TABLE}}' => $mysql ? 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '',
        ]);
    }

    private ?bool $vectors = null;

    /** Whether the database has a type for vectors and their distance (MariaDB 11.7 and later): the search by meaning. */
    public function vectors(): bool
    {
        if ($this->vectors === null) {
            $this->vectors = $this->mariadb() && version_compare((string) strtok($this->version(), '-'), '11.7', '>=');
        }
        return $this->vectors;
    }

    private ?string $version = null;

    private function version(): string
    {
        return $this->version ??= $this->driver === 'mysql' ? (string) $this->value('SELECT VERSION()') : '';
    }

    /** Whether the server is MariaDB, not the MySQL it speaks alike with. */
    private function mariadb(): bool
    {
        return str_contains(strtolower($this->version()), 'mariadb');
    }

    public function now(): int
    {
        return time();
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }
}
