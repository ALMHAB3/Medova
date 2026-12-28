-- What was entered or changed after a moment, for look.sh: whoever goes back to that moment has to enter it again by hand.
\set ON_ERROR_STOP on
\pset footer off
\pset null '-'
set time zone 'Africa/Tripoli';

\echo '=== New patients'
select p.created_at, p.file_number, concat_ws(' ', p.first_name, p.father_name, p.family_name) as name, p.birth_date, u.phone from app.patients p join app.users u on u.id = p.user_id where p.created_at > :'moment' order by 1;
\echo '=== Allergies recorded or withdrawn'
select greatest(a.recorded_at, a.withdrawn_at) as at, case when a.withdrawn_at > :'moment' then 'withdrawn' else 'recorded' end as change, p.file_number, a.kind, a.substance, a.reaction, a.author_name
from app.allergies a join app.patients p on p.id = a.patient_id where greatest(a.recorded_at, a.withdrawn_at) > :'moment' order by 1;
\echo '=== Staff who began or were removed: remove those again before anyone logs in'
select greatest(m.started_at, m.ended_at) as at, case when m.ended_at > :'moment' then 'REMOVED' else 'began' end as change, m.full_name, m.role, o.name as organization, u.phone
from app.staff_memberships m join app.organizations o on o.id = m.organization_id join app.users u on u.id = m.user_id where greatest(m.started_at, m.ended_at) > :'moment' order by 1;
\echo '=== Consents given or withdrawn'
select greatest(c.granted_at, c.revoked_at) as at, case when c.revoked_at > :'moment' then 'withdrawn' else 'given' end as change, p.file_number, m.full_name as doctor
from app.consents c join app.patients p on p.id = c.patient_id join app.staff_memberships m on m.id = c.membership_id where greatest(c.granted_at, c.revoked_at) > :'moment' order by 1;
\echo '=== New institutions, contracts and branches'
select created_at, 'institution' as what, name from app.organizations where created_at > :'moment'
union all select c.created_at, 'contract ' || c.reference, o.name from app.institution_contracts c join app.organizations o on o.id = c.organization_id where c.created_at > :'moment'
union all select b.created_at, 'branch ' || b.name, o.name from app.branches b join app.organizations o on o.id = b.organization_id where b.created_at > :'moment' order by 1;
\echo '=== All that was done, by the audit (changed passwords, platform roles, two-factor and more)'
select action, outcome, count(*), min(occurred_at) as first, max(occurred_at) as last from app.audit_logs where occurred_at > :'moment' group by 1, 2 order by 1, 2;
\echo '=== Rows with a later time, in every table: is there a table here that nothing above shows?'
select string_agg(format('select %L as "table", count(*) as rows from app.%I where greatest(%s) > %L', table_name, table_name, columns, :'moment'), ' union all ') || ' order by 1'
from (select table_name, string_agg(format('%I', column_name), ', ') as columns from information_schema.columns join information_schema.tables using (table_schema, table_name)
    where table_schema = 'app' and table_type = 'BASE TABLE' and data_type = 'timestamp with time zone' and column_name <> 'expires_at' group by 1) t \gexec
