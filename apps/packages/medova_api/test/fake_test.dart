import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/testing.dart';

import 'contract/scenarios.dart' show refused;

const _password = 'example password';
const _patientPhone = '0910000001', _doctorPhone = '0920000001';

/// What the real server does only after minutes or days. Everything else is in contract_test.dart, which holds the fake
/// against that server. The times are those of backend/config and backend/tests.
void main() {
  late FakeMedovaServer server;
  late FakeMedovaApi patient, doctor;
  late String authenticator, organization;

  setUp(() async {
    server = FakeMedovaServer();
    patient = FakeMedovaApi(kind: AccountKind.patient, server: server);
    final challenge = await _register(patient, _patientPhone);
    await patient.verifyRegistration(challengeId: challenge, code: server.codeFor(_patientPhone));

    organization = server.addOrganization(branches: ['فرع المثال']);
    server.addStaff(organization: organization, phone: _doctorPhone, fullName: 'طبيب المثال', branch: 'فرع المثال');
    doctor = FakeMedovaApi(kind: AccountKind.staff, server: server);
    await doctor.acceptInvitation(token: server.invitationFor(_doctorPhone), password: _password);
    await doctor.login(login: _doctorPhone, password: _password);
    authenticator = await doctor.setUpTwoFactor();
    await doctor.confirmTwoFactor(code: authenticatorCode(authenticator, server.now));
    await doctor.chooseOrganization(organization);
  });

  Future<SentRequest> ask() async => doctor.askForConsent(fileNumber: (await patient.getProfile()).fileNumber);

  test('a request ends after 15 minutes', () async {
    final sent = await ask();
    server.advance(const Duration(minutes: 14, seconds: 59));
    expect(await patient.listReceivedRequests(), hasLength(1));
    server.advance(const Duration(seconds: 1));
    expect(sent.expiresAt, server.now);
    expect(await patient.listReceivedRequests(), isEmpty);
    await expectLater(patient.approveRequest(sent.id), refused('request_expired'));
    expect((await doctor.getAskedRequest(sent.id)).status, RequestStatus.expired);
    expect(await doctor.listAskedRequests(), isEmpty);
  });

  test('a consent ends after 24 hours, and the work of a doctor before it', () async {
    server.advance(const Duration(hours: 1));
    final sent = await ask();
    server.advance(const Duration(minutes: 5));
    await patient.approveRequest(sent.id);
    final opened = await doctor.getAskedRequest(sent.id);
    expect(opened.consentExpiresAt, server.now.add(const Duration(hours: 24)));

    // The session of the staff ends first, so the doctor signs in again.
    server.advance(const Duration(hours: 23, minutes: 59));
    await expectLater(doctor.listAllergies(opened.patient!.id), refused('unauthenticated'));
    await doctor.login(login: _doctorPhone, password: _password);
    await doctor.verifyTwoFactor(code: authenticatorCode(authenticator, server.now));
    await doctor.chooseOrganization(organization);
    expect((await doctor.listAllergies(opened.patient!.id)).status, AllergyStatus.notRecorded);
    expect((await patient.listGivenConsents()).single.branch, 'فرع المثال');

    server.advance(const Duration(minutes: 1));
    await expectLater(doctor.listAllergies(opened.patient!.id), refused('record_closed'));
    expect((await patient.listGivenConsents()).single.status, ConsentStatus.expired);
    final after = await doctor.getAskedRequest(sent.id);
    expect((after.status, after.patient, after.consentExpiresAt), (RequestStatus.approved, null, null));
  });

  test('a code ends after 10 minutes, and an hour later three more may be sent', () async {
    final api = FakeMedovaApi(kind: AccountKind.patient, server: server);
    const phone = '0910000002';
    late String challenge;
    for (var i = 0; i < 3; i++) {
      challenge = await _register(api, phone);
    }
    server.advance(const Duration(minutes: 10));
    await expectLater(
      api.verifyRegistration(challengeId: challenge, code: server.codeFor(phone)),
      refused('invalid_code'),
    );
    await expectLater(
      _register(api, phone),
      throwsA(isA<ApiFailure>().having((e) => e.retryAfter, 'retryAfter', const Duration(minutes: 50))),
    );
    server.advance(const Duration(minutes: 50));
    challenge = await _register(api, phone);
    await api.verifyRegistration(challengeId: challenge, code: server.codeFor(phone));
  });

  test('an invitation ends after 48 hours', () async {
    server.addStaff(organization: organization, phone: '0920000002', fullName: 'موظف المثال', role: 'reception');
    server.advance(const Duration(hours: 48));
    await expectLater(
      doctor.acceptInvitation(token: server.invitationFor('0920000002'), password: _password),
      refused('invalid_invitation'),
    );
  });

  test('a session ends after 12 hours for staff and after 90 days for a patient', () async {
    server.advance(const Duration(hours: 12));
    await expectLater(doctor.listOwnOrganizations(), refused('unauthenticated'));
    server.advance(const Duration(days: 89));
    await patient.getProfile();
    server.advance(const Duration(days: 1));
    await expectLater(patient.getProfile(), refused('unauthenticated'));
  });

  test('a hundred allergies are the most that a patient records', () async {
    for (var i = 0; i < 100; i++) {
      server.advance(const Duration(minutes: 2));
      await patient.addOwnAllergy(substance: 'مادة رقم $i');
    }
    server.advance(const Duration(hours: 1));
    await expectLater(patient.addOwnAllergy(substance: 'مادة المثال'), refused('too_many_allergies'));
    await expectLater(patient.stateOwnNoneKnown(), refused('allergies_recorded'));
  });
}

Future<String> _register(MedovaApi api, String phone) => api.register(
  firstName: 'تجربة',
  fatherName: 'الاختبار',
  familyName: 'المثال',
  birthDate: '1990-05-31',
  sex: Sex.female,
  phone: phone,
  username: 'user_${phone.substring(7)}',
  password: _password,
  channel: Channel.sms,
);
