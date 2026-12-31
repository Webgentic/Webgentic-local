<?php

declare(strict_types=1);

namespace Webgentic\Local\Storage;

use PDO;
use PDOException;
use RuntimeException;

/**
 * The SQLite connection. Opened only by the daemon and the CLI, never by the web tier.
 *
 * The web tier runs as a different Unix user that cannot read the database file (see
 * docs/threat-model.md, "The three users"). `tests/Arch/ArchitectureTest.php` checks that nothing
 * under src/Http/ refers to this class.
 */
final class Database
{
    private PDO $pdo;

    private function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * Open (and create, if absent) the database file.
     *
     * @param string $path Absolute path to the SQLite file, or ':memory:' for tests.
     */
    public static function open(string $path): self
    {
        if ($path !== ':memory:') {
            $dir = dirname($path);
            if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
                throw new RuntimeException('Cannot create data directory ' . $dir);
            }
        }

        try {
            $pdo = new PDO('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $e) {
            throw new RuntimeException('Cannot open database at ' . $path . ': ' . $e->getMessage(), 0, $e);
        }

        // WAL, so a long read (the interface polling a turn) does not block a write (the
        // daemon recording an event). NORMAL instead of FULL, because the transcripts are
        // separate append-only files and do not depend on database syncs.
        if ($path !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL');
        }
        $pdo->exec('PRAGMA synchronous = NORMAL');
        $pdo->exec('PRAGMA foreign_keys = ON');
        $pdo->exec('PRAGMA busy_timeout = 5000');

        if ($path !== ':memory:') {
            @chmod($path, 0600);
        }

        return new self($pdo);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $params = []): array
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll();

        return $rows;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $params = []): ?array
    {
        $rows = $this->select($sql, $params);

        return $rows[0] ?? null;
    }

    /**
     * @param array<string|int, mixed> $params
     * @return int Number of affected rows.
     */
    public function execute(string $sql, array $params = []): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    public function lastInsertId(): int
    {
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * Run $work inside a transaction, rolling back on any throwable.
     *
     * Use it when two writes must succeed or fail together, for example a change's status and
     * its audit row. Two separate transactions could leave a crash between them with a change
     * the interface shows as pending and the disk shows as live.
     *
     * @template T
     * @param callable():T $work
     * @return T
     */
    public function transaction(callable $work): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $work();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
