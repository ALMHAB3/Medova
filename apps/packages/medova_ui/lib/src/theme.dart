import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import 'tokens.dart';

ThemeData medovaTheme() {
  final scheme = ColorScheme.fromSeed(seedColor: MedovaColors.primary).copyWith(
    primary: MedovaColors.primary,
    onPrimary: MedovaColors.onDark,
    surface: MedovaColors.surface,
    onSurface: MedovaColors.ink,
    onSurfaceVariant: MedovaColors.inkSecondary,
    error: MedovaColors.danger,
    outline: MedovaColors.border,
  );
  return ThemeData(
    colorScheme: scheme,
    fontFamily: MedovaText.fontFamily,
    scaffoldBackgroundColor: MedovaColors.background,
    textSelectionTheme: const TextSelectionThemeData(
      cursorColor: MedovaColors.primary,
      selectionColor: MedovaColors.focusRing,
      selectionHandleColor: MedovaColors.primary,
    ),
    textTheme: TextTheme(
      bodyMedium: MedovaText.body,
      bodySmall: MedovaText.small,
      bodyLarge: MedovaText.body,
      titleLarge: MedovaText.title,
      titleMedium: MedovaText.strong,
      labelLarge: MedovaText.button,
    ),
  );
}

/// White signs of the phone (time, battery) over the coloured headers.
const medovaDarkHeaderOverlay = SystemUiOverlayStyle(
  statusBarColor: Color(0x00000000),
  statusBarIconBrightness: Brightness.light,
  statusBarBrightness: Brightness.dark,
);
