import 'dart:io';

import 'package:flutter_test/flutter_test.dart';

import 'samples.dart';
import 'support.dart';

void main() {
  test('every component has a sample', () {
    final components = {
      for (final file in Directory('lib/src').listSync().whereType<File>())
        if (!file.path.endsWith('.g.dart') && !file.path.endsWith('pressable.dart'))
          for (final match in RegExp(
            r'^class ((?:Medova|Ltr)\w+)(?:<\w+>)? extends (?:Stateless|Stateful)Widget',
            multiLine: true,
          ).allMatches(file.readAsStringSync()))
            match[1]!,
    };
    // The page has tests of its own. An icon or a drawing says nothing and cannot be pressed.
    expect(
      samples.keys.toSet(),
      components.difference({'MedovaPage', 'MedovaIcon', 'MedovaDuoIcon', 'MedovaDrawing', 'MedovaHospital'}),
    );
  });

  for (final MapEntry(key: name, value: widgets) in samples.entries) {
    for (final (width, scale) in [(390.0, 1.0), (320.0, 1.0), (320.0, 2.0)]) {
      testWidgets('$name at $width wide and text x$scale: fits, reads, can be pressed', (tester) async {
        final semantics = tester.ensureSemantics();
        await show(tester, onPage(widgets), width: width, scale: scale);
        expect(tester.takeException(), isNull);
        await expectLater(tester, meetsGuideline(androidTapTargetGuideline));
        await expectLater(tester, meetsGuideline(labeledTapTargetGuideline));
        expect(await faintTexts(tester), isEmpty);
        semantics.dispose();
      });
    }
  }
}
