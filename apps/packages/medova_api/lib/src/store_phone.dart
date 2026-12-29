import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'session.dart';

/// The store for this platform.
SessionStore deviceSessionStore() => PhoneSessionStore();

/// The Keystore of Android and the Keychain of iOS.
///
/// Both applications exclude all their files from backups (AndroidManifest.xml), and the entry of iOS stays on this device.
/// iOS keeps the Keychain when an application is deleted. So the first start after an installation, which the ordinary
/// preferences show because they are deleted with the application, clears it.
final class PhoneSessionStore implements SessionStore {
  PhoneSessionStore({
    this._storage = const FlutterSecureStorage(
      iOptions: IOSOptions(accessibility: KeychainAccessibility.first_unlock_this_device),
    ),
  });

  static const _session = 'session';
  static const _device = 'device_id';
  static const _installed = 'installed';

  final FlutterSecureStorage _storage;
  late final Future<void> _ready = _clearAfterInstallation();

  Future<void> _clearAfterInstallation() async {
    final preferences = SharedPreferencesAsync();
    if (await preferences.getBool(_installed) ?? false) {
      return;
    }
    await _storage.deleteAll();
    await preferences.setBool(_installed, true);
  }

  @override
  Future<Session?> read() async {
    await _ready;
    return Session.decode(await _storage.read(key: _session));
  }

  @override
  Future<void> write(Session session) async {
    await _ready;
    await _storage.write(key: _session, value: session.encode());
  }

  @override
  Future<void> clear() async {
    await _ready;
    await _storage.delete(key: _session);
  }

  @override
  Future<String> deviceId() async {
    await _ready;
    final known = await _storage.read(key: _device);
    if (known != null) {
      return known;
    }
    final id = newDeviceId();
    await _storage.write(key: _device, value: id);
    return id;
  }
}
