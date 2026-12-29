import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'drawings.g.dart';
import 'pressable.dart';
import 'strings.dart';
import 'tokens.dart';

enum MedovaButtonKind { primary, secondary, danger }

/// The wide button. One primary button on a screen; danger only in the step that confirms.
class MedovaButton extends StatelessWidget {
  const MedovaButton(
    this.text, {
    super.key,
    required this.onPressed,
    this.kind = MedovaButtonKind.primary,
    this.icon,
    this.busy = false,
  });

  const MedovaButton.secondary(this.text, {super.key, required this.onPressed, this.icon, this.busy = false})
    : kind = MedovaButtonKind.secondary;

  const MedovaButton.danger(this.text, {super.key, required this.onPressed, this.icon, this.busy = false})
    : kind = MedovaButtonKind.danger;

  final String text;

  /// Null if it cannot be pressed now.
  final VoidCallback? onPressed;
  final MedovaButtonKind kind;
  final LineIcon? icon;

  /// The answer is awaited: it keeps its look and place, and takes no second press.
  final bool busy;

  @override
  Widget build(BuildContext context) {
    const shape = BorderRadius.all(MedovaRadius.x32);
    final off = onPressed == null && !busy;
    final color = switch (kind) {
      _ when off => MedovaColors.inkSecondary,
      MedovaButtonKind.secondary => MedovaColors.primaryText,
      _ => MedovaColors.onDark,
    };
    return Pressable(
      onTap: onPressed,
      enabled: !busy,
      radius: MedovaRadius.x32,
      onDark: kind != MedovaButtonKind.secondary && !off,
      label: busy ? '$text، ${MedovaStrings.current.waiting}' : null,
      decoration: switch (kind) {
        _ when off => const BoxDecoration(color: MedovaColors.skeleton, borderRadius: shape),
        MedovaButtonKind.primary => const BoxDecoration(
          gradient: MedovaColors.buttonGradient,
          borderRadius: shape,
          boxShadow: MedovaElevation.button,
        ),
        MedovaButtonKind.secondary => BoxDecoration(
          color: MedovaColors.surface,
          borderRadius: shape,
          border: Border.all(color: MedovaColors.secondaryBorder, width: 1.5),
        ),
        MedovaButtonKind.danger => const BoxDecoration(
          color: MedovaColors.dangerButton,
          borderRadius: shape,
          boxShadow: MedovaElevation.button,
        ),
      },
      child: Container(
        constraints: const BoxConstraints(minHeight: 56),
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        alignment: Alignment.center,
        child: Row(
          mainAxisAlignment: MainAxisAlignment.center,
          mainAxisSize: MainAxisSize.min,
          spacing: 12,
          children: [
            if (busy)
              SizedBox.square(dimension: 20, child: CircularProgressIndicator(strokeWidth: 2.5, color: color))
            else if (icon != null)
              MedovaIcon(icon!, color: color),
            Flexible(
              child: Text(
                text,
                textAlign: TextAlign.center,
                style: MedovaText.button.copyWith(color: color),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// Two answers that are equally easy to reach. The first stands at the right in Arabic, or above if the text is large.
class MedovaButtonPair extends StatelessWidget {
  const MedovaButtonPair(this.first, this.second, {super.key});

  final Widget first, second;

  @override
  Widget build(BuildContext context) => isLargeText(context)
      ? Column(crossAxisAlignment: CrossAxisAlignment.stretch, spacing: 12, children: [first, second])
      : IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: 8,
            children: [
              Expanded(child: first),
              Expanded(child: second),
            ],
          ),
        );
}

/// An action of less weight: words only. In red for what ends or withdraws something.
class MedovaLink extends StatelessWidget {
  const MedovaLink(this.text, {super.key, required this.onPressed, this.icon, this.danger = false})
    : _inline = false,
      _onHeader = false;

  /// Beside or below something else, as wide as its words.
  const MedovaLink.inline(this.text, {super.key, required this.onPressed, this.icon, this.danger = false})
    : _inline = true,
      _onHeader = false;

  /// On a coloured header, white as the button that leads back. White words on a shade of white were too faint there.
  const MedovaLink.onHeader(this.text, {super.key, required this.onPressed})
    : icon = null,
      danger = false,
      _inline = true,
      _onHeader = true;

  final String text;
  final VoidCallback? onPressed;
  final LineIcon? icon;
  final bool danger;
  final bool _inline, _onHeader;

  @override
  Widget build(BuildContext context) {
    final color = switch (this) {
      _ when _onHeader => MedovaColors.primaryText,
      _ when onPressed == null => MedovaColors.inkSecondary,
      _ when danger => MedovaColors.danger,
      _ => MedovaColors.primaryText,
    };
    return Pressable(
      onTap: onPressed,
      radius: MedovaRadius.x24,
      onDark: _onHeader,
      decoration: _onHeader
          ? const BoxDecoration(color: MedovaColors.surface, borderRadius: BorderRadius.all(MedovaRadius.x24))
          : null,
      child: Padding(
        padding: EdgeInsets.symmetric(horizontal: _onHeader ? 16 : (_inline ? 0 : 12), vertical: 4),
        child: Row(
          mainAxisSize: _inline ? MainAxisSize.min : MainAxisSize.max,
          mainAxisAlignment: MainAxisAlignment.center,
          spacing: 8,
          children: [
            if (icon != null) MedovaIcon(icon!, color: color),
            Flexible(
              child: Text(
                text,
                textAlign: _inline ? TextAlign.start : TextAlign.center,
                style: MedovaText.strong.copyWith(color: color),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// The smaller filled button inside a card that asks for an answer.
class MedovaCardButton extends StatelessWidget {
  const MedovaCardButton(this.text, {super.key, required this.onPressed});

  final String text;
  final VoidCallback? onPressed;

  @override
  Widget build(BuildContext context) => Pressable(
    onTap: onPressed,
    radius: MedovaRadius.x24,
    onDark: true,
    decoration: const BoxDecoration(color: MedovaColors.primary, borderRadius: BorderRadius.all(MedovaRadius.x24)),
    child: Padding(
      padding: const EdgeInsets.symmetric(horizontal: 20, vertical: 4),
      child: Row(
        mainAxisSize: MainAxisSize.min,
        spacing: 8,
        children: [
          Flexible(
            child: Text(text, style: MedovaText.strong.copyWith(color: MedovaColors.onDark)),
          ),
          const MedovaIcon(LineIcon.forward, color: MedovaColors.onDark),
        ],
      ),
    ),
  );
}

/// The white round button that leads back.
class MedovaBackButton extends StatelessWidget {
  const MedovaBackButton({super.key, required this.onPressed});

  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) => SizedBox.square(
    dimension: 48,
    child: Pressable(
      onTap: onPressed,
      radius: MedovaRadius.x24,
      label: MedovaStrings.current.back,
      decoration: const BoxDecoration(color: MedovaColors.surface, shape: BoxShape.circle),
      child: const Center(child: MedovaIcon(LineIcon.back, color: MedovaColors.primaryText)),
    ),
  );
}
