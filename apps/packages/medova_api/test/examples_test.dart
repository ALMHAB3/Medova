import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/medova_api.dart';
import 'package:medova_api/src/transport.dart';

import 'openapi.dart';

const _id = '01900000-0000-7000-8000-000000000001';

/// Every address that the applications use, and the method for it.
final Map<String, Future<Object?> Function(MedovaApi)> calls = {
  'register': (api) => api.register(
    firstName: 'تجربة',
    fatherName: 'الاختبار',
    familyName: 'المثال',
    birthDate: '1990-05-31',
    sex: Sex.female,
    phone: '0910000001',
    username: 'test_user',
    password: 'example password',
    channel: Channel.sms,
  ),
  'verifyRegistration': (api) => api.verifyRegistration(challengeId: _id, code: '000000'),
  'login': (api) => api.login(login: '0910000001', password: 'example password'),
  'startRecovery': (api) => api.startRecovery(login: '0910000001'),
  'completeRecovery': (api) => api.completeRecovery(challengeId: _id, code: '000000', password: 'example password'),
  'acceptInvitation': (api) => api.acceptInvitation(token: '0000-0000', password: 'example password'),
  'logout': (api) => api.logout(),
  'listSessions': (api) => api.listSessions(),
  'endSession': (api) => api.endSession(_id),
  'changePassword': (api) => api.changePassword(current: 'example password', password: 'another example'),
  'startContact': (api) =>
      api.startContact(channel: Channel.email, to: 'new@example.com', password: 'example password'),
  'verifyContact': (api) => api.verifyContact(challengeId: _id, code: '000000'),
  'setUpTwoFactor': (api) => api.setUpTwoFactor(),
  'confirmTwoFactor': (api) => api.confirmTwoFactor(code: '000000'),
  'verifyTwoFactor': (api) => api.verifyTwoFactor(code: '000000'),
  'listOwnOrganizations': (api) => api.listOwnOrganizations(),
  'leaveOrganization': (api) => api.leaveOrganization(_id),
  'getProfile': (api) => api.getProfile(),
  'listReceivedRequests': (api) => api.listReceivedRequests(),
  'approveRequest': (api) => api.approveRequest(_id),
  'declineRequest': (api) => api.declineRequest(_id),
  'listGivenConsents': (api) => api.listGivenConsents(),
  'revokeConsent': (api) => api.revokeConsent(_id),
  'listOwnAllergies': (api) => api.listOwnAllergies(),
  'addOwnAllergy': (api) => api.addOwnAllergy(substance: 'غبار الاختبار', reaction: 'عطاس', replaces: _id),
  'stateOwnNoneKnown': (api) => api.stateOwnNoneKnown(),
  'withdrawOwnAllergy': (api) => api.withdrawOwnAllergy(_id),
  'listAccess': (api) => api.listAccess(before: _id),
  'getOrganization': (api) => api.getOrganization(),
  'askForConsent': (api) => api.askForConsent(fileNumber: 'MDV-0000000000'),
  'listAskedRequests': (api) => api.listAskedRequests(),
  'getAskedRequest': (api) => api.getAskedRequest(_id),
  'listAllergies': (api) => api.listAllergies(_id),
  'addAllergy': (api) => api.addAllergy(_id, substance: 'غبار الاختبار'),
  'stateNoneKnown': (api) => api.stateNoneKnown(_id),
  'withdrawAllergy': (api) => api.withdrawAllergy(_id, _id),
};

final class _Canned implements Transport {
  _Canned(this.answer);

  final WireResponse answer;
  final List<WireRequest> requests = [];

  @override
  Future<WireResponse> send(WireRequest request, {required Future<void> abort}) async {
    requests.add(request);
    return answer;
  }
}

final class _Api extends MedovaApi {
  _Api({required super.transport, required super.kind, required super.store}) : super(pauses: const []);
}

Future<(MedovaApi, _Canned)> _with(
  int status,
  Object? answer, {
  required bool signedIn,
  required AccountKind kind,
}) async {
  final transport = _Canned(WireResponse(status, body: answer == null ? '' : jsonEncode(answer)));
  final store = MemorySessionStore();
  if (signedIn) {
    await store.write(Session(token: '$_id|example', kind: kind, organizationId: _id));
  }
  final api = _Api(transport: transport, kind: kind, store: store);
  await api.restore();
  return (api, transport);
}

void main() {
  final used = openApi.operations.where((operation) => operation.isUsed).toList();

  test('there is one method for every address in use, and none for another', () {
    expect(calls.keys.toSet(), used.map((operation) => operation.id).toSet());
  });

  for (final operation in used) {
    group(operation.id, () {
      for (final MapEntry(key: status, value: response) in operation.responses.entries) {
        final examples = Operation.examplesOf(response);
        for (final MapEntry(key: name, value: example) in (examples.isEmpty ? {'empty': null} : examples).entries) {
          test('reads $status $name', () async {
            final isStaff = switch (example) {
              {'two_factor': _} => true,
              _ => jsonEncode(operation.definition['security']).contains('staff'),
            };
            final (api, transport) = await _with(
              status,
              example,
              signedIn: operation.needsToken,
              kind: isStaff ? AccountKind.staff : AccountKind.patient,
            );
            if (operation.id == 'logout') {
              expect(await api.logout(), status < 402);
            } else if (status < 400) {
              await calls[operation.id]!(api);
            } else {
              final error = (example! as Map<String, dynamic>)['error'] as Map<String, dynamic>;
              await expectLater(
                calls[operation.id]!(api),
                throwsA(
                  isA<ApiFailure>()
                      .having((e) => e.code, 'code', error['code'])
                      .having((e) => e.message, 'message', error['message'])
                      .having((e) => e.status, 'status', status)
                      .having((e) => e.fields, 'fields', error['fields'] ?? isEmpty),
                ),
              );
            }

            final request = transport.requests.single;
            expect(operation.fits(request.method, request.path), isTrue, reason: '${request.method} ${request.path}');
            expect(request.headers.containsKey('authorization'), operation.needsToken);
            expect(request.headers.containsKey('x-organization-id'), operation.needsOrganization);
            if (operation.requestSchema case final schema?) {
              expect(openApi.faults(jsonDecode(request.body!), schema), isEmpty);
            } else {
              expect(request.body, isNull);
            }
          });
        }
      }
    });
  }

  Future<T> read<T>(String id, String example, Future<T> Function(MedovaApi) call) async {
    final operation = openApi.operations.firstWhere((item) => item.id == id);
    final (status, response) = operation.responses.entries
        .map((item) => (item.key, item.value))
        .firstWhere((item) => item.$1 < 300);
    final (api, _) = await _with(
      status,
      Operation.examplesOf(response)[example],
      signedIn: true,
      kind: AccountKind.staff,
    );
    return call(api);
  }

  test('an allergy, a statement that none is known, and nothing recorded are three things', () async {
    final listed = await read('listOwnAllergies', 'listed', (api) => api.listOwnAllergies());
    expect(listed.status, AllergyStatus.listed);
    expect(listed.allergies.last.substance, 'مادة المثال');
    expect(listed.allergies.last.reaction, 'طفح');
    expect(listed.allergies.first.source, RecordSource.doctor);
    expect(listed.allergies.first.organization, 'مستشفى المثال');
    expect(listed.withdrawnTotal, 2);
    expect(listed.withdrawn.first.withdrawnAt, DateTime.utc(2026, 12, 1, 8, 30));
    expect(listed.withdrawn.last.substance, isNull);

    final none = await read('listAllergies', 'none_known', (api) => api.listAllergies(_id));
    expect((none.status, none.noneKnown.length), (AllergyStatus.noneKnown, 1));
    final nothing = await read('listAllergies', 'not_recorded', (api) => api.listAllergies(_id));
    expect((nothing.status, nothing.noneKnown.length), (AllergyStatus.notRecorded, 0));
  });

  test('a list of allergies that is cut short or contradicts itself is no answer', () async {
    for (final answer in [
      {'status': 'not_recorded', 'allergies': <Object>[], 'none_known': <Object>[], 'withdrawn_total': 0},
      {
        'status': 'listed',
        'allergies': <Object>[],
        'none_known': <Object>[],
        'withdrawn_total': 0,
        'withdrawn': <Object>[],
      },
      {
        'status': 'new',
        'allergies': <Object>[],
        'none_known': <Object>[],
        'withdrawn_total': 0,
        'withdrawn': <Object>[],
      },
      <String, Object>{},
    ]) {
      final (api, _) = await _with(200, answer, signedIn: true, kind: AccountKind.patient);
      await expectLater(api.listOwnAllergies(), throwsA(isA<UnexpectedAnswer>()));
    }
  });

  test('the other answers are read as they are', () async {
    final request = await read('getAskedRequest', 'approved', (api) => api.getAskedRequest(_id));
    expect((request.status, request.patient?.name), (RequestStatus.approved, 'تجربة الاختبار المثال'));
    expect(request.consentExpiresAt, DateTime.utc(2026, 12, 2, 10, 5));
    final revoked = await read('getAskedRequest', 'revoked', (api) => api.getAskedRequest(_id));
    expect((revoked.status, revoked.patient), (RequestStatus.approved, null));
    final consents = await read('listGivenConsents', 'two', (api) => api.listGivenConsents());
    expect(consents.map((item) => item.status), [ConsentStatus.active, ConsentStatus.revoked]);
    final profile = await read('getProfile', 'patient', (api) => api.getProfile());
    expect((profile.phone.verified, profile.email?.verified), (true, false));
    final places = await read('listOwnOrganizations', 'one', (api) => api.listOwnOrganizations());
    expect((places.single.roles.single.role, places.single.type), (StaffRole.doctor, OrganizationType.hospital));
    final sessions = await read('listSessions', 'two', (api) => api.listSessions());
    expect(sessions.map((item) => item.current), [true, false]);
    final log = await read('listAccess', 'more', (api) => api.listAccess());
    expect(log.next, isNotNull);
  });

  test('a staff sign-in without the second step is no answer', () async {
    final (api, _) = await _with(200, {'token': '$_id|example'}, signedIn: false, kind: AccountKind.staff);
    await expectLater(api.login(login: 'a', password: 'b'), throwsA(isA<UnexpectedAnswer>()));
    expect(api.session.value, isNull);
  });
}
