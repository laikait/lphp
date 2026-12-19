<?php

declare(strict_types=1);

namespace App\Engine\Presentation;

use App\Engine\Database\Connection;
use App\Engine\Database\Query\Condition;
use App\Engine\Database\Query\QueryBuilder;

/** Opt-in, per-request observations. Never add SQL or bindings to the HTTP response. */
final class PaginationDiagnostics
{
    /** @var list<array{operation:string,milliseconds:float,offset:int,order:list<string>,warnings:list<string>}> */
    private array $entries = [];

    public function __construct(private readonly Connection $connection, private readonly float $slowMs = 100) {}

    /** @return list<array{operation:string,milliseconds:float,offset:int,order:list<string>,warnings:list<string>}> */
    public function entries(): array
    {
        return $this->entries;
    }

    /** @internal */
    public function record(QueryBuilder $query, string $operation, int|float $start): void
    {
        $milliseconds = (\hrtime(true) - $start) / 1e6;
        $state = $query->state();
        $warnings = [];
        $order = $operation === 'page' ? \array_column($state->orders, 'column') : [];
        $offset = $operation === 'page' ? $state->offset : 0;
        if ($milliseconds >= $this->slowMs) {
            $warnings[] = 'slow_' . $operation;
        }
        if ($offset >= 10000) {
            $warnings[] = 'deep_offset';
        }
        if ($order && !$state->joins && !\str_contains($state->table, '.')) {
            $fixed = [];
            foreach ($state->wheres as $where) {
                if ($where->boolean === 'or') {
                    $fixed = [];
                    break;
                }
                if ($where->kind === Condition::COMPARE && $where->operator === '=') {
                    $fixed[] = $where->column;
                }
            }
            try {
                if (!$this->supportsOrder($state->table, $order, $fixed)) {
                    $warnings[] = 'check_order_index';
                }
            } catch (\App\Engine\Database\DatabaseException) {
                $warnings[] = 'index_metadata_unavailable';
            }
        }
        $this->entries[] = \compact('operation', 'milliseconds', 'offset', 'order', 'warnings');
    }

    /** @param list<string> $order
     * @param list<string> $fixed */
    private function supportsOrder(string $table, array $order, array $fixed): bool
    {
        $sql = match ($this->connection->driver()) {
            'sqlite' => "SELECT i.name AS idx, c.name AS col, c.seqno AS pos FROM pragma_index_list(?) i JOIN pragma_index_info(i.name) c WHERE i.partial = 0 UNION ALL SELECT 'pk',name,pk FROM pragma_table_info(?) WHERE pk > 0 ORDER BY idx,pos",
            'mysql' => 'SELECT index_name AS idx, column_name AS col FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? ORDER BY index_name,seq_in_index',
            'pgsql' => 'SELECT i.indexrelid AS idx,a.attname AS col FROM pg_index i CROSS JOIN LATERAL unnest(i.indkey) WITH ORDINALITY AS k(num,pos) LEFT JOIN pg_attribute a ON a.attrelid=i.indrelid AND a.attnum=k.num WHERE i.indrelid=to_regclass(?) AND i.indpred IS NULL AND i.indisvalid AND k.pos<=i.indnkeyatts ORDER BY i.indexrelid,k.pos',
            'sqlsrv' => 'SELECT k.index_id AS idx,c.name AS col FROM sys.index_columns k JOIN sys.columns c ON k.object_id=c.object_id AND k.column_id=c.column_id JOIN sys.indexes i ON k.object_id=i.object_id AND k.index_id=i.index_id WHERE k.object_id=OBJECT_ID(?) AND k.key_ordinal>0 AND i.is_disabled=0 AND i.has_filter=0 ORDER BY k.index_id,k.key_ordinal',
            default => null,
        };
        if ($sql === null) {
            return true;
        }
        $indexes = [];
        foreach ($this->connection->select($sql, $this->connection->driver() === 'sqlite' ? [$table,$table] : [$table]) as $row) {
            $indexes[$row['idx']][] = $row['col'];
        }
        $wanted = \array_values(\array_diff($order, $fixed));
        foreach ($indexes as $columns) {
            $keys = \array_values(\array_diff($columns, $fixed));
            if (\array_slice($keys, 0, \count($wanted)) === $wanted) {
                return true;
            }
        }
        return !$wanted;
    }
}
