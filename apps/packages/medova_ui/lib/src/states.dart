import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'drawings.g.dart';
import 'strings.dart';
import 'tokens.dart';

/// A screen with nothing to list, or one that says how something ended: a drawing, what it is, and what comes next. The next step
/// itself is a button in the page's footer.
class MedovaState extends StatelessWidget {
  const MedovaState({super.key, required this.drawing, required this.title, this.text, this.tint = MedovaTint.violet});

  final Drawing drawing;
  final String title;
  final String? text;
  final MedovaTint tint;

  // Left, top, size and colour of the dots around the circle of 176.
  static const _dots = [
    (8.0, 30.0, 14.0, 0xFFF2B84B),
    (150.0, 18.0, 10.0, 0xFFE4759C),
    (164.0, 120.0, 12.0, 0xFF8672DA),
    (-2.0, 118.0, 9.0, 0xFF5FB6D6),
    (34.0, 2.0, 7.0, 0xFFE8785F),
    (128.0, 164.0, 8.0, 0xFF48A06F),
  ];

  @override
  Widget build(BuildContext context) => Column(
    mainAxisSize: MainAxisSize.min,
    children: [
      Container(
        width: 176,
        height: 176,
        margin: const EdgeInsets.only(bottom: 24),
        decoration: BoxDecoration(color: tint.surface, shape: BoxShape.circle),
        child: Stack(
          alignment: Alignment.center,
          clipBehavior: Clip.none,
          children: [
            for (final (left, top, size, color) in _dots)
              Positioned(
                left: left,
                top: top,
                child: Container(
                  width: size,
                  height: size,
                  decoration: BoxDecoration(color: Color(color), shape: BoxShape.circle),
                ),
              ),
            MedovaDrawing(drawing, size: 116),
          ],
        ),
      ),
      Semantics(
        header: true,
        child: Text(title, textAlign: TextAlign.center, style: MedovaText.title),
      ),
      if (text != null)
        Padding(
          padding: const EdgeInsets.only(top: 4),
          child: Text(text!, textAlign: TextAlign.center, style: MedovaText.secondary),
        ),
    ],
  );
}

/// Where something is being read. It stands still: movement would say no more, and disturbs some people.
class MedovaSkeleton extends StatelessWidget {
  const MedovaSkeleton({super.key, required this.height, this.width, this.radius = MedovaRadius.x8});

  final double height;
  final double? width;
  final Radius radius;

  @override
  Widget build(BuildContext context) => Container(
    width: width,
    height: height,
    decoration: BoxDecoration(color: MedovaColors.skeleton, borderRadius: BorderRadius.all(radius)),
  );
}

/// A list that is being read: a large card, if the screen has one, and some rows.
class MedovaLoading extends StatelessWidget {
  const MedovaLoading({super.key, this.card = false, this.rows = 2});

  final bool card;
  final int rows;

  @override
  Widget build(BuildContext context) => Semantics(
    container: true,
    liveRegion: true,
    label: MedovaStrings.current.loading,
    child: Column(
      spacing: 12,
      children: [
        if (card) const MedovaSkeleton(height: 120, width: double.infinity, radius: MedovaRadius.x24),
        for (var i = 0; i < rows; i++)
          Container(
            padding: const EdgeInsets.all(16),
            decoration: const BoxDecoration(
              color: MedovaColors.surface,
              borderRadius: BorderRadius.all(MedovaRadius.x24),
              boxShadow: MedovaElevation.card,
            ),
            child: const Row(
              spacing: 12,
              children: [
                MedovaSkeleton(height: 48, width: 48, radius: MedovaRadius.x16),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    spacing: 12,
                    children: [
                      FractionallySizedBox(widthFactor: .6, child: MedovaSkeleton(height: 16)),
                      FractionallySizedBox(widthFactor: .85, child: MedovaSkeleton(height: 12)),
                    ],
                  ),
                ),
              ],
            ),
          ),
      ],
    ),
  );
}

/// Where the reader is in a form of several steps.
class MedovaSteps extends StatelessWidget {
  const MedovaSteps({super.key, required this.step, required this.of});

  final int step, of;

  @override
  Widget build(BuildContext context) => Semantics(
    container: true,
    label: MedovaStrings.current.step(step, of),
    child: Row(
      spacing: 8,
      children: [
        for (var i = 1; i <= of; i++)
          Expanded(
            child: Container(
              height: 4,
              decoration: BoxDecoration(
                color: i <= step ? MedovaColors.primary : MedovaColors.stepOff,
                borderRadius: const BorderRadius.all(MedovaRadius.x4),
              ),
            ),
          ),
      ],
    ),
  );
}
