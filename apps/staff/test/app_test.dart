import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:medova_staff/app.dart';

void main() {
  for (final (width, scale) in [
    for (final width in [320.0, 390.0, 1280.0])
      for (final scale in [1.0, 2.0]) (width, scale),
  ]) {
    testWidgets('starts in Arabic, from right to left, at $width wide and text x$scale', (tester) async {
      tester.view.physicalSize = Size(width, 700);
      tester.view.devicePixelRatio = 1;
      tester.platformDispatcher.textScaleFactorTestValue = scale;
      addTearDown(tester.view.reset);
      addTearDown(tester.platformDispatcher.clearAllTestValues);
      await tester.pumpWidget(const StaffApp());
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      final title = find.text('أهلًا بك في مدوفا');
      expect(title, findsOne);
      expect(Directionality.of(tester.element(title)), TextDirection.rtl);
      expect(Localizations.localeOf(tester.element(title)).languageCode, 'ar');
    });
  }
}
