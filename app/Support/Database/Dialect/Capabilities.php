<?php

namespace App\Support\Database\Dialect;

/**
 * What the connected engine can do, for the code that must behave differently and for
 * the Dashboard and deployment-check, which report it (D5, D7).
 *
 * The values are facts about the engine family plus, for the security paths, whether
 * that family's SQL translation exists. They never require a query, so reading them
 * cannot fail and never opens a connection.
 */
final class Capabilities
{
    public function __construct(
        /** D7: records are LIST-partitioned by collection. PostgreSQL only. */
        public readonly bool $partitioning,
        /** D5: `indexed: true` creates an index. On the MySQL family it is a no-op. */
        public readonly bool $fieldIndexes,
        /** DDL takes part in the surrounding transaction (MySQL commits implicitly). */
        public readonly bool $transactionalDdl,
        /** D3: a `$regex` read runs under an engine execution limit. */
        public readonly bool $statementTimeout,
        /** The record read ACL is a WHERE clause on this engine. */
        public readonly bool $sqlRecordAcl,
        /** Search membership and redaction are a WHERE clause on this engine. */
        public readonly bool $sqlSearch,
        /** The A2 relation reference check is a WHERE clause on this engine. */
        public readonly bool $sqlRelationReferences,
        /**
         * D6: the column type behind `timestamp()` columns. `datetime` on the MySQL family,
         * where TIMESTAMP ends in 2038 and converts through the session time zone; the
         * values are UTC on every engine.
         */
        public readonly string $temporalType = 'timestamp',
    ) {}

    /**
     * Every security path is SQL. An engine where this is false must not serve requests:
     * there is no in-memory fallback to take over.
     */
    public function securityPathsInSql(): bool
    {
        return $this->sqlRecordAcl && $this->sqlSearch && $this->sqlRelationReferences;
    }

    /**
     * @return array<string, bool|string>
     */
    public function toArray(): array
    {
        return [
            'partitioning' => $this->partitioning,
            'field_indexes' => $this->fieldIndexes,
            'transactional_ddl' => $this->transactionalDdl,
            'statement_timeout' => $this->statementTimeout,
            'sql_record_acl' => $this->sqlRecordAcl,
            'sql_search' => $this->sqlSearch,
            'sql_relation_references' => $this->sqlRelationReferences,
            'temporal_type' => $this->temporalType,
        ];
    }
}
