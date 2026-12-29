import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

import 'l10n/app_localizations.dart';

class StaffApp extends StatelessWidget {
  const StaffApp({super.key});

  @override
  Widget build(BuildContext context) => MaterialApp(
    onGenerateTitle: (context) => AppLocalizations.of(context).appTitle,
    theme: medovaTheme(),
    debugShowCheckedModeBanner: false,
    localizationsDelegates: AppLocalizations.localizationsDelegates,
    supportedLocales: AppLocalizations.supportedLocales,
    home: const WelcomePage(),
  );
}

/// What stands here until signing in takes its place.
class WelcomePage extends StatelessWidget {
  const WelcomePage({super.key});

  @override
  Widget build(BuildContext context) {
    final words = AppLocalizations.of(context);
    if (!isWide(context)) {
      return MedovaPage(
        header: const MedovaScene(),
        children: [MedovaTitle(words.welcomeTitle, text: words.brandText)],
      );
    }
    return Scaffold(
      body: Row(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Expanded(child: Center(child: MedovaTitle(words.welcomeTitle))),
          Expanded(
            child: MedovaScenePanel(title: words.brand, text: words.brandText),
          ),
        ],
      ),
    );
  }
}
