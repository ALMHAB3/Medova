<?php

namespace Tests\Support;

/** Use together with CommitsData. */
trait InstitutionTables
{
    /**
     * Every table that belongs to an institution: by organization_id, or by a foreign key to such a table. A child
     * without either is invisible to this, so CatalogTest wants a foreign key on every uuid column.
     *
     * @return list<string>
     */
    protected function institutionTables(): array
    {
        return array_column($this->owner()->select(<<<'SQL'
            with recursive own as (
                select attrelid as id from pg_attribute join pg_class on pg_class.oid = attrelid
                    where relnamespace = 'app'::regnamespace and relkind in ('r', 'p') and attname = 'organization_id' and not attisdropped
                union select 'app.organizations'::regclass
                union select conrelid from pg_constraint join own on confrelid = own.id where contype = 'f'
            ) select relname from own join pg_class on pg_class.oid = own.id order by 1
            SQL), 'relname');
    }
}
