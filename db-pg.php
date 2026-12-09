<?php
/**
 * Scenium: Supabase (PostgreSQL) connection layer.
 *
 * The old pages were written for MySQL (mysqli). This file gives them the
 * same methods ($db->prepare, bind_param, execute, get_result, fetch_assoc,
 * insert_id, begin_transaction, commit, rollback) but runs them on
 * PostgreSQL through PDO. So most pages work without being rewritten.
 *
 * It also fixes two small SQL differences on the fly:
 *   1. `backticks` become "double quotes"
 *   2. a bare  user  table name becomes "user" (user is reserved in PostgreSQL)
 */

if (!defined('MYSQLI_ASSOC')) define('MYSQLI_ASSOC', 1);
if (!defined('MYSQLI_NUM'))   define('MYSQLI_NUM', 2);
if (!defined('MYSQLI_BOTH'))  define('MYSQLI_BOTH', 3);
if (!defined('MYSQLI_REPORT_ERROR'))  define('MYSQLI_REPORT_ERROR', 1);
if (!defined('MYSQLI_REPORT_STRICT')) define('MYSQLI_REPORT_STRICT', 2);
if (!function_exists('mysqli_report')) {
    function mysqli_report(int $flags): bool { return true; }
}
if (!class_exists('mysqli_sql_exception', false)) {
    class mysqli_sql_exception extends RuntimeException {}
}

function pg_translate_sql(string $sql): string
{
    $sql = str_replace('`', '"', $sql);
    return preg_replace(
        '/\b(FROM|JOIN|INTO|UPDATE)(\s+)user\b/i',
        '$1$2"user"',
        $sql
    );
}

/** Turn a PDO error into the error code the old pages already check for. */
function pg_wrap_error(PDOException $e): mysqli_sql_exception
{
    $state = (string) $e->getCode();
    $code = 1;
    if ($state === '23505') $code = 1062;        // duplicate key
    elseif ($state === '23503') $code = 1451;    // foreign key
    elseif ($state === '40P01') $code = 1213;    // deadlock
    error_log('Scenium DB error [' . $state . ']: ' . $e->getMessage());
    return new mysqli_sql_exception($e->getMessage(), $code, $e);
}

class PgResult
{
    public int $num_rows = 0;
    private array $rows;
    private int $pos = 0;

    public function __construct(array $rows)
    {
        $this->rows = $rows;
        $this->num_rows = count($rows);
    }

    public function fetch_assoc(): ?array
    {
        return $this->rows[$this->pos++] ?? null;
    }

    public function fetch_row(): ?array
    {
        $r = $this->fetch_assoc();
        return $r === null ? null : array_values($r);
    }

    public function fetch_array(int $mode = MYSQLI_BOTH): ?array
    {
        $r = $this->fetch_assoc();
        if ($r === null) return null;
        if ($mode === MYSQLI_ASSOC) return $r;
        if ($mode === MYSQLI_NUM) return array_values($r);
        return $r + array_values($r);
    }

    public function fetch_all(int $mode = MYSQLI_NUM): array
    {
        $rows = array_slice($this->rows, $this->pos);
        $this->pos = $this->num_rows;
        return $mode === MYSQLI_ASSOC
            ? $rows
            : array_map('array_values', $rows);
    }

    public function free(): void {}
    public function close(): void {}
}

class PgStmt
{
    public int $affected_rows = 0;
    public int $insert_id = 0;
    public string $error = '';
    private PgDb $db;
    private PDOStatement $st;
    private bool $isInsert;
    private array $bound = [];
    private ?PgResult $result = null;

    public function __construct(PgDb $db, PDOStatement $st, bool $isInsert)
    {
        $this->db = $db;
        $this->st = $st;
        $this->isInsert = $isInsert;
    }

    public function bind_param(string $types, &...$vars): bool
    {
        $this->bound = $vars; // array elements keep their references
        return true;
    }

    public function execute(?array $params = null): bool
    {
        $values = $params ?? $this->bound;
        $clean = [];
        foreach ($values as $v) {
            $clean[] = is_bool($v) ? (int) $v : $v;
        }
        try {
            $this->st->execute($clean);
        } catch (PDOException $e) {
            throw pg_wrap_error($e);
        }
        $this->affected_rows = $this->st->rowCount();
        $this->result = null;
        if ($this->isInsert) {
            $this->insert_id = $this->db->lastInsertId();
        }
        return true;
    }

    public function get_result(): PgResult|false
    {
        if ($this->st->columnCount() === 0) return false;
        if ($this->result === null) {
            $rows = $this->st->fetchAll(PDO::FETCH_ASSOC);
            $this->result = new PgResult(pg_normalize_rows($rows));
        }
        return $this->result;
    }

    public function store_result(): bool { return true; }
    public function close(): bool { return true; }
}

/** PostgreSQL gives true/false; the old pages expect MySQL's 1/0. */
function pg_normalize_rows(array $rows): array
{
    foreach ($rows as &$row) {
        foreach ($row as &$value) {
            if (is_bool($value)) $value = $value ? 1 : 0;
        }
        unset($value);
    }
    unset($row);
    return $rows;
}

class PgDb
{
    public int $connect_errno = 0;
    public ?string $connect_error = null;
    private PDO $pdo;
    private int $lastInsert = 0;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function pdo(): PDO { return $this->pdo; }

    public function prepare(string $sql): PgStmt
    {
        $isInsert = (bool) preg_match('/^\s*INSERT\b/i', $sql);
        try {
            $st = $this->pdo->prepare(pg_translate_sql($sql));
        } catch (PDOException $e) {
            throw pg_wrap_error($e);
        }
        return new PgStmt($this, $st, $isInsert);
    }

    public function query(string $sql): PgResult|bool
    {
        $isInsert = (bool) preg_match('/^\s*INSERT\b/i', $sql);
        try {
            $st = $this->pdo->query(pg_translate_sql($sql));
        } catch (PDOException $e) {
            throw pg_wrap_error($e);
        }
        if ($isInsert) $this->lastInsert = $this->lastInsertId();
        if ($st->columnCount() === 0) return true;
        return new PgResult(pg_normalize_rows($st->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function begin_transaction(): bool { return $this->pdo->beginTransaction(); }
    public function commit(): bool { return $this->pdo->inTransaction() ? $this->pdo->commit() : true; }
    public function rollback(): bool { return $this->pdo->inTransaction() ? $this->pdo->rollBack() : true; }
    public function set_charset(string $c): bool { return true; }
    public function close(): bool { return true; }

    /** Id made by the last INSERT in this session (works with identity/serial ids). */
    public function lastInsertId(): int
    {
        try {
            return (int) $this->pdo->query('SELECT lastval()')->fetchColumn();
        } catch (PDOException $e) {
            // lastval() fails inside an aborted transaction or if no sequence was used.
            return 0;
        }
    }

    public function __get(string $name)
    {
        if ($name === 'insert_id') return $this->lastInsertId();
        if ($name === 'error') return '';
        return null;
    }
}

/**
 * Connect to Supabase. Password comes from the SCENIUM_DB_PASSWORD
 * environment variable, or from the private file outside htdocs.
 */
function pg_connect_scenium(): PgDb
{
    if (!extension_loaded('pdo_pgsql')) {
        error_log('Scenium: pdo_pgsql extension is not enabled');
        die('Database error');
    }

    $password = getenv('SCENIUM_DB_PASSWORD') ?: '';
    if ($password === '') {
        $file = getenv('SCENIUM_DB_PASSWORD_FILE') ?: 'C:/xampp/scenium-private/database-password.txt';
        if (is_readable($file)) {
            $password = rtrim((string) file_get_contents($file), "\r\n");
        }
    }
    if ($password === '') {
        error_log('Scenium: database password not found');
        die('Database error');
    }

    $host = getenv('SCENIUM_DB_HOST') ?: 'aws-0-ap-northeast-1.pooler.supabase.com';
    $port = getenv('SCENIUM_DB_PORT') ?: '5432';
    $user = getenv('SCENIUM_DB_USER') ?: 'postgres.pscztadgwfkomppbfmbs';
    $name = getenv('SCENIUM_DB_NAME') ?: 'postgres';
    $ssl  = getenv('SCENIUM_DB_SSLMODE') ?: 'require';

    try {
        $pdo = new PDO(
            "pgsql:host=$host;port=$port;dbname=$name;sslmode=$ssl;connect_timeout=10",
            $user,
            $password,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]
        );
        $pdo->exec("SET TIME ZONE 'Asia/Manila'");
        $pdo->exec('SET search_path TO scenium, public');
    } catch (PDOException $e) {
        error_log('Scenium: Supabase connection failed; code=' . $e->getCode());
        die('Database error');
    }

    return new PgDb($pdo);
}
