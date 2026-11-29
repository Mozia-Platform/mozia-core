import { useDatabaseProfile } from '@/hooks/use-database-profile';

/**
 * D5: on MySQL and MariaDB `indexed` is saved with the schema but creates no index.
 * Says so where the flag is shown or edited, instead of implying an index exists.
 */
export function FieldIndexNotice() {
    const database = useDatabaseProfile();

    if (database === null || database.capabilities.field_indexes) {
        return null;
    }

    return (
        <p className="text-xs text-muted-foreground">
            Indexed fields are saved but not indexed on {database.label}.
            Queries on them still work, without an index.
        </p>
    );
}
