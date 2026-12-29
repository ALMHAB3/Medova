import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'buttons.dart';
import 'drawings.g.dart';
import 'theme.dart';
import 'tokens.dart';

/// The violet ground with its two circles.
class HeaderBackground extends StatelessWidget {
  const HeaderBackground({
    super.key,
    required this.child,
    this.radius = const BorderRadius.vertical(bottom: MedovaRadius.x32),
  }) : _card = false;

  const HeaderBackground.card({super.key, required this.child})
    : radius = const BorderRadius.all(MedovaRadius.x24),
      _card = true;

  final Widget child;
  final BorderRadius radius;
  final bool _card;

  @override
  Widget build(BuildContext context) => ClipRRect(
    borderRadius: radius,
    child: DecoratedBox(
      decoration: const BoxDecoration(gradient: MedovaColors.headerGradient),
      child: Stack(
        children: [
          if (_card)
            const PositionedDirectional(end: -40, top: -70, child: _Circle(180, Color(0x17FFFFFF)))
          else ...const [
            PositionedDirectional(start: -70, top: -90, child: _Circle(220, Color(0x1AFFFFFF))),
            PositionedDirectional(end: -30, bottom: -70, child: _Circle(150, Color(0x14FFFFFF))),
          ],
          child,
        ],
      ),
    ),
  );
}

class _Circle extends StatelessWidget {
  const _Circle(this.size, this.color);

  final double size;
  final Color color;

  @override
  Widget build(BuildContext context) => Container(
    width: size,
    height: size,
    decoration: BoxDecoration(color: color, shape: BoxShape.circle),
  );
}

/// The header of every screen but sign-in and home. With [onBack] the title is centred, without it the screen is one of the
/// navigation and the title is larger.
class MedovaHeader extends StatelessWidget {
  const MedovaHeader({super.key, required this.title, this.onBack, this.drawing});

  final String title;
  final VoidCallback? onBack;
  final Drawing? drawing;

  @override
  Widget build(BuildContext context) {
    // A drawing carries no meaning, so with large text its place goes to the title.
    final disc = drawing == null || isLargeText(context) ? null : _Disc(drawing!);
    return _HeaderFrame(
      children: [
        if (onBack != null) MedovaBackButton(onPressed: onBack!),
        Expanded(
          child: Semantics(
            header: true,
            child: Text(
              title,
              textAlign: onBack == null ? TextAlign.start : TextAlign.center,
              style: (onBack == null ? MedovaText.title : MedovaText.large).copyWith(color: MedovaColors.onDark),
            ),
          ),
        ),
        // Balances the back button, so that the title is in the middle.
        disc ?? SizedBox(width: onBack != null && !isLargeText(context) ? 48 : 0),
      ],
    );
  }
}

/// Who works here now, with the way to another institution.
class MedovaAccountHeader extends StatelessWidget {
  const MedovaAccountHeader({
    super.key,
    required this.name,
    required this.text,
    this.drawing,
    this.action,
    this.onAction,
  });

  final String name, text;
  final Drawing? drawing;
  final String? action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) {
    final link = action == null ? null : MedovaLink.onHeader(action!, onPressed: onAction);
    final below = isLargeText(context);
    return _HeaderFrame(
      children: [
        if (drawing != null) MedovaAvatar(drawing!, size: 48, color: MedovaColors.surface),
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(name, style: MedovaText.large.copyWith(color: MedovaColors.onDark)),
              Text(text, style: MedovaText.small.copyWith(color: MedovaColors.onDark)),
              if (below && link != null) Padding(padding: const EdgeInsets.only(top: 8), child: link),
            ],
          ),
        ),
        if (!below) ?link,
      ],
    );
  }
}

class _HeaderFrame extends StatelessWidget {
  const _HeaderFrame({required this.children});

  final List<Widget> children;

  @override
  Widget build(BuildContext context) => AnnotatedRegion<SystemUiOverlayStyle>(
    value: medovaDarkHeaderOverlay,
    child: HeaderBackground(
      child: Container(
        constraints: BoxConstraints(minHeight: 80 + MediaQuery.paddingOf(context).top),
        padding: EdgeInsets.fromLTRB(16, 8 + MediaQuery.paddingOf(context).top, 16, 8),
        child: Row(spacing: 12, children: children),
      ),
    ),
  );
}

class _Disc extends StatelessWidget {
  const _Disc(this.drawing);

  final Drawing drawing;

  @override
  Widget build(BuildContext context) => Container(
    width: 64,
    height: 64,
    alignment: Alignment.center,
    decoration: const BoxDecoration(color: Color(0xF0FFFFFF), shape: BoxShape.circle),
    child: MedovaDrawing(drawing, size: 48),
  );
}

/// The header of the patient's home. What follows it directly lies [overlap] on the violet.
class MedovaGreeting extends StatelessWidget {
  const MedovaGreeting({
    super.key,
    required this.greeting,
    required this.name,
    this.avatar = Drawing.rose,
    this.drawing = Drawing.sun,
  });

  final String greeting, name;
  final Drawing avatar, drawing;

  static const double overlap = 56;

  @override
  Widget build(BuildContext context) => AnnotatedRegion<SystemUiOverlayStyle>(
    value: medovaDarkHeaderOverlay,
    child: Stack(
      clipBehavior: Clip.none,
      children: [
        const Positioned(
          left: 0,
          right: 0,
          top: 0,
          bottom: -overlap,
          child: HeaderBackground(child: SizedBox.expand()),
        ),
        Padding(
          padding: EdgeInsets.fromLTRB(16, 8 + MediaQuery.paddingOf(context).top, 16, 16),
          child: Row(
            spacing: 12,
            children: [
              MedovaAvatar(avatar),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(greeting, style: MedovaText.body.copyWith(color: MedovaColors.onDark)),
                    Semantics(
                      header: true,
                      child: Text(name, style: MedovaText.title.copyWith(height: 1.3, color: MedovaColors.onDark)),
                    ),
                  ],
                ),
              ),
              if (!isLargeText(context)) MedovaDrawing(drawing, size: 56),
            ],
          ),
        ),
      ],
    ),
  );
}

/// The hospital above the sheet that carries a form or a request. [avatar] stands on the edge of the sheet.
class MedovaScene extends StatelessWidget {
  const MedovaScene({super.key, this.height = 204, this.onBack, this.avatar});

  /// Below the signs of the phone. 204 for sign-in, 152 if a message stands above the form, 168 for a request.
  final double height;
  final VoidCallback? onBack;
  final Drawing? avatar;

  @override
  Widget build(BuildContext context) {
    final top = MediaQuery.paddingOf(context).top;
    return AnnotatedRegion<SystemUiOverlayStyle>(
      value: medovaDarkHeaderOverlay,
      child: SizedBox(
        height: height + top + (avatar == null ? 0 : 8),
        child: Stack(
          children: [
            Positioned(
              left: 0,
              right: 0,
              top: 0,
              height: height + top,
              child: const ColoredBox(color: MedovaColors.sceneSky, child: MedovaHospital()),
            ),
            Positioned(
              left: 0,
              right: 0,
              top: height + top - 32,
              height: 32,
              child: const DecoratedBox(
                decoration: BoxDecoration(
                  color: MedovaColors.background,
                  borderRadius: BorderRadius.vertical(top: MedovaRadius.x32),
                ),
              ),
            ),
            if (onBack != null)
              PositionedDirectional(
                start: 16,
                top: top + 8,
                child: MedovaBackButton(onPressed: onBack!),
              ),
            if (avatar != null)
              Align(
                alignment: Alignment.bottomCenter,
                child: Container(
                  decoration: const BoxDecoration(color: MedovaColors.surface, shape: BoxShape.circle),
                  // The white ring lies around the 88 of the circle.
                  child: Padding(
                    padding: const EdgeInsets.all(4),
                    child: MedovaAvatar(avatar!, size: 88, color: MedovaAvatar.doctor),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

/// The half of the screen beside sign-in on a computer.
class MedovaScenePanel extends StatelessWidget {
  const MedovaScenePanel({super.key, required this.title, required this.text});

  final String title, text;

  @override
  Widget build(BuildContext context) => ColoredBox(
    color: MedovaColors.sceneSky,
    child: Stack(
      fit: StackFit.expand,
      children: [
        const MedovaHospital(),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 96, 16, 0),
          child: Column(
            children: [
              Text(title, style: MedovaText.brand),
              Text(
                text,
                textAlign: TextAlign.center,
                style: MedovaText.body.copyWith(fontSize: 20, color: MedovaColors.onDark),
              ),
            ],
          ),
        ),
      ],
    ),
  );
}
