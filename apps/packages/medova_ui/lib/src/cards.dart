import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'buttons.dart';
import 'drawings.g.dart';
import 'headers.dart';
import 'messages.dart';
import 'pressable.dart';
import 'tokens.dart';

/// The white card. With [raised] it stands out as the first thing on a screen.
class MedovaCard extends StatelessWidget {
  const MedovaCard({
    super.key,
    required this.child,
    this.raised = false,
    this.onTap,
    this.padding = const EdgeInsets.all(16),
    this.gradient,
  });

  final Widget child;
  final bool raised;
  final VoidCallback? onTap;
  final EdgeInsetsGeometry padding;
  final Gradient? gradient;

  @override
  Widget build(BuildContext context) {
    final decoration = BoxDecoration(
      color: MedovaColors.surface,
      gradient: gradient,
      borderRadius: const BorderRadius.all(MedovaRadius.x24),
      boxShadow: raised ? MedovaElevation.button : MedovaElevation.card,
    );
    final content = Padding(padding: padding, child: child);
    return onTap == null
        ? DecoratedBox(decoration: decoration, child: content)
        : Pressable(onTap: onTap, radius: MedovaRadius.x24, decoration: decoration, child: content);
  }
}

/// An icon, a value with what it is, and at the end a state or an action. If it leads somewhere it has an arrow by itself.
class MedovaRowCard extends StatelessWidget {
  const MedovaRowCard({
    super.key,
    required this.leading,
    required this.title,
    this.subtitle,
    this.titleLtr = false,
    this.large = false,
    this.trailing,
    this.onTap,
  });

  final Widget leading;
  final String title;
  final String? subtitle;

  /// For a phone or an email.
  final bool titleLtr;
  final bool large;
  final Widget? trailing;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final below = trailing != null && isLargeText(context);
    final row = Row(
      spacing: 12,
      children: [
        leading,
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              // Placed at the beginning of the line by the column, in whatever direction it is read.
              Text(
                title,
                style: large ? MedovaText.large : MedovaText.strong,
                textDirection: titleLtr ? TextDirection.ltr : null,
              ),
              if (subtitle != null) Text(subtitle!, style: MedovaText.small),
            ],
          ),
        ),
        if (trailing != null && !below)
          trailing!
        else if (trailing == null && onTap != null)
          const MedovaIcon(LineIcon.chevron),
      ],
    );
    return MedovaCard(
      onTap: onTap,
      child: below ? Column(crossAxisAlignment: CrossAxisAlignment.start, spacing: 8, children: [row, trailing!]) : row,
    );
  }
}

/// A small card with an icon on a coloured patch in its corner, two beside each other in a [MedovaCardGrid].
class MedovaBlobCard extends StatelessWidget {
  const MedovaBlobCard({
    super.key,
    required this.title,
    required this.text,
    required this.icon,
    required this.tint,
    this.onTap,
  });

  final String title, text;
  final DuoIcon icon;
  final MedovaTint tint;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final content = ClipRRect(
      borderRadius: const BorderRadius.all(MedovaRadius.x24),
      child: Stack(
        children: [
          PositionedDirectional(
            end: -24,
            bottom: -36,
            child: Container(
              width: 124,
              height: 104,
              decoration: BoxDecoration(
                color: tint.surface,
                borderRadius: const BorderRadius.all(Radius.elliptical(62, 52)),
              ),
            ),
          ),
          PositionedDirectional(end: 16, bottom: 12, child: MedovaDuoIcon(icon, tint: tint, size: 48)),
          Container(
            constraints: const BoxConstraints(minHeight: 148),
            width: double.infinity,
            // Whatever the size of the text, it ends above the icon.
            padding: const EdgeInsets.fromLTRB(16, 16, 16, 64),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(title, style: MedovaText.strong.copyWith(height: 1.4)),
                Text(text, style: MedovaText.small.copyWith(height: 1.45)),
              ],
            ),
          ),
        ],
      ),
    );
    const decoration = BoxDecoration(
      color: MedovaColors.surface,
      borderRadius: BorderRadius.all(MedovaRadius.x24),
      boxShadow: MedovaElevation.card,
    );
    return onTap == null
        ? DecoratedBox(decoration: decoration, child: content)
        : Pressable(onTap: onTap, radius: MedovaRadius.x24, decoration: decoration, child: content);
  }
}

/// One fact in a few words on its colour. It says, and does not lead anywhere.
class MedovaTintCard extends StatelessWidget {
  const MedovaTintCard({super.key, required this.text, required this.icon, required this.tint});

  final String text;
  final DuoIcon icon;
  final MedovaTint tint;

  @override
  Widget build(BuildContext context) => Container(
    constraints: const BoxConstraints(minHeight: 120),
    padding: const EdgeInsets.all(16),
    decoration: BoxDecoration(color: tint.surface, borderRadius: const BorderRadius.all(MedovaRadius.x24)),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      spacing: 8,
      children: [
        MedovaDuoIcon(icon, tint: tint, size: 40),
        Text(text, style: MedovaText.strong.copyWith(height: 1.4)),
      ],
    ),
  );
}

/// Two columns of equal cards, or one if the text is large.
class MedovaCardGrid extends StatelessWidget {
  const MedovaCardGrid({super.key, required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => isLargeText(context)
      ? Column(crossAxisAlignment: CrossAxisAlignment.stretch, spacing: 12, children: children)
      : Column(
          spacing: 12,
          children: [
            for (var i = 0; i < children.length; i += 2)
              IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  spacing: 12,
                  children: [
                    Expanded(child: children[i]),
                    Expanded(child: i + 1 < children.length ? children[i + 1] : const SizedBox()),
                  ],
                ),
              ),
          ],
        );
}

/// Something that waits for an answer: a warm card above everything else.
class MedovaAskCard extends StatelessWidget {
  const MedovaAskCard({
    super.key,
    required this.title,
    required this.text,
    required this.drawing,
    required this.action,
    required this.onPressed,
    this.timeLeft,
  });

  final String title, text, action;
  final Drawing drawing;
  final String? timeLeft;
  final VoidCallback? onPressed;

  static const _ink = Color(0xFF6A3A20);

  @override
  Widget build(BuildContext context) => Container(
    padding: const EdgeInsets.all(16),
    decoration: const BoxDecoration(
      gradient: LinearGradient(
        begin: Alignment.topLeft,
        end: Alignment.bottomRight,
        colors: [Color(0xFFFFE9C7), Color(0xFFFFD3C2)],
      ),
      borderRadius: BorderRadius.all(MedovaRadius.x24),
      boxShadow: MedovaElevation.button,
    ),
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      spacing: 8,
      children: [
        Row(
          spacing: 12,
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(title, style: MedovaText.large.copyWith(height: 1.4)),
                  Text(text, style: MedovaText.small.copyWith(color: _ink)),
                ],
              ),
            ),
            if (!isLargeText(context)) MedovaDrawing(drawing, size: 72),
          ],
        ),
        Wrap(
          alignment: WrapAlignment.spaceBetween,
          crossAxisAlignment: WrapCrossAlignment.center,
          spacing: 8,
          runSpacing: 8,
          children: [
            MedovaCardButton(action, onPressed: onPressed),
            if (timeLeft != null)
              Row(
                mainAxisSize: MainAxisSize.min,
                spacing: 4,
                children: [
                  const MedovaIcon(LineIcon.clock, color: _ink),
                  Flexible(
                    child: Text(timeLeft!, style: MedovaText.strong.copyWith(color: _ink)),
                  ),
                ],
              ),
          ],
        ),
      ],
    ),
  );
}

/// One allergy. The name is the largest, then what it does, then who recorded it.
class MedovaAllergyCard extends StatelessWidget {
  const MedovaAllergyCard({
    super.key,
    required this.substance,
    this.reaction,
    required this.recorded,
    this.action,
    this.onAction,
  });

  final String substance, recorded;
  final String? reaction, action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final link = action == null ? null : MedovaLink.inline(action!, danger: true, onPressed: onAction);
    final below = isLargeText(context);
    return MedovaCard(
      gradient: LinearGradient(
        begin: AlignmentDirectional.centerEnd.resolve(Directionality.of(context)),
        end: AlignmentDirectional.centerStart.resolve(Directionality.of(context)),
        colors: const [MedovaColors.surface, MedovaColors.surface, Color(0xFFFDEBE6)],
        stops: const [0, .62, 1],
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: 12,
        children: [
          const MedovaTile(DuoIcon.alert, tint: MedovaTint.red),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(substance, style: MedovaText.large.copyWith(height: 1.6)),
                if (reaction != null) Text(reaction!, style: MedovaText.secondary),
                Text(recorded, style: MedovaText.small),
                if (below) ?link,
              ],
            ),
          ),
          if (!below && link != null) Transform.translate(offset: const Offset(0, -8), child: link),
        ],
      ),
    );
  }
}

/// The name above a record on a computer.
class MedovaRecordHeader extends StatelessWidget {
  const MedovaRecordHeader({super.key, required this.name, required this.text, this.pill});

  final String name, text;
  final MedovaPill? pill;

  @override
  Widget build(BuildContext context) => HeaderBackground.card(
    child: Padding(
      padding: const EdgeInsets.all(24),
      child: Row(
        spacing: 12,
        children: [
          const MedovaAvatar(Drawing.folder, size: 64, color: MedovaColors.surface),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(name, style: MedovaText.title.copyWith(color: MedovaColors.onDark)),
                Text(text, style: MedovaText.body.copyWith(color: MedovaColors.onDark)),
                if (isLargeText(context)) ?pill,
              ],
            ),
          ),
          if (!isLargeText(context)) ?pill,
        ],
      ),
    ),
  );
}
