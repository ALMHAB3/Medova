import 'dart:convert';
import 'dart:math';

/// Patients and staff have separate accounts, even if they are one person. Each application is for one of them.
enum AccountKind { patient, staff }

/// What a member of staff must do before anything else: link an authenticator, or type its code.
enum TwoFactorStep { setup, verify }

/// Who is signed in on this device.
final class Session {
  const Session({required this.token, required this.kind, this.twoFactor, this.organizationId});

  final String token;
  final AccountKind kind;

  /// Null once the second step is passed, and for patients.
  final TwoFactorStep? twoFactor;

  /// Where the member of staff works now.
  final String? organizationId;

  Session passed() => Session(token: token, kind: kind, organizationId: organizationId);

  Session inOrganization(String? id) => Session(token: token, kind: kind, twoFactor: twoFactor, organizationId: id);

  String encode() =>
      jsonEncode({'token': token, 'kind': kind.name, 'two_factor': twoFactor?.name, 'organization_id': organizationId});

  /// Null for something that this version cannot read. Then the person signs in again.
  static Session? decode(String? text) {
    try {
      final saved = jsonDecode(text ?? 'null');
      if (saved case {'token': final String token, 'kind': final String kind}) {
        final step = saved['two_factor'] as String?;
        return Session(
          token: token,
          kind: AccountKind.values.byName(kind),
          twoFactor: step == null ? null : TwoFactorStep.values.byName(step),
          organizationId: saved['organization_id'] as String?,
        );
      }
    } on Object {
      // Below.
    }
    return null;
  }
}

/// Keeps the session, and the id that this device gives itself. Nothing else is ever kept.
abstract interface class SessionStore {
  Future<Session?> read();

  Future<void> write(Session session);

  Future<void> clear();

  /// Made once on this device. It says nothing about the person, and stays when they sign out.
  Future<String> deviceId();
}

/// Forgets everything when the application ends.
final class MemorySessionStore implements SessionStore {
  MemorySessionStore({String? deviceId}) : _deviceId = deviceId ?? newDeviceId();

  final String _deviceId;
  Session? _session;

  @override
  Future<Session?> read() async => _session;

  @override
  Future<void> write(Session session) async => _session = session;

  @override
  Future<void> clear() async => _session = null;

  @override
  Future<String> deviceId() async => _deviceId;
}

/// A random UUID, version 4.
String newDeviceId() {
  final random = Random.secure();
  final bytes = List.generate(16, (_) => random.nextInt(256));
  bytes[6] = bytes[6] & 0x0F | 0x40;
  bytes[8] = bytes[8] & 0x3F | 0x80;
  final hex = [for (final byte in bytes) byte.toRadixString(16).padLeft(2, '0')].join();
  return '${hex.substring(0, 8)}-${hex.substring(8, 12)}-${hex.substring(12, 16)}-${hex.substring(16, 20)}-${hex.substring(20)}';
}
