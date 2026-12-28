# Medova

منصة صحية ليبية تربط المريض بالطبيب والمستشفى والعيادة والمختبر والصيدلية حول ملف صحي واحد يتحكم فيه المريض.

**الحالة:** الخادم وقاعدة البيانات (المرحلة 1) يعملان على جهاز التطوير ببيانات وهمية. لا شاشات بعد، ولا تطبيق منشور. التفاصيل في [حالة الأساس](docs/foundation-status-ar.md).

## للقراءة

- [وثيقة المشروع، النسخة الثانية](docs/project-blueprint-ar.md)
- [حالة الأساس: ما يعمل، وما لم يُنجز، وما ينتظر قرارًا](docs/foundation-status-ar.md)
- [عند وقوع حادث أمني](docs/runbooks/incident.md)
- [النسخ الاحتياطي والاستعادة](docs/runbooks/backup-restore.md)

## For developers

You need Docker with Compose, PHP 8.3 and Composer 2. From the repository root:

```sh
infra/dev-env.sh
docker compose up -d --wait
cd backend
composer install
php artisan migrate
php artisan serve               # http://127.0.0.1:8000/api/v1/health
```

The rest, with the tests, is in [local-setup.md](docs/runbooks/local-setup.md).

| Where | What |
|---|---|
| `backend/app/Modules` | the Laravel API, one directory for each module |
| `backend/routes/api.php` | every address, with who may use it |
| `backend/tests/Feature/PermissionMatrixTest.php` | who may do what, as a table |
| `infra` | the database image, the local settings, backup and restore |
| `docs/superpowers/plans` | the plan of the server, task by task |

The repository is public: fake data only, no secrets, no real names, no negotiated rates.
