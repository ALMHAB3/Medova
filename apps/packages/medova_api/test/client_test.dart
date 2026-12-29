import 'dart:async';

import 'package:fake_async/fake_async.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/testing.dart';

const _password = 'example password';

/// A patient who has just opened the account.
Future<FakeMedovaApi> _patient(FakeMedovaServer server, {String phone = '0910000001', SessionStore? store}) async {
  final api = FakeMedovaApi(kind: AccountKind.patient, server: server, store: store);
  await api.verifyRegistration(challengeId: await _register(api, phone), code: server.codeFor(phone));
  api.line.arrived.clear();
  return api;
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

Future<FakeMedovaApi> _doctor(
  FakeMedovaServer server,
  List<String> organizations, {
  String phone = '0920000001',
}) async {
  for (final organization in organizations) {
    server.addStaff(organization: organization, phone: phone, fullName: 'طبيب المثال');
  }
  final api = FakeMedovaApi(kind: AccountKind.staff, server: server);
  await api.acceptInvitation(token: server.invitationFor(phone), password: _password);
  await api.login(login: phone, password: _password);
  await api.confirmTwoFactor(code: authenticatorCode(await api.setUpTwoFactor(), server.now));
  await api.chooseOrganization(organizations.first);
  api.line.arrived.clear();
  return api;
}

Matcher _refused(String code) => throwsA(isA<ApiFailure>().having((e) => e.code, 'code', code));
final _over = throwsA(isA<SessionChanged>());
final _offline = throwsA(isA<OfflineFailure>());

void main() {
  late FakeMedovaServer server;
  setUp(() => server = FakeMedovaServer());

  group('an answer that is lost on the way', () {
    test('an approval is sent again, and counts once', () async {
      final patient = await _patient(server);
      final doctor = await _doctor(server, [server.addOrganization()]);
      final request = await doctor.askForConsent(fileNumber: (await patient.getProfile()).fileNumber);
      patient.line
        ..arrived.clear()
        ..loseAnswers = 2;
      await patient.approveRequest(request.id);
      expect(patient.line.arrived, List.filled(3, 'POST /me/consent-requests/${request.id}/approve'));
      expect(await patient.listGivenConsents(), hasLength(1));
    });

    test('so are reading, declining, revoking and withdrawing', () async {
      final patient = await _patient(server);
      final doctor = await _doctor(server, [server.addOrganization()]);
      final number = (await patient.getProfile()).fileNumber;
      final declined = await doctor.askForConsent(fileNumber: number);
      patient.line.loseAnswers = 1;
      await patient.declineRequest(declined.id);
      final approved = await doctor.askForConsent(fileNumber: number);
      await patient.approveRequest(approved.id);
      patient.line.loseAnswers = 1;
      final consents = await patient.listGivenConsents();
      final record = (await doctor.getAskedRequest(approved.id)).patient!.id;
      final entry = await doctor.addAllergy(record, substance: 'مادة المثال');
      doctor.line.loseAnswers = 1;
      await doctor.withdrawAllergy(record, entry);
      patient.line.loseAnswers = 1;
      await patient.revokeConsent(consents.single.id);
      final own = await patient.addOwnAllergy(substance: 'غبار الاختبار');
      patient.line.loseAnswers = 1;
      expect(await patient.withdrawOwnAllergy(own), isNotEmpty);
    });

    test('after three tries it says that it may have arrived', () async {
      final patient = await _patient(server);
      patient.line.loseAnswers = 3;
      await expectLater(
        patient.getProfile(),
        throwsA(isA<OfflineFailure>().having((e) => e.mayHaveArrived, 'mayHaveArrived', isTrue)),
      );
      expect(patient.line.arrived, hasLength(3));
    });

    test('nothing is repeated that would send a message, count a try or write twice', () async {
      final organization = server.addOrganization();
      final doctor = await _doctor(server, [organization]);
      final patient = await _patient(server);
      final request = await doctor.askForConsent(fileNumber: (await patient.getProfile()).fileNumber);
      await patient.approveRequest(request.id);
      final record = (await doctor.getAskedRequest(request.id)).patient!.id;
      final once = <(FakeMedovaApi, Future<Object?> Function(MedovaApi))>[
        (patient, (api) => _register(api, '0910000002')),
        (patient, (api) => api.startRecovery(login: '0910000001')),
        (patient, (api) => api.verifyRegistration(challengeId: request.id, code: '000000')),
        (patient, (api) => api.completeRecovery(challengeId: request.id, code: '000000', password: _password)),
        (patient, (api) => api.login(login: '0910000001', password: _password)),
        (patient, (api) => api.changePassword(current: 'x', password: 'another example')),
        (patient, (api) => api.startContact(channel: Channel.email, to: 'a@example.com', password: _password)),
        (patient, (api) => api.verifyContact(challengeId: request.id, code: '000000')),
        (patient, (api) => api.addOwnAllergy(substance: 'مادة المثال')),
        (patient, (api) => api.stateOwnNoneKnown()),
        (patient, (api) => api.endSession(request.id)),
        (doctor, (api) => api.acceptInvitation(token: 'x', password: _password)),
        (doctor, (api) => api.verifyTwoFactor(code: '000000')),
        (doctor, (api) => api.confirmTwoFactor(code: '000000')),
        (doctor, (api) => api.askForConsent(fileNumber: '1')),
        (doctor, (api) => api.addAllergy(record, substance: 'غبار الاختبار')),
        (doctor, (api) => api.stateNoneKnown(record)),
      ];
      for (final (api, call) in once) {
        final line = api.line
          ..arrived.clear()
          ..loseAnswers = 1;
        await expectLater(call(api), _offline);
        expect(line.arrived, hasLength(1));
      }
    });

    test(
      'a registration whose last answer is lost: the code is used, the account exists, and signing in leads on',
      () async {
        final api = FakeMedovaApi(kind: AccountKind.patient, server: server);
        final challenge = await _register(api, '0910000001');
        final code = server.codeFor('0910000001');
        api.line.loseAnswers = 1;
        await expectLater(api.verifyRegistration(challengeId: challenge, code: code), _offline);
        expect(api.session.value, isNull);
        await expectLater(api.verifyRegistration(challengeId: challenge, code: code), _refused('invalid_code'));
        await api.login(login: '0910000001', password: _password);
        expect((await api.getProfile()).phone.verified, isTrue);
      },
    );

    test('without a connection nothing has arrived', () async {
      final patient = await _patient(server);
      patient.line.offline = true;
      await expectLater(
        patient.addOwnAllergy(substance: 'مادة المثال'),
        throwsA(isA<OfflineFailure>().having((e) => e.mayHaveArrived, 'mayHaveArrived', isFalse)),
      );
    });

    test('a server that cannot work now is asked again only for what may be repeated', () async {
      final patient = await _patient(server);
      server.broken = 503;
      await expectLater(patient.getProfile(), _refused('unavailable'));
      expect(patient.line.arrived, hasLength(3));
      await expectLater(patient.stateOwnNoneKnown(), _refused('unavailable'));
      expect(patient.line.arrived, hasLength(4));
      server.broken = 500;
      await expectLater(patient.getProfile(), _refused('server_error'));
      expect(patient.line.arrived, hasLength(5));
    });
  });

  test('each try has a time limit, and is given up', () {
    fakeAsync((time) {
      final api = FakeMedovaApi(
        kind: AccountKind.patient,
        server: server,
        pauses: const [Duration(seconds: 1)],
        timeLimit: const Duration(seconds: 15),
      );
      final never = Completer<void>();
      api.line.hold = never.future;
      Object? once, twice;
      api
          .startRecovery(login: '0910000001')
          .then<void>(
            (_) {},
            onError: (Object e) {
              once = e;
            },
          );
      time.elapse(const Duration(seconds: 14));
      expect(once, isNull);
      time.elapse(const Duration(seconds: 2));
      expect(once, isA<OfflineFailure>().having((e) => e.mayHaveArrived, 'mayHaveArrived', isTrue));

      api.line.hold = null;
      Object? signedIn;
      _patient(server).then((patient) {
        patient.line.hold = never.future;
        signedIn = patient;
        patient.getProfile().then<void>(
          (_) {},
          onError: (Object e) {
            twice = e;
          },
        );
      });
      time.elapse(Duration.zero);
      expect(signedIn, isNotNull);
      time.elapse(const Duration(seconds: 46));
      expect(twice, isA<OfflineFailure>());
    });
  });

  group('a session that has ended elsewhere', () {
    test('goes once, from memory and from the store, however many calls find out', () async {
      final store = MemorySessionStore();
      final patient = await _patient(server, store: store);
      final ended = <void>[];
      final seen = <Session?>[];
      patient.sessionEnded.listen(ended.add);
      patient.session.addListener(() => seen.add(patient.session.value));
      server.endSessions('0910000001');

      final results = await Future.wait([
        for (final call in [patient.getProfile, patient.listOwnAllergies, patient.listGivenConsents])
          call().then<Object?>((_) => null, onError: (Object e) => e),
      ]);
      expect(results.whereType<ApiFailure>().single.code, 'unauthenticated');
      expect(results.whereType<SessionChanged>(), hasLength(2));
      expect(ended, hasLength(1));
      expect(seen, [null]);
      expect(await store.read(), isNull);
      await expectLater(patient.getProfile(), _over);
    });

    test('a late answer about it does not end the next one', () async {
      final patient = await _patient(server);
      final hold = Completer<void>();
      server.endSessions('0910000001');
      patient.line.hold = hold.future;
      final late = patient.getProfile();
      await pumpEventQueue();
      patient.line.hold = null;
      final session = await patient.login(login: '0910000001', password: _password);
      hold.complete();
      await expectLater(late, _over);
      expect(patient.session.value, session);
    });

    test('a wrong password at sign-in ends nothing', () async {
      final patient = await _patient(server);
      patient.sessionEnded.listen((_) => fail('It has not ended'));
      await expectLater(patient.login(login: '0910000001', password: 'wrong'), _refused('invalid_login'));
      expect(patient.session.value, isNotNull);
    });
  });

  group('signing out', () {
    test('everything goes at once, also without a connection, and the result says whether the server knows', () async {
      final store = MemorySessionStore();
      final patient = await _patient(server, store: store);
      patient.line.offline = true;
      final done = patient.logout();
      expect(patient.session.value, isNull);
      expect(await done, isFalse);
      expect(await store.read(), isNull);

      patient.line.offline = false;
      await patient.login(login: '0910000001', password: _password);
      expect(await patient.logout(), isTrue);
      expect(await patient.logout(), isTrue);
    });

    test('what was asked before gives nothing to the next person', () async {
      final store = MemorySessionStore();
      final patient = await _patient(server, store: store);
      await _patient(server, phone: '0910000002');
      final hold = Completer<void>();
      patient.line.hold = hold.future;
      final profile = patient.getProfile();
      await pumpEventQueue();
      patient.line.hold = null;
      await patient.logout();
      await patient.login(login: '0910000002', password: _password);
      hold.complete();
      await expectLater(profile, _over);
      expect((await patient.getProfile()).username, 'user_002');
    });
  });

  group('the institution', () {
    test('every request carries the chosen one, and an answer of the earlier one is dropped', () async {
      final (first, second) = (
        server.addOrganization(name: 'مستشفى المثال'),
        server.addOrganization(name: 'عيادة المثال'),
      );
      final doctor = await _doctor(server, [first, second]);
      expect((await doctor.getOrganization()).name, 'مستشفى المثال');
      final hold = Completer<void>();
      doctor.line.hold = hold.future;
      final earlier = doctor.listAskedRequests();
      final account = doctor.listSessions();
      await pumpEventQueue();
      doctor.line.hold = null;
      await doctor.chooseOrganization(second);
      expect((await doctor.getOrganization()).name, 'عيادة المثال');
      hold.complete();
      await expectLater(earlier, _over);
      expect(await account, hasLength(1), reason: 'it does not depend on the institution');
    });

    test('leaving the chosen one forgets it, and nothing is asked without one', () async {
      final organization = server.addOrganization();
      final doctor = await _doctor(server, [organization]);
      await doctor.leaveOrganization(organization);
      expect(doctor.session.value?.organizationId, isNull);
      doctor.line.arrived.clear();
      await expectLater(doctor.getOrganization(), _over);
      expect(doctor.line.arrived, isEmpty);
    });
  });

  test('the session is there again at the next start, with its step and institution, for its own kind only', () async {
    final store = MemorySessionStore();
    final organization = server.addOrganization();
    server.addStaff(organization: organization, phone: '0920000001', fullName: 'طبيب المثال');
    final before = FakeMedovaApi(kind: AccountKind.staff, server: server, store: store);
    await before.acceptInvitation(token: server.invitationFor('0920000001'), password: _password);
    await before.login(login: '0920000001', password: _password);

    final after = FakeMedovaApi(kind: AccountKind.staff, server: server, store: store);
    await after.restore();
    expect(after.session.value?.twoFactor, TwoFactorStep.setup);
    await after.confirmTwoFactor(code: authenticatorCode(await after.setUpTwoFactor(), server.now));
    await after.chooseOrganization(organization);
    final again = Session.decode((await store.read())!.encode())!;
    expect((again.twoFactor, again.organizationId, again.kind), (null, organization, AccountKind.staff));

    final other = FakeMedovaApi(kind: AccountKind.patient, server: server, store: store);
    await other.restore();
    expect(other.session.value, isNull);
    expect(Session.decode('{'), isNull);
    expect(Session.decode('{"token": "x", "kind": "other"}'), isNull);
  });

  test('a store that cannot keep the session does not keep anyone out', () async {
    final patient = await _patient(server, store: _BrokenStore());
    expect(patient.session.value, isNotNull);
    await patient.getProfile();
  });

  test('the time is that of the server, whatever the clock of the device says', () async {
    final api = _WrongClock(server);
    expect(api.now().difference(server.now), const Duration(hours: 3));
    await api.startRecovery(login: '0910000001');
    expect(api.now(), server.now);
  });

  test('no failure and no session tells anything private when it is written to a log', () async {
    final patient = await _patient(server);
    final failures = <Object>[
      await patient
          .changePassword(current: 'secret words', password: 'other secret')
          .then((_) => '', onError: (Object e) => e),
      await patient
          .startContact(channel: Channel.sms, to: '12', password: _password)
          .then((_) => '', onError: (Object e) => e),
      patient.session.value!,
      await patient.getProfile(),
    ];
    for (final failure in failures) {
      expect(
        '$failure',
        isNot(anyOf(contains('secret'), contains('12'), contains('|'), contains('MDV'), contains('091'))),
      );
    }
    expect(() => patient.approveRequest('0910000001'), throwsA(isNot(predicate((e) => '$e'.contains('0910000001')))));
  });
}

final class _BrokenStore implements SessionStore {
  @override
  Future<Session?> read() async => null;

  @override
  Future<void> write(Session session) async => throw StateError('full');

  @override
  Future<void> clear() async {}

  @override
  Future<String> deviceId() async => newDeviceId();
}

final class _WrongClock extends MedovaApi {
  _WrongClock(this.server) : super(transport: FakeLine(server), kind: AccountKind.patient, store: MemorySessionStore());

  final FakeMedovaServer server;

  @override
  DateTime localNow() => server.now.add(const Duration(hours: 3));
}
