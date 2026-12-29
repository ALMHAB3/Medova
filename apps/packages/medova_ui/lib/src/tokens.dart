import 'package:flutter/widgets.dart';

/// Colours for text, surfaces and controls. Those of the drawings are in [MedovaTint].
abstract final class MedovaColors {
  static const primary = Color(0xFF5F43D2);
  static const primaryDark = Color(0xFF482EB4);
  static const primaryText = Color(0xFF5333D0);
  static const soft = Color(0xFFEBE6FA);
  static const background = Color(0xFFF3F1FA);
  static const surface = Color(0xFFFFFFFF);
  static const ink = Color(0xFF211E2E);
  static const inkSecondary = Color(0xFF55516A);
  static const placeholder = Color(0xFF6B6782);
  static const border = Color(0xFF7D7992);
  static const secondaryBorder = Color(0xFFCBC1EE);
  static const focusRing = Color(0xFFDCD4F8);
  static const divider = Color(0xFFEAE6F5);
  static const skeleton = Color(0xFFE1DDED);
  static const stepOff = Color(0xFFDAD6E6);
  static const neutral = Color(0xFFE9E7EF);

  static const danger = Color(0xFF93201A);
  static const dangerSurface = Color(0xFFFBE4E1);
  static const dangerButton = Color(0xFFB3261E);
  static const warning = Color(0xFF6B4700);
  static const warningSurface = Color(0xFFFBEFD3);
  static const success = Color(0xFF1B5E3F);
  static const successSurface = Color(0xFFDFF1E4);

  static const onDark = Color(0xFFFFFFFF);
  static const sceneSky = Color(0xFF7560D6);
  static const scrim = Color(0x8C211E2E);

  static const buttonGradient = LinearGradient(colors: [primaryDark, Color(0xFF7960DB)]);

  /// Begins darker than in the drawings (#7F68E0), and all words on it are white: there small words had a contrast of 3.0.
  static const headerGradient = LinearGradient(
    begin: Alignment(-.7, -1),
    end: Alignment(.7, 1),
    colors: [Color(0xFF6E57D3), primaryDark],
  );
  static const sidebarGradient = LinearGradient(
    begin: Alignment.topCenter,
    end: Alignment.bottomCenter,
    colors: [primary, Color(0xFF3A2494)],
  );
}

/// A colour family of the drawings and of what lies behind them. Never for text or buttons.
enum MedovaTint {
  violet(Color(0xFF5F43D2), Color(0xFF482EB4), Color(0xFFCFC5F5), Color(0xFFE9E3FB)),
  blue(Color(0xFF2E86AB), Color(0xFF1B5A75), Color(0xFFA0D2E6), Color(0xFFD9EEF6)),
  orange(Color(0xFFE08A2E), Color(0xFF99530F), Color(0xFFF8CB95), Color(0xFFFDEBD3)),
  red(Color(0xFFD9483B), Color(0xFF962A20), Color(0xFFF4ABA2), Color(0xFFFCE0DB)),
  pink(Color(0xFFC0578C), Color(0xFF7A2B58), Color(0xFFEFB6D3), Color(0xFFF9E1EE)),
  green(Color(0xFF2F9E6B), Color(0xFF1B5E3F), Color(0xFFA5DDBF), Color(0xFFDDF2E5));

  const MedovaTint(this.main, this.dark, this.light, this.surface);

  final Color main;
  final Color dark;
  final Color light;
  final Color surface;
}

abstract final class MedovaSpace {
  static const double x4 = 4, x8 = 8, x12 = 12, x16 = 16, x24 = 24, x32 = 32, x48 = 48, x64 = 64, x96 = 96;
}

abstract final class MedovaRadius {
  static const x4 = Radius.circular(4), x8 = Radius.circular(8), x12 = Radius.circular(12), x16 = Radius.circular(16);
  static const x24 = Radius.circular(24), x32 = Radius.circular(32);
}

/// Cards, buttons, floating bars, the bottom sheet, dialogs.
abstract final class MedovaElevation {
  static const card = [
    BoxShadow(color: Color(0x1A30226E), offset: Offset(0, 1), blurRadius: 3),
    BoxShadow(color: Color(0x1A30226E), offset: Offset(0, 1), blurRadius: 2),
  ];
  static const button = [
    BoxShadow(color: Color(0x1F30226E), offset: Offset(0, 3), blurRadius: 6),
    BoxShadow(color: Color(0x1730226E), offset: Offset(0, 2), blurRadius: 4),
  ];
  static const bar = [BoxShadow(color: Color(0x1A30226E), offset: Offset(0, -3), blurRadius: 12)];
  static const sheet = [
    BoxShadow(color: Color(0x2630226E), offset: Offset(0, 15), blurRadius: 25),
    BoxShadow(color: Color(0x0D30226E), offset: Offset(0, 5), blurRadius: 10),
  ];
  static const dialog = [BoxShadow(color: Color(0x3330226E), offset: Offset(0, 20), blurRadius: 40)];
}

abstract final class MedovaText {
  static const fontFamily = 'packages/medova_ui/IBMPlexSansArabic';

  static const _base = TextStyle(
    fontFamily: fontFamily,
    color: MedovaColors.ink,
    fontWeight: FontWeight.w400,
    leadingDistribution: TextLeadingDistribution.even,
    letterSpacing: 0,
  );

  static final small = _base.copyWith(fontSize: 14, height: 1.6, color: MedovaColors.inkSecondary);
  static final body = _base.copyWith(fontSize: 16, height: 1.6);
  static final secondary = body.copyWith(color: MedovaColors.inkSecondary);
  static final strong = body.copyWith(fontWeight: FontWeight.w600);
  static final section = strong.copyWith(height: 1.4, color: MedovaColors.inkSecondary);
  static final large = strong.copyWith(fontSize: 18, height: 1.5);
  static final button = strong.copyWith(fontSize: 18, height: 1.4);
  static final title = strong.copyWith(fontSize: 24, height: 1.35);
  static final code = strong.copyWith(fontSize: 24, height: 1.3);
  static final number = strong.copyWith(fontSize: 36, height: 1.3);
  static final brand = strong.copyWith(fontSize: 48, height: 1.3, color: MedovaColors.onDark);
}

/// The reader has made text so large that things beside each other must go below each other.
bool isLargeText(BuildContext context) => MediaQuery.textScalerOf(context).scale(16) > 22;

/// From this width on there is a sidebar in place of the bottom navigation, and a dialog in place of the bottom sheet.
const double medovaWideWidth = 900;

bool isWide(BuildContext context) => MediaQuery.sizeOf(context).width >= medovaWideWidth;
