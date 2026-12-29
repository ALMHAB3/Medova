import 'package:material_ui/material_ui.dart';

import 'buttons.dart';
import 'page.dart';
import 'states.dart';
import 'tokens.dart';

/// Asks once more before something that cannot be taken back, from the lower edge on a phone and in the middle on a computer.
/// True only if the button was pressed.
Future<bool> confirmMedova(
  BuildContext context, {
  required String title,
  required String text,
  required String confirm,
  required String cancel,
  bool danger = true,
}) async {
  final wide = isWide(context);
  Widget content(BuildContext context) =>
      _Confirm(title: title, text: text, confirm: confirm, cancel: cancel, danger: danger);
  final answer = wide
      ? await showDialog<bool>(
          context: context,
          barrierColor: MedovaColors.scrim,
          builder: (context) => MedovaDialog(child: content(context)),
        )
      : await showModalBottomSheet<bool>(
          context: context,
          isScrollControlled: true,
          useSafeArea: true,
          barrierColor: MedovaColors.scrim,
          backgroundColor: MedovaColors.surface,
          shape: const RoundedRectangleBorder(borderRadius: BorderRadius.vertical(top: MedovaRadius.x32)),
          builder: (context) => SafeArea(
            child: SingleChildScrollView(padding: const EdgeInsets.fromLTRB(16, 24, 16, 24), child: content(context)),
          ),
        );
  return answer ?? false;
}

class _Confirm extends StatelessWidget {
  const _Confirm({
    required this.title,
    required this.text,
    required this.confirm,
    required this.cancel,
    required this.danger,
  });

  final String title, text, confirm, cancel;
  final bool danger;

  @override
  Widget build(BuildContext context) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.stretch,
    children: [
      MedovaTitle(title, text: text),
      const SizedBox(height: 24),
      MedovaButton(
        confirm,
        kind: danger ? MedovaButtonKind.danger : MedovaButtonKind.primary,
        onPressed: () => Navigator.pop(context, true),
      ),
      MedovaLink(cancel, onPressed: () => Navigator.pop(context, false)),
    ],
  );
}

/// The white box in the middle of a computer screen, as for a [MedovaState] with its buttons.
class MedovaDialog extends StatelessWidget {
  const MedovaDialog({super.key, required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Center(
    child: Container(
      width: 480,
      margin: const EdgeInsets.all(16),
      decoration: const BoxDecoration(
        color: MedovaColors.surface,
        borderRadius: BorderRadius.all(MedovaRadius.x24),
        boxShadow: MedovaElevation.dialog,
      ),
      child: Material(
        type: MaterialType.transparency,
        child: SingleChildScrollView(padding: const EdgeInsets.all(32), child: child),
      ),
    ),
  );
}
