import { usePage } from '@inertiajs/react';

/**
 * The database engine this server runs on and what it can do (Stage 2, D5/D7).
 * Shared by HandleInertiaRequests to signed-in Dashboard users only; null otherwise.
 */
export type DatabaseProfile = {
    engine: 'pgsql' | 'mysql' | 'mariadb' | 'unsupported';
    label: string;
    capabilities: {
        partitioning: boolean;
        field_indexes: boolean;
        transactional_ddl: boolean;
        statement_timeout: boolean;
        sql_record_acl: boolean;
        sql_search: boolean;
        sql_relation_references: boolean;
        temporal_type: 'timestamp' | 'datetime';
    };
};

type SharedProps = { database?: DatabaseProfile | null };

export function useDatabaseProfile(): DatabaseProfile | null {
    return usePage<SharedProps>().props.database ?? null;
}
