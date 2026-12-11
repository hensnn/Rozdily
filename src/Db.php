<?php
declare(strict_types=1);

/** SQLite (WAL). Schéma se zakládá a povyšuje samo podle PRAGMA user_version. */
final class Db
{
    private const SCHEMA_VERSION = 1;
    private static ?PDO $pdo = null;
    private static bool $inTx = false;

    public static function dataDir(): string
    {
        $d = (string)cfg('data_dir', ROOT . '/data');
        if (!is_dir($d)) {
            @mkdir($d, 0770, true);
        }
        return $d;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            $pdo = new PDO('sqlite:' . self::dataDir() . '/rozdily.sqlite');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA journal_mode=WAL');
            $pdo->exec('PRAGMA busy_timeout=8000');
            $pdo->exec('PRAGMA foreign_keys=ON');
            self::$pdo = $pdo;
            self::migrate();
        }
        return self::$pdo;
    }

    private static function migrate(): void
    {
        $v = (int)self::$pdo->query('PRAGMA user_version')->fetchColumn();
        if ($v >= self::SCHEMA_VERSION) {
            return;
        }
        self::$pdo->exec('BEGIN IMMEDIATE');
        try {
            $v = (int)self::$pdo->query('PRAGMA user_version')->fetchColumn();
            if ($v < 1) {
                self::$pdo->exec(<<<'SQL'
CREATE TABLE users(
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL UNIQUE COLLATE NOCASE,
  pass_hash TEXT NOT NULL,
  is_admin INTEGER NOT NULL DEFAULT 0,
  disabled INTEGER NOT NULL DEFAULT 0,
  created_at INTEGER NOT NULL
);
CREATE TABLE sessions(
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  created_at INTEGER NOT NULL,
  last_seen INTEGER NOT NULL
);
CREATE TABLE settings(key TEXT PRIMARY KEY, value TEXT NOT NULL);
CREATE TABLE fails(k TEXT NOT NULL, ts INTEGER NOT NULL);
CREATE INDEX fails_k ON fails(k, ts);
CREATE TABLE puzzles(
  id INTEGER PRIMARY KEY,
  created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
  created_at INTEGER NOT NULL,
  status TEXT NOT NULL,              -- generating | ready | failed
  title TEXT NOT NULL DEFAULT '',
  theme TEXT NOT NULL,
  theme_text TEXT NOT NULL DEFAULT '',
  style TEXT NOT NULL,
  difficulty TEXT NOT NULL,
  want_count INTEGER NOT NULL,
  diff_count INTEGER NOT NULL DEFAULT 0,
  diffs_json TEXT NOT NULL DEFAULT '[]',
  gen_json TEXT NOT NULL DEFAULT '{}',
  api_calls INTEGER NOT NULL DEFAULT 0,
  lock_until INTEGER NOT NULL DEFAULT 0,
  error TEXT NOT NULL DEFAULT ''
);
CREATE TABLE attempts(
  id INTEGER PRIMARY KEY,
  puzzle_id INTEGER NOT NULL REFERENCES puzzles(id) ON DELETE CASCADE,
  user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  attempt_no INTEGER NOT NULL,
  status TEXT NOT NULL,              -- active | done | gaveup | timeout
  started_at INTEGER NOT NULL,
  elapsed_ms INTEGER NOT NULL DEFAULT 0,
  running_since INTEGER,             -- NULL = stopky stojí
  wrong INTEGER NOT NULL DEFAULT 0,
  hints INTEGER NOT NULL DEFAULT 0,
  found_json TEXT NOT NULL DEFAULT '{}',
  total_ms INTEGER,
  finished_at INTEGER
);
CREATE INDEX attempts_pu ON attempts(puzzle_id, user_id);
SQL);
            }
            self::$pdo->exec('PRAGMA user_version=' . self::SCHEMA_VERSION);
            self::$pdo->exec('COMMIT');
        } catch (Throwable $e) {
            self::$pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    public static function run(string $sql, array $p = []): PDOStatement
    {
        $st = self::pdo()->prepare($sql);
        $st->execute($p);
        return $st;
    }

    public static function all(string $sql, array $p = []): array
    {
        return self::run($sql, $p)->fetchAll();
    }

    public static function row(string $sql, array $p = []): ?array
    {
        $r = self::run($sql, $p)->fetch();
        return $r === false ? null : $r;
    }

    public static function val(string $sql, array $p = [])
    {
        $r = self::run($sql, $p)->fetchColumn();
        return $r === false ? null : $r;
    }

    public static function lastId(): int
    {
        return (int)self::pdo()->lastInsertId();
    }

    /** Zápisová transakce (BEGIN IMMEDIATE) – souběžné požadavky se řadí za sebe. */
    public static function tx(callable $fn)
    {
        $pdo = self::pdo();
        if (self::$inTx) {
            return $fn();   // vnořené volání běží v rámci vnější transakce
        }
        $pdo->exec('BEGIN IMMEDIATE');
        self::$inTx = true;
        try {
            $r = $fn();
            $pdo->exec('COMMIT');
            return $r;
        } catch (Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        } finally {
            self::$inTx = false;
        }
    }
}
