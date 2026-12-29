import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/testing.dart';

import 'world.dart';

const _nobody = '01900000-0000-7000-8000-000000000001';

Matcher refused(String code, [String? field]) => throwsA(
  isA<ApiFailure>()
      .having((e) => e.code, 'code', code)
      .having((e) => field == null || e.fields.containsKey(field), 'names $field', isTrue),
);

Future<String> _register(
  MedovaApi api,
  String phone, {
  String? username,
  String? email,
  Channel channel = Channel.sms,
  String firstName = 'تجربة',
  String familyName = 'المثال',
  String birthDate = '1990-05-31',
  String secret = password,
}) => api.register(
  firstName: firstName,
  fatherName: 'الاختبار',
  familyName: familyName,
  birthDate: birthDate,
  sex: Sex.female,
  phone: phone,
  username: username ?? 'user_${phone.substring(3)}_x',
  password: secret,
  channel: channel,
  email: email,
);

/// Someone with an account, on a device that is signed in.
Future<MedovaApi> _patient(World world, [String? phone]) async {
  final (number, api) = (phone ?? world.phone(), world.device(AccountKind.patient));
  final challenge = await _register(api, number);
  await api.verifyRegistration(challengeId: challenge, code: await world.codeFor(number));
  return api;
}

/// A doctor who works in the hospital now, and the address of the authenticator.
Future<(MedovaApi, String)> _doctor(World world, String hospital, {String name = 'طبيب المثال', String? phone}) async {
  final number = phone ?? world.phone();
  await world.addStaff(hospital, number, name);
  return _start(world, number, hospital);
}

Future<(MedovaApi, String)> _start(World world, String phone, String hospital) async {
  final api = world.device(AccountKind.staff);
  await api.acceptInvitation(token: await world.invitationFor(phone), password: password);
  await api.login(login: phone, password: password);
  final authenticator = await api.setUpTwoFactor();
  await api.confirmTwoFactor(code: codeNow(api, authenticator));
  await api.chooseOrganization(hospital);
  return (api, authenticator);
}

/// The patient agrees, and the doctor gets the id of the record.
Future<String> _open(MedovaApi doctor, MedovaApi patient) async {
  final sent = await doctor.askForConsent(fileNumber: (await patient.getProfile()).fileNumber);
  await patient.approveRequest(sent.id);
  return (await doctor.getAskedRequest(sent.id)).patient!.id;
}

/// What the applications do, in the order in which people do it. Each runs against the fake and against the real server,
/// and what the two answer has to be the same.
final scenarios = <String, Future<void> Function(World)>{
  'opening an account': (world) async {
    final (phone, api) = (world.phone(), world.device(AccountKind.patient));
    await expectLater(
      _register(
        api,
        '12',
        username: '1',
        firstName: 'A',
        familyName: 'المثال X',
        birthDate: '2026-13-01',
        secret: 'short',
      ),
      refused('validation_failed', 'phone'),
    );
    await expectLater(
      _register(api, phone, birthDate: '1890-01-01', secret: '12$phone'),
      refused('validation_failed', 'password'),
    );
    await expectLater(_register(api, phone, birthDate: '2020-01-01'), refused('validation_failed', 'birth_date'));
    await expectLater(_register(api, phone, email: 'no address'), refused('validation_failed', 'email'));
    await expectLater(_register(api, phone, channel: Channel.email), refused('validation_failed', 'email'));

    final challenge = await _register(api, phone);
    final code = await world.codeFor(phone);
    await expectLater(api.verifyRegistration(challengeId: challenge, code: '12'), refused('validation_failed', 'code'));
    await expectLater(
      api.verifyRegistration(challengeId: 'x', code: code),
      refused('validation_failed', 'challenge_id'),
    );
    await expectLater(api.verifyRegistration(challengeId: _nobody, code: code), refused('invalid_code'));
    final wrong = code == '000000' ? '111111' : '000000';
    await expectLater(api.verifyRegistration(challengeId: challenge, code: wrong), refused('invalid_code'));
    expect(api.session.value, isNull);

    expect(await api.verifyRegistration(challengeId: challenge, code: code), startsWith('MDV-'));
    await expectLater(api.verifyRegistration(challengeId: challenge, code: code), refused('invalid_code'));
    final profile = await api.getProfile();
    expect((profile.firstName, profile.phone.verified, profile.email), ('تجربة', true, null));
    await expectLater(_register(api, world.phone(), username: profile.username), refused('username_taken'));
  },

  'an account by email, with the digits of the keyboard at hand': (world) async {
    final phone = world.phone();
    final email = 'test${phone.substring(3)}@example.com';
    final api = world.device(AccountKind.patient);
    final arabic = phone.replaceAllMapped(RegExp('[0-9]'), (digit) => '٠١٢٣٤٥٦٧٨٩'[int.parse(digit[0]!)]);
    final challenge = await _register(
      api,
      arabic,
      email: email.toUpperCase(),
      channel: Channel.email,
      username: 'User_${phone.substring(3)}_X',
      birthDate: '١٩٩٠-٠٥-٣١',
    );
    await api.verifyRegistration(challengeId: challenge, code: await world.codeFor(email));
    final profile = await api.getProfile();
    expect((profile.email?.verified, profile.phone.verified), (true, false));

    // The phone is not proven yet, so it opens nothing.
    final other = world.device(AccountKind.patient);
    await expectLater(other.login(login: phone, password: password), refused('invalid_login'));
    await other.login(login: ' $email ', password: password);

    final proof = await api.startContact(channel: Channel.sms, to: phone, password: password);
    await api.verifyContact(challengeId: proof, code: await world.codeFor(phone));
    expect((await api.getProfile()).phone.verified, isTrue);
    expect(await api.listSessions(), hasLength(2));
  },

  'two who open an account at the same time': (world) async {
    final phone = world.phone();
    final (first, second) = (world.device(AccountKind.patient), world.device(AccountKind.patient));
    final one = await _register(first, phone, username: 'one_${phone.substring(3)}_x');
    final codeOne = await world.codeFor(phone);
    final two = await _register(second, phone, username: 'two_${phone.substring(3)}_x');
    final codeTwo = await world.codeFor(phone);
    final number = world.phone();
    final three = await _register(second, number, username: 'one_${phone.substring(3)}_x');
    final codeThree = await world.codeFor(number);
    await first.verifyRegistration(challengeId: one, code: codeOne);
    await expectLater(second.verifyRegistration(challengeId: two, code: codeTwo), refused('contact_taken'));
    await expectLater(second.verifyRegistration(challengeId: three, code: codeThree), refused('username_taken'));

    // Whoever has the account hears of it, and the other learns nothing.
    expect(await _register(second, phone, username: 'four_${phone.substring(3)}'), isNotEmpty);
  },

  'signing in, and the sessions': (world) async {
    final phone = world.phone();
    final first = await _patient(world, phone);
    final second = world.device(AccountKind.patient);
    await expectLater(second.login(login: phone, password: 'something else'), refused('invalid_login'));
    await expectLater(second.login(login: world.phone(), password: password), refused('invalid_login'));
    await expectLater(second.login(login: '', password: ''), refused('validation_failed', 'login'));
    await expectLater(
      world.device(AccountKind.staff).login(login: phone, password: password),
      refused('invalid_login'),
    );
    await second.login(login: '+218 ${phone.substring(1, 3)}-${phone.substring(3)}', password: password);

    final sessions = await first.listSessions();
    expect(sessions.map((item) => item.current), [false, true]);
    await first.endSession(sessions.first.id);
    await expectLater(first.endSession(sessions.first.id), refused('not_found'));
    await expectLater(second.getProfile(), refused('unauthenticated'));
    expect(second.session.value, isNull);

    // One session for each device.
    await second.login(login: phone, password: password);
    await second.login(login: phone, password: password);
    expect(await second.listSessions(), hasLength(2));
    final session = second.session.value!;
    expect(session.kind, AccountKind.patient);
    expect(await second.logout(), isTrue);
    expect(await first.listSessions(), hasLength(1));
  },

  'too many passwords': (world) async {
    final phone = world.phone();
    final patient = await _patient(world, phone);
    final stranger = world.device(AccountKind.patient);
    for (var i = 0; i < 10; i++) {
      await expectLater(stranger.login(login: phone, password: 'guess number $i'), refused('invalid_login'));
    }
    await expectLater(
      stranger.login(login: phone, password: password),
      throwsA(isA<ApiFailure>().having((e) => e.retryAfter, 'retryAfter', greaterThan(const Duration(minutes: 13)))),
    );
    // The own device stays open.
    await patient.login(login: phone, password: password);
  },

  'too many passwords for a change': (world) async {
    final patient = await _patient(world);
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    for (final api in [patient, doctor]) {
      for (var i = 0; i < 10; i++) {
        await expectLater(
          api.changePassword(current: 'guess $i', password: 'another example'),
          refused('wrong_password'),
        );
      }
      for (final call in <Future<Object?> Function()>[
        () => api.changePassword(current: password, password: 'another example'),
        () => api.startContact(channel: Channel.email, to: 'new@example.com', password: password),
        if (api == doctor) () => api.setUpTwoFactor(password: password),
      ]) {
        await expectLater(call(), refused('too_many_requests'));
      }
    }
  },

  'too much from one place without an account': (world) async {
    final api = world.device(AccountKind.patient);
    for (var i = 0; i < 30; i++) {
      await expectLater(api.startRecovery(login: ''), refused('validation_failed'));
    }
    for (final call in <Future<Object?> Function()>[
      () => _register(api, world.phone()),
      () => api.verifyRegistration(challengeId: _nobody, code: '000000'),
      () => api.login(login: world.phone(), password: password),
      () => api.startRecovery(login: world.phone()),
      () => api.completeRecovery(challengeId: _nobody, code: '000000', password: password),
      () => api.acceptInvitation(token: 'AAAA', password: password),
    ]) {
      await expectLater(call(), refused('too_many_requests'));
    }
  },

  'too many codes': (world) async {
    final phone = world.phone();
    final api = world.device(AccountKind.patient);
    late String challenge, code;
    for (var i = 0; i < 3; i++) {
      challenge = await _register(api, phone);
      code = await world.codeFor(phone);
    }
    await expectLater(_register(api, phone), refused('too_many_requests'));
    final wrong = code == '000000' ? '111111' : '000000';
    for (var i = 0; i < 5; i++) {
      await expectLater(api.verifyRegistration(challengeId: challenge, code: wrong), refused('invalid_code'));
    }
    await expectLater(api.verifyRegistration(challengeId: challenge, code: code), refused('invalid_code'));
  },

  'a forgotten password': (world) async {
    final phone = world.phone();
    final patient = await _patient(world, phone);
    final api = world.device(AccountKind.patient);
    await expectLater(api.startRecovery(login: ''), refused('validation_failed', 'login'));
    expect(await api.startRecovery(login: world.phone()), isNotEmpty, reason: 'nobody learns who has an account');
    final challenge = await api.startRecovery(login: phone);
    final code = await world.codeFor(phone);
    Future<void> complete(String secret, {String? typed}) =>
        api.completeRecovery(challengeId: challenge, code: typed ?? code, password: secret);
    await expectLater(complete('short'), refused('validation_failed', 'password'));
    await expectLater(complete('my $phone'), refused('validation_failed', 'password'));
    await expectLater(
      complete('another example', typed: code == '000000' ? '111111' : '000000'),
      refused('invalid_code'),
    );
    await complete('another example');
    await expectLater(complete('another example'), refused('invalid_code'));
    await expectLater(patient.getProfile(), refused('unauthenticated'));
    await expectLater(api.login(login: phone, password: password), refused('invalid_login'));
    await api.login(login: phone, password: 'another example');
  },

  'a new password': (world) async {
    final phone = world.phone();
    final (api, other) = (await _patient(world, phone), world.device(AccountKind.patient));
    await other.login(login: phone, password: password);
    await expectLater(api.changePassword(current: '', password: 'short'), refused('validation_failed', 'new'));
    await expectLater(
      api.changePassword(current: 'not this one', password: 'another example'),
      refused('wrong_password'),
    );
    await expectLater(api.changePassword(current: password, password: password), refused('same_password'));
    await expectLater(api.changePassword(current: password, password: 'x$phone'), refused('validation_failed', 'new'));
    await api.changePassword(current: password, password: ' another example ');
    expect(await api.listSessions(), hasLength(1));
    await expectLater(other.getProfile(), refused('unauthenticated'));
    await expectLater(other.login(login: phone, password: 'another example'), refused('invalid_login'));
    await other.login(login: phone, password: ' another example ');
  },

  'a new number': (world) async {
    final (old, phone, taken) = (world.phone(), world.phone(), world.phone());
    final (api, other) = (await _patient(world, old), world.device(AccountKind.patient));
    await _patient(world, taken);
    await other.login(login: old, password: password);
    Future<String> start(String to, {String secret = password, Channel channel = Channel.sms}) =>
        api.startContact(channel: channel, to: to, password: secret);
    await expectLater(start('12'), refused('validation_failed', 'to'));
    await expectLater(start('12', channel: Channel.email), refused('validation_failed', 'to'));
    await expectLater(start(''), refused('validation_failed', 'to'));
    await expectLater(start(phone, secret: 'not this one'), refused('wrong_password'));
    await expectLater(start(old), refused('contact_in_use'));
    expect(await start(taken), isNotEmpty, reason: 'the owner hears of it, and nobody else');

    final challenge = await start(phone);
    final code = await world.codeFor(phone);
    await expectLater(other.verifyContact(challengeId: _nobody, code: code), refused('invalid_code'));
    await expectLater(api.verifyContact(challengeId: challenge, code: '1'), refused('validation_failed', 'code'));
    final late = await start(phone);
    final lateCode = await world.codeFor(phone);

    // Someone else proves it first.
    final quick = world.device(AccountKind.patient);
    final registration = await _register(quick, phone);
    await quick.verifyRegistration(challengeId: registration, code: await world.codeFor(phone));
    await expectLater(api.verifyContact(challengeId: late, code: lateCode), refused('contact_taken'));

    final free = world.phone();
    await api.verifyContact(challengeId: await start(free), code: await world.codeFor(free));
    await expectLater(other.getProfile(), refused('unauthenticated'));
    await expectLater(other.login(login: old, password: password), refused('invalid_login'));
    await other.login(login: free, password: password);
  },

  'the first day of a doctor': (world) async {
    final (hospital, phone) = (await world.hospital(), world.phone());
    await world.addStaff(hospital.id, phone, 'طبيب المثال');
    final api = world.device(AccountKind.staff);
    final invitation = await world.invitationFor(phone);
    await expectLater(api.acceptInvitation(token: '', password: 'short'), refused('validation_failed', 'token'));
    await expectLater(api.acceptInvitation(token: 'AAAA-AAAA', password: password), refused('invalid_invitation'));
    await expectLater(
      api.acceptInvitation(token: invitation, password: phone),
      refused('validation_failed', 'password'),
    );
    await api.acceptInvitation(token: invitation.toLowerCase().replaceAll('-', ' '), password: password);
    await expectLater(api.acceptInvitation(token: invitation, password: password), refused('invalid_invitation'));

    expect((await api.login(login: phone, password: password)).twoFactor, TwoFactorStep.setup);
    await expectLater(api.listOwnOrganizations(), refused('two_factor_required'));
    expect(api.session.value, isNotNull);
    await expectLater(api.confirmTwoFactor(code: '000000'), refused('invalid_code'));
    final authenticator = await api.setUpTwoFactor();
    await expectLater(api.confirmTwoFactor(code: 'x' * 51), refused('validation_failed', 'code'));
    final recovery = await api.confirmTwoFactor(code: codeNow(api, authenticator));
    expect(recovery, hasLength(10));
    expect(api.session.value?.twoFactor, isNull);
    await expectLater(api.getProfile(), refused('not_found'));

    final place = (await api.listOwnOrganizations()).single;
    expect(
      (place.id, place.status, place.roles.single.role),
      (hospital.id, OrganizationStatus.active, StaffRole.doctor),
    );
    await api.chooseOrganization(place.id);
    expect((await api.getOrganization()).branches, isEmpty);

    // Another device.
    final second = world.device(AccountKind.staff);
    expect((await second.login(login: phone, password: password)).twoFactor, TwoFactorStep.verify);
    await expectLater(second.listOwnOrganizations(), refused('two_factor_required'));
    await expectLater(second.setUpTwoFactor(), refused('two_factor_required'));
    await expectLater(second.confirmTwoFactor(code: '000000'), refused('two_factor_required'));
    await expectLater(second.verifyTwoFactor(code: ''), refused('validation_failed', 'code'));
    final code = codeNext(second, authenticator);
    await second.verifyTwoFactor(code: '${code.substring(0, 3)} ${code.substring(3)}');
    expect(second.session.value?.twoFactor, isNull);

    // Each code once, also those on paper.
    final third = world.device(AccountKind.staff);
    await third.login(login: phone, password: password);
    await expectLater(third.verifyTwoFactor(code: code), refused('invalid_code'));
    await third.verifyTwoFactor(code: recovery.first.toLowerCase().replaceAll('-', ''));
    await third.login(login: phone, password: password);
    for (var i = 0; i < 3; i++) {
      await expectLater(third.verifyTwoFactor(code: recovery.first), refused('invalid_code'));
    }
    await expectLater(third.verifyTwoFactor(code: recovery[1]), refused('too_many_requests'));
    await expectLater(api.confirmTwoFactor(code: '000000'), refused('too_many_requests'));

    // A new authenticator takes the password.
    await expectLater(api.setUpTwoFactor(), refused('wrong_password'));
    await expectLater(api.setUpTwoFactor(password: 'not this one'), refused('wrong_password'));
    await api.setUpTwoFactor(password: password);
    expect(await api.logout(), isTrue);
  },

  'an invitation to a number that belongs to someone else meanwhile': (world) async {
    final (hospital, phone) = (await world.hospital(), world.phone());
    await world.addStaff(hospital.id, phone, 'طبيب المثال');
    final invitation = await world.invitationFor(phone);
    final (other, _) = await _doctor(world, hospital.id, name: 'طبيبة المثال');
    final challenge = await other.startContact(channel: Channel.sms, to: phone, password: password);
    await other.verifyContact(challengeId: challenge, code: await world.codeFor(phone));
    final api = world.device(AccountKind.staff);
    await expectLater(api.acceptInvitation(token: invitation, password: password), refused('contact_taken'));
  },

  'the account of a doctor': (world) async {
    final hospital = await world.hospital();
    final phone = world.phone();
    final (api, _) = await _doctor(world, hospital.id, phone: phone);
    final email = 'work${phone.substring(3)}@example.com';
    await api.verifyContact(
      challengeId: await api.startContact(channel: Channel.email, to: email, password: password),
      code: await world.codeFor(email),
    );
    await api.changePassword(current: password, password: 'another example');
    final other = world.device(AccountKind.staff);
    final challenge = await other.startRecovery(login: email);
    await other.completeRecovery(challengeId: challenge, code: await world.codeFor(email), password: password);
    await expectLater(api.listSessions(), refused('unauthenticated'));
    expect((await other.login(login: email, password: password)).twoFactor, TwoFactorStep.verify);
  },

  'the institutions of a doctor': (world) async {
    final (first, second) = (await world.hospital(), await world.hospital());
    final phone = world.phone();
    final (api, _) = await _doctor(world, first.id, phone: phone);
    await world.addStaff(second.id, phone, 'طبيب المثال');
    expect((await api.listOwnOrganizations()).map((item) => item.id), [first.id, second.id]);
    await api.chooseOrganization(null);
    await expectLater(api.getOrganization(), throwsA(isA<SessionChanged>()));

    await api.chooseOrganization(second.id);
    expect(await api.listAskedRequests(), isEmpty);
    await world.suspend(second.id);
    await expectLater(api.listAskedRequests(), refused('not_found'));
    expect((await api.listOwnOrganizations()).last.status, OrganizationStatus.suspended);
    await world.reactivate(second.id);
    expect(await api.listAskedRequests(), isEmpty);

    await api.leaveOrganization(second.id);
    expect(api.session.value?.organizationId, isNull);
    await expectLater(api.leaveOrganization(second.id), refused('not_found'));
    await api.chooseOrganization(second.id);
    await expectLater(api.getOrganization(), refused('not_found'));
    expect(await api.listOwnOrganizations(), hasLength(1));
  },

  'a manager and someone at the reception see no records': (world) async {
    final hospital = await world.hospital();
    final (manager, _) = await _start(world, hospital.manager, hospital.id);
    expect((await manager.getOrganization()).id, hospital.id);
    await expectLater(manager.listAskedRequests(), refused('not_found'));
    await expectLater(manager.leaveOrganization(hospital.id), refused('last_manager'));
    final phone = world.phone();
    await world.addStaff(hospital.id, phone, 'موظف المثال', role: 'reception');
    final (reception, _) = await _start(world, phone, hospital.id);
    await expectLater(reception.askForConsent(fileNumber: 'MDV-0000000000'), refused('not_found'));
    await expectLater(reception.listAllergies(_nobody), refused('not_found'));
  },

  'asking for consent, and the answer': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    final patient = await _patient(world);
    final number = (await patient.getProfile()).fileNumber;
    await expectLater(doctor.askForConsent(fileNumber: ''), refused('validation_failed', 'file_number'));
    await expectLater(doctor.askForConsent(fileNumber: 'x' * 51), refused('validation_failed', 'file_number'));
    await expectLater(doctor.askForConsent(fileNumber: 'MDV-0000000001'), refused('invalid_file_number'));
    await expectLater(doctor.getAskedRequest(_nobody), refused('not_found'));

    // A new request takes the place of the one before.
    final replaced = await doctor.askForConsent(fileNumber: number);
    final sent = await doctor.askForConsent(fileNumber: ' ${number.substring(4, 8)} ${number.substring(8)}');
    expect(sent.expiresAt.difference(patient.now()).inMinutes, inInclusiveRange(14, 15));
    expect((await doctor.getAskedRequest(replaced.id)).status, RequestStatus.expired);
    await expectLater(patient.approveRequest(replaced.id), refused('request_expired'));
    await expectLater(patient.declineRequest(replaced.id), refused('request_expired'));
    final received = (await patient.listReceivedRequests()).single;
    expect((received.id, received.doctorName, received.organization), (sent.id, 'طبيب المثال', 'مستشفى المثال'));
    expect((await doctor.listAskedRequests()).single.status, RequestStatus.pending);

    // Someone else can do nothing with it.
    final stranger = await _patient(world);
    await expectLater(stranger.approveRequest(sent.id), refused('not_found'));
    await expectLater(stranger.declineRequest(sent.id), refused('not_found'));
    final (colleague, _) = await _doctor(world, hospital.id, name: 'طبيبة المثال');
    await expectLater(colleague.getAskedRequest(sent.id), refused('not_found'));

    // The same answer twice is one answer.
    await patient.approveRequest(sent.id);
    await patient.approveRequest(sent.id);
    await expectLater(patient.declineRequest(sent.id), refused('already_answered'));
    final opened = await doctor.getAskedRequest(sent.id);
    expect((opened.status, opened.patient?.name), (RequestStatus.approved, 'تجربة الاختبار المثال'));
    expect(opened.consentExpiresAt!.difference(patient.now()).inMinutes, inInclusiveRange(1438, 1440));
    expect(await patient.listReceivedRequests(), isEmpty);

    final declined = await doctor.askForConsent(fileNumber: number);
    await patient.declineRequest(declined.id);
    await patient.declineRequest(declined.id);
    await expectLater(patient.approveRequest(declined.id), refused('already_answered'));
    expect((await doctor.getAskedRequest(declined.id)).status, RequestStatus.declined);
    expect((await doctor.listAskedRequests()).single.id, sent.id);
    await expectLater(doctor.askForConsent(fileNumber: number), refused('too_many_requests'));

    // A number that nobody has looks like one whose owner does not answer.
    final unknown = await doctor.askForConsent(fileNumber: 'MDV-0000000000');
    expect((await doctor.getAskedRequest(unknown.id)).status, RequestStatus.pending);
  },

  'taking consent back': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    final (patient, stranger) = (await _patient(world), await _patient(world));
    await expectLater(doctor.listAllergies(_nobody), refused('record_closed'));
    final record = await _open(doctor, patient);
    await _open(doctor, patient);
    final consents = await patient.listGivenConsents();
    expect(consents.map((item) => item.status), [ConsentStatus.active, ConsentStatus.active]);
    await expectLater(stranger.revokeConsent(consents.first.id), refused('not_found'));
    await patient.revokeConsent(consents.first.id);
    await patient.revokeConsent(consents.first.id);
    expect((await patient.listGivenConsents()).map((item) => item.status), [
      ConsentStatus.revoked,
      ConsentStatus.revoked,
    ]);
    for (final call in <Future<void> Function()>[
      () => doctor.listAllergies(record),
      () => doctor.addAllergy(record, substance: ''),
      () => doctor.stateNoneKnown(record),
      () => doctor.withdrawAllergy(record, _nobody),
    ]) {
      await expectLater(call(), refused('record_closed'));
    }
    expect(await doctor.listAskedRequests(), isEmpty);

    // Whoever leaves the institution has no consent either.
    await _open(doctor, patient);
    await doctor.leaveOrganization(hospital.id);
    expect((await patient.listGivenConsents()).first.status, ConsentStatus.ended);
  },

  'a request of a doctor who does not work there any more': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    final patient = await _patient(world);
    final sent = await doctor.askForConsent(fileNumber: (await patient.getProfile()).fileNumber);
    await world.suspend(hospital.id);
    expect(await patient.listReceivedRequests(), isEmpty);
    await expectLater(patient.approveRequest(sent.id), refused('request_expired'));
    await world.reactivate(hospital.id);
    await doctor.leaveOrganization(hospital.id);
    await expectLater(patient.approveRequest(sent.id), refused('request_expired'));
  },

  'the own allergies': (world) async {
    final patient = await _patient(world);
    expect((await patient.listOwnAllergies()).status, AllergyStatus.notRecorded);
    final none = await patient.stateOwnNoneKnown();
    expect((await patient.listOwnAllergies()).status, AllergyStatus.noneKnown);
    await expectLater(patient.stateOwnNoneKnown(), refused('already_recorded'));

    await expectLater(patient.addOwnAllergy(substance: ''), refused('validation_failed', 'substance'));
    await expectLater(patient.addOwnAllergy(substance: 'ا', reaction: 'ب'), refused('validation_failed', 'reaction'));
    await expectLater(
      patient.addOwnAllergy(substance: '123', reaction: '456'),
      refused('validation_failed', 'substance'),
    );
    await expectLater(
      patient.addOwnAllergy(substance: 'ا' * 121, reaction: 'ا' * 301, replaces: 'x'),
      refused('validation_failed', 'replaces'),
    );
    final first = await patient.addOwnAllergy(substance: ' مادة  المثال ', reaction: 'طفح');
    final listed = await patient.listOwnAllergies();
    expect((listed.status, listed.noneKnown.length, listed.withdrawnTotal), (AllergyStatus.listed, 0, 1));
    expect(listed.allergies.single.canWithdraw, isTrue);
    await expectLater(patient.addOwnAllergy(substance: 'مادة المثال', reaction: 'طَفح'), refused('already_recorded'));
    await expectLater(patient.addOwnAllergy(substance: 'ماده المثال', reaction: 'طفح'), refused('already_recorded'));
    await patient.addOwnAllergy(substance: 'مادة المثال');
    await expectLater(patient.stateOwnNoneKnown(), refused('allergies_recorded'));
    await expectLater(patient.withdrawOwnAllergy(_nobody), refused('not_found'));

    // A correction is one step.
    await expectLater(patient.addOwnAllergy(substance: 'مادة المثال', replaces: first), refused('already_recorded'));
    expect((await patient.listOwnAllergies()).allergies, hasLength(2));
    final second = await patient.addOwnAllergy(substance: 'مادة المثال', reaction: 'حكة', replaces: first);
    await expectLater(patient.addOwnAllergy(substance: 'غبار الاختبار', replaces: first), refused('already_withdrawn'));
    await expectLater(patient.addOwnAllergy(substance: 'غبار الاختبار', replaces: _nobody), refused('not_found'));
    final words = await patient.withdrawOwnAllergy(second);
    expect(await patient.withdrawOwnAllergy(second), words);
    expect(await patient.withdrawOwnAllergy(none), isNot(words));
    expect((await patient.listOwnAllergies()).withdrawn, hasLength(3));
  },

  'more allergies than anyone has': (world) async {
    final patient = await _patient(world);
    for (var i = 0; i < 60; i++) {
      await patient.addOwnAllergy(substance: 'مادة رقم $i');
    }
    await expectLater(patient.addOwnAllergy(substance: 'مادة المثال'), refused('too_many_requests'));
    await expectLater(patient.stateOwnNoneKnown(), refused('too_many_requests'));
    await expectLater(patient.withdrawOwnAllergy(_nobody), refused('too_many_requests'));
    expect((await patient.listOwnAllergies()).allergies, hasLength(60));
  },

  'the allergies in the hands of a doctor': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    final (colleague, _) = await _doctor(world, hospital.id, name: 'طبيبة المثال');
    final patient = await _patient(world);
    final record = await _open(doctor, patient);
    await _open(colleague, patient);

    final statement = await doctor.stateNoneKnown(record);
    await expectLater(doctor.stateNoneKnown(record), refused('already_recorded'));
    await colleague.stateNoneKnown(record);
    expect((await colleague.listAllergies(record)).noneKnown.map((item) => item.canWithdraw), [true, false]);
    await doctor.withdrawAllergy(record, statement);
    await doctor.withdrawAllergy(record, statement);

    final own = await patient.addOwnAllergy(substance: 'غبار الاختبار', reaction: 'عطاس');
    await expectLater(doctor.addAllergy(record, substance: 'ا'), refused('validation_failed', 'substance'));
    final entry = await doctor.addAllergy(record, substance: 'مادة المثال');
    await expectLater(doctor.addAllergy(record, substance: 'مادة المثال'), refused('already_recorded'));
    await expectLater(doctor.stateNoneKnown(record), refused('allergies_recorded'));
    await expectLater(doctor.withdrawAllergy(record, own), refused('not_your_entry'));
    await expectLater(doctor.withdrawAllergy(record, _nobody), refused('not_found'));
    await expectLater(colleague.withdrawAllergy(record, entry), refused('not_your_entry'));
    await expectLater(patient.withdrawOwnAllergy(entry), refused('not_your_entry'));
    await expectLater(patient.addOwnAllergy(substance: 'مادة أخرى', replaces: entry), refused('not_your_entry'));
    await expectLater(doctor.addAllergy(record, substance: 'مادة أخرى', replaces: own), refused('not_your_entry'));
    await expectLater(doctor.addAllergy(record, substance: 'مادة أخرى', replaces: _nobody), refused('not_found'));
    final corrected = await doctor.addAllergy(record, substance: 'مادة المثال', reaction: 'طفح', replaces: entry);
    await expectLater(doctor.addAllergy(record, substance: 'مادة أخرى', replaces: entry), refused('already_withdrawn'));

    final seen = await doctor.listAllergies(record);
    expect(seen.allergies.map((item) => item.id), [corrected, own]);
    expect(seen.allergies.map((item) => item.canWithdraw), [true, false]);
    expect(seen.withdrawn.single.id, entry, reason: 'a statement that was wrong is only for the patient');
    expect((await patient.listOwnAllergies()).withdrawn, hasLength(3));

    // The patient sees every step.
    final page = await patient.listAccess();
    expect(page.next, isNull);
    expect(page.entries.first.doctorName, 'طبيب المثال');
    expect(page.entries.map((item) => item.action).toSet(), hasLength(4));
  },

  'more records than anyone reads': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    for (var i = 0; i < 60; i++) {
      await expectLater(doctor.listAllergies(_nobody), refused('record_closed'));
    }
    for (final call in <Future<void> Function()>[
      () => doctor.listAllergies(_nobody),
      () => doctor.addAllergy(_nobody, substance: 'مادة المثال'),
      () => doctor.stateNoneKnown(_nobody),
      () => doctor.withdrawAllergy(_nobody, _nobody),
    ]) {
      await expectLater(call(), refused('too_many_requests'));
    }
  },

  'a long list of who opened the record': (world) async {
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id);
    final patient = await _patient(world);
    expect((await patient.listAccess()).entries, isEmpty);
    final record = await _open(doctor, patient);
    for (var i = 0; i < 51; i++) {
      await doctor.listAllergies(record);
    }
    final first = await patient.listAccess();
    expect(first.entries, hasLength(50));
    final last = await patient.listAccess(before: first.next);
    expect((last.entries.length, last.next), (1, null));
    await expectLater(patient.listAccess(before: 'x'), refused('validation_failed', 'before'));
  },

  'nothing answers without the right session': (world) async {
    final (phone, staffPhone) = (world.phone(), world.phone());
    final patient = await _patient(world, phone);
    final hospital = await world.hospital();
    final (doctor, _) = await _doctor(world, hospital.id, phone: staffPhone);

    final account = <Future<Object?> Function(MedovaApi)>[
      (api) => api.listSessions(),
      (api) => api.endSession(_nobody),
      (api) => api.changePassword(current: password, password: 'another example'),
      (api) => api.startContact(channel: Channel.sms, to: phone, password: password),
      (api) => api.verifyContact(challengeId: _nobody, code: '000000'),
    ];
    final own = <Future<Object?> Function(MedovaApi)>[
      (api) => api.getProfile(),
      (api) => api.listReceivedRequests(),
      (api) => api.approveRequest(_nobody),
      (api) => api.declineRequest(_nobody),
      (api) => api.listGivenConsents(),
      (api) => api.revokeConsent(_nobody),
      (api) => api.listOwnAllergies(),
      (api) => api.addOwnAllergy(substance: 'مادة المثال'),
      (api) => api.stateOwnNoneKnown(),
      (api) => api.withdrawOwnAllergy(_nobody),
      (api) => api.listAccess(),
    ];
    final secondStep = <Future<Object?> Function(MedovaApi)>[
      (api) => api.setUpTwoFactor(),
      (api) => api.confirmTwoFactor(code: '000000'),
      (api) => api.verifyTwoFactor(code: '000000'),
    ];
    final work = <Future<Object?> Function(MedovaApi)>[
      (api) => api.listOwnOrganizations(),
      (api) => api.leaveOrganization(_nobody),
      (api) => api.getOrganization(),
      (api) => api.askForConsent(fileNumber: '1'),
      (api) => api.listAskedRequests(),
      (api) => api.getAskedRequest(_nobody),
      (api) => api.listAllergies(_nobody),
      (api) => api.addAllergy(_nobody, substance: 'مادة المثال'),
      (api) => api.stateNoneKnown(_nobody),
      (api) => api.withdrawAllergy(_nobody, _nobody),
    ];

    for (final (api, number, calls) in [
      (patient, phone, [...account, ...own]),
      (doctor, staffPhone, [...secondStep, ...work]),
    ]) {
      for (final call in calls) {
        final other = world.device(api.kind);
        await other.login(login: number, password: password);
        await other.chooseOrganization(hospital.id);
        await api.endSession((await api.listSessions()).first.id);
        await expectLater(call(other), refused('unauthenticated'));
      }
    }
    final signedOut = world.device(AccountKind.patient);
    await signedOut.login(login: phone, password: password);
    await patient.endSession((await patient.listSessions()).first.id);
    expect(await signedOut.logout(), isTrue, reason: 'it has ended before');

    final halfway = world.device(AccountKind.staff);
    await halfway.login(login: staffPhone, password: password);
    await halfway.chooseOrganization(hospital.id);
    for (final call in [...account, ...work]) {
      await expectLater(call(halfway), refused('two_factor_required'));
    }

    // The addresses of the other kind of account are not there.
    await patient.chooseOrganization(hospital.id);
    for (final call in [...secondStep, ...work]) {
      await expectLater(call(patient), refused('not_found'));
    }
    for (final call in own) {
      await expectLater(call(doctor), refused('not_found'));
    }
  },
};
