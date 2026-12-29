import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:medova_ui/medova_ui.dart';

/// The real font, because the test font is wider than any other and has no Arabic.
Future<void> testExecutable(FutureOr<void> Function() testMain) async {
  TestWidgetsFlutterBinding.ensureInitialized();
  final font = FontLoader(MedovaText.fontFamily);
  for (final weight in ['Regular', 'SemiBold']) {
    font.addFont(File('fonts/IBMPlexSansArabic-$weight.ttf').readAsBytes().then(ByteData.sublistView));
  }
  await font.load();
  await testMain();
}
