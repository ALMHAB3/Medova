-- What a restored database must have in common with the one that was lost, one line each: restore-drill.sh compares the two. All
-- rows and all that decides who may do what in the schema app, and the roles and databases of the server. For small databases only, because it reads every row. Run by psql as the superuser.
\set ON_ERROR_STOP on
\pset tuples_only on
\pset format unaligned

-- Rows: how many, and a checksum of all that is in them.
select format('select ''rows %1$s: '' || count(*) || '' '' || coalesce(md5(string_agg(t::text, chr(10) order by t::text)), ''-'') from app.%1$I t', relname)
from pg_class where relnamespace = 'app'::regnamespace and relkind = 'r' order by relname \gexec

select 'row security ' || relname || ': ' || relrowsecurity || ' ' || relforcerowsecurity from pg_class where relnamespace = 'app'::regnamespace and relkind = 'r' order by relname;
select 'policy ' || tablename || '.' || policyname || ': ' || cmd || ' ' || roles::text || ' ' || md5(concat_ws('|', permissive, qual, with_check)) from pg_policies order by 1;
select 'trigger ' || tgrelid::regclass || '.' || tgname || ': ' || tgenabled::text || ' ' || md5(pg_get_triggerdef(oid)) from pg_trigger where not tgisinternal order by 1;
select 'function ' || oid::regprocedure || ': ' || pg_get_userbyid(proowner) || ' ' || md5(pg_get_functiondef(oid)) || ' ' || coalesce(proacl::text, '-') from pg_proc where pronamespace = 'app'::regnamespace and prokind in ('f', 'p') order by 1;
select 'rights ' || relname || ': ' || pg_get_userbyid(relowner) || ' ' || coalesce(relacl::text, '-') from pg_class where relnamespace = 'app'::regnamespace and relkind in ('r', 'v', 'S') order by relname;
select 'rights ' || attrelid::regclass || '.' || attname || ': ' || attacl::text from pg_attribute where attacl is not null and attrelid::regclass::text like 'app.%' order by 1;
select 'rights of schema ' || nspname || ': ' || pg_get_userbyid(nspowner) || ' ' || coalesce(nspacl::text, '-') from pg_namespace where nspname in ('app', 'public') order by 1;
select 'default rights ' || pg_get_userbyid(defaclrole) || ' ' || defaclobjtype::text || ': ' || defaclacl::text from pg_default_acl order by 1;
select 'column ' || attrelid::regclass || '.' || attname || ': ' || format_type(atttypid, atttypmod) || ' ' || attnotnull || ' ' || coalesce(pg_get_expr(adbin, adrelid), '-')
from pg_attribute join pg_class c on c.oid = attrelid left join pg_attrdef on adrelid = attrelid and adnum = attnum
where relnamespace = 'app'::regnamespace and relkind in ('r', 'v') and attnum > 0 and not attisdropped order by 1;
select 'view ' || viewname || ': ' || md5(definition) from pg_views where schemaname = 'app' order by 1;
select 'index ' || indexname || ': ' || md5(indexdef) from pg_indexes where schemaname = 'app' order by 1;
select 'constraint ' || conrelid::regclass || '.' || conname || ': ' || convalidated || ' ' || md5(pg_get_constraintdef(oid)) from pg_constraint where connamespace = 'app'::regnamespace and conrelid <> 0 order by 1;
select 'extension ' || extname || ': ' || extversion from pg_extension order by 1;

-- What belongs to the whole server. The passwords are checksums of their stored form.
select 'role ' || rolname || ': ' || concat_ws(' ', rolsuper, rolinherit, rolcreaterole, rolcreatedb, rolcanlogin, rolreplication, rolbypassrls, md5(rolpassword)) from pg_authid where rolname !~ '^pg_' order by 1;
select 'member ' || roleid::regrole || ' ' || member::regrole from pg_auth_members where member::regrole::text !~ '^pg_' order by 1;
select 'database ' || datname || ': ' || pg_get_userbyid(datdba) || ' ' || coalesce(datacl::text, '-') from pg_database order by 1;
