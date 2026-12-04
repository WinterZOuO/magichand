<?php

namespace MagicBusiness\Services;

/**
 * Thin prepared-statement wrapper over mysqli. EVERY query goes through prepare()/bind_param(): there is no
 * string interpolation of values anywhere in the plugin. Transactions nest by joining the outermost one
 * (no savepoints): an exception at any depth reaches the outermost transaction() call, which rolls back.
 */
final class Db
{
    /** @var \mysqli */
    private $mysqli;
    /** @var int */
    private $depth = 0;

    public function __construct(\mysqli $mysqli)
    {
        $this->mysqli = $mysqli;
    }

    public function raw(): \mysqli
    {
        return $this->mysqli;
    }

    /** @return array<int,array<string,mixed>> */
    public function all(string $sql, array $params = []): array
    {
        $stmt = $this->execute($sql, $params);
        try {
            $result = $stmt->get_result();
            if ($result === false) {
                return [];
            }
            $rows = $result->fetch_all(MYSQLI_ASSOC);
            $result->free();
            return $rows;
        } finally {
            $stmt->close();
        }
    }

    public function row(string $sql, array $params = []): ?array
    {
        $rows = $this->all($sql, $params);
        return $rows[0] ?? null;
    }

    /** First column of the first row, or null. */
    public function value(string $sql, array $params = [])
    {
        $row = $this->row($sql, $params);
        return $row === null ? null : reset($row);
    }

    /** @return int affected rows */
    public function exec(string $sql, array $params = []): int
    {
        $stmt = $this->execute($sql, $params);
        $n = $stmt->affected_rows;
        $stmt->close();
        return (int) $n;
    }

    /** @return int AUTO_INCREMENT id of the inserted row */
    public function insert(string $sql, array $params = []): int
    {
        $stmt = $this->execute($sql, $params);
        $id = $stmt->insert_id;
        $stmt->close();
        return (int) $id;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /**
     * Run $fn inside a transaction (joins an open one). Returns $fn's result.
     * @template T
     * @param callable(Db):T $fn
     * @return T
     */
    public function transaction(callable $fn)
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $fn($this);
            } finally {
                $this->depth--;
            }
        }
        try {
            if (!$this->mysqli->begin_transaction()) {
                throw new DbException('cannot start a transaction: ' . $this->mysqli->error, (int) $this->mysqli->errno);
            }
        } catch (\mysqli_sql_exception $e) {
            throw new DbException('cannot start a transaction: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
        $this->depth = 1;
        try {
            $result = $fn($this);
            $this->mysqli->commit();
            return $result;
        } catch (\Throwable $e) {
            try {
                $this->mysqli->rollback();
            } catch (\Throwable $ignored) {
                // the connection may be gone; the original exception is the one that matters
            }
            throw $e;
        } finally {
            $this->depth = 0;
        }
    }

    private function execute(string $sql, array $params): \mysqli_stmt
    {
        try {
            $stmt = $this->mysqli->prepare($sql);
            if ($stmt === false) {
                throw new DbException('prepare failed: ' . $this->mysqli->error, (int) $this->mysqli->errno);
            }
            if ($params) {
                $types = '';
                $values = [];
                foreach (array_values($params) as $p) {
                    if (is_bool($p)) {
                        $p = $p ? 1 : 0;
                    }
                    $types .= is_int($p) ? 'i' : (is_float($p) ? 'd' : 's');
                    $values[] = $p === null || is_int($p) || is_float($p) ? $p : (string) $p;
                }
                $stmt->bind_param($types, ...$values);
            }
            if (!$stmt->execute()) {
                $errno = (int) $stmt->errno;
                $msg = $stmt->error;
                $stmt->close();
                throw new DbException('execute failed: ' . $msg, $errno);
            }
            return $stmt;
        } catch (\mysqli_sql_exception $e) {
            throw new DbException('database error: ' . $e->getMessage(), (int) $e->getCode(), $e);
        }
    }
}
