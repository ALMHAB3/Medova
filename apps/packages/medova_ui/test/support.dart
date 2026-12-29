import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

const _picture = ValueKey('picture');

/// Shows it as in an application in Arabic, on a phone of this size.
Future<void> show(
  WidgetTester tester,
  Widget child, {
  double width = 390,
  double height = 844,
  double scale = 1,
}) async {
  tester.view.physicalSize = Size(width, height);
  tester.view.devicePixelRatio = 1;
  tester.platformDispatcher.textScaleFactorTestValue = scale;
  addTearDown(tester.view.reset);
  addTearDown(tester.platformDispatcher.clearAllTestValues);
  await tester.pumpWidget(
    RepaintBoundary(
      key: _picture,
      child: MaterialApp(
        theme: medovaTheme(),
        debugShowCheckedModeBanner: false,
        builder: (context, page) => Directionality(textDirection: TextDirection.rtl, child: page!),
        home: child,
      ),
    ),
  );
  await tester.pump(const Duration(milliseconds: 400));
}

/// On the ground of a screen, below each other, with the margin that a screen gives.
Widget onPage(List<Widget> children) => Scaffold(
  body: SingleChildScrollView(
    child: Padding(
      padding: const EdgeInsets.all(16),
      child: Column(crossAxisAlignment: CrossAxisAlignment.start, spacing: 16, children: children),
    ),
  ),
);

/// Relative luminance and contrast as WCAG 2 defines them.
double contrast(Color a, Color b) {
  final (one, two) = (a.computeLuminance() + .05, b.computeLuminance() + .05);
  return one > two ? one / two : two / one;
}

/// Every text that is too close to its ground, with its contrast.
///
/// The guideline of flutter_test guesses the two colours from the most common pixels in the area of the semantics node. With thin
/// letters, or an icon in the same node, it takes the edge of a letter for the letter. This one knows the colour of the text,
/// paints the page once more without its words, and takes the worst pixel where they were.
Future<List<String>> faintTexts(WidgetTester tester, {double least = 4.5}) async {
  final boundary = tester.renderObject<RenderRepaintBoundary>(find.byKey(_picture));
  final texts = [
    for (final element in find.byType(RichText).evaluate())
      if (element.renderObject! case final RenderParagraph paragraph
          when (paragraph.text.style?.color?.a ?? 0) > 0 && paragraph.text.toPlainText().trim().isNotEmpty)
        (paragraph, paragraph.text, paragraph.text.style!.color!),
  ];
  for (final (paragraph, text, _) in texts) {
    paragraph.text = TextSpan(
      text: text.toPlainText(),
      style: text.style!.copyWith(color: const Color(0x00000000)),
    );
  }
  await tester.pump();
  final (ByteData pixels, int width, int height) = (await tester.runAsync(() async {
    final image = await boundary.toImage();
    final data = (await image.toByteData(format: ui.ImageByteFormat.rawRgba))!;
    return (data, image.width, image.height);
  }))!;
  final faint = <String>[];
  for (final (paragraph, text, color) in texts) {
    final area = MatrixUtils.transformRect(
      paragraph.getTransformTo(boundary),
      Offset.zero & paragraph.size,
    ).intersect(Rect.fromLTWH(0, 0, width.toDouble(), height.toDouble()));
    var worst = 21.0;
    for (var y = area.top.ceil(); y < area.bottom.floor(); y++) {
      for (var x = area.left.ceil(); x < area.right.floor(); x++) {
        final at = (y * width + x) * 4;
        final ground = Color.fromARGB(255, pixels.getUint8(at), pixels.getUint8(at + 1), pixels.getUint8(at + 2));
        worst = math.min(worst, contrast(Color.alphaBlend(color, ground), ground));
      }
    }
    if (worst < least) {
      faint.add('${text.toPlainText()}: ${worst.toStringAsFixed(2)}');
    }
    paragraph.text = text;
  }
  await tester.pump();
  return faint;
}
