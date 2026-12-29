import 'package:web/web.dart' as web;

import 'session.dart';

/// The store for this platform.
SessionStore deviceSessionStore() => WebSessionStore();

/// The session ends with the tab, because a computer in a clinic is shared. Only the id of the device stays.
final class WebSessionStore implements SessionStore {
  static const _session = 'medova.session';
  static const _device = 'medova.device_id';

  @override
  Future<Session?> read() async => Session.decode(web.window.sessionStorage.getItem(_session));

  @override
  Future<void> write(Session session) async => web.window.sessionStorage.setItem(_session, session.encode());

  @override
  Future<void> clear() async => web.window.sessionStorage.removeItem(_session);

  @override
  Future<String> deviceId() async {
    final known = web.window.localStorage.getItem(_device);
    if (known != null) {
      return known;
    }
    final id = newDeviceId();
    web.window.localStorage.setItem(_device, id);
    return id;
  }
}
