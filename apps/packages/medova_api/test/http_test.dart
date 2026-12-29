@TestOn('vm')
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/medova_api.dart';

const _id = '01900000-0000-7000-8000-000000000001';

void main() {
  late HttpServer server;
  late List<HttpRequest> requests;
  late FutureOr<void> Function(HttpRequest) answer;

  setUp(() async {
    requests = [];
    server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    server.listen((request) async {
      requests.add(request);
      await answer(request);
    });
  });
  tearDown(() => server.close(force: true));

  Future<MedovaApi> api({Duration timeLimit = const Duration(seconds: 15), int? port}) async {
    final store = MemorySessionStore();
    await store.write(const Session(token: '$_id|example', kind: AccountKind.patient));
    final api = HttpMedovaApi(
      server: Uri.parse('http://127.0.0.1:${port ?? server.port}/'),
      kind: AccountKind.patient,
      store: store,
      timeLimit: timeLimit,
      pauses: const [Duration.zero],
    );
    await api.restore();
    return api;
  }

  void json(HttpRequest request, int status, Object body) => request.response
    ..statusCode = status
    ..headers.contentType = ContentType.json
    ..write(jsonEncode(body))
    ..close();

  test('sends the token, the language of the answer and the name of the application', () async {
    answer = (request) => json(request, 200, {'requests': <Object>[]});
    expect(await (await api()).listReceivedRequests(), isEmpty);
    final sent = requests.single;
    expect('${sent.uri}', '/api/v1/me/consent-requests');
    expect(sent.headers.value('authorization'), 'Bearer $_id|example');
    expect(sent.headers.value('accept'), 'application/json');
    expect(sent.headers.value('user-agent'), startsWith('Medova ('));
  });

  test('gives up a request at the time limit, also in the middle of an answer', () async {
    answer = (request) async {
      request.response
        ..headers.contentType = ContentType.json
        ..contentLength = 100
        ..write('{"requests":');
      await request.response.flush();
    };
    final watch = Stopwatch()..start();
    await expectLater(
      (await api(timeLimit: const Duration(milliseconds: 300))).listReceivedRequests(),
      throwsA(isA<OfflineFailure>()),
    );
    expect(watch.elapsed, lessThan(const Duration(seconds: 3)));
    expect(requests, hasLength(2));
  });

  test('does not follow a redirect with the token', () async {
    answer = (request) => request.response
      ..statusCode = 302
      ..headers.set('location', '/elsewhere')
      ..close();
    await expectLater((await api()).listReceivedRequests(), throwsA(isA<UnexpectedAnswer>()));
    expect(requests, hasLength(1));
  });

  test('a page of something in between is no answer of the server', () async {
    answer = (request) => request.response
      ..headers.contentType = ContentType.html
      ..write('<html></html>')
      ..close();
    await expectLater((await api()).listReceivedRequests(), throwsA(isA<UnexpectedAnswer>()));
  });

  test('a computer that does not answer at all has received nothing', () async {
    final closed = await ServerSocket.bind(InternetAddress.loopbackIPv4, 0);
    final port = closed.port;
    await closed.close();
    await expectLater(
      (await api(port: port)).addOwnAllergy(substance: 'مادة المثال'),
      throwsA(isA<OfflineFailure>().having((e) => e.mayHaveArrived, 'mayHaveArrived', isFalse)),
    );
  });

  test('a connection that breaks may have delivered the request', () async {
    answer = (request) async => (await request.response.detachSocket(writeHeaders: false)).destroy();
    await expectLater(
      (await api()).addOwnAllergy(substance: 'مادة المثال'),
      throwsA(isA<OfflineFailure>().having((e) => e.mayHaveArrived, 'mayHaveArrived', isTrue)),
    );
    expect(requests, hasLength(1));
  });

  test('goes to no other computer without https', () {
    for (final address in ['http://medova.example', 'http://192.168.1.2', 'ftp://localhost']) {
      expect(
        () => HttpMedovaApi(server: Uri.parse(address), kind: AccountKind.patient, store: MemorySessionStore()),
        throwsArgumentError,
        reason: address,
      );
    }
    HttpMedovaApi(server: Uri.parse('https://medova.example'), kind: AccountKind.patient, store: MemorySessionStore());
  });

  test('a name that only begins like this computer is another computer', () {
    expect(
      () => HttpMedovaApi(
        server: Uri.parse('http://127.example.com'),
        kind: AccountKind.patient,
        store: MemorySessionStore(),
      ),
      throwsArgumentError,
    );
  });
}
