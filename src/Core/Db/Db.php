<?php
declare(strict_types=1);

namespace Profit360\Core\Db;

use PDO;
use PDOStatement;
use RuntimeException;

/** İnce PDO sarmalayıcısı. */
final class Db
{
    public function __construct(public readonly PDO $pdo) {}

    public function q(string $sql, array $p = []): PDOStatement { $st = $this->pdo->prepare($sql); $st->execute($p); return $st; }
    public function all(string $sql, array $p = []): array { return $this->q($sql, $p)->fetchAll(); }
    public function one(string $sql, array $p = []): ?array { $r = $this->q($sql, $p)->fetch(); return $r === false ? null : $r; }
    public function val(string $sql, array $p = []): mixed { $v = $this->q($sql, $p)->fetchColumn(); return $v === false ? null : $v; }
    public function exec(string $sql): void { $this->pdo->exec($sql); }
    public function id(): int { return (int)$this->pdo->lastInsertId(); }

    public function insert(string $table, array $row): int
    {
        $this->assertIdent($table);
        $cols = array_keys($row); foreach ($cols as $c) $this->assertIdent($c);
        $this->q("INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')', array_values($this->norm($row)));
        return $this->id();
    }

    /** INSERT ... ON DUPLICATE KEY UPDATE: mükerrer kayıt önleme için benzersiz anahtarlarla kullanılır. */
    public function upsert(string $table, array $row, array $updateCols): void
    {
        $this->assertIdent($table);
        $cols = array_keys($row); foreach ([...$cols, ...$updateCols] as $c) $this->assertIdent($c);
        $upd = implode(',', array_map(fn($c) => "`$c`=VALUES(`$c`)", $updateCols)) ?: '`' . $cols[0] . '`=`' . $cols[0] . '`';
        $this->q("INSERT INTO `$table` (`" . implode('`,`', $cols) . '`) VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ") ON DUPLICATE KEY UPDATE $upd", array_values($this->norm($row)));
    }

    public function update(string $table, array $set, string $where, array $params = []): int
    {
        $this->assertIdent($table); foreach (array_keys($set) as $c) $this->assertIdent($c);
        $sql = "UPDATE `$table` SET " . implode(',', array_map(fn($c) => "`$c`=?", array_keys($set))) . " WHERE $where";
        return $this->q($sql, [...array_values($this->norm($set)), ...$params])->rowCount();
    }

    public function tx(callable $fn): mixed
    {
        if ($this->pdo->inTransaction()) return $fn($this);
        $this->pdo->beginTransaction();
        try { $r = $fn($this); $this->pdo->commit(); return $r; }
        catch (\Throwable $e) { if ($this->pdo->inTransaction()) $this->pdo->rollBack(); throw $e; }
    }

    /** IN (?,?,?) için yer tutucular */
    public static function in(array $values): string { return $values ? implode(',', array_fill(0, count($values), '?')) : 'NULL'; }

    private function norm(array $row): array
    {
        return array_map(fn($v) => is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : (is_bool($v) ? (int)$v : $v), $row);
    }
    private function assertIdent(string $s): void { if (!preg_match('/^[a-zA-Z0-9_]+$/', $s)) throw new RuntimeException("Geçersiz tanımlayıcı: $s"); }
}
