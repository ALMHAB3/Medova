@TestOn('vm')
library;

import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:medova_api/testing.dart' show FakeMedovaApi;

import 'contract/scenarios.dart';
import 'contract/world.dart';
import 'openapi.dart';

const _server = String.fromEnvironment('server');

/// The same scenarios against the fake and, with tool/contract.sh, against the real server. The answers of the two are
/// compared word by word, so [FakeMedovaApi] cannot drift from what the server does.
void main() {
  final office = _server.isEmpty
      ? null
      : Office(
          server: Uri.parse(_server),
          messages: const String.fromEnvironment('messages'),
          phone: const String.fromEnvironment('phone'),
          password: const String.fromEnvironment('password'),
        );
  final people = Random().nextInt(9000000);
  final seen = <(String, String?)>{};

  setUpAll(() async => office?.open());

  for (final (index, MapEntry(key: name, value: scenario)) in scenarios.entries.indexed) {
    group(name, () {
      late FakeWorld fake;
      final numbers = people + index * 20;

      test('with the fake', () async {
        fake = FakeWorld(numbers);
        await scenario(fake);
        expect(fake.transcript.faults, isEmpty);
        seen.addAll(fake.transcript.seen);
      });

      test('with the real server, which answers the same', () async {
        final real = RealWorld(numbers, office!);
        await scenario(real);
        expect(real.transcript.faults, isEmpty);
        final (wanted, got) = (real.transcript.lines, fake.transcript.lines);
        for (var i = 0; i < wanted.length && i < got.length; i++) {
          expect(
            got[i],
            wanted[i],
            reason: 'exchange ${i + 1}: this is the answer of the fake, and expected is that of the server',
          );
        }
        expect(got.length, wanted.length);
      }, skip: office == null ? 'tool/contract.sh runs it' : false);
    });
  }

  test('the scenarios reach every answer of every address in use', () {
    final described = {
      for (final operation in openApi.operations.where((operation) => operation.isUsed)) ...[
        (operation.id, null),
        for (final MapEntry(key: status, value: response) in operation.responses.entries)
          if (status >= 400)
            for (final example in Operation.examplesOf(response).values)
              (operation.id, ((example! as JsonMap)['error'] as JsonMap)['code'] as String),
      ],
    };
    bool isBeyondReach((String, String?) item) => switch (item) {
      // The client asks nothing of an institution before one is chosen.
      (_, 'organization_required') => true,
      // The server itself is in trouble.
      (_, 'delivery_failed' || 'unavailable') => true,
      // A hundred of them, at sixty an hour. fake_test.dart moves the clock.
      (_, 'too_many_allergies') => true,
      // Only for an account that is neither of the two kinds, and for a password that is no text.
      ('logout', 'not_found') || ('setUpTwoFactor', 'validation_failed') => true,
      _ => false,
    };
    final missing = described.difference(seen);
    expect(missing.where((item) => !isBeyondReach(item)), isEmpty);
  });
}
