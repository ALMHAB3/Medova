import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_svg/flutter_svg.dart';

import 'drawings.g.dart';
import 'tokens.dart';

// All of these are SVG, so they are sharp at any size, and none of them speaks to a screen reader: the words beside them do.

/// An outline icon. Give [label] only if there are no words beside it.
class MedovaIcon extends StatelessWidget {
  const MedovaIcon(this.icon, {super.key, this.size = 20, this.color, this.label});

  final LineIcon icon;
  final double size;
  final Color? color;
  final String? label;

  @override
  Widget build(BuildContext context) => SvgPicture.string(
    icon.svg,
    width: size,
    height: size,
    matchTextDirection: icon.mirrored,
    colorFilter: ColorFilter.mode(
      color ?? DefaultTextStyle.of(context).style.color ?? MedovaColors.ink,
      BlendMode.srcIn,
    ),
    excludeFromSemantics: label == null,
    semanticsLabel: label,
  );
}

/// An icon in two tones of one colour family.
class MedovaDuoIcon extends StatelessWidget {
  const MedovaDuoIcon(this.icon, {super.key, this.tint = MedovaTint.violet, this.size = 32});

  final DuoIcon icon;
  final MedovaTint tint;
  final double size;

  @override
  Widget build(BuildContext context) => SvgPicture.string(
    icon.svg,
    width: size,
    height: size,
    colorMapper: _TintMapper(tint),
    excludeFromSemantics: true,
  );
}

class _TintMapper extends ColorMapper {
  const _TintMapper(this.tint);

  final MedovaTint tint;

  @override
  Color substitute(String? id, String elementName, String attributeName, Color color) => switch (color.toARGB32()) {
    0xFF000001 => tint.main,
    0xFF000002 => tint.dark,
    0xFF000003 => tint.light,
    _ => color,
  };

  @override
  bool operator ==(Object other) => other is _TintMapper && other.tint == tint;

  @override
  int get hashCode => tint.hashCode;
}

/// A large coloured drawing.
class MedovaDrawing extends StatelessWidget {
  const MedovaDrawing(this.drawing, {super.key, required this.size});

  final Drawing drawing;
  final double size;

  @override
  Widget build(BuildContext context) =>
      SvgPicture.string(drawing.svg, width: size, height: size, excludeFromSemantics: true);
}

/// The square with an icon at the beginning of a row.
class MedovaTile extends StatelessWidget {
  const MedovaTile(this.icon, {super.key, this.tint = MedovaTint.violet});

  final DuoIcon icon;
  final MedovaTint tint;

  @override
  Widget build(BuildContext context) => Container(
    width: 48,
    height: 48,
    alignment: Alignment.center,
    decoration: BoxDecoration(color: tint.surface, borderRadius: const BorderRadius.all(MedovaRadius.x16)),
    child: MedovaDuoIcon(icon, tint: tint),
  );
}

/// A drawing in a circle, where other applications show a face. We draw no people.
class MedovaAvatar extends StatelessWidget {
  const MedovaAvatar(this.drawing, {super.key, this.size = 56, this.color = patient});

  final Drawing drawing;
  final double size;
  final Color color;

  static const patient = Color(0xFFF9DFDC);
  static const doctor = Color(0xFFE3DBFA);

  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    alignment: Alignment.center,
    decoration: BoxDecoration(color: color, shape: BoxShape.circle),
    child: MedovaDrawing(drawing, size: size * .74),
  );
}

/// The hospital, as wide as there is room, standing on the lower edge.
class MedovaHospital extends StatelessWidget {
  const MedovaHospital({super.key});

  @override
  Widget build(BuildContext context) => ClipRect(
    child: SvgPicture.string(
      hospitalSceneSvg,
      fit: BoxFit.fitWidth,
      alignment: Alignment.bottomCenter,
      excludeFromSemantics: true,
    ),
  );
}

/// Reads the small icons before the first screen, so that they do not appear one after the other. Fetches nothing.
Future<void> prepareMedovaIcons() => Future.wait([
  for (final icon in LineIcon.values)
    if (SvgStringLoader(icon.svg) case final loader)
      svg.cache.putIfAbsent(loader.cacheKey(null), () => loader.loadBytes(null)),
]);

/// The licences of what comes with this package, for the page of licences.
void registerMedovaLicenses() => LicenseRegistry.addLicense(() async* {
  yield LicenseEntryWithLineBreaks(const [
    'IBM Plex Sans Arabic',
  ], await rootBundle.loadString('packages/medova_ui/licenses/IBMPlexSansArabic-OFL.txt'));
  yield LicenseEntryWithLineBreaks(const [
    'Lucide',
  ], await rootBundle.loadString('packages/medova_ui/licenses/Lucide-ISC.txt'));
});
