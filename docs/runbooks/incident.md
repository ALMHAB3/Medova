# عند وقوع حادث أمني

لصاحب المشروع. **إن كان الحادث الآن فابدأ من القسم 1.** إن ضاعت بيانات أو فسدت دون أن يدخل أحد، فالدليل الصحيح هو [backup-restore.md](backup-restore.md).

لا يوجد خادم حقيقي بعد: جُرّبت الأوامر على نسخة محلية ببيانات وهمية. وما يُفعل من حساب مدير يحتاج إلى شاشات الإدارة، ولم تُبنَ بعد. ولا يوجد رقم دعم يتصل به الناس، مع أن رسائل التنبيه تقول «تواصل مع الدعم».

## قبل أي حادث: املأ هذا الجدول

اكتبه في نسخة مطبوعة تحتفظ بها، لا في هذا الملف، لأن المستودع عام.

| من | الاسم والهاتف |
|---|---|
| يقرر إيقاف الخدمة وإعادتها، وبديله إن غاب | **[يحدده صاحب المشروع]** |
| ينفذ الأوامر على الخادم، ليلًا أيضًا | **[يحدده صاحب المشروع]** |
| المحامي | **[يحدده صاحب المشروع]** |
| يرد على من يتصل بالدعم ويتأكد من هويته | **[يحدده صاحب المشروع]** |
| الطبيب المسؤول | **[يحدده صاحب المشروع]** |
| طوارئ شركة الاستضافة وشركة الرسائل | **[يحدده صاحب المشروع]** |

## 1. من أين أبدأ؟

| ما حدث | ماذا تفعل |
|---|---|
| شخص آخر يستعمل حساب موظف أو مدير | القسم 3 كله، ثم 6 |
| شخص آخر يستعمل حساب مريض | إن كان رقم الهاتف في الحساب ما زال رقمه: يختار «نسيت كلمة المرور» من شاشة الدخول، فتُغلق كل الجلسات. **إن غيّر السارق الرقم أو أضاف بريدًا فلا يستطيع المريض العودة وحده:** القسم 3 |
| مدير منصة فقد هاتفه أو تطبيق التحقق | القسم 4 |
| تسربت بيانات، أو دخل أحد إلى الخادم، أو لا تعرف | الأقسام 2 ثم 5 ثم 6 ثم 7 ثم 8 بالترتيب |

**إن شككت فأوقف الخدمة.** الثمن أن الأطباء لا يرون الحساسية حتى تعود، فاتصل بالمؤسسات ليسألوا المرضى مباشرة. لا تحذف شيئًا، واكتب على ورقة ما فعلته ومتى.

الأوامر من مجلد المشروع على الخادم. اكتب هذا أولًا في كل نافذة:

```sh
web=backend
scheduler=backend
medova() { docker compose -f compose.yaml -f compose.backup.yaml "$@"; }
```

على خادم حقيقي للموقع نسخة وللمجدول نسخة أخرى فيها أسراره ([السبب](local-setup.md#audit-copy-and-alerts)). اكتب في السطر الأول مجلد `backend` الذي للموقع، وفي الثاني الذي للمجدول.

## 2. أوقف الخدمة

```sh
for release in "$web" "$scheduler"; do (cd "$release" && php artisan down); done
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/api/v1/health
```

يجب أن يظهر `503`. (ضع منفذ التطبيق عندك بدل 8000. إن كان التطبيق على أكثر من خادم فنفّذه على كل واحد.) تتوقف معه الرسائل ومراقبة الاطلاع حتى القسم 9.

**إن دخل أحد إلى الخادم نفسه فهذا لا يكفي:** اقطع عنه الإنترنت من لوحة شركة الاستضافة. لا تطفئه ولا تعد تثبيته، واتصل بمن ينفذ الأوامر.

## 3. حساب مسروق، لموظف أو مريض

**أ. ابحث عن الحساب.** اكتب في السطر الأول جزءًا من اسمه كما كُتب في Medova، أو رقم ملف المريض، أو الهاتف. **إن كان السارق قد غيّر الهاتف فابحث بالاسم.** موظفو المنصة بلا أسماء، فاكتب `administrator` أو `support` أو `finance` ليظهروا كلهم.

```sh
find='موظف الاختبار'
medova exec -T -u postgres db psql -d medova -x -v find="$find" <<'SQL'
-- find
select u.id, u.kind, u.phone, u.email, w.who, u.password is not null as has_password,
  (select max(occurred_at) from app.audit_logs where actor_user_id = u.id and action like 'contact_%') as contact_changed,
  (select max(occurred_at) from app.audit_logs where actor_user_id = u.id and action = 'login_succeeded') as last_login
from app.users u cross join lateral (select concat_ws(' | ',
  (select concat_ws(' ', first_name, father_name, family_name, file_number) from app.patients where user_id = u.id),
  (select string_agg(concat_ws(', ', m.full_name, m.role, o.name, case when m.ended_at is not null then 'ended' end), ' | ') from app.staff_memberships m join app.organizations o on o.id = m.organization_id where m.user_id = u.id),
  (select string_agg(role, ' | ') from app.platform_roles where user_id = u.id)) as who) w
where :'find' <> '' and strpos(concat_ws(' | ', w.who, u.phone, u.email, u.username), :'find') > 0
order by contact_changed desc nulls last limit 50;
SQL
```

`contact_changed` هو آخر مرة أُكّد فيها هاتف أو بريد أو تغيّر. إن ظهر أكثر من شخص فلا تخمّن: اسأل عن المؤسسة والدور. ثم انسخ `id`.

**ب. أغلقه.** ضع `id` في السطر الأول:

```sh
id='00000000-0000-0000-0000-000000000000'
medova exec -T -u postgres db psql -d medova -1 -v ON_ERROR_STOP=1 -v id="$id" <<'SQL'
-- close
update app.users set password = null where id = :'id' and kind = 'staff';
-- A patient must have a password and a contact: here a password that nothing fits, and an address that nobody can have.
update app.users set password = '$argon2id$v=19$m=65536,t=4,p=1$' || repeat('A', 22) || '$' || repeat('A', 43),
  phone_verified_at = null, email = 'closed-' || id || '@account.invalid', email_verified_at = now() where id = :'id' and kind = 'patient';
delete from app.personal_access_tokens where tokenable_id = :'id';
delete from app.two_factor_secrets where user_id = :'id';
delete from app.two_factor_recovery_codes where user_id = :'id';
delete from app.staff_invitations where user_id = :'id';
update app.consents set revoked_at = now() where revoked_at is null and expires_at > now() and patient_id in (select id from app.patients where user_id = :'id');
insert into app.audit_logs (action, outcome, subject_type, subject_id, request_id) select 'account_closed', 'allowed', 'user', id, gen_random_uuid() from app.users where id = :'id';
select kind, phone as closed from app.users where id = :'id';
SQL
```

في آخر ما يظهر يجب أن ترى سطرًا واحدًا فيه نوع الحساب ورقمه. إن ظهر `(0 rows)` أو `ERROR` فلم يُغلق شيء. بعدها لا دخول ولا استعادة لكلمة المرور، في كل المؤسسات، وتنتهي الموافقات التي أعطاها المريض.

**ج. ماذا فعل السارق؟ لا تتخطّ هذه.** ربما أضاف لنفسه حسابًا ثانيًا يعمل الآن. ضع `id` ووقتًا قبل السرقة (`+02` توقيت ليبيا):

```sh
id='00000000-0000-0000-0000-000000000000'
medova exec -T -u postgres db psql -d medova -x -v id="$id" -v since='2027-01-31 14:00:00+02' <<'SQL'
-- actions
select a.occurred_at, a.action, a.outcome, o.name as organization, t.id as person, m.full_name as person_name, t.phone as person_phone, t.password is not null as person_can_log_in
from app.audit_logs a
  left join lateral (select * from app.staff_memberships where (a.subject_type = 'staff_membership' and id = a.subject_id)
    or (a.action in ('organization_created', 'organization_manager_replaced') and organization_id = a.subject_id and role = 'manager')
    order by abs(extract(epoch from started_at - a.occurred_at)) limit 1) m on true
  left join app.organizations o on o.id = case when a.subject_type = 'organization' then a.subject_id else coalesce(m.organization_id, a.organization_id) end
  left join app.users t on t.id = case when a.subject_type = 'user' then a.subject_id else m.user_id end
where a.actor_user_id = :'id' and a.occurred_at >= :'since' and a.subject_type is distinct from 'patient'
order by a.occurred_at;
SQL
```

- **كل `person` ظهر هنا** أُضيف أو دُعي أو غُيّر بيد السارق (`staff_added` و`invitation_sent` و`platform_…_granted` و`organization_…`): اتصل بمدير تلك المؤسسة واسأله عنه. من لا يعرفه أحد أغلقه بالخطوة ب، **ثم أعد الخطوة ج له هو أيضًا**، حتى لا يبقى أحد.
- من ألغى السارق دخوله (`two_factor_reset` أو `staff_removed`) يُعاد. ومؤسسة أوقفها أو عقد غيّره يُصحَّح.
- ثم القسم 6 لكل حساب أغلقته. **إن خرج فارغًا فهذا لا ينهي الحادث:** يعني فقط أن هذا الحساب لم يفتح ملفات بنفسه.

**د. أعد الحساب إلى صاحبه.** بعد أن يتأكد الشخص المكلّف في الجدول من هويته وجهًا لوجه أو بوثيقة، لا بمعرفة الاسم أو رقم الملف. ضع رقمًا في يده الآن:

```sh
id='00000000-0000-0000-0000-000000000000'
phone='+218900000000'
medova exec -T -u postgres db psql -d medova -1 -v ON_ERROR_STOP=1 -v id="$id" -v phone="$phone" <<'SQL'
-- reopen
update app.users set phone = :'phone', phone_verified_at = now(), email = null, email_verified_at = null where id = :'id';
insert into app.audit_logs (action, outcome, subject_type, subject_id, request_id) select 'account_reopened', 'allowed', 'user', id, gen_random_uuid() from app.users where id = :'id';
select kind, phone as reopened from app.users where id = :'id';
SQL
```

- **المريض** يختار «نسيت كلمة المرور»، ثم يراجع قائمة حساسيته: ربما كتب فيها السارق شيئًا أو حذفه.
- **الموظف** يعيد مدير مؤسسته إرسال الدعوة إليه. ومدير المؤسسة وموظف Medova يرسلها إليهما مدير المنصة.
- **مدير المنصة الوحيد:** لا أحد يدعوه. اذهب إلى القسم 4.

## 4. مدير منصة فقد هاتفه

- **يوجد مدير منصة آخر:** يلغي له التحقق بخطوتين من حسابه، فتُغلق جلساته وتصل دعوة إلى رقمه. إن سُرق الهاتف فاطلب أولًا من شركة الاتصالات إيقاف الشريحة وإصدار بديلة.
- **لا يوجد غيره:** اكتب هذا على الخادم. يسألك عن هاتفه وعن كلمة مرور جديدة مرتين:

  ```sh
  (cd "$web" && php artisan medova:restore-administrator)
  ```

  يعمل بالهاتف المسجل الآن. إن غيّره السارق فصحّحه أولًا بالخطوتين أ ود من القسم 3. ثم سجّل الدخول **فورًا** واربط تطبيق التحقق من جديد، فحتى ذلك الحين تكفي كلمة المرور وحدها.

## 5. احفظ الدليل، قبل أي إصلاح أو استعادة

```sh
umask 077
evidence=~/medova-evidence-$(date +%Y%m%d-%H%M%S)
mkdir "$evidence"
(cd "$scheduler" && php artisan audit:export)
cp -a "$(sed -n 's/^AUDIT_ARCHIVE_PATH=//p' "$scheduler/.env")" "$evidence/audit"
cp -a "$web/storage/logs" "$evidence/logs-web"
cp -a "$scheduler/storage/logs" "$evidence/logs-scheduler"
medova logs --no-color --timestamps > "$evidence/database.log"
medova exec -T -u postgres db /opt/medova-backup/backup.sh
medova run --rm --no-deps -T db tar -C /var/lib/pgbackrest -c . > "$evidence/backups.tar"
(cd "$evidence" && find . -type f ! -name SHA256SUMS -exec sha256sum {} + > SHA256SUMS)
ls "$evidence"
```

فيه نسخة سجل الاطلاع، وسجلات التطبيق والقاعدة، ونسخة كاملة من القاعدة كما هي الآن. إن فشل سطر فأكمل بقية الأسطر واكتب ما فشل. **انسخ المجلد إلى جهاز آخر**، ومعه سجل خادم الويب. يحتاج فتحه إلى المفتاحين `AUDIT_ARCHIVE_KEY` و`BACKUP_CIPHER_KEY`، فاحفظهما في مكان آخر غيره.

## 6. أي مرضى تأثروا؟

المرضى الذين فتح هذا الحساب ملفاتهم أو كتب فيها، منذ وقت تختاره. `id` من القسم 3:

```sh
id='00000000-0000-0000-0000-000000000000'
medova exec -T -u postgres db psql -d medova -x -v id="$id" -v since='2027-01-31 14:00:00+02' <<'SQL'
-- patients
select p.file_number, p.first_name, p.family_name, o.phone, string_agg(distinct a.action, ', ') as actions, count(*) as times, min(a.occurred_at) as first, max(a.occurred_at) as last
from app.audit_logs a join app.patients p on p.id = a.patient_id left join app.users o on o.id = p.user_id
where a.actor_user_id = :'id' and a.subject_type = 'patient' and a.outcome = 'allowed' and a.occurred_at >= :'since'
group by p.id, o.phone order by first;
SQL
```

**`allergy_added` أو `allergy_withdrawn` خطر على المريض:** أخبر الطبيب المسؤول الآن، ليراجعها من يعرف المريض.

فيها أسماء مرضى: لا تحفظها على الخادم ولا ترسلها في رسالة. **من سيطر على التطبيق أو دخل إلى الخادم أو القاعدة نفسها لا يظهر هنا**، فاعتبر عندها أن كل المرضى تأثروا.

## 7. أغلق كل الأبواب

**كل الجلسات.** يدخل الجميع من جديد، ولا يضيع شيء:

```sh
medova exec -T -u postgres db psql -d medova -c 'delete from app.personal_access_tokens'
```

**المفاتيح.** غيّر ما يمكن أن يكون قد رآه المهاجم فقط. من دخل إلى الخادم رآها كلها. احفظ القديم خارج الخادم قبل تغييره، فالنسخ القديمة تحتاج إليه.

| السر | الثمن | كيف |
|---|---|---|
| كلمات مرور القاعدة | توقف قصير | `medova exec -u postgres db psql -d medova` ثم `\password medova_app`، ومثله `medova_owner` و`medova_audit` و`postgres`. ضع الجديدة في `.env` (`MEDOVA_APP_PASSWORD` وأخواتها و`POSTGRES_PASSWORD`) وفي ملف `.env` لكل نسخة، حيث توجد: `DB_PASSWORD` في النسختين، و`DB_AUDIT_PASSWORD` في نسخة المجدول وحدها، و`DB_OWNER_PASSWORD` حيث يُشغّل `migrate` |
| `REDIS_PASSWORD` | توقف قصير | غيّره في `.env` وفي ملفي النسختين، ثم `medova up -d --wait redis` |
| `AUDIT_ARCHIVE_KEY` | لا شيء، والملفات القديمة تبقى بالمفتاح القديم | في نسخة المجدول وحدها: انقل القديم إلى `AUDIT_ARCHIVE_PREVIOUS_KEYS`، واكتب الجديد: `echo "base64:$(openssl rand -base64 32)"` |
| **`APP_KEY`** | **كبير:** يبدأ كل موظف من دعوة جديدة، بكلمة مرور وتطبيق تحقق جديدين، وتبطل الدعوات والرموز المنتظرة، ويصل إلى الجميع تنبيه «جهاز جديد» | الأوامر تحت الجدول |
| حساب الاستضافة وحساب GitHub | لا شيء | **ابدأ بهما**، من جهاز سليم، مع تحقق بخطوتين |
| `BACKUP_CIPHER_KEY` | لا يمكن تغييره على نسخ موجودة | ليس الآن. القسم 4 من [backup-restore.md](backup-restore.md) |

بعد أي تغيير في `.env` أعد تشغيل خادم الويب وعامل الطابور والمجدول، وأعد `config:cache` في كل نسخة إن كنت تستعمله.

`APP_KEY` فقط إن تسرب. السطر الأول يعرض القديم لتحفظه، والمفتاح الجديد واحد في النسختين:

```sh
grep '^APP_KEY=' "$web/.env"
(cd "$web" && php artisan config:clear && php artisan key:generate --force)
(cd "$scheduler" && php artisan config:clear)
sed -i "s|^APP_KEY=.*|$(grep '^APP_KEY=' "$web/.env")|" "$scheduler/.env"
medova exec -T -u postgres db psql -d medova -1 -v ON_ERROR_STOP=1 <<'SQL'
-- key
update app.users set password = null where kind = 'staff';
delete from app.two_factor_secrets;
delete from app.two_factor_recovery_codes;
delete from app.staff_invitations;
delete from app.verification_codes;
delete from app.personal_access_tokens;
SQL
(cd "$web" && php artisan queue:clear redis --force)
```

تُحذف كلمات مرور الموظفين عمدًا: دون تطبيق التحقق تكفي كلمة المرور وحدها لأول دخول، فمن سرق واحدة يسبق صاحبها ويربط تطبيقه هو.

العودة بالترتيب:

1. نفّذ أمر القسم 4 لمدير منصة واحد، وأعد الخدمة (القسم 9)، وليدخل فورًا ويربط تطبيق التحقق.
2. يرسل هو الدعوات إلى بقية موظفي Medova وإلى مديري المؤسسات.
3. يرسل كل مدير مؤسسة الدعوات إلى موظفيه (30 دعوة في الساعة على الأكثر لكل من يرسل).

## 8. من يُبلّغ

| من | من يبلغه ومتى |
|---|---|
| المؤسسات المتأثرة | **[يحدده صاحب المشروع]** |
| المرضى المتأثرون (القسم 6)، ونص الرسالة | **[يحدده صاحب المشروع والمحامي]** |
| الجهات الرسمية: أيها، وخلال كم من الوقت | **[يحدده المحامي]** |
| إن كان الخطر على صحة أحد | الطبيب المسؤول أولًا |

قل ما تعرفه وما لا تعرفه بعد، ولا تخمّن. لا أحد يصرّح غير من يقرر.

## 9. أعد الخدمة

يقرر ذلك من في الجدول الأول، بعد أن عُرف كيف دخل المهاجم وأُغلق ذلك الباب. أعد تشغيل خادم الويب وعامل الطابور والمجدول، ثم:

```sh
for release in "$web" "$scheduler"; do (cd "$release" && php artisan up); done
curl -s http://127.0.0.1:8000/api/v1/ready
```

انتظر ربع ساعة حتى يصبح كل شيء `ok`. ثم اكتب خلال أيام: ماذا حدث، ومتى عُرف، وما الذي سيمنع تكراره.
