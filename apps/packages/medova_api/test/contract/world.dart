import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:dio/io.dart';
import 'package:medova_api/src/transport.dart';
import 'package:medova_api/testing.dart';

import '../openapi.dart';

const password = 'example password';

/// The authenticator of each person shows one code for 30 seconds, and the server takes each code once.
String codeNow(MedovaApi api, String url) => authenticatorCode(url, api.now());
String codeNext(MedovaApi api, String url) => authenticatorCode(url, api.now().add(const Duration(seconds: 30)));

/// A server and what lies outside of the applications. Everything a scenario does with it, it can do with the other too.
abstract class World {
  World(this._people);

  /// The same in both worlds, so that the same names and numbers are written and refused.
  final int _people;
  int _next = 0;
  int _devices = 0;
  final transcript = Transcript();

  /// A mobile number that nobody has used.
  String phone() => '091${'${(_people + _next++) % 10000000}'.padLeft(7, '0')}';

  Transport newLine(int device);

  /// The application on a new device.
  MedovaApi device(AccountKind kind) => _Device(Recorder(newLine(_devices++), transcript), kind);

  /// The latest code sent there that was not read yet.
  Future<String> codeFor(String to);
  Future<String> invitationFor(String phone);

  /// A hospital without branches, and its manager, who has an invitation.
  Future<({String id, String manager})> hospital();
  Future<void> addStaff(String organization, String phone, String name, {String role = 'doctor'});
  Future<void> suspend(String organization);
  Future<void> reactivate(String organization);
}

final class _Device extends MedovaApi {
  _Device(Transport line, AccountKind kind)
    : super(transport: line, kind: kind, store: MemorySessionStore(), pauses: const []);
}

final class FakeWorld extends World {
  FakeWorld(super._people);

  final server = FakeMedovaServer();

  @override
  Transport newLine(int device) => _Ticking(server);

  @override
  Future<String> codeFor(String to) async => server.codeFor(to);

  @override
  Future<String> invitationFor(String phone) async => server.invitationFor(phone);

  @override
  Future<({String id, String manager})> hospital() async {
    final (id, manager) = (server.addOrganization(), phone());
    server.addStaff(organization: id, phone: manager, fullName: 'مدير المثال', role: 'manager');
    return (id: id, manager: manager);
  }

  @override
  Future<void> addStaff(String organization, String phone, String name, {String role = 'doctor'}) async =>
      server.addStaff(organization: organization, phone: phone, fullName: name, role: role);

  @override
  Future<void> suspend(String organization) async => server.suspend(organization);

  @override
  Future<void> reactivate(String organization) async => server.suspend(organization, suspended: false);
}

/// Time passes between two requests.
final class _Ticking implements Transport {
  _Ticking(this._server) : _line = FakeLine(_server);

  final FakeMedovaServer _server;
  final FakeLine _line;

  @override
  Future<WireResponse> send(WireRequest request, {required Future<void> abort}) {
    _server.advance(const Duration(milliseconds: 100));
    return _line.send(request, abort: abort);
  }
}

/// The real server on this computer, started by tool/contract.sh.
final class RealWorld extends World {
  RealWorld(super._people, this._office);

  final Office _office;

  @override
  Transport newLine(int device) => _office.line();

  final _read = <String>{};

  Future<String> _message(String to, RegExp wanted) async {
    final deadline = DateTime.now().add(const Duration(seconds: 20)); // Some are sent by the queue.
    while (DateTime.now().isBefore(deadline)) {
      final file = File(_office.messages);
      for (final line in (file.existsSync() ? file.readAsLinesSync() : const <String>[]).reversed) {
        final match = line.contains(' $to ') ? wanted.firstMatch(line) : null;
        if (match != null && _read.add(line)) {
          return match[1]!;
        }
        if (match != null) {
          break; // Only older ones follow.
        }
      }
      await Future<void>.delayed(const Duration(milliseconds: 100));
    }
    throw StateError('No message has arrived. Is the queue worker running?');
  }

  static String _written(String to) => to.contains('@') ? to : '+218${to.substring(1)}';

  @override
  Future<String> codeFor(String to) => _message(_written(to), RegExp(r' code (\d{6})$'));

  @override
  Future<String> invitationFor(String phone) => _message(_written(phone), RegExp(r' invitation ([0-9A-Z-]+):'));

  @override
  Future<({String id, String manager})> hospital() async {
    final manager = phone();
    final answer = await _office.ask('POST', '/admin/organizations', {
      'name': 'مستشفى المثال',
      'type': 'hospital',
      'city': 'مدينة المثال',
      'manager_phone': manager,
      'manager_name': 'مدير المثال',
      'confirm_duplicate': true,
      'contract': {
        'reference': 'EXAMPLE-$manager',
        'signed_on': '2026-01-10',
        'starts_on': '2026-02-01',
        'ends_on': null,
      },
      'rates': {'consultation': 1111},
    });
    return (id: answer['id'] as String, manager: manager);
  }

  @override
  Future<void> addStaff(String organization, String phone, String name, {String role = 'doctor'}) => _office.ask(
    'POST',
    '/admin/organizations/$organization/staff',
    {'phone': phone, 'full_name': name, 'role': role},
  );

  @override
  Future<void> suspend(String organization) =>
      _office.ask('POST', '/admin/organizations/$organization/suspend', {'reason': 'contract_breach'});

  @override
  Future<void> reactivate(String organization) => _office.ask('POST', '/admin/organizations/$organization/reactivate');
}

/// The administrator of the real server.
final class Office {
  Office({required this.server, required this.messages, required this.phone, required this.password});

  final Uri server;

  /// Where the server writes what it would send.
  final String messages, phone, password;
  late final Transport _line = line();
  late final MedovaApi _administrator = _Device(_line, AccountKind.staff);

  Future<void> open() async {
    await _administrator.login(login: phone, password: password);
    await _administrator.confirmTwoFactor(code: codeNow(_administrator, await _administrator.setUpTwoFactor()));
  }

  Future<Map<String, dynamic>> ask(String method, String path, [Object? body]) async {
    final answer = await _line.send(
      WireRequest(
        method,
        path,
        headers: {
          'accept': 'application/json',
          'content-type': 'application/json',
          'authorization': 'Bearer ${_administrator.session.value!.token}',
        },
        body: body == null ? null : jsonEncode(body),
      ),
      abort: Future.delayed(const Duration(seconds: 30)),
    );
    if (answer.status >= 300) {
      throw StateError('$method $path: ${answer.status} ${answer.body}');
    }
    return answer.body.isEmpty ? {} : jsonDecode(answer.body) as Map<String, dynamic>;
  }

  static final _addresses = Random();

  /// From an address of its own, because the server counts the tries of each. Linux has all of 127.0.0.0/8.
  Transport line() {
    final from = '127.${1 + _addresses.nextInt(254)}.${_addresses.nextInt(256)}.${1 + _addresses.nextInt(254)}';
    return HttpTransport(
      server,
      adapter: IOHttpClientAdapter(
        createHttpClient: () =>
            HttpClient()
              ..connectionFactory = (uri, _, _) => Socket.startConnect(uri.host, uri.port, sourceAddress: from),
      ),
    );
  }
}

/// What went to and fro, without what differs from one time to the next.
final class Transcript {
  final lines = <String>[];

  /// The operation, and the code of the refusal or null.
  final seen = <(String, String?)>{};
  final faults = <String>[];
  final _names = <String, String>{};

  void add(WireRequest request, WireResponse answer) {
    final operation = openApi.operationFor(request.method, request.path);
    faults.addAll(
      openApi.exchangeFaults(
        method: request.method,
        path: request.path,
        request: request.body,
        status: answer.status,
        answer: answer.body,
      ),
    );
    final body = answer.body.isEmpty ? null : jsonDecode(answer.body);
    seen.add((
      operation.id,
      switch (body) {
        {'error': {'code': final String code}} => code,
        _ => null,
      },
    ));
    final time = parseHttpDate(answer.headers['date'] ?? '');
    if (time == null) {
      faults.add('${operation.id}: no time');
    }
    final wait = int.tryParse(answer.headers['retry-after'] ?? '');
    lines.add(
      '${request.method} ${_plain(request.path)} ${answer.status} '
      '${wait == null ? '' : 'wait ${(wait / 60).ceil()}m '}${jsonEncode(_shown(body, time ?? DateTime(0)))}',
    );
  }

  Object? _shown(Object? value, DateTime now) => switch (value) {
    final Map<String, dynamic> map => {
      // The order of the keys means nothing.
      for (final key in map.keys.toList()..sort())
        key: switch (key) {
          'token' when map[key] is String => 'a token',
          'recovery_codes' => (map[key] as List).length,
          'otpauth_url' => (map[key] as String).replaceFirst(RegExp('secret=[A-Z2-7]{32}'), 'secret'),
          'device' => (map[key] as String).replaceFirst(RegExp(r'\(.*\)'), ''),
          _ => _shown(map[key], now),
        },
    },
    final List<dynamic> list => [for (final item in list) _shown(item, now)],
    final String text when RegExp(r'^\d{4}-\d\d-\d\dT').hasMatch(text) =>
      '${(DateTime.parse(text).difference(now).inSeconds / 300).round() * 5}m',
    final String text => _plain(text),
    _ => value,
  };

  String _plain(String text) => text.replaceAllMapped(
    RegExp(r'[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}|MDV-\d{10}'),
    (match) => _names.putIfAbsent(match[0]!, () => '#${_names.length}'),
  );
}

final class Recorder implements Transport {
  Recorder(this._line, this._transcript);

  final Transport _line;
  final Transcript _transcript;

  @override
  Future<WireResponse> send(WireRequest request, {required Future<void> abort}) async {
    final answer = await _line.send(request, abort: abort);
    _transcript.add(request, answer);
    return answer;
  }
}
