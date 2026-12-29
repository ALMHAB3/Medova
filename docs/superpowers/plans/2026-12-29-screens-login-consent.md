# Login and Consent Screens Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development to implement this plan task-by-task (one implementer and one reviewer per task). Steps use checkbox (`- [ ]`) syntax for tracking. Two owner approvals are hard stops: this plan, and the drawings of Task 2.

## ملخص لصاحب المشروع

تبني هذه الخطة أول شاشات مدوفا: **تطبيق المريض**، و**تطبيق الطبيب** على الهاتف وفي المتصفح. بعدها يستطيع مريض أن ينشئ حسابه، ويستطيع طبيب أن يطلب فتح ملفه، فيوافق المريض من هاتفه ويرى الطبيب الحساسية. كل ذلك ببيانات وهمية.

| # | المهمة | عندما تنتهي |
|---|---|---|
| 1 | وصف كامل لعناوين الخادم، وثلاثة نواقص فيه | الشاشات والخادم متفقان، ويفشل الفحص الآلي إن اختلفا |
| 2 | **رسم الشاشات، ثم موافقتك** | ترى كل شاشة قبل برمجتها. لا أبدأ المهمة 3 دون موافقتك |
| 3 | الأساس المشترك | الألوان والأزرار والحقول في مكان واحد للتطبيقين |
| 4 | المريض: إنشاء الحساب والدخول | حساب برمز، ودخول، واستعادة كلمة المرور |
| 5 | المريض: الموافقات والملف | يوافق أو يرفض أو يسحب، ويسجل حساسيته، ويرى من فتح ملفه |
| 6 | المريض: حسابي | الهاتف والبريد وكلمة المرور والأجهزة |
| 7 | الموظف: الدعوة والدخول بخطوتين | يدخل أي موظف ويختار مؤسسته |
| 8 | الطبيب: طلب الملف والحساسية | يكتب رقم الملف وينتظر الموافقة ثم يرى الحساسية |
| 9 | التجربة الكاملة والتسليم | نسخة Android تجريبية تفتحها على هاتفك دون خادم |

### الشاشات

- **المريض:** الدخول، حساب جديد في 3 خطوات، نسيت كلمة المرور، الرئيسية وفيها رقم الملف، طلب طبيب، من يستطيع رؤية ملفي، حساسيتي، من فتح ملفي، حسابي.
- **الموظف والطبيب:** قبول الدعوة، الدخول، ربط تطبيق التحقق، رموز الاحتياط، رمز التحقق، اختيار المؤسسة، طلب فتح ملف، انتظار الموافقة، ملف المريض وحساسيته، حسابي.

### ما يتغير عن الرسم القديم

- الألوان البنفسجية ومبادئ التصميم التي اعتمدتها تبقى كما هي.
- كلمة المرور 10 أحرف أو أكثر، لا 8، لأن الخادم بُني هكذا.
- يُحذف «تذكرني»، لأن جلسة المريض 90 يومًا كما حددت.
- يُضاف اسم المستخدم إلى إنشاء الحساب.
- يُحذف مربع «أوافق على الشروط» الآن، لأن نص الشروط لم يكتبه المحامي بعد. **يعود قبل الإطلاق.**

### مقترحات مني، تبقى إن وافقت على الخطة

1. **شاشات مدير المؤسسة وإدارة مدوفا في خطة تالية.** في هذه الخطة أضيف المؤسسات التجريبية من الخادم.
2. **متصفح العيادة يسجل الخروج بعد 15 دقيقة دون استعمال**، لأن الحاسوب قد يستعمله أكثر من شخص.
3. **لا يمكن تصوير شاشات الملف على الهاتف.** في المتصفح لا يمكن منع ذلك.
4. **العربية وحدها الآن.** تُجهَّز النصوص بحيث تُضاف الإنجليزية لاحقًا.

### ما لن تستطيع فعله بعد هذه الخطة

- استعمال حقيقي: لا استضافة ولا شركة رسائل بعد. النسخة التجريبية تعرض رمز التحقق على الشاشة، وتطبيق المريض فيها لا يتصل بتطبيق الطبيب: كل منهما يمثّل الطرف الآخر.
- إشعار يصل والتطبيق مغلق: يظهر الطلب عندما يفتح المريض التطبيق. على الطبيب أن يقول له «افتح مدوفا».
- نسخة على هاتف iPhone: تحتاج إلى حساب Apple للمطورين. نتأكد فقط من أن التطبيق يُبنى له.

### ما يحتاج إليك أثناءها

- اعتماد الرسم في المهمة 2. إن كانت لديك عيادة تعرفها، فاعرض عليها الرسم أيضًا، كما في القسم 22 من وثيقة المشروع.
- تجربة النسخة في المهمة 9 مع 5 أشخاص على الأقل، بينهم كبار سن.

---

**Goal:** A patient app and a staff app in Flutter with which a patient registers, signs in and answers a doctor's request, and a doctor signs in with two factors, asks for a record and reads and changes allergies, against the existing Laravel API.

**Architecture:** One Dart pub workspace in `apps/` with two applications (`patient`, `staff`) and two packages (`medova_ui`, `medova_api`). `medova_api` has one interface with two implementations: HTTP, and a fake in memory that the widget tests and the demo build share. `backend/openapi.yaml` is the contract: PHP tests check the server against it, and Dart tests check the client's models and the fake against its examples.

**Tech Stack:** Flutter 3.50.4 (Dart 3.14.4), `material_ui`, `flutter_riverpod` 3, `go_router` 18, `dio` 5, `flutter_secure_storage` 11, `connectivity_plus`, `no_screenshot`, `toastification`, a QR package chosen in Task 7. Exact versions are pinned by a committed `pubspec.lock`. A package is added by the first task that needs it.

**Spec:** `docs/project-blueprint-ar.md`, sections 3, 4, 11, 15, 17, 18, 19 and 22.

**Not in this plan:** manager, administrator and finance screens; push notifications; booking and the home screen's services; photos and symbols; family; biometrics; English; store releases; hosting; a real SMS or email provider; correcting a name or birth date and deleting an account, which the server cannot do yet.

## Global Constraints

- Fake data only. The repository is public: no secrets, real names, negotiated rates or contracts.
- The payment provider's name appears nowhere in the applications, drawings or new documents.
- No drawn people. Illustrations show things.
- Screen names match the server's texts in `backend/lang/ar`, which speak of «شاشة الدخول» and «قائمة مؤسساتك». The product is «مدوفا» in Arabic text.
- The server decides everything about access. An application hides a button for convenience only and never takes a hidden button for a permission.
- Error messages from the server are shown as they are. Logic depends on `error.code`, never on the message. `error.fields` goes under its field.
- Never logged or sent to a third party: tokens, passwords, codes, names, phones, file numbers, allergies. No analytics or crash service.
- Medical data is not stored on the device. Offline, a screen shows what is in memory with the time it was read, or the offline state.
- Every screen has loading, error, empty and offline states, and is tested at text scale 2.0 and at 320 logical pixels wide.
- Touch targets are 48 or more, text contrast 4.5:1, colour never carries meaning alone, every control has a label for a screen reader. Phones, emails, codes and file numbers are shown left to right inside right-to-left text, with Latin digits; input takes Arabic digits too.
- No pull request and no push to `main` without the owner's approval.

## Review Focus

1. **The answer to a request is lost on the way:** approving twice is harmless on the server, so the app may retry an approval. It must not retry a registration, a code request or a new allergy by itself.
2. **A request expires, is withdrawn, or is answered on another device while its screen is open:** the patient sees what happened and no button that cannot work.
3. **The consent ends while the doctor reads:** the record leaves the screen at `consent_expires_at` and on the first `record_closed`, also from the browser's back button.
4. **Session ended elsewhere (401):** all data in memory goes, once, and the login screen says why. Several requests failing together make one message.
5. **Two people on one clinic computer:** nothing of the first account is visible to the second, in memory, history, storage or autofill.
6. **The doctor changes institution:** no record, request or list of the earlier one stays, and every request carries the new `X-Organization-Id`.
7. **"Not recorded" is not "no allergies":** the two must look and read differently for the doctor. The wrong one can harm a patient.

## File Structure

```
backend/openapi.yaml
docs/design/principles.md, docs/design/login-consent/   drawings and their source
apps/
  pubspec.yaml            workspace
  packages/medova_ui/     colours, type, spacing, elevation, fields, buttons, cards, states
  packages/medova_api/    interface, models, HTTP client, fake, session storage
  patient/                Android, iOS
  staff/                  Android, iOS, Web
.github/workflows/apps.yml
```

---

### Task 1: The contract, and three gaps in the server

**Files:** create `backend/openapi.yaml`, `backend/tests/Feature/OpenApiTest.php`, `backend/config/cors.php`; change the consent migration set (a new migration), `DoctorConsentController`, `routes/api.php`, `PermissionMatrixTest`.

**Gaps that the screens expose:**
- A doctor who reloads the page loses the request's id, and with it a consent that still lasts up to 24 hours: the server has no list. Add `GET /organization/consent-requests`: the doctor's own requests in this institution that are pending, or approved with an active consent. It returns the same fields as the single one plus `id`. A pending one says nothing about whether the file number exists.
- Cross-origin access has the framework's default, which is any origin. The staff web application is served from the API's own origin, so allow none.
- The browser needs security headers and a content policy for the web application. They belong to the web server, which does not exist yet: write the required headers into the runbook for hosting and use them in Task 9's local server.

- [ ] Write a failing test: every route of `route:list` under `/api/v1` is in the description with the same method, and nothing else is.
- [ ] Describe all routes: request, answers, error codes, the kind of account, the header. Give each answer an example with fake data.
- [ ] Test real answers of the feature tests against the schemas for every route that these screens use.
- [ ] Write failing tests for the new list: another doctor, another institution, expired, declined, withdrawn consent, unknown file number, patient token; then the database function and the route. Add it to the permission matrix.
- [ ] Close cross-origin access, with a test.
- [ ] Full suite, Pint, CI green. Commit.

### Task 2: Drawings, then the owner's approval

**Files:** create `docs/design/principles.md`, `docs/design/login-consent/`.

- [x] Restore the approved principles and palette: primary `#5F43D2`, button gradient `#482EB4` to `#7960DB`, accents `#8672DA` and `#755BDE`, surfaces `#EFECF8`, `#F3F1FA`, `#FFFFFF`, text `#211E2E` and `#55516A`, field borders `#7D7992`; green for a normal value, amber for warning, red for danger. Spacing 4, 8, 12, 16, 24, 32, 48, 64, 96; type 14, 16, 18, 20, 24, 30, 36, 48 in weights 400 and 600; radii 4, 8, 12, 16, 24, 32; IBM Plex Sans Arabic, with its licence file.
- [x] Draw every patient screen listed above at phone size, and every staff screen at phone and computer size.
- [x] Draw the states that carry risk: offline, expired request, consent ended, session ended, too many tries, suspended institution, staff member with no institution, allergies "not recorded" against "no known allergies".
- [x] Say in the drawing of a request: who asks, where, what they will see, for how long, and how to stop it. «أوافق» and «أرفض» are equally easy to reach; approval is not preselected.
- [x] Check spacing, contrast and touch targets by script, then look at each picture.
- [x] Send the pictures to the owner. **Stop until they approve.** Repeat after changes.

Approved by the owner on 2026-12-29, in the livelier version (coloured headers, objects and icons).

### Task 3: Workspace, design package, client package, CI

**Files:** create `apps/`, `.github/workflows/apps.yml`.

**Interfaces:** `MedovaApi` (one method for each route in use), `ApiFailure(code, message, fields, status)`, `OfflineFailure`, `Session` (token, kind, chosen institution), `FakeMedovaApi` (a small server in memory with a movable clock).

- [ ] `medova_ui` with a test for each component: text scale 2.0, 320 wide, right to left, semantics, contrast.
- [ ] `medova_api`: models tested against the examples in `openapi.yaml`; one 401 handler; time limit on each request; the retry rule of Review Focus 1.
- [ ] One set of tests that runs against the fake and against the real local server, so that the fake cannot drift.
- [ ] Session storage. Phones: the system's secure storage, excluded from backups, and cleared on the first start after an installation, because iOS keeps it. Web: `sessionStorage` for the token, so it ends with the tab; the device id alone in `localStorage`.
- [ ] CI: format, analyze, tests, a debug APK, a web build, and an iOS build without signing. Actions pinned by hash like the existing ones; the path filter leaves the server's checks as they are.

### Task 4: Patient, registration and sign-in

**Routes:** `/auth/register`, `/auth/register/verify`, `/auth/login`, `/auth/recover`, `/auth/recover/complete`.

- [ ] Registration in three steps: identity (three names, birth date, male or female); contact and account (phone, optional email, username, password); code. An error of the server returns to the step that holds its field. Nothing typed is lost on the way back.
- [ ] Checks on the device repeat the server's (16 years in Tripoli time, username, password of 10), for speed only.
- [ ] Code: one field that takes paste, Arabic digits and the system's autofill; the masked destination; time left out of 10 minutes; a new code after 60 seconds, by sending the form again; the choice of phone or email if there is an email.
- [ ] Sign-in by phone or email. The field says that a username does not work.
- [ ] Recovery gives the same words whether or not an account exists, then goes to sign-in: the server signs nobody in after a recovery.
- [ ] Tests for `contact_taken`, `username_taken`, `invalid_code`, `delivery_failed`, `too_many_requests`, offline, and a second tap while waiting.

### Task 5: Patient, consent and record

**Routes:** `/me`, `/me/consent-requests*`, `/me/consents*`, `/me/allergies*`, `/me/access-log`.

- [ ] Home: name, file number large enough to read out and with a copy button, pending requests first, then the state of allergies and the last opening of the record. No place for services that do not exist yet.
- [ ] Requests are read again every 10 seconds while the home screen is in front, on return to the application and on pull; never in the background.
- [ ] Decide on a request, with the time left. Approve, decline, expired, `already_answered`.
- [ ] Who can see my record: active ones with the time left and a withdrawal that is confirmed once and names the doctor; ended ones below.
- [ ] Allergies: add, state that there are none, withdraw. What doctors still see after a withdrawal is the server's message.
- [ ] Access log in pages.
- [ ] No screenshots of these screens, and a cover in the list of recent applications.

### Task 6: Patient, my account

**Routes:** `/me`, `/auth/contacts*`, `/auth/password`, `/auth/sessions*`, `/auth/logout`.

- [ ] Phone and email masked with their state; change or confirm with the password and a code.
- [ ] Change of password, and which sessions end by it as the server does it.
- [ ] Devices with a session, this one marked, and ending another.
- [ ] Sign-out works offline: local data goes at once, and the screen says that the session on the server ends when it can be reached or expires.

### Task 7: Staff, invitation, two factors, institution

**Routes:** `/auth/invitation/accept`, `/auth/login`, `/auth/two-factor/*`, `/auth/organizations*`, `/organization`, and Task 6's account routes.

- [ ] Accept an invitation: the code in groups as it was sent, a password, then sign-in.
- [ ] Set up: a QR code on a computer; on a phone, a button that opens the authenticator and the key to copy. Recovery codes are shown once, can be copied or printed, and need «حفظتها» to go on.
- [ ] Verify by code or by recovery code. A restart in the middle returns to the right step.
- [ ] Institutions: chosen by itself if there is one; suspended ones shown as such, without the reason, which the server does not give; none, with what to do. Leaving one is confirmed.
- [ ] Staff who are not doctors reach a screen that says their work is not in this version.
- [ ] Sign-out in the browser after 15 minutes without use, with a warning one minute before.

### Task 8: Doctor, request and allergies

**Routes:** `/organization/consent-requests*`, `/organization/patients/{patient}/allergies*`.

- [ ] File number: grouped as the patient reads it, Arabic digits taken, `invalid_file_number` before anything is asked. The words after sending do not say that the number exists.
- [ ] Waiting: reads the state every 5 seconds while in front, with the time left; approved, declined, expired. The doctor may go on with something else: the list of Task 1 keeps it.
- [ ] Record: the patient's full name, the time the consent ends, allergies with the reaction, who recorded each and when, withdrawn ones apart. "Not recorded" is a warning to ask, not a green mark.
- [ ] Add, state none, withdraw one's own entries. `not_your_entry` and `already_withdrawn` read the list again.
- [ ] Leave the record at the end of the consent (Review Focus 3), on change of institution, and on sign-out.

### Task 9: The whole journey, and handover

- [ ] An integration test against the real server: invitation, two factors, registration, request, approval, allergy, withdrawal, refusal.
- [ ] A local web server for the staff build with the headers of Task 1, and the same journey in Chromium.
- [ ] Demo builds with the fake and a banner «نسخة تجريبية»: one Android file for each application, made by CI, with a page in Arabic on how to install them. A demo build has no server address in it.
- [ ] Every screen by screen reader order, keyboard on the web, text scale 2.0; pictures of the built screens next to the approved drawings.
- [ ] `docs/runbooks/local-setup.md`, and the status page: what works, what does not, what the owner must do.
- [ ] Independent review of the whole branch, then the owner decides on the merge.
