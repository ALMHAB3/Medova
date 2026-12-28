# Foundation (Server) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task (one implementer and one reviewer per task). Steps use checkbox (`- [ ]`) syntax for tracking. The boxes were never ticked: tasks 1 to 12 are built, and what is still missing is in `docs/foundation-status-ar.md`.

## ملخص لصاحب المشروع

هذه الخطة تبني **الخادم** في المرحلة 1: الحسابات والأدوار وعزل المؤسسات والموافقات وسجل الاطلاع والنسخ الاحتياطي والمراقبة. لا تظهر فيها شاشات. شاشات الدخول والموافقة لها خطة ثانية بعد رسمها واعتمادها.

| # | المهمة | عندما تنتهي |
|---|---|---|
| 1 | هيكل المشروع والفحص الآلي | كل رفع إلى GitHub يُفحص وحده |
| 2 | هوية قاعدة البيانات وسجل الاطلاع | قاعدة البيانات تعرف من يسأل، والسجل لا يُعدّل |
| 3 | تسجيل المريض | حساب برمز تحقق ورقم ملف |
| 4 | الدخول والاستعادة | دخول بالهاتف أو البريد، وتنبيه عند جهاز جديد |
| 5 | الطاقم والخطوتان | لا يعمل أي موظف دون تحقق بخطوتين |
| 6 | المؤسسات والعقود | لا تُضاف مؤسسة دون عقد ونسبة |
| 7 | الموظفون والعزل | كل مؤسسة ترى بياناتها فقط |
| 8 | الموافقات | طلب الطبيب وموافقة المريض 24 ساعة |
| 9 | باب الملف الصحي | الحساسية أول معلومة طبية خلف الباب |
| 10 | مراقبة الاطلاع | تنبيه عند اطلاع غير معتاد، ونسخة مشفرة من سجل الاطلاع |
| 11 | النسخ الاحتياطي والاستعادة | استعادة مجرّبة فعلًا |
| 12 | مصفوفة الصلاحيات ودليل الحوادث | كل دور مُختبر ضد كل سجل |

**القيم التي حددها صاحب المشروع (1 إلى 4) والمقترحات الباقية (5 و6):**

1. الحد الأدنى لإنشاء المريض حسابه بنفسه 16 سنة، ويراجعه المحامي قبل الإطلاق. الأصغر يأتي مع ملفات العائلة.
2. تنبيه فقط عند الدخول من جهاز جديد، دون رمز.
3. عند نسيان كلمة المرور يُدخل المستخدم بريده **أو** رقم هاتفه، فيصله رمز عليه ويغيّر كلمة المرور. بعد التغيير تنتهي كل الجلسات القديمة ويصل تنبيه إلى الهاتف والبريد المؤكدين.
4. تبقى جلسة المريض 90 يومًا، وجلسة الموظف 12 ساعة.
5. يطلب الطبيب فتح الملف برقم ملف المريض، وينتهي الطلب بعد 15 دقيقة إن لم يوافق.
6. تنبيه الإدارة إذا فتح شخص واحد ملفات أكثر من 30 مريضًا في ساعة.

---

**Goal:** A tested Laravel API in which every account, role, institution boundary, consent and record view is enforced twice (application and database) and logged once, immutably.

**Architecture:** One Laravel application split into modules under `app/Modules`. Every request runs inside `Actor::run`, which opens a transaction and sets the acting user and institution as transaction-local PostgreSQL settings; row-level security (RLS) policies read them. The `actor` middleware does this for a logged-in user. Routes that create or authenticate a user (register, verify, login, recovery, invitation, two-factor verify) do not carry `actor`; they call `Actor::run` themselves with the right user. The application connects as a role that owns nothing and cannot bypass RLS.

**Tech Stack:** PHP 8.3, Laravel 13, Sanctum 4, `pragmarx/google2fa` 9, PostgreSQL 18, Redis, PHPUnit, Pint, Docker Compose, pgBackRest, GitHub Actions.

**Spec:** `docs/project-blueprint-ar.md`, sections 2, 3, 4, 5, 8, 11, 17, 18, 19, 20, 22 (phase 1) and 23.

**Not in this plan:** screens, appointments, payments, branches' schedules, doctor licences (phase 2), family files, emergency access, sensitive-condition consent, files, a real SMS provider, production hosting.

## Global Constraints

- Fake data only. The repository is public: no secrets, no real names, no negotiated rates, no contracts.
- API prefix `/api/v1`. JSON errors: `{"error":{"code":"snake_case","message":"<Arabic>"}}`. Validation errors (422 `validation_failed`) also carry `error.fields`, a map from field name to a list of Arabic messages; no other error has it. No stack traces, SQL or identifiers in messages.
- All ids are UUIDv7 from `uuidv7()`. All times `timestamptz`, stored in UTC.
- Rates are integers in basis points (`1..10000`). There is no default rate anywhere, including seeders and factories: tests pass one explicitly.
- Database roles: `medova_owner` runs migrations; `medova_app` runs the application, owns nothing, has `NOBYPASSRLS`; `medova_audit` copies and watches the audit, through its own functions only (Task 10).
- One person who is both patient and staff has two separate accounts, which may share a phone or email. A token is good for its own kind only: every signed-in route sits in a `Route::group(['accounts' => [...]])` that names the kinds it takes, and one that names none answers 404 to everyone. `/me*` is for patients, `/admin/*` and `/organization/*` for staff, and what both may do to their own account is under `/auth/*`.
- Every `SECURITY DEFINER` function sets `search_path = pg_catalog, app, pg_temp` and revokes `EXECUTE` from `PUBLIC`.
- Every table holding patient or institution data has `ENABLE` and `FORCE ROW LEVEL SECURITY`. An access outside policy returns 404, not 403.
- Logs never contain passwords, codes, tokens, names, phones, emails or medical content.
- The payment provider's name never appears in user-facing text.
- Tests run against real PostgreSQL as `medova_app`, never SQLite.
- Commit trailers as configured for the session. No pull request unless the owner asks.

## Review Focus

1. **Phone typed the way people type it** (`091 234 5678`, `+218912345678`, `00218…`, Arabic digits `٠٩١…`): all are the same account. Pinned in Task 3.
2. **Two people registering the same username or phone at the same instant:** one succeeds, the other gets a normal error, never a 500. Task 3.
3. **SMS or email provider down:** the user gets a clear "try again" and is not charged an attempt; the account is not left half-created. Task 3.
4. **A staff member removed while logged in, or working in two institutions:** the very next request loses access; institution A's session never shows institution B. Task 7.
5. **Consent ending while the doctor has the file open:** the next read is refused and the message says consent ended, without revealing anything new. Task 9.

## File Structure

```
backend/
  app/Modules/
    Shared/     Actor.php, Audit.php, ApiError.php, PhoneNumber.php, Http/BindActor.php
    Accounts/   registration, verification, login, devices, recovery, two-factor
    Platform/   platform roles, first administrator command
    Organizations/  organizations, contracts, rates, staff memberships
    Records/    consent requests and consents, RecordAccess, allergies
  database/migrations/
  routes/api.php
  tests/Feature/<Module>/, tests/Unit/, tests/Support/Actors.php
infra/
  postgres/     Dockerfile, init/01-roles.sql, pgbackrest.conf
  backup/       backup.sh, restore.sh, restore-drill.sh
docs/runbooks/  local-setup.md, backup-restore.md, incident.md
compose.yaml, compose.backup.yaml
.github/workflows/ci.yml, restore-drill.yml
```

Each module holds its own controllers, requests, models and services. Modules call each other through the classes named in the Interfaces blocks only.

---

### Task 1: Project skeleton and CI

**Files:** Create `backend/` (Laravel 13), `compose.yaml`, `infra/postgres/Dockerfile`, `infra/postgres/init/01-roles.sql`, `.github/workflows/ci.yml`, `.gitignore`, `docs/runbooks/local-setup.md`, `app/Modules/Shared/ApiError.php`. Test: `tests/Feature/HealthTest.php`, `tests/Feature/DatabaseRoleTest.php`, `tests/Feature/ErrorFormatTest.php`.

**Interfaces — Produces:** connections `pgsql` (as `medova_app`) and `pgsql_owner` (migrations only); schema `app`; `ApiError extends RuntimeException` with `__construct(string $code, string $message, int $status)`; `GET /api/v1/health` → `{"status":"ok"}`.

- [ ] **Step 1: Write failing tests**

```php
public function test_health_is_ok() { $this->getJson('/api/v1/health')->assertOk()->assertExactJson(['status' => 'ok']); }

public function test_application_role_cannot_bypass_security() {
    $r = DB::selectOne('select rolsuper, rolbypassrls, rolcreaterole from pg_roles where rolname = current_user');
    $this->assertSame([false, false, false], [$r->rolsuper, $r->rolbypassrls, $r->rolcreaterole]);
    $this->assertSame('medova_app', DB::selectOne('select current_user as u')->u);
}

public function test_unexpected_error_is_generic() {
    Route::get('/api/v1/_boom', fn () => throw new RuntimeException('secret detail'));
    $this->getJson('/api/v1/_boom')->assertStatus(500)
        ->assertJsonPath('error.code', 'server_error')->assertDontSee('secret detail');
}
```

- [ ] **Step 2:** `cd backend && php artisan test` → the three tests FAIL.
- [ ] **Step 3: Implement.** Compose services `db` (127.0.0.1:54329) and `redis` (127.0.0.1:63799), both with health checks and no public ports. Development passwords come from `.env`, with `.env.example` holding placeholders. `php artisan migrate` must use `pgsql_owner`; `ALTER DEFAULT PRIVILEGES` grants nothing to `medova_app`, so each migration grants exactly what its table needs.
- [ ] **Step 4: CI.** Jobs on every push: `composer validate --strict`, `composer audit`, `vendor/bin/pint --test`, migrate from empty, `php artisan test`, and a secret scan over the full history. Actions pinned by commit SHA; workflow permission `contents: read`.
- [ ] **Step 5:** `docker compose up -d --wait && php artisan migrate && php artisan test && vendor/bin/pint --test` → all pass. Commit, push, confirm the CI run is green.

### Task 2: Database actor and append-only audit

**Files:** Create `Shared/Actor.php`, `Shared/Audit.php`, `Shared/Http/BindActor.php`, migration `create_app_context_and_audit`. Test: `tests/Feature/Shared/ActorTest.php`, `AuditTest.php`.

**Interfaces — Produces:**
- `Actor::run(?string $userId, ?string $organizationId, Closure $work): mixed` — one transaction, `set_config('app.user_id', …, true)` and `app.organization_id` likewise. Nesting with a different actor throws `LogicException`. A request always begins without an organization: only the middleware `organization-role` (Task 7) calls `Actor::enterOrganization(string $id)`, after its check in the same transaction; from then on `Actor::organizationId(): string` gives it, and the audit has it.
- SQL `app.current_user_id(): uuid`, `app.current_organization_id(): uuid`; null when unset or empty.
- `Audit::allowed(string $action, ?string $patientId = null, ?string $subjectType = null, ?string $subjectId = null): void` — same transaction as the work.
- `Audit::denied(string $action, ?string $patientId, string $reason, ?string $subjectType = null, ?string $subjectId = null): void` — queued on the request and written in a fresh transaction after rollback.
- Middleware alias `actor`.
- Table `audit_logs(id, occurred_at, actor_user_id, organization_id, action, patient_id, subject_type, subject_id, outcome, reason, ip inet, request_id uuid)`; `outcome in ('allowed','denied')`.

**Rules for this and later migrations and jobs:**
- Create functions with `create or replace function`: `migrate:fresh` drops tables but not functions, so a plain `create function` fails on its second run.
- PostgreSQL's default `EXECUTE` for `PUBLIC` is revoked, so `medova_app` needs an explicit `grant execute on function … to medova_app` for every function it calls, including those used in its policies.
- A queued job dispatched inside `Actor::run` must run only after commit (`after_commit` on the Redis queue connection), and never if the transaction rolls back. Add a test for both.

- [ ] **Step 1: Write failing tests:** `test_settings_do_not_leak_to_next_request` (run as user A, then select the setting outside → null); `test_nested_other_actor_is_refused`; `test_denied_entry_survives_rollback`; `test_allowed_entry_disappears_with_failed_work`; `test_application_cannot_update_or_delete_audit` (both raise SQLSTATE `42501`); `test_owner_update_is_blocked_by_trigger`; `test_application_cannot_read_audit_directly`; `test_request_id_is_returned_in_header` (`X-Request-Id` equals the logged value).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** `medova_app` gets `INSERT` only on `audit_logs`. A `BEFORE UPDATE OR DELETE OR TRUNCATE` trigger raises for every role. `occurred_at` and `actor_user_id` are set by the database from context, not accepted from the caller.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 3: Patient registration and verification

**Files:** Create `Shared/PhoneNumber.php`, `Accounts/{RegistrationController,Registration,VerificationCodes,CodeSender,LogCodeSender}.php`, models `User`, `Patient`, migration `create_accounts`. Test: `tests/Unit/PhoneNumberTest.php`, `tests/Feature/Accounts/RegistrationTest.php`.

**Interfaces — Produces:**
- `PhoneNumber::normalize(string $input): string` → `+2189########`, else `ApiError('invalid_phone', …, 422)`.
- `interface CodeSender { public function send(string $channel, string $to, string $code): void; public function notice(string $channel, string $to, string $notice, string $account, ?string $organization = null): void; public function invitation(string $phone, string $token, ?string $organization = null): void; }`, all throwing `CodeDeliveryFailed`. `$notice` names a message without a code, such as `account_exists`, and `$account` (`patient` or `staff`) says which account it is about; `AccountNotices::text($notice, $account, $organization)` gives the text. `$organization` is the name of an institution, for the notices about work in one.
- `VerificationCodes::issue(string $purpose, string $channel, string $to, array|Closure $payload = [], ?User $owner = null): string` (returns the challenge id; a closure runs only once the send limit is passed; with `$owner`, who has the contact already, `account_exists` is sent instead and no code ever fits the challenge) and `::consume(string $challengeId, string $purpose, string $code): array` (returns the payload). Neither may be called inside a transaction.
- `VerificationCodes::reserve(string $purpose, string $channel, string $to): string` counts as a send, sends nothing, and no code fits until `::fulfil(string $challengeId, string $purpose, string $channel, string $to, array $payload = []): bool` sends one (false if the challenge has ended). A code lives 10 minutes, which the database decides. A new one never ends the earlier ones to the same destination, because anyone can start one and would cancel the owner's code.
- `RateLimit::take(array $limits): Closure` (sliding window, keyed hashes, 503 without Redis; the closure gives the event back), `ClientKey::current(): ?string` (IPv4 whole, IPv6 as its /64), `KeyedHash::of(string $kind, string $value): string`. Public auth routes go inside the `LimitPublicRequests` group.
- `FileNumber::generate(): string`, `::isValid(string $number): bool`; `Digits::toAscii(string $text): string`; `User::findByVerified(string $kind, string $channel, string $contact): ?User`; `Login::issueToken(User $user, string $deviceId): string` (a keyed hash of the device id is the token's name).
- Routes are closed by default: every route in `routes/api.php` has the group `signed-in` (`auth:sanctum`, then `actor`) unless it is in the public group there, and a test lists the public ones.
- `GET /me` → for patients only: the username, masked contacts with `verified`, and `patient` (file number and names).
- `POST /auth/register` → 202 `{"challenge_id"}`; `POST /auth/register/verify` → 201 `{"token","patient":{"file_number"}}`.
- Tables `users(id, username, phone, phone_verified_at, email, email_verified_at, password, kind)` with `kind in ('patient','staff')`; `patients(id, user_id null, file_number, first_name, father_name, family_name, birth_date, sex)`; `verification_codes`.

**Rules:** first, father and family name each 2–50 letters without counting marks, at most 3 marks on a letter, one script per name (Arabic, Latin or Tifinagh), tatweel removed and compatibility forms made ordinary (NFKC); `sex in ('male','female')`; age ≥ 16 on the day (`config medova.accounts.minimum_age = 16`); username `^[a-z][a-z0-9_]{3,29}$`, stored lower-case; email optional; password 10–128 characters and not equal to or containing the phone or username. Code: 6 digits, 10 minutes, 5 wrong tries, single use, stored as a keyed hash. Each try is counted by one atomic update, committed in its own transaction **before** the code is compared, so parallel guesses cannot exceed the limit and the rollback of a 4xx cannot undo the count. At most 3 sends per hour per destination for each purpose and 60 per client, and 30 requests per minute per client on the public auth routes (`config/medova.php`). Names keep the letters that were typed, so the later patient search must fold Farsi ya and kaf (ی ک) to Arabic (ي ك), as well as hamza, marks and ta marbuta. File number: `MDV-` + 9 random digits + 1 Luhn check digit.

- [ ] **Step 1: Write failing tests**

```php
#[DataProvider('sameNumber')]
public function test_formats_are_one_number(string $in) { $this->assertSame('+218912345678', PhoneNumber::normalize($in)); }
public static function sameNumber(): array {
    return [['0912345678'], ['091 234 5678'], ['91-2345678'], ['+218912345678'], ['00218912345678'], ['٠٩١٢٣٤٥٦٧٨']];
}
```
Feature tests: `test_no_user_exists_before_verification`; `test_verified_channel_only_is_marked` (code by email leaves `phone_verified_at` null); `test_taken_phone_gives_same_202_as_new_phone` and its owner receives a notice instead of a code; `test_taken_username_is_422_username_taken`; `test_two_simultaneous_same_username_create_one_user` (second → 422, two connections); `test_sixth_wrong_code_kills_challenge` (over HTTP, and the right code is then refused too); `test_parallel_wrong_codes_never_compare_more_than_five` (several connections); `test_code_works_once`; `test_expired_code_is_refused`; `test_day_before_16th_birthday_is_refused_and_birthday_is_accepted`; `test_failed_delivery_returns_503_and_does_not_count` (`error.code` = `delivery_failed`); `test_patient_sees_only_own_patient_row`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Pending registration data lives encrypted in the challenge payload, with the password already hashed. Unique indexes: `username`; `(kind, phone) where phone_verified_at is not null`; `(kind, lower(email)) where email_verified_at is not null`; map violations to `ApiError` (`username_taken`, `contact_taken`). Only the contact that receives the code is checked for an owner. `verification_codes` is closed to `medova_app`, which reaches it only through `SECURITY DEFINER` functions, by challenge id. The update policy on `patients` has no effect until a later form grants the columns. `users` has no RLS, but only the Accounts module queries it. `patients` RLS: select, insert and update where `user_id = app.current_user_id()`; verification runs the insert through `Actor::run($newUserId, null, …)`. The register and verify routes do not carry `actor`.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 4: Login, devices and recovery

**Files:** Extend `Accounts/Login.php`; create `Accounts/{SessionController,Sessions,KnownDevices,Passwords,PasswordChange,RecoveryController,Recovery,SendRecoveryCode,ContactController,Contacts,AccountNotices,SendNotice}.php`, `lang/ar/notices.php`, migration `create_sessions_and_devices`. Test: `tests/Feature/Accounts/{LoginTest,SessionsTest,RecoveryTest,ContactsTest}.php`.

**Interfaces — Consumes:** `VerificationCodes`, `PhoneNumber`, `CodeSender`. **Produces:**
- `POST /auth/login {app, login, password, device_id}` → 200 `{"token"}`, for staff with `"two_factor": "setup"|"verify"` (what their app shows next), plus a `new_device` notice when the device is unknown; `POST /auth/logout`; `GET /auth/sessions`; `DELETE /auth/sessions/{id}`.
- `POST /auth/recover {app, login}` → always 202 `{"challenge_id"}`; `POST /auth/recover/complete {app, challenge_id, code, password}`. `app` is `patient` or `staff`, and selects the kind of account. Failure counters, purposes (`patient_recovery`, `staff_recovery`, `patient_contact`, `staff_contact`) and so the send limits are separate for each kind. The code goes only to the verified phone or email that was typed.
- `POST /auth/password {current, new}`.
- `POST /auth/contacts {channel, to, password}` → 202 `{"challenge_id"}`; `POST /auth/contacts/verify {challenge_id, code}`: confirms the second channel given at registration, or replaces the phone or email. Without it, recovery by the channel not used at registration can never work.
- `AccountNotices::securityChanged(User $user, string $what): void`, inside `Actor::run`: queues a notice to every contact verified in `$user`, which must be as it was before the change, so a replaced contact is told too. `$what` is a key of `lang/ar/notices.php`, the only place with the texts; at most 5 an hour per account and kind.
- `Login::issueToken(User $user, string $deviceId): string` — patient 90 days, staff 12 hours. Inside `Actor::run` for that user, whose row must be new or held by `User::lock`. It replaces the token of the same device, remembers the device, and sends `new_device` unless it is the account's first.
- `Passwords::rules(?string $phone, ?string $username): array`, `::check(?User $user, string $password, string $kind, string $login): bool` for an unknown device (counts the failure first, per login and per client; the same work without a user), `::checkFromKnownDevice(User $user, string $password, string $deviceHash): bool` for a known device or a session, whose token name is the hash. `Sessions::{endAll,endOthers}(User $user)`, `::lockUser(User $user): User` (401 if the session ended meanwhile).
- `VerificationCodes::consume(…, ?Closure $check = null)`: `$check` gets the payload of a right code, and if it throws the code stays usable while tries are left. A wrong code throws `InvalidCode`, whose `payload` tells the server, never the client, whose challenge it was.
- `users` has row security: every row can be read, and an account can update only itself. A route that uses `VerificationCodes` for a signed-in user goes in the `withoutMiddleware('actor')` group and calls `Actor::run` itself.
- Errors: `invalid_login` 401; `wrong_password`, `same_password`, `contact_in_use`, `contact_taken` 422.

- [ ] **Step 1: Write failing tests:** `test_login_with_phone_or_verified_email`; `test_username_is_not_a_login`; `test_unverified_email_cannot_log_in`; `test_wrong_password_and_unknown_account_answer_identically` (same status, body, and a password hash is computed in both); `test_unknown_device_logs_in_and_sends_one_notice_known_device_sends_none`; ten failures in 15 minutes are answered 401 and the next is 429, per login typed and 50 per client from unknown devices; a known device or a signed-in user has only a counter of its own, of 10, so that failures of others, even from the same address, do not lock out the owner, and a correct password then also waits; `test_failed_attempts_are_still_counted_after_the_4xx` (login and recovery, over HTTP); `test_parallel_wrong_recovery_codes_never_compare_more_than_five`; `test_recovery_code_goes_only_to_the_typed_channel`; `test_recovery_by_unverified_email_or_unknown_login_answers_202_and_sends_nothing`; `test_recovery_ends_all_sessions_and_notifies_every_verified_channel`; `test_staff_recovery_gives_no_session` (that staff still need two-factor after it is tested in Task 5, where it exists); `test_password_change_ends_all_other_sessions_and_notifies`; `test_second_channel_can_be_confirmed_and_then_used_for_login_and_recovery`; `test_replacing_phone_needs_password_and_code_ends_other_sessions_and_notifies_old_phone`; `test_contact_taken_by_another_account_is_not_revealed`; `test_expired_token_is_401`; `test_user_cannot_revoke_another_users_session` (404).
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Login and recovery routes do not carry `actor`. Audit `login_succeeded` inside `Actor::run($user->id, null, …)`; `login_failed` with `Audit::denied` inside `Actor::run(null, null, …)`, with the user as subject when the account exists; and `password_changed`, `session_revoked`. Failed logins and wrong recovery codes are counted as in Task 3: atomically and committed before the password or code is compared. Limits use `RateLimit` with `ClientKey`, and the public routes `LimitPublicRequests`. A signed-in request for a code (`/auth/contacts`) uses its own purpose, so that public sends cannot use up its limit.
  Recovery must not reveal an account by its answer, its time or a provider failure. The request only normalizes the login, calls `reserve(Recovery::purpose($kind), …)`, dispatches one job for every login, known or not, and answers 202. The job looks the account up and calls `fulfil` if the login is a verified contact. It implements `ShouldBeEncrypted`, since its payload holds the login, and never holds a code; it retries a few times within the 10 minutes, and failed jobs stay unstored (`queue.failed` is `null`). A login that is neither a phone nor an email also gets a 202. A delivery that fails for good still counts as a send, because nobody may be told. Add tests: `test_provider_failure_in_recovery_still_answers_202`; `test_known_and_unknown_login_do_the_same_work_in_the_request`; `test_queued_recovery_holds_no_phone_or_code_in_clear`.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 5: Staff accounts, platform roles and two-factor

**Files:** Create `Shared/ReadableToken.php`, `Accounts/{Invitations,InvitationController,TwoFactor,TwoFactorController}.php`, `Accounts/Http/{RequireAccount,RequireTwoFactor}.php`, `Platform/{PlatformRole,RequirePlatformRole,PlatformStaffController,AdministratorCommand,CreateAdministratorCommand,RestoreAdministratorCommand,AdministratorExists}.php`, migration `create_platform_roles_and_two_factor`, `tests/Support/SignsInStaff.php`. Test: `tests/Feature/Accounts/{TwoFactorTest,InvitationsTest,SeparateAccountsTest}.php`, `tests/Feature/Platform/{PlatformRoleTest,CreateAdministratorTest,RestoreAdministratorTest}.php`, `tests/Feature/CatalogTest.php`.

**Interfaces — Consumes:** `Login`, `Sessions`, `Delivery`, `RateLimit`, `AccountNotices`. **Produces:**
- `platform_roles(user_id, role)`; `role in ('administrator','support','finance')`; SQL `app.has_platform_role(role text): boolean` for the current actor, false until the person has accepted; middleware `platform-role:<role>` (404 for everyone else, audited).
- `Invitations::invite(string $phone, ?string $email): User`, inside `Actor::run`: the database part. It returns the active staff account of the phone unchanged, or the one pending row of that phone (whose email it replaces, if one is given), or a new one (`kind = staff`, no password; `User::isActive()` is false). `Invitations::send(User $user, ?string $by, ?Workplace $workplace = null): bool`, outside any transaction and so after the commit: makes a new token, which replaces the earlier one, and sends it by SMS; false if the account is active. It is also the resend. A job holds only the user's id, never a token. At most 3 an hour to one phone; a failed delivery is not counted. `::trySend` is for a success that stands without the message: it returns false instead of an error.
- `Invitations::endIfWithoutWork(string $userId): void`: whoever takes a role away calls it, and an open invitation of a person without any work left ends. SQL `app.end_invitation_without_work` decides what is work: platform roles, and memberships from Task 6.
- `POST /auth/invitation/accept {token, password}` → 204, no session. The token has 100 bits in Crockford's base32 (`ReadableToken`), is kept as a keyed hash in `staff_invitations(user_id, token_hash, expires_at)`, lives 48 hours and works once. Accepting marks only the phone verified. Error `invalid_invitation` 422.
- `POST /auth/two-factor/setup {password?}` → `{"otpauth_url"}`; `/confirm {code}` → `{"recovery_codes"}`, ten, shown once; `/verify {code}` takes a code of the app or a recovery code. `TwoFactor::reset(User $person, User $administrator): User`, inside `Actor::run`; the caller then sends the invitation.
- Middleware `two-factor`, part of `signed-in`: a staff session without it reaches only `/auth/two-factor/{setup,confirm,verify}` and `/auth/logout`; otherwise 403 `two_factor_required`. A route is exempt only if it removes the middleware.
- `GET|POST /admin/platform-staff {phone, email?, role}`, `DELETE /admin/platform-staff/{user}/roles/{role}`, `POST /admin/platform-staff/{user}/two-factor/reset`, `POST /admin/platform-staff/{user}/invitation`. Adding (201) and resetting (200) are saved even if the message cannot be sent, and answer `invitation_sent: true|false`; only the resend reports `delivery_failed` 503 or 429. Errors: `last_administrator`, `own_two_factor`, `already_accepted` 422.
- `php artisan medova:create-administrator` asks for the phone twice, an optional email and the password twice; refuses if an administrator exists. `php artisan medova:restore-administrator` asks for the phone of an existing administrator and a new password twice, removes the two-factor data, ends all sessions, audits and sends a notice; one answer for every phone that is not an administrator's.
- A password keeps its outer spaces. In a request, name the field `password`, or add its name to `trimStrings(except: …)` in `bootstrap/app.php`. In the command, `$this->secret()` trims the answer, so ask with a `Question` that has `setTrimmable(false)`. Test both.

**Rules:**
- A patient's phone is invited like any other: refusing it would block doctors who are patients, and would tell an administrator who is one. The database refuses a `patients` row for staff, and a role or invitation for a patient, by foreign keys on `(user_id, kind)`.
- An invitation goes to the phone only, never to the email: the phone is then verified in every active staff account, so the same phone always finds the same person and nobody gets two staff accounts.
- Two-factor: secret of 160 bits, encrypted; one step of 30 seconds before and after; a step once used, and all before it, never works again, not even the one that confirmed the setup. Recovery codes have 50 bits, are kept as keyed hashes and work once. Wrong codes of both kinds share one counter of 5 in 15 minutes for each person, counted before the comparison. When they are used up, the owner gets one notice in that window, because whoever got so far has the password; refused tries are audited too. The label in the authenticator holds only the masked phone. "Passed" is a column of the session, so a new login needs a code again.
- A new authenticator replaces one in use only from a passed session and with the password, and takes its place only when confirmed; it renews the recovery codes and ends the other sessions. An administrator's reset is for another person only. It also clears the password, since whoever stole it could otherwise be first to set up a new authenticator, ends all sessions and any open invitation, starts the failure counter again, tells the person and sends a new invitation to their phone. The contacts stay verified, so the phone stays theirs. Until they accept, roles are void, they do not count as an administrator, and recovery sends nothing, with the usual answer.
- `platform_roles` can be read by its person and by administrators, and is changed only by definer functions that lock the table, check the administrator role and then count: the last administrator who has a password cannot be removed. A reset takes the same lock, so two administrators cannot reset each other at once. The administrator check in the application is the first line, the database the second.
- The first administrator's phone is marked verified because the operator, who has the server, vouches for it by typing it twice: there may be no SMS provider yet. Whoever has a mistyped phone could recover the password and set up two-factor first, so the administrator logs in at once.

- [ ] **Step 1: Write failing tests:** `test_staff_without_two_factor_reaches_nothing_else` and `test_a_token_reaches_only_the_routes_of_its_kind_of_account` (both over every registered route); `test_staff_still_need_two_factor_after_recovery`; `test_same_totp_code_cannot_be_reused`; `test_recovery_code_works_once`; `test_sixth_wrong_two_factor_code_is_refused_over_http`; `test_parallel_wrong_two_factor_codes_never_compare_more_than_five`; `test_two_factor_secret_is_encrypted_at_rest`; `test_replacing_the_authenticator_needs_a_passed_session_and_the_password`; `test_command_never_accepts_password_as_argument`; `test_second_first_administrator_is_refused`; `test_two_runs_at_once_create_one`; `test_support_cannot_add_platform_staff` (404); `test_last_administrator_cannot_be_removed`, also by two at once; `test_staff_reset_of_two_factor_needs_another_administrator` (audited, notifies the person); `test_a_reset_leads_through_the_phone_to_a_new_password_and_a_new_authenticator`; `test_the_only_administrator_gets_back_in`; `test_the_owner_hears_once_that_the_wrong_codes_are_used_up`; `test_every_table_forces_row_security_unless_it_is_listed_here` and `test_every_definer_function_pins_search_path_and_is_not_public` (catalog queries, so later migrations are covered); `test_an_active_account_is_returned_and_nothing_of_it_changes`; `test_the_phone_of_a_patient_is_invited_like_any_other`; `test_failures_in_one_app_do_not_lock_the_other`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Accepting an invitation does not carry `actor`; it calls `Actor::run` with the person the token belongs to. Two-factor routes carry it: their counter is in Redis, so a rollback does not undo it.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 6: Institutions, contracts and rates

**Files:** Create `Organizations/{Organization,Contract,CommissionRate,Manager,CreateOrganization,ReplaceContract,ContractRequest,OrganizationRequest,OrganizationController}.php`, `Accounts/SendInvitation.php`, `Shared/PlainText.php`, migration `create_organizations_and_contracts`, `tests/Support/AddsOrganizations.php`. Test: `tests/Feature/Organizations/{OrganizationTest,OrganizationsSchemaTest}.php`.

**Interfaces — Consumes:** `Invitations`, `app.has_platform_role`. **Produces:**
- `organizations(id, name, type, city, status, suspension_reason null)`; `type in ('hospital','clinic','dental_clinic','laboratory','pharmacy')`; `status in ('active','suspended')`.
- `institution_contracts(id, organization_id, reference, signed_on, starts_on, ends_on null, agreed_ends_on null, voided_at null)`; `commission_rates(contract_id, service_type, rate_bps)`; `service_type in ('consultation','laboratory','pharmacy','follow_up')`.
- `staff_memberships(id, organization_id, user_id, role, started_at, ended_at null)`, for the manager only until Task 7, which adds the branch. An institution has exactly one manager (`Manager::{of,appoint,replace}`), whom an administrator appoints.
- `CreateOrganization::handle(array $organization, array $contract, array $ratesBps, string $managerPhone, string $managerName, bool $confirmDuplicate = false): Organization` and `ReplaceContract::handle(string $organizationId, array $contract, array $ratesBps, ?string $corrects = null): Organization`, inside `Actor::run`. The new contract's `starts_on` is the day of the change, and the previous contract ends the day before; contracts never overlap. `$corrects` is the id of a contract that has not started: it becomes void, and the new one takes its place.
- `Contract::rateFor(string $organizationId, string $service, CarbonInterface $at): ?int`: null when no rate was agreed for that day in Tripoli, and also for an actor who may not read the contract. The caller must refuse the service on null; there is nothing to fall back on. The first task that prices a booking must give its actor a way to read the rate.
- `Contract::day(?CarbonInterface $at = null): string`: the calendar day in Tripoli. SQL `app.organization_has_contract(org uuid, day date): boolean`, for every actor; Task 7 and later decide what an institution without a present contract may not do.
- SQL `app.has_work(user_id uuid): boolean`: a platform role or an active membership. `app.end_invitation_without_work` uses it. `Invitations::sendAfterCommit(User $user, Workplace $workplace, bool $added = false): void`, inside `Actor::run`, queues `SendInvitation`, which holds ids and the institution, which the message names and the audit entry carries (with `$added` it tells someone who is active with a notice instead), and sends nothing to someone who has lost the work meanwhile. At the send limit it waits until the limit allows, for at most six tries, and then logs `Invitation not sent` with the user's id. `app.renew_invitation` makes no invitation for a person without work: it and `app.end_invitation_without_work` hold the person's row, so an invitation cannot outlive a replacement made at the same moment. Whoever is invited must have the role or membership first.
- `POST /admin/organizations {name, type, city, manager_phone, manager_name, contract: {reference, signed_on, starts_on, ends_on?}, rates: {<service>: <basis points>}, confirm_duplicate?}`; `GET /admin/organizations?before=` (pages by id, the newest first) and `GET /admin/organizations/{id}` (contracts with their rates and `voided`, the latest start first, and the manager's masked phone and `accepted`); `POST /admin/organizations/{id}/contracts {contract, rates, corrects?}`, `/suspend {reason}`, `/reactivate`, `/manager {phone, manager_name}`, `/invitation`.
- Middleware `platform-role:<role>[,<role>]`: one of them is enough.
- Errors 422: `rate_required`, `organization_exists`, `contract_reference_taken`, `future_contract_exists`, `contract_not_correctable`, `contract_starts_too_early`, `contract_starts_in_past`, `already_suspended`, `already_active`, `already_manager`, `already_accepted`.

**Rules:**
- Rates are whole numbers in JSON and are never converted: a text, a decimal, 0, a negative number or an unknown service is refused with the name of the field. A laboratory has only the service `laboratory`, a pharmacy only `pharmacy`, the others all four.
- Contracts and rates are never changed or deleted, not even by the database owner: triggers refuse it. A rate can be added only in the transaction of its contract. Two changes of a contract are possible, only through `ReplaceContract`: `ends_on` moves among the days from yesterday on, up to `agreed_ends_on`, which is the end that was signed, and an earlier end needs a contract that starts the next day; and `voided_at` is set once, only before the first day.
- No day before today in Tripoli changes its contract or rate, also by SQL, so a contract that replaces one starts today at the earliest. After a contract that has ended, a new one may start on any later day, also in the past, and the days between have no rate.
- A contract starts at most a year ahead, against a mistyped year, and an institution is not added with a contract that has ended. While a contract waits to start, no other is added, only a corrected one in its place, which starts today at the earliest. `corrects` names it, so that none becomes void by accident and one of two corrections at once wins. A void contract keeps its rates and is shown, but counts for nothing: overlap, `rateFor`, `app.organization_has_contract` and the reference, which the corrected one may use again. Then the contract before it ends on the day before the corrected one, and never after the agreed end.
- `staff_memberships.ended_at` is set once, by the database's clock.
- The same name in the same city is refused unless `confirm_duplicate` is `true`. SQL `app.comparable_name` ignores what people write differently (case, hamza on alef, ta marbuta, alef maqsura, Persian letters, harakat, digits); what is saved keeps the letters that were typed.
- A manager who has an active staff account keeps it as it is and gets a notice. Everyone else is invited. An active manager who is replaced gets a notice too.
- Reasons for a suspension are the codes in `Organization::SUSPENSION_REASONS`; the audit entry is `organization_suspended_<reason>`.

- [ ] **Step 1: Write failing tests**

```php
public function test_organization_without_rate_is_refused() {
    $this->asAdministrator()->postJson('/api/v1/admin/organizations', $this->valid(['rates' => []]))
        ->assertStatus(422)->assertJsonPath('error.code', 'rate_required');
    $this->assertSame(0, $this->owner()->table('organizations')->count());
}
public function test_database_itself_refuses_organization_without_contract() {
    $this->expectException(QueryException::class);
    $this->owner()->transaction(fn ($db) => $db->table('organizations')->insert($this->row()));
}
```
Also: `test_no_public_route_creates_an_organization`; `test_support_and_finance_cannot_create` (404); `test_rate_bounds_are_1_to_10000`; `test_missing_rate_reports_which_service_and_no_default_is_used`; `test_new_contract_keeps_old_rate_readable`; `test_overlapping_contracts_are_refused_by_database`; `test_manager_receives_invitation_after_commit_only`; `test_invitation_whose_job_was_lost_can_be_sent_again`; `test_two_replacements_at_once_make_one_contract`; `test_contracts_and_rates_never_change`; `test_only_administrators_write_and_only_they_and_finance_read`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** A `DEFERRABLE INITIALLY DEFERRED` constraint trigger requires at commit that each organization has a contract and a manager, and each contract a rate. No user can cause its error, so nothing maps it. An exclusion constraint on `daterange(starts_on, ends_on, '[]')` prevents overlap (extension `btree_gist`, in the schema `public`, which the application cannot use). `administrator` writes; `administrator` and `finance` read; members are added in Task 7. A job lost after commit (queue down) leaves the organization saved and the manager uninvited, so an administrator can send the invitation again (`Invitations::send`); the earlier token then stops working. The transaction calls `Invitations::invite`, and the job, which holds the manager's id, `Invitations::send`. Audit `organization_created`, `contract_replaced`, `contract_voided`, `organization_suspended_<reason>`, `organization_reactivated`, `organization_manager_replaced`.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 7: Staff memberships and isolation

**Files:** Create `Organizations/{StaffMembership,Staff,TellRemovedStaff,StaffController,Branch,OwnOrganizationController,OwnMembershipController,RequireOrganizationRole}.php`, `Shared/Page.php`, migration `create_branches_and_member_access`, `tests/Support/{Actors,InstitutionTables,SignedIn}.php`, `Accounts/Workplace.php`, `lang/ar/invitations.php`. Test: `tests/Feature/Organizations/{StaffTest,IsolationTest}.php`.

**Interfaces — Consumes:** `Invitations`, `Actor`, `two-factor`. **Produces:**
- `branches(id, organization_id, name)`, a name once in an institution. `staff_memberships` of Task 6 gets `branch_id null`, by a foreign key on `(organization_id, branch_id)`, `full_name` (never null), and a unique index against the same active role twice; `role in ('manager','reception','doctor','laboratory','pharmacist')`.
- SQL `app.has_organization_role(organization uuid, roles text[]): boolean` — active membership **and** active organization, and the person has a password. A contract plays no part.
- Middleware `organization-role:<role>[,<role>]`, on every route under `/organization` and on no other; a route that names no role is closed. It alone reads the header `X-Organization-Id`: missing or malformed → 422 `organization_required`; unknown, suspended, another's, or without the role → 404. It must stay together with `actor`.
- For all roles: `GET /organization` (name, type, city, branches). For the manager: `GET /organization/contracts` (own contracts and rates, no void ones), `POST /organization/branches {name}`, `PATCH /organization/branches/{id} {name}`, `GET /organization/staff?before=`, `POST /organization/staff {phone, full_name, role, branch_id?}` → 201, `PATCH /organization/staff/{id} {full_name}` (of others), `DELETE /organization/staff/{id}`, `POST /organization/staff/{id}/invitation` → 202. The id is that of the membership.
- For staff, without the header: `GET /auth/organizations` (the own ones, suspended ones too, with `status`, `full_name` and `roles`), `DELETE /auth/organizations/{id}` (leaves).
- For administrators: `GET /admin/organizations/{id}/staff?before=` (also `user_id` and `accepted`), `POST /admin/organizations/{id}/staff {phone, full_name, role}` → 201 (any role of the type except manager, for anyone, the manager too), `PATCH /admin/organizations/{id}/staff/{membership} {full_name}` (of anyone there, the manager too), `DELETE /admin/organizations/{id}/staff/{membership}` (not that of the manager), `POST /admin/staff/{user}/two-factor/reset` for whoever works in an institution.
- `Organization::workplace(): Workplace {id, plainName()}`: the name as messages show it, without links, quotes or invisible characters. `AccountNotices::aboutWork(User $user, string $what, Workplace $workplace): void`, inside `Actor::run`, for whatever a manager may cause: 5 an hour of a kind for each institution (by id), and 10 an hour for the person over all, apart from notices about security.
- `StaffMembership::active(string $organizationId): Builder`; `Page::of(Builder $query, Request $request): array` for lists in pages; `PersonName::fullRules()`, `PlainText::{normalizeInput,nameRules}`.
- Errors 422: `organization_required`, `already_has_role`, `own_membership`, `manager_membership`, `last_manager`, `branch_exists`.
- Test helpers `Actors::{administrator,support,finance}()`, `::{manager,reception,doctor,laboratory,pharmacist}(?string $organization = null)`, `::patient()`, `::organization(...)` and `::member($organization, $role, $person)`. Each person is a `SignedIn {id, token, organization}`; `$this->as($person)` sends the token and the header, and `$person->in($other)` acts elsewhere.

**Rules:**
- The setting `app.organization_id` grants nothing: every policy that uses it also calls `app.has_organization_role`, and `CatalogTest` checks that for `qual` and `with_check` apart, for every policy of these tables; one that differs is listed there with its reason. With an institution chosen, `app.has_platform_role` is false, so that an administrator who also works in a hospital sees only that one from there.
- Every later table that belongs to an institution, by `organization_id` or by a foreign key to such a table, fails `test_no_table_of_an_institution_shows_its_rows_to_another` until its fixture is added there. A child table without a foreign key would be invisible to that, so `CatalogTest` wants one on every `uuid` column in `app` except `id`, or an entry in its list. Views in `app` need `security_invoker = true`, and materialized views are refused. A table that people of an institution write also needs a test like `test_only_the_manager_writes_and_only_in_the_own_institution`: the catalog cannot say which role is right.
- Who reads memberships by a policy: administrators all; the manager those of the institution, ended ones too; everyone else only their own active ones; finance only those of managers. A task that shows a colleague, or a doctor to a patient, adds a function that gives only what it needs.
- The name of staff belongs to the membership, not to the person: a manager who types a phone would otherwise read the name that another institution wrote, and so learn that its owner has an account. A manager sees only what was typed there. Patients decide by this name, so the institution vouches for it: nobody changes the own one, or a doctor could ask for consent under another name. The manager corrects those of others, also refused for the own by a trigger, and an administrator anyone's; all active memberships of the person in that institution get it, and nothing elsewhere changes. Audit `staff_name_changed`, with the membership as subject. Whoever shows a doctor to a patient takes the `full_name` of the membership in that institution, and keeps a copy where the patient will read it later. The same reason keeps the person's id (its time is that of the account) and `accepted` out of what a manager sees.
- An active person who is added works there at once, gets a notice with the name of the institution, and can leave. Someone new or not active is invited in the name of the institution, and on acceptance gets a notice for each one where they work by then. Adding and removing do the same in the request for both, and one job decides. An invitation without work is void at once, also before the job has ended it. Limits: 30 an hour for each inviter and 60 for each institution, together with the resends.
- A manager gives the roles of the type: hospital, clinic and dental clinic all four, a laboratory `reception` and `laboratory`, a pharmacy `reception` and `pharmacist`: the desk, and who provides the services of `CommissionRate::SERVICES`. Never `manager`, and never a role to themselves: an administrator gives the manager of a small clinic the role of doctor, which the manager may end. The database has the same rules.
- When a contract has ended the staff keep access, because the records must stay within reach. Suspension shuts all out at the next request.
- Refusals are audited (`organization_access_refused`, with `not_staff_here` or `organization_role_missing`) once in 15 minutes for each person and institution, and at most 20 for each person.

- [ ] **Step 1: Write failing tests:** `test_manager_of_a_sees_nothing_of_b` (organizations, branches, contracts, staff: each through HTTP **and** a raw query inside `Actor::run`); `test_foreign_organization_header_is_404`; `test_removed_staff_loses_access_on_next_request` with the old token; `test_removal_during_use_ends_access_at_once`; `test_suspended_organization_blocks_all_its_staff`; `test_the_end_of_a_contract_does_not_shut_the_staff_out`; `test_doctor_in_two_organizations_acts_in_one_at_a_time`; `test_no_institution_leaks_between_requests_and_jobs`; `test_membership_elsewhere_is_not_revealed` (A's manager inviting B's doctor gets the normal success, with no mention of B); `test_manager_cannot_grant_manager_or_change_self`; `test_manager_reads_own_rates_only`; `test_every_organization_route_names_its_roles_and_runs_after_the_actor`; `test_every_table_with_organization_id_forces_rls` (catalog query, so later tables are covered) and `test_no_table_of_an_institution_shows_its_rows_to_another`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Rows require `organization_id = app.current_organization_id()` and a role check. Only an administrator appoints managers. Before an institution is chosen no policy shows a membership, so the own ones come from `app.my_memberships()` and `app.leave_organization(uuid)`. `TellRemovedStaff` calls `Invitations::endIfWithoutWork` after a membership ended. Two-factor of institution staff is reset by Medova's administrators only, never by the institution's manager.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 8: Consent requests and consents

**Files:** Create `Records/{DoctorConsentController,PatientConsentController}.php`, `FileNumber::normalize`, migration `create_consents`. Test: `tests/Feature/Records/ConsentTest.php`.

**Interfaces — Consumes:** `organization-role:doctor`, `Audit`, `RateLimit`. **Produces:**
- `consent_requests(id, patient_id null, file_number_hash, membership_id, doctor_user_id, organization_id, doctor_name, organization_name, branch_name null, created_at, expires_at, answered_at, answer)` with `answer in ('approved','declined','replaced')`; `consents(id, request_id, patient_id, membership_id, doctor_user_id, organization_id, granted_at, expires_at, revoked_at)`. The database fixes 15 minutes and 24 hours, also as checks. `membership_id` is the doctor's membership at the time of the request, and the names are copies from that moment.
- Doctor: `POST /organization/consent-requests {file_number}` → 202 `{"request_id","expires_at"}`; `GET /organization/consent-requests/{id}` → `{"status","expires_at","patient","consent_expires_at"}`, `status` being `pending|approved|declined|expired`. `patient` is `{"id","name"}` only while the consent from this request is active, and otherwise null, also for a status `approved`.
- Patient: `GET /me/consent-requests` → those that can still be answered: `id`, `doctor_name`, `organization`, `branch`, `expires_at`; `POST /me/consent-requests/{id}/approve|decline` → 204; `GET /me/consents` → the active ones first, then the latest, 50 together, with `status` `active|expired|revoked|ended` (`ended`: the doctor left the institution); `DELETE /me/consents/{id}` → 204.
- Errors 422: `invalid_file_number`, `request_expired`, `already_answered`.
- SQL `app.has_active_consent(patient uuid): boolean` — current doctor, current organization, not revoked, `clock_timestamp() < expires_at`, and the membership of the consent still at work: not ended, organization active, account with a password.
- `FileNumber::normalize(string $typed): string` accepts Arabic digits, spaces, hyphens, small letters and a missing `MDV`.

**Rules:**
- `medova_app` has no right on either table, only on the functions. A row says whether a file number exists, so not even the doctor's own rows can be read. Nor does the application learn the patient of a request: it audits with the subject `consent_request` or `consent`, and a trigger on `audit_logs` fills in the patient and the organization, and refuses an entry whose subject does not exist. Nobody but the owner can read the audit.
- A number that nobody has gives a stored request without a patient, with the same answer, headers, queries, limits and audit action, and nothing is queued for any number. The doctor learns that a number exists only from an answer of the patient, so `declined` tells it too. The total for a number is common to all doctors, so a doctor refused before the own three are used up learns that others have asked for it.
- No SMS or other message for a request: it costs, and any doctor could flood a patient with it. The request waits in `GET /me/consent-requests`; a push notice comes with the apps, and must be sent for a known number without changing the time of the answer.
- A second request by the same doctor for the same number in the same institution replaces the open one, which the doctor then sees as `expired`, whether the number is known or not. The keyed hash of the number finds it.
- Limits an hour: 20 requests for each doctor in all institutions together, 3 for each doctor and number, 15 for each number by all doctors together, and 20 mistyped numbers for each doctor. One doctor alone cannot shut the others out from a patient.
- The patient sees the doctor, institution and branch under the names they had at the request, before and after answering, whatever is renamed later.
- The same answer again is a 204 and changes nothing; the opposite one is `already_answered`.
- A renewal is a new request, and its approval a consent of its own beside the old one. Revoking any consent, also an expired one, ends every active consent of that doctor in that institution. A renewal and a revocation at once both hold the patient's row, so whichever comes second counts.
- A consent belongs to a membership, so a doctor who left and is added again has none. A suspension stops it and does not use it up: it goes on afterwards if time is left. The same holds for the reset of a doctor's account.
- Time is `clock_timestamp()`, read after the locks, because `now()` is the start of the transaction.
- `patient_id` is not the user id, so consents for children fit later; the functions then need to know who answers for them.
- Not in this plan: a way for a patient to refuse one doctor for good.

- [ ] **Step 1: Write failing tests:** `test_unknown_file_number_looks_like_a_real_one` (same status, headers, body shape and queries, later `expired`); `test_wrong_check_digit_is_422_before_any_lookup`; `test_consent_lasts_24_hours` (true at 23:59:59, false at 24:00:00); `test_consent_ends_also_inside_a_long_transaction`; `test_consent_is_for_that_doctor_in_that_organization_only`; `test_request_cannot_be_approved_after_15_minutes`; `test_approving_twice_creates_one_consent`; `test_revocation_is_immediate`; `test_revoking_one_consent_ends_all_of_that_doctor_there`; `test_patient_cannot_answer_anothers_request` (404); `test_21st_request_in_an_hour_by_one_doctor_is_429`; `test_4th_request_of_one_doctor_for_one_file_number_is_429` (another doctor still can); `test_16th_request_in_an_hour_for_one_file_number_is_429`; `test_the_names_stay_as_they_were_when_the_doctor_asked`; `test_the_locks_that_keep_answers_requests_and_removals_in_order`; `test_a_repeated_request_takes_the_place_of_the_open_one`; `test_a_doctor_who_leaves_and_returns_needs_a_new_consent`; `test_doctor_cannot_insert_a_consent_by_sql`; `test_only_a_doctor_there_asks_and_only_the_patient_answers` (every role, by SQL); `test_the_audit_knows_the_patient_and_shows_it_to_nobody`; and in parallel: many approvals, approve and decline, approvals around the expiry, revocation and renewal, removal of the doctor and approval.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Every function is `SECURITY DEFINER`. Locks: an answer takes the patient, the membership, then the request; a revocation the patient, then the consents. A new request takes the membership, the open request, and last, by its foreign key, the patient (`key share`). That is no deadlock only because an answer locks the patient `for no key update`, which goes together with `key share`: patients are never locked `for update`. Audit `consent_requested`, `consent_approved`, `consent_declined`, `consent_revoked`.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 9: The record gate, first medical data and the patient's view of who looked

**Files:** Create `Records/{RecordAccess,Allergy,DoctorAllergyController,PatientAllergyController,AccessLogController}.php`, `Shared/Http/ForbidStorage.php`, `lang/ar/access.php`, migration `create_allergies_and_access_log`, `tests/Support/OpensRecords.php`. Test: `tests/Feature/Records/{RecordAccessTest,AllergyTest,AccessLogTest}.php`.

**Interfaces — Consumes:** `app.has_active_consent`, `Audit`. **Produces:**
- `RecordAccess::open(string $patientId, string $action, Closure $work): mixed` — the only way any module reads or writes the record of someone else; returns what `$work` returns, or `LogicException` if that is lazy (a cursor, query, closure or stream, also inside a list). Actions are constants, each in `RecordAccess::ACTIONS` with the part of the record it belongs to (`allergies_read`, `allergy_added`, `allergy_withdrawn`, `no_allergies_stated`; reading a part is always `<part>_read`), and each has its Arabic name in `lang/ar/access.php`. A change whose work returns `false` changed nothing and is audited as a reading. It audits `allowed` with the work, or throws `ApiError('record_closed', …, 404)` and audits `denied`. Reason codes, in the audit only: `no_consent`, `consent_expired`, `consent_revoked`, `consent_ended` (the doctor left and was added again), `not_staff_here`.
- SQL `app.may_open_record(patient uuid, part text): boolean` — THE rule, asked by `open` and by everything below; an unknown part is an error (`22023`). Only the consent opens a record now. The allergies for the doctor of a confirmed appointment, and the basics in an emergency, will be added inside this function and nowhere else. `app.open_record` also keeps a revocation waiting, notes the patient and the part for this transaction in `app.open_record`, and returns until when the consent lasts (an access without a consent will need `infinity` there); `app.record_refusal` gives the reason from the doctor's own consents.
- SQL `app.require_record(patient, part)`, the first line of every function that touches a medical table: the error `MR001` unless it is the own record or the one that is open. `app.record_row(patient, part)`, the only row security of such a table. For the allergies `app.allergies_of(patient)`, `app.add_allergy(patient, kind, substance, reaction)` and `app.withdraw_allergy(patient, id)`.
- `allergies(id, patient_id, kind, substance null, reaction null, source, recorded_by, organization_id null, author_name null, organization_name null, recorded_at, withdrawn_at null, withdrawn_by null, withdrawn_source null)`; `kind in ('allergy','none_known')`, `source in ('patient','doctor')`.
- `GET|POST /me/allergies`, `POST /me/allergies/none-known`, `DELETE /me/allergies/{id}`, and the same four under `/organization/patients/{patient}/allergies` for `organization-role:doctor`. Reading gives `{"status","allergies","none_known","withdrawn","withdrawn_total"}`; `withdrawn` has the latest 200, for a doctor the allergies only. An entry has `id`, `substance`, `reaction`, `source`, `author`, `organization`, `recorded_at`, `can_withdraw`, and a withdrawn one also `kind`, `withdrawn_at` and `withdrawn_by` (`patient` or `doctor`). `DELETE /me/allergies/{id}` → 200 `{"message"}`, which says that doctors with a consent still see the allergy, or that they no longer see the statement that none is known; that of a doctor → 204. `POST {substance, reaction?, replaces?}` → 201 `{"id"}`; `replaces` withdraws an own entry and adds the correction, or does neither.
- `GET /me/access-log?before=` → `{"entries":[{"at","doctor_name","organization","action"}],"next"}`, 50 in a page, from `app.my_access_log(before uuid, page_size int)`.
- `Actor::userId()`; `Actor::ensure(Closure $work, bool $done)`: what must be saved however the run ends, or nothing goes out; `Audit::seen(...)`, which uses it; `PlainText::rules(int $max)`. An audit entry with the subject `patient` is about that patient's record: a trigger fills in the patient, and `audit_logs.actor_name` and `.organization_name` as they are at that moment.
- Errors 422: `already_recorded`, `allergies_recorded`, `already_withdrawn`, `not_your_entry`, `too_many_allergies`.

**Rules:**
- The check and the reading are one decision. A revocation waits for a request that is under way, by an advisory lock that is shared by readers and taken alone by the revocation, so that later openings queue behind it; its time is that after the wait. Once the patient reads "revoked", nothing is still being read or written. A writing that came first stays. What cannot be held, the end of the 24 hours or of the membership, is checked again after the work, inside its savepoint, and also when the work threw: then all of it is undone and refused.
- However the request ends, the audit has exactly one entry for each opening: with the work, or, if that was undone, as a reading at the end of the transaction or in a new one after the rollback. If that cannot be written the answer is an error without content. An entry written after a rollback may be a moment later than a revocation that had been waiting.
- Medical tables are closed to the application altogether; it has only the functions. Row security that raises an error was tried and is unsound: PostgreSQL does not ask it when no row matches (the dangerous empty answer), and may ask it about rows of other patients before the filter. A function checks the patient before anything is read, so a forgotten gate, or another patient inside it, is the error `MR001` and never an empty list. Row security stays underneath, for the owner too: a function that forgets the patient in its query still gets nothing of others.
- A later medical table: `patient_id uuid not null references app.patients (id)`, also in a child table (with a foreign key on the pair to its parent), `FORCE ROW LEVEL SECURITY` with one policy, `app.record_row(patient_id, '<part>')` and nothing else, no right for `medova_app`, functions that begin with `perform app.require_record(p_patient_id, '<part>')`, and the part in the list of `app.may_open_record` and in `RecordAccess::ACTIONS`. `CatalogTest` finds every table that leads to a patient by foreign keys, compares the whole expression, and checks the rights and every function that names such a table, granted or not: a new one goes on its list `MEDICAL_FUNCTIONS`. No function in `app` puts a query together with `execute`. A function takes one patient only.
- Each route under `/organization` is on the short list of those that touch no record, or names the patient as `patients/{patient}` and begins with `open`, before it looks at the input. `test_every_route_of_an_institution_touches_no_record_or_goes_through_the_gate` calls each of the latter without a consent and wants the refusal and its entry.
- `medova_app` works under limits (`config/database.php`): 10 seconds for a transaction, a statement and a lock, 5 for an idle transaction, in requests, jobs and commands. So a revocation never waits longer than that. Such an end, and a deadlock, is a 503 `unavailable`. Migrations connect as the owner without limits. A task with longer work divides it into transactions or sets its own limit with a reason.
- Only `read committed`: any other isolation level is refused (`0A000`), because after waiting for a lock the latest must be read.
- A refused record gives the same answer, headers and queries for an unknown patient, for one without consent and for one who consented to someone else. "The consent ended" is said only to the doctor who had one in that institution. The audit keeps what was tried as `subject_id`, and `patient_id` stays null if there is no such patient.
- 60 requests a minute for each person to records of others, refused ones too, and each until then is in the audit. If the counter is down the record opens all the same: a doctor must not miss an allergy.
- `status` is `not_recorded`, `none_known` or `listed`. An empty list never means "no allergies". Someone has to state that none is known, which is refused while there is an allergy, and which an allergy ends, whoever adds it.
- Entries are never changed or deleted, by the owner neither; each is withdrawn once, by its author, and a statement that none is known also ends with the first allergy. For the entry of someone else a doctor adds a new one, and the patient asks the doctor. The author, institution and time come from the database.
- The same substance with the same reaction is refused once more, compared by `app.comparable_name`, but for each author apart: what one doctor confirmed must stay when the patient or another doctor withdraws the own entry. A patient has at most 100 active own entries and 60 changes an hour.
- A doctor also sees the allergies that were withdrawn, when and by whom, apart from the active ones and without effect on `status`: "none known" after a withdrawn allergy is a reason to ask. The patient is told so when withdrawing.
- The substance is free text. A coded catalogue is needed before prescriptions, because the check against an allergy cannot rest on spelling.
- The text is stored readable in the database, protected by the encryption of the disk and of the backups (Task 11 and hosting). It appears in no log, error, job, notice or audit entry.
- The patient's list shows what others have opened or changed. Refused tries are not shown: they alarm without context, and Medova reviews them (Task 10). Consents have their own list. The patient's own readings are not audited, the own changes are, and neither is listed.
- Pages go by the id of the entry, which is in the order of time and never the same twice, so equal times leave no gap.
- Every answer of the server has `Cache-Control: no-store`.

- [ ] **Step 1: Write failing tests:** `test_patient_reads_own_record`; `test_doctor_without_consent_gets_404_and_a_denied_entry`; `test_doctor_with_consent_reads_and_an_allowed_entry_exists`; `test_every_record_without_consent_is_closed_in_the_same_way`; `test_consent_ending_between_two_reads_closes_the_second` (`record_closed`; Arabic message says the consent ended only if this doctor had one); `test_a_consent_that_ends_during_the_work_refuses_all_of_it`; `test_a_revocation_waits_for_an_open_record_and_a_record_for_a_revocation`; `test_reception_manager_administrator_support_never_read_allergies`, also by raw SQL; `test_doctor_cannot_change_entry_written_by_patient`; `test_nothing_recorded_is_not_the_same_as_none_known`; `test_access_log_shows_doctor_and_institution_but_not_other_patients`; `test_if_audit_cannot_be_written_the_read_fails`; `test_a_look_is_written_down_however_the_request_ends`; `test_a_record_that_was_not_opened_is_a_loud_error_for_staff`; `test_a_change_that_opens_a_medical_table_is_found`; and in parallel: revocation with reading and writing, the same substance, withdrawals, and "none known" with an allergy.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** Validate ids from the route as UUIDs before they reach `Audit`: a malformed one is a plain 404. Locks: `open` takes the shared one of the record, then a change the one on the patient's allergies, before any row. A revocation takes that of the record, the patient, then the consents, so nothing behind the gate may lock the patient more strongly than a foreign key does.
- [ ] **Step 4:** Run → PASS. Commit.

### Task 10: Audit copy and unusual-access alerts

**Files:** Create `Shared/{AuditArchive,AuditArchiveError,AuditDatabase}.php`, `Shared/Console/{ExportAuditCommand,FlagUnusualAccessCommand,VerifyAuditCommand}.php`, `Platform/{SecurityAlert,SecurityAlertController}.php`, migration `create_audit_export_and_alerts`, `infra/postgres/audit-role.sql`, `infra/add-audit-role.sh`, `tests/Support/WritesAudit.php`. Test: `tests/Feature/Shared/{AuditExportTest,UnusualAccessTest}.php`.

**Interfaces — Produces:**
- `php artisan audit:export` every 15 minutes, `audit:flag` every 5 minutes, `audit:verify` every week and by hand. Each ends with 0, or with an error and another code. A failure is in the log (`Scheduled command failed`), without personal data.
- Database role `medova_audit` (connection `pgsql_audit`, password `DB_AUDIT_PASSWORD`): it reads no table and has only the functions of these commands, which `medova_app` does not have.
- `AUDIT_ARCHIVE_PATH`, an absolute path outside the application, and `AUDIT_ARCHIVE_KEY`, with `AUDIT_ARCHIVE_PREVIOUS_KEYS` to read older files. Config `medova.audit.{archive_path, archive_key, archive_previous_keys, patients_per_hour = 30, refusals_per_hour = 10, batch = 5000}`.
- `audit_logs.transaction_id`; `audit_progress`, one row for each of the two tasks; `security_alerts(id, kind, actor_user_id, actor_name, organization_id, organizations, window_start, last_at, count, raised_at, changed_at, seen_by, seen_at)`; `kind in ('many_patients','many_refusals')`.
- `GET /admin/security-alerts?before=` → `{"alerts":[{"id","kind","person":{"id","name"},"organization":{"id","name"},"organizations":[{"id","name"}],"count","window_start","last_at","changed_at","seen_at","seen_by"}],"next"}`; `POST /admin/security-alerts/{id}/seen` with `{"changed_at"}` exactly as the list gave it → 204, also if someone has seen it before; 422 `own_alert`; 422 `alert_changed` if the alert has grown since: read it again. `organization` is the only one with its name of that moment, or id null and «عدة مؤسسات» when there are several; null for refusals without an institution.
- SQL `app.audit_ages()` → `export_seconds`, `flag_seconds`, for `medova_app` (Task 11): the time since the command last had nothing left to do, or since the oldest entry that waits, if that is longer; null if it has never finished.

**Rules:**
- An ordinary request runs as `medova_app`, so functions that read the audit are granted to `medova_audit` only. In production only the scheduler has its password and the archive key.
- What is ready to be read is decided in one place, `app.next_audit_entries`: entries in the order of `(transaction_id, id)` below `pg_snapshot_xmin(pg_current_snapshot())`, read in the same statement. So an entry that is saved late is never passed by. A transaction that stays open in this PostgreSQL server holds both commands back; the runs still succeed, and only the age shows it.
- The export plans a file in the database, writes it while no transaction is open, reads it back, and then confirms it. The plan stays until it is confirmed, so a run that was stopped is repeated with the same entries under the same name.
- A file is `<number>_<transactions>_<time>.jsonl.gz.enc`: whole entries, one JSON line each, compressed, then encrypted with libsodium's secretstream. Beside it, `….manifest.json` has the range, the count, the id of the key, the SHA-256 of the file and that of the manifest before. The database keeps the hash of the last manifest, so a file missing at the end is found too. The encryption is bound to the same facts.
- `audit:verify` reads all files: the chain, the checksums, the encryption, and every entry against the database, not only their number. So it also finds an entry that was changed, removed or added in the database.
- An archive that does not have the last confirmed file, or has later ones, is left alone and the export fails: the database was restored from an older backup, or the path is wrong. The later files may be the only copy (see the runbook).
- Only the export makes the archive's directory (0700), and refuses one that others can open. `audit:verify` writes nothing, so it works on a read-only copy.
- Nothing deletes from `audit_logs`, the archive or the alerts. How long they are kept is not decided.
- Transaction numbers survive a physical backup (pgBackRest) but not a dump that is loaded into a new server: then both commands fail with "the position in the audit is ahead of this database".
- Alerts: more than 30 different patients whose records one person opened in any 60 minutes, over all institutions, the own record not counted; or 10 refused tries, also at patients who do not exist. All entries since the last run are looked at, with every hour that they belong to, so the time of the runs does not matter.
- A flood by one person must not stop the watch over the others: an alert is written once for each person and batch, and a batch that takes longer than 8 seconds is tried again with half as many entries.
- One alert for as long as it goes on: it grows, and `count` is the highest number in 60 minutes. After an hour below the limit it is a new one. An alert that was seen never changes: whatever was not in it at that moment becomes a new alert, also if it happened before.
- Only administrators see alerts, with no patient and no time of a single opening. Seen is set once, with who and when, never by the person whom it is about: with a single administrator that alert stays open.
- Administrators get the notice `security_alert`, without a name, at most once an hour in total. An alert within that hour is told of after it. If the queue is down the run fails, and the next one tells.

- [ ] **Step 1: Write failing tests:** `test_31_distinct_patients_in_an_hour_raise_one_alert` and 30 raise none; `test_31_reads_of_one_patient_raise_none`; `test_10_denied_reads_in_an_hour_raise_an_alert`; `test_the_window_slides`; `test_an_entry_that_is_saved_late_completes_an_earlier_window`; `test_export_resumes_without_gap_or_duplicate_after_a_failed_run`; `test_entry_of_a_transaction_held_open_during_an_export_is_in_a_later_one` (a later entry that commits first is also exported exactly once); `test_of_two_exports_at_once_one_works_and_the_other_leaves_quietly`; `test_exported_file_is_encrypted_and_has_a_checksum`; `test_a_missing_or_changed_file_or_entry_is_found`; `test_an_archive_that_does_not_fit_the_database_is_left_alone`; `test_without_a_good_key_of_its_own_nothing_runs`; `test_alert_contains_no_patient_identity`; `test_support_cannot_see_alerts`; `test_an_administrator_cannot_put_the_own_alert_away`; `test_administrators_are_told_at_most_once_an_hour_without_a_name`; `test_the_audit_role_has_only_its_functions`.
- [ ] **Step 2:** Run → FAIL.
- [ ] **Step 3: Implement.** The stamp trigger sets `transaction_id` from `pg_current_xact_id()`. The index on `(transaction_id, id)` takes the place of `audit_logs_export`. Count openings of records by the entries with the subject `patient`: consents name a patient too. Check with some hundred thousand entries that the flag run uses the indexes.
- [ ] **Step 4:** Run → PASS. Commit. The copy off the server and the immutable copy need real hosting: **not done**.

### Task 11: Backup, restore drill and health

**Files:** Create `infra/postgres/pgbackrest.conf`, `compose.backup.yaml`, `infra/backup/{backup.sh,restore.sh,look.sh,start.sh,archive.pl,get.sh,changed-since.sql,restore-drill.sh,compose.drill.yaml,drill-data.php,fingerprint.sql}`, `Shared/Http/ReadinessController.php`, migration `create_backup_status`, `.github/workflows/restore-drill.yml`, `docs/runbooks/backup-restore.md`. Test: `tests/Feature/ReadinessTest.php`; the drill script is its own test.

**Interfaces — Produces:**
- `docker compose -f compose.yaml -f compose.backup.yaml`: the database with WAL archiving (`archive_timeout = 300`) into an encrypted repository in its own volume, with `BACKUP_CIPHER_KEY`. `compose.yaml` alone, for development, archives nothing.
- `infra/backup/backup.sh` once a day: a full backup, then a check of everything in the repository; its exit codes are in the runbook. `infra/backup/restore.sh latest | '<moment with its zone>' [timeline]`, or `back before-restore-…` for the data that a restore put aside; `infra/backup/look.sh before-restore-… ['<moment>']` shows what was entered in it after that moment.
- `GET /api/v1/ready` → `{"status","checks":{"database","wal_archiving","last_backup_age_seconds","last_audit_export_age_seconds","last_audit_flag_age_seconds","redis","queue_age_seconds"}}`, each `ok|failed`, or `unknown` if the database or Redis, from which it is read, does not answer; 503 if any is not `ok`.
- SQL `app.backup_age()` (null without a backup) and `app.wal_archiving()` for `medova_app`; table `app.backup_status`, one row, written only by `backup.sh` as the superuser.

**Rules:**
- The application gets no way to the repository and cannot write `backup_status`. The row says until when everything is in a backup, and is written only after every check.
- `/ready` answers only if `REMOTE_ADDR` is the loopback address and no header shows a proxy (`Forwarded`, `Via`, `X-Forwarded-*`, `X-Original-Forwarded-For`, `X-Real-IP`, `X-Client-IP`, `CF-Connecting-IP`, `True-Client-IP`); otherwise 404. It takes no token: it tells names of checks and nothing else, and a token would be one more secret. It needs no login, session or limit, changes nothing, and gives up on each dependency after two seconds.
- Limits: backup 26 hours, export 45 minutes, flag 20 minutes (which also shows that the scheduler runs), queue 5 minutes. The queue is measured by the oldest job that a worker could have taken: a job for later counts from its time, one that a dead worker left from when it may be tried again, and one that is waiting for another try not at all. Jobs that failed for good are in the log only.
- `wal_archiving` fails if the last try failed, or if a file has been waiting for ten minutes: a try can also hang. Where nothing changes nothing waits. An age below zero is a fault.
- WAL that cannot be archived is kept (no `archive-push-queue-max`): a full disk that stops the database is seen, lost changes are not.
- `pgbackrest verify` ends with 0 also if it finds a fault, and does not notice a missing WAL file. So `backup.sh` reads its report, and looks for gaps itself.
- Every restore begins a new timeline, and PostgreSQL alone would always follow the newest: a second restore to a later moment would quietly end at the first. So `restore.sh` begins every one, also with `back`, under a number higher than all in the archive and beside the data, and writes into its history since when it is in use. The newest is then always the one in use (pgBackRest too throws old files away by that order), and a moment belongs to the last that had begun by then. It names the timeline and a backup that leads to it, and checks where the server ended. Data that was put back by hand would break this: `start.sh` does not start it before `restore.sh back current`.
- Nothing else touches the data during a restore: the server holds a lock on the volume while it runs (`start.sh`), a restore needs that lock, one of its own, and a server that does not answer at all. Whatever stops it, the data from before comes back, at once or at the next run, and until then the server refuses to start. A server started from `compose.yaml` alone holds no lock, and is seen only by its answer.
- Backups are kept for 14 days by time, not number, so an extra one shortens nothing.
- After a restore, a new backup at once. After one to an earlier moment, all sessions and consents end first: what was ended since then is back.
- The archive of the audit is not in the backups: it is what shows that the database was changed. Restored after the database, and never deleted from.
- The drill touches only what has the label `medova.drill=true`, makes all its secrets, and uses the scripts that the runbook uses. It compares every row, policy, trigger, function, right and role by a fingerprint, goes to other moments and back to the old data, and then breaks things on purpose, each of which must be found.

- [ ] **Step 1:** Confirm on pgBackRest's own site that the chosen version is maintained and supports PostgreSQL 18, and record the source in the runbook. If not, stop and report; do not switch tools silently.
- [ ] **Step 2: Write failing tests:** each dependency down → 503 naming only that check; backup older than 26 hours → `failed`; request from another address or through a proxy → 404; the limits above.
- [ ] **Step 3: Write `restore-drill.sh`:** back up, mark, delete on purpose, lose the data and Redis of a **separate** drill server, restore to the end and to the moment before the deletion, and check both: the fingerprint, `FORCE RLS` on every protected table, that nobody can update `audit_logs`, `audit:verify` with the archive, decryption with `APP_KEY`, `/health`, `/ready` and a login. Then the faults. Print elapsed time; exit non-zero on any mismatch.
- [ ] **Step 4:** Implement until the tests and the drill pass. Put the measured restore time in the runbook with the data size, stating that it is a small development database.
- [ ] **Step 5:** Commit. The off-server copy and the immutable copy need real hosting: list both in the runbook as **not done**.

### Task 12: Permission matrix, incident page and final check

**Files:** Create `tests/Feature/PermissionMatrixTest.php`, `docs/runbooks/incident.md`, `docs/foundation-status-ar.md`; modify `README.md`.

**Interfaces — Consumes:** everything above.

- [ ] **Step 1: Write the matrix test.** Data provider: every registered `/api/v1` route × {guest, patient, other patient, doctor with consent, doctor without, doctor of another institution, reception, manager, laboratory, pharmacist, administrator, support, finance, staff before two-factor} → expected status. A route missing from the table fails the test, so later phases must extend it.
- [ ] **Step 2:** Run; fix any gap in the owning module, not in the test's expectation. A changed expectation needs the spec line that justifies it.
- [ ] **Step 3:** The catalog tests moved to Task 5 (`tests/Feature/CatalogTest.php`): every table forces row security unless it is listed there with its reason, and every definer function pins its search path and is not public. Check that the lists (also `NOT_MEDICAL`, and the routes that touch no record in `RecordAccessTest`) have not grown without a reason, and `MEDICAL_FUNCTIONS`, the only functions that may name a medical table. Look also for what no test can see: a function with more than one parameter for a patient, of which `app.require_record` checks one; a new medical column on a table that is not medical, such as `patients`; and a table that names a person by `user_id` only.
- [ ] **Step 4: Write `incident.md`** in Arabic, one page: who decides, how to stop the service, how to end all sessions, how to preserve the audit copy, who informs patients and authorities. Names and legal deadlines stay marked as needing the owner and the lawyer.
- [ ] **Step 5: Write `foundation-status-ar.md`:** what works, what was tested, what is not done (real SMS, hosting, off-server backup, legal opinion on the age of 16, the reassigned-phone risk in recovery), and the three known limits of the audit: `medova_app` can name any actor by SQL; the owner can remove the triggers, so the off-server copy is the protection; and `medova_app` can hold the advisory locks of `audit:export` and `audit:flag`, which then leave quietly, so only the ages in `/api/v1/ready` show that nobody watches.
- [ ] **Step 6:** From an empty clone: `docker compose up -d --wait`, migrate, full tests, Pint, drill, CI green. Then a whole-branch review before anything reaches `main`, which needs the owner's approval.

**Production needs** (copy to `foundation-status-ar.md`, each marked done or not):

- A real SMS sender and a real email sender in place of `LogCodeSender`, which refuses to start outside development.
- The scheduler (`schedule:run` every minute); without it expired registration data is not deleted, the audit is not copied and nobody is warned of unusual access. Only it has `DB_AUDIT_PASSWORD` and `AUDIT_ARCHIVE_KEY`: `config:cache` writes both into `bootstrap/cache/config.php`, so the scheduler and the web server (with the queue workers) each need their own `.env` and their own cached configuration.
- A copy of the audit archive off the server that cannot be changed, and the archive key kept somewhere else too: without the key the copies cannot be read.
- `compose.backup.yaml` or the same settings, the daily timer for `backup.sh`, and a monitor on the server that asks `/api/v1/ready` and tells a person (runbook `backup-restore.md`).
- `BACKUP_CIPHER_KEY` and `APP_KEY` kept somewhere else too: without the first no backup can be read.
- A copy of the backups off the server that cannot be changed: **not done**. Until then, losing the server loses everything.
- A restore of a real backup on another server, before launch and then every month, and measured with data of the expected size.
- A queue worker, restarted on each release; without it no recovery code and no invitation of a manager or other staff is sent.
- PHP with Argon2id, and `intl`.
- PHP-FPM, or an equivalent that can end a response before the work after it (`fastcgi_finish_request`); otherwise the time of a wrong recovery code tells whether the account exists.
- Trusted proxies set to the real load balancer; otherwise all users count as one client, or a client can choose its own address.
