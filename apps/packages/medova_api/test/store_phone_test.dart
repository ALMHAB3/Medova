@TestOn('vm')
library;

import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/medova_api.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';
import 'package:shared_preferences_platform_interface/types.dart';

const _session = Session(token: 'example', kind: AccountKind.patient);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late Map<String, String> secure;
  late List<Map<Object?, Object?>> options;

  /// The ordinary preferences go with the application, the secure ones may stay.
  void install() => SharedPreferencesAsyncPlatform.instance = InMemorySharedPreferencesAsync.empty();

  setUp(() {
    secure = {};
    options = [];
    install();
    TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger.setMockMethodCallHandler(
      const MethodChannel('plugins.it_nomads.com/flutter_secure_storage'),
      (call) async {
        final arguments = call.arguments as Map<Object?, Object?>;
        options.add(arguments['options']! as Map<Object?, Object?>);
        final key = arguments['key'] as String?;
        switch (call.method) {
          case 'read':
            return secure[key];
          case 'write':
            secure[key!] = arguments['value']! as String;
          case 'delete':
            secure.remove(key);
          case 'deleteAll':
            secure.clear();
          default:
            fail(call.method);
        }
        return null;
      },
    );
  });

  test('the session and the id of the device are there at the next start', () async {
    final first = deviceSessionStore();
    await first.write(_session);
    final device = await first.deviceId();
    final next = deviceSessionStore();
    expect((await next.read())?.token, 'example');
    expect(await next.deviceId(), device);
    await next.clear();
    expect(await next.read(), isNull);
    expect(await next.deviceId(), device, reason: 'signing out leaves the device known');
  });

  test('the first start after an installation clears what the phone has kept', () async {
    final before = deviceSessionStore();
    await before.write(_session);
    final device = await before.deviceId();
    install();
    final after = deviceSessionStore();
    expect(await after.read(), isNull);
    expect(await after.deviceId(), isNot(device));
  });

  test('nothing but the mark of the installation is outside of the secure storage', () async {
    final store = deviceSessionStore();
    await store.write(_session);
    await store.deviceId();
    final open = await SharedPreferencesAsyncPlatform.instance!.getPreferences(
      const GetPreferencesParameters(filter: PreferencesFilters()),
      const SharedPreferencesOptions(),
    );
    expect(open, {'installed': true});
  });

  test('neither application is part of a backup of Android', () {
    var folder = Directory.current;
    while (!File('${folder.path}/patient/pubspec.yaml').existsSync()) {
      folder = folder.parent;
    }
    for (final app in ['patient', 'staff']) {
      final main = '${folder.path}/$app/android/app/src/main';
      final manifest = File('$main/AndroidManifest.xml').readAsStringSync();
      expect(manifest, contains('android:allowBackup="false"'));
      expect(manifest, contains('android:dataExtractionRules="@xml/data_extraction_rules"'));
      final rules = File('$main/res/xml/data_extraction_rules.xml').readAsStringSync();
      expect(RegExp('<exclude domain="(root|sharedpref)"').allMatches(rules).length, greaterThanOrEqualTo(4));
    }
  });
}
