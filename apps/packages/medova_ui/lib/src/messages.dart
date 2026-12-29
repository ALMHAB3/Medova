import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'drawings.g.dart';
import 'tokens.dart';

enum MedovaTone {
  calm(MedovaColors.soft, MedovaColors.primaryText),
  success(MedovaColors.successSurface, MedovaColors.success),
  warning(MedovaColors.warningSurface, MedovaColors.warning),
  danger(MedovaColors.dangerSurface, MedovaColors.danger),
  neutral(MedovaColors.neutral, MedovaColors.inkSecondary);

  const MedovaTone(this.surface, this.ink);

  final Color surface, ink;
}

/// A state in one or two words. The words carry it, the colour only helps.
class MedovaPill extends StatelessWidget {
  const MedovaPill(this.text, {super.key, this.tone = MedovaTone.calm, this.icon});

  final String text;
  final MedovaTone tone;
  final LineIcon? icon;

  @override
  Widget build(BuildContext context) => Container(
    constraints: const BoxConstraints(minHeight: 32),
    padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 4),
    decoration: BoxDecoration(color: tone.surface, borderRadius: const BorderRadius.all(MedovaRadius.x16)),
    child: Row(
      mainAxisSize: MainAxisSize.min,
      spacing: 4,
      children: [
        if (icon != null) MedovaIcon(icon!, size: 16, color: tone.ink),
        Flexible(
          child: Text(
            text,
            style: MedovaText.small.copyWith(color: tone.ink, fontWeight: FontWeight.w600),
          ),
        ),
      ],
    ),
  );
}

/// Something the reader must see before going on: offline, session ended, too many tries, nothing recorded.
class MedovaNotice extends StatelessWidget {
  const MedovaNotice({super.key, required this.icon, required this.title, this.text, this.tone = MedovaTone.calm});

  final LineIcon icon;
  final String title;
  final String? text;
  final MedovaTone tone;

  @override
  Widget build(BuildContext context) {
    final calm = tone == MedovaTone.calm;
    final ink = calm ? MedovaColors.ink : tone.ink;
    return Semantics(
      container: true,
      // It appears because something has happened, so it is read out by itself.
      liveRegion: !calm,
      child: Container(
        padding: const EdgeInsets.all(16),
        decoration: BoxDecoration(color: tone.surface, borderRadius: const BorderRadius.all(MedovaRadius.x16)),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          spacing: 12,
          children: [
            Padding(
              padding: const EdgeInsets.only(top: 2),
              child: MedovaIcon(icon, size: 24, color: ink),
            ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(title, style: MedovaText.strong.copyWith(color: ink)),
                  if (text != null)
                    Text(text!, style: MedovaText.body.copyWith(color: calm ? MedovaColors.inkSecondary : ink)),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// A quiet explanation below something.
class MedovaNote extends StatelessWidget {
  const MedovaNote(this.text, {super.key, this.icon = LineIcon.info});

  final String text;
  final LineIcon icon;

  @override
  Widget build(BuildContext context) => Row(
    crossAxisAlignment: CrossAxisAlignment.start,
    spacing: 8,
    children: [
      Padding(
        padding: const EdgeInsets.only(top: 2),
        child: MedovaIcon(icon, color: MedovaColors.inkSecondary),
      ),
      Expanded(child: Text(text, style: MedovaText.small)),
    ],
  );
}
