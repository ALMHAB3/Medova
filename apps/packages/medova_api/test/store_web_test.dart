@TestOn('browser')
library;

import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/medova_api.dart';
import 'package:web/web.dart' as web;

void main() {
  setUp(() {
    web.window.sessionStorage.clear();
    web.window.localStorage.clear();
  });

  test('the session is kept for the tab alone, and only the id of the device stays', () async {
    final store = deviceSessionStore();
    await store.write(const Session(token: 'example', kind: AccountKind.staff));
    final device = await store.deviceId();
    expect((await deviceSessionStore().read())?.token, 'example');
    expect(await deviceSessionStore().deviceId(), device);

    expect(web.window.localStorage.length, 1);
    expect(web.window.localStorage.getItem(web.window.localStorage.key(0)!), device);

    await store.clear();
    expect(web.window.sessionStorage.length, 0);
    expect(await store.deviceId(), device);
  });
}
