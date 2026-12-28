# عند وقوع حادث أمني

لصاحب المشروع. **إن كان الحادث الآن فابدأ من القسم 1.** إن ضاعت بيانات أو فسدت دون أن يدخل أحد، فالدليل الصحيح هو [backup-restore.md](backup-restore.md).

لا يوجد خادم حقيقي بعد: جُرّبت الأوامر على نسخة محلية ببيانات وهمية. وما يُفعل من حساب مدير يحتاج إلى شاشات الإدارة، ولم تُبنَ بعد.

## قبل أي حادث: املأ هذا الجدول

اكتبه في نسخة مطبوعة تحتفظ بها، لا في هذا الملف، لأن المستودع عام.

| من | الاسم والهاتف |
|---|---|
| يقرر إيقاف الخدمة وإعادتها، وبديله إن غاب | **[يحدده صاحب المشروع]** |
| ينفذ الأوامر على الخادم، ليلًا أيضًا | **[يحدده صاحب المشروع]** |
| المحامي | **[يحدده صاحب المشروع]** |
| الطبيب المسؤول | **[يحدده صاحب المشروع]** |
| طوارئ شركة الاستضافة وشركة الرسائل | **[يحدده صاحب المشروع]** |

## 1. من أين أبدأ؟

| ما حدث | ماذا تفعل |
|---|---|
| شخص آخر يستعمل حساب موظف | القسم 3، ثم 6 |
| مدير منصة فقد هاتفه أو تطبيق التحقق | القسم 4 |
| شخص آخر يستعمل حساب مريض | يختار المريض «نسيت كلمة المرور» من شاشة الدخول، فتُغلق كل جلساته. إن سُرقت شريحته أيضًا فليوقفها أولًا |
| تسربت بيانات، أو دخل أحد إلى الخادم، أو لا تعرف | الأقسام 2 ثم 5 ثم 6 ثم 7 ثم 8 بالترتيب |

**إن شككت فأوقف الخدمة.** الثمن أن الأطباء لا يرون الحساسية حتى تعود، فاتصل بالمؤسسات ليسألوا المرضى مباشرة. لا تحذف شيئًا، واكتب على ورقة ما فعلته ومتى.

الأوامر من مجلد المشروع على الخادم. اكتب هذا أولًا في كل نافذة:

```sh
medova() { docker compose -f compose.yaml -f compose.backup.yaml "$@"; }
```

## 2. أوقف الخدمة

```sh
(cd backend && php artisan down)
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:8000/api/v1/health
```

يجب أن يظهر `503`. (ضع منفذ التطبيق عندك بدل 8000. إن كان التطبيق على أكثر من خادم فنفّذه على كل واحد.) تتوقف معه الرسائل ومراقبة الاطلاع حتى القسم 9.

**إن دخل أحد إلى الخادم نفسه فهذا لا يكفي:** اقطع عنه الإنترنت من لوحة شركة الاستضافة. لا تطفئه ولا تعد تثبيته، واتصل بمن ينفذ الأوامر.

## 3. حساب موظف مسروق

ضع رقم هاتف الموظف في السطر الأول، ثم انسخ الباقي كما هو:

```sh
phone='+218900000000'
medova exec -T -u postgres db psql -d medova -v phone="$phone" <<'SQL'
with person as (update app.users set password = null where kind = 'staff' and phone = :'phone' returning id),
  sessions as (delete from app.personal_access_tokens where tokenable_id in (select id from person)),
  authenticator as (delete from app.two_factor_secrets where user_id in (select id from person)),
  codes as (delete from app.two_factor_recovery_codes where user_id in (select id from person)),
  invitation as (delete from app.staff_invitations where user_id in (select id from person))
select count(*) as closed from person;
SQL
```

يجب أن يظهر `1`. إن ظهر `0` فالرقم خطأ ولم يتغير شيء. يُغلق الحساب في لحظته، في كل المؤسسات، ولا يستطيع أحد استعادة كلمة مروره.

لإعادته: عندما يكون رقم الهاتف في يد صاحبه، يعيد مدير مؤسسته إرسال الدعوة إليه. وإن كان هو مدير المؤسسة أو من موظفي Medova فمدير المنصة يرسلها.

## 4. مدير منصة فقد هاتفه

- **يوجد مدير منصة آخر:** يلغي له التحقق بخطوتين من حسابه، فتُغلق جلساته وتصل دعوة إلى رقمه. إن سُرق الهاتف فاطلب أولًا من شركة الاتصالات إيقاف الشريحة وإصدار بديلة.
- **لا يوجد غيره:** اكتب هذا على الخادم. يسألك عن هاتفه وعن كلمة مرور جديدة مرتين:

  ```sh
  (cd backend && php artisan medova:restore-administrator)
  ```

  ثم سجّل الدخول **فورًا** واربط تطبيق التحقق من جديد، فحتى ذلك الحين تكفي كلمة المرور وحدها.

## 5. احفظ الدليل، قبل أي إصلاح أو استعادة

```sh
umask 077
evidence=~/medova-evidence-$(date +%Y%m%d-%H%M%S)
mkdir "$evidence"
(cd backend && php artisan audit:export)
cp -a "$(sed -n 's/^AUDIT_ARCHIVE_PATH=//p' backend/.env)" "$evidence/audit"
cp -a backend/storage/logs "$evidence/logs"
medova logs --no-color --timestamps > "$evidence/database.log"
medova exec -T -u postgres db /opt/medova-backup/backup.sh
medova run --rm --no-deps -T db tar -C /var/lib/pgbackrest -c . > "$evidence/backups.tar"
(cd "$evidence" && find . -type f ! -name SHA256SUMS -exec sha256sum {} + > SHA256SUMS)
ls "$evidence"
```

فيه نسخة سجل الاطلاع، وسجلات التطبيق والقاعدة، ونسخة كاملة من القاعدة كما هي الآن. إن فشل سطر فأكمل بقية الأسطر واكتب ما فشل. **انسخ المجلد إلى جهاز آخر**، ومعه سجل خادم الويب. يحتاج فتحه إلى المفتاحين `AUDIT_ARCHIVE_KEY` و`BACKUP_CIPHER_KEY`، فاحفظهما في مكان آخر غيره.

## 6. أي مرضى تأثروا؟

المرضى الذين فتح هذا الموظف ملفاتهم منذ وقت تختاره (`+02` توقيت ليبيا):

```sh
phone='+218900000000'
medova exec -T -u postgres db psql -d medova -v phone="$phone" -v since='2027-01-31 14:00:00+02' <<'SQL'
select p.file_number, p.first_name, p.family_name, o.phone, count(*) as times, min(a.occurred_at) as first, max(a.occurred_at) as last
from app.audit_logs a join app.patients p on p.id = a.patient_id left join app.users o on o.id = p.user_id
where a.actor_user_id in (select id from app.users where kind = 'staff' and phone = :'phone')
  and a.subject_type = 'patient' and a.outcome = 'allowed' and a.occurred_at >= :'since'
group by p.id, o.phone order by first;
SQL
```

فيها أسماء مرضى: لا تحفظها على الخادم ولا ترسلها في رسالة. **من دخل إلى الخادم أو القاعدة نفسها لا يظهر هنا**، فاعتبر عندها أن كل المرضى تأثروا.

## 7. أغلق كل الأبواب

**كل الجلسات.** يدخل الجميع من جديد، ولا يضيع شيء:

```sh
medova exec -T -u postgres db psql -d medova -c 'delete from app.personal_access_tokens'
```

**المفاتيح.** غيّر ما يمكن أن يكون قد رآه المهاجم فقط. من دخل إلى الخادم رآها كلها. احفظ القديم خارج الخادم قبل تغييره، فالنسخ القديمة تحتاج إليه.

| السر | الثمن | كيف |
|---|---|---|
| كلمات مرور القاعدة | توقف قصير | `medova exec -u postgres db psql -d medova` ثم `\password medova_app`، ومثله `medova_owner` و`medova_audit` و`postgres`. ضع الجديدة في `.env` (`MEDOVA_APP_PASSWORD` وأخواتها و`POSTGRES_PASSWORD`) وفي `backend/.env` (`DB_PASSWORD` و`DB_OWNER_PASSWORD` و`DB_AUDIT_PASSWORD`) |
| `REDIS_PASSWORD` | توقف قصير | غيّره في الملفين، ثم `medova up -d --wait redis` |
| `AUDIT_ARCHIVE_KEY` | لا شيء، والملفات القديمة تبقى بالمفتاح القديم | انقل القديم إلى `AUDIT_ARCHIVE_PREVIOUS_KEYS`، واكتب الجديد: `echo "base64:$(openssl rand -base64 32)"` |
| **`APP_KEY`** | **كبير:** يعيد كل موظف ربط تطبيق التحقق، وتبطل الرموز الاحتياطية والدعوات ورموز التحقق المنتظرة، ويصل إلى الجميع تنبيه «جهاز جديد» | الأوامر تحت الجدول |
| حساب الاستضافة وحساب GitHub | لا شيء | **ابدأ بهما**، من جهاز سليم، مع تحقق بخطوتين |
| `BACKUP_CIPHER_KEY` | لا يمكن تغييره على نسخ موجودة | ليس الآن. القسم 4 من [backup-restore.md](backup-restore.md) |

بعد أي تغيير في `backend/.env` أعد تشغيل خادم الويب وعامل الطابور، وأعد `config:cache` إن كنت تستعمله.

`APP_KEY` فقط إن تسرب. السطر الأول يعرض القديم لتحفظه:

```sh
grep '^APP_KEY=' backend/.env
(cd backend && php artisan config:clear && php artisan key:generate --force)
medova exec -T -u postgres db psql -d medova -c 'delete from app.two_factor_secrets' -c 'delete from app.two_factor_recovery_codes' -c 'delete from app.staff_invitations' -c 'delete from app.verification_codes' -c 'delete from app.personal_access_tokens'
(cd backend && php artisan queue:clear redis --force)
```

بعدها، **وقبل القسم 9**، نفّذ الأمر الذي في القسم 4 لكل مدير منصة، حتى لا يسبقه أحد إلى ربط تطبيق التحقق. ثم تُرسل الدعوات من جديد لمن لم يقبلها.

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
(cd backend && php artisan up)
curl -s http://127.0.0.1:8000/api/v1/ready
```

انتظر ربع ساعة حتى يصبح كل شيء `ok`. ثم اكتب خلال أيام: ماذا حدث، ومتى عُرف، وما الذي سيمنع تكراره.
