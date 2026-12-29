import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'drawings.g.dart';
import 'pressable.dart';
import 'strings.dart';
import 'tokens.dart';

class MedovaDestination {
  const MedovaDestination(this.icon, this.label, {this.count = 0});

  final LineIcon icon;
  final String label;

  /// How many wait there.
  final int count;

  String get _spoken => count == 0 ? label : MedovaStrings.current.badge(label, count);
}

/// Three or four places at the lower edge of a phone.
class MedovaBottomNavigation extends StatelessWidget {
  const MedovaBottomNavigation({
    super.key,
    required this.destinations,
    required this.current,
    required this.onSelected,
  });

  final List<MedovaDestination> destinations;
  final int current;
  final ValueChanged<int> onSelected;

  @override
  Widget build(BuildContext context) => Container(
    decoration: const BoxDecoration(
      color: MedovaColors.surface,
      borderRadius: BorderRadius.vertical(top: MedovaRadius.x24),
      boxShadow: MedovaElevation.bar,
    ),
    padding: EdgeInsets.fromLTRB(8, 8, 8, 8 + MediaQuery.viewPaddingOf(context).bottom.clamp(4, 40)),
    // As in Android itself, these words grow only a little, because four of them share one line.
    child: MediaQuery.withClampedTextScaling(
      maxScaleFactor: 1.3,
      child: Row(
        children: [
          for (final (i, item) in destinations.indexed)
            Expanded(
              child: Pressable(
                onTap: () => onSelected(i),
                selected: i == current,
                label: item._spoken,
                child: Padding(
                  padding: const EdgeInsets.symmetric(vertical: 2),
                  child: Column(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Stack(
                        clipBehavior: Clip.none,
                        children: [
                          Container(
                            width: 56,
                            height: 32,
                            alignment: Alignment.center,
                            decoration: i == current
                                ? const BoxDecoration(
                                    color: MedovaColors.soft,
                                    borderRadius: BorderRadius.all(MedovaRadius.x16),
                                  )
                                : null,
                            child: MedovaIcon(
                              item.icon,
                              size: 24,
                              color: i == current ? MedovaColors.primaryText : MedovaColors.inkSecondary,
                            ),
                          ),
                          if (item.count > 0) PositionedDirectional(start: 26, top: -4, child: _Badge(item.count)),
                        ],
                      ),
                      Text(
                        item.label,
                        maxLines: 1,
                        style: MedovaText.small.copyWith(
                          color: i == current ? MedovaColors.primaryText : null,
                          fontWeight: i == current ? FontWeight.w600 : null,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            ),
        ],
      ),
    ),
  );
}

class _Badge extends StatelessWidget {
  const _Badge(this.count);

  final int count;

  @override
  Widget build(BuildContext context) => Container(
    constraints: const BoxConstraints(minWidth: 20, minHeight: 20),
    padding: const EdgeInsets.symmetric(horizontal: 5, vertical: 1.5),
    alignment: Alignment.center,
    decoration: const BoxDecoration(color: MedovaColors.dangerButton, borderRadius: BorderRadius.all(MedovaRadius.x12)),
    child: Text(
      '$count',
      style: MedovaText.small.copyWith(color: MedovaColors.onDark, fontWeight: FontWeight.w600, height: 1.2),
    ),
  );
}

/// The same places at the side of a computer screen, with who is signed in and the way out below them.
class MedovaSidebar extends StatelessWidget {
  const MedovaSidebar({
    super.key,
    required this.brand,
    required this.destinations,
    required this.current,
    required this.onSelected,
    required this.signOutLabel,
    required this.onSignOut,
    this.name,
    this.organization,
  });

  final String brand, signOutLabel;
  final List<MedovaDestination> destinations;

  /// Null if the screen belongs to none of them.
  final int? current;
  final ValueChanged<int> onSelected;
  final VoidCallback onSignOut;
  final String? name, organization;

  @override
  Widget build(BuildContext context) => Container(
    width: 248,
    decoration: const BoxDecoration(gradient: MedovaColors.sidebarGradient),
    child: CustomScrollView(
      slivers: [
        SliverFillRemaining(
          hasScrollBody: false,
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: 24, horizontal: 16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: 8,
              children: [
                Padding(
                  padding: const EdgeInsets.fromLTRB(8, 0, 8, 16),
                  child: Row(
                    spacing: 12,
                    children: [
                      Container(
                        width: 40,
                        height: 40,
                        alignment: Alignment.center,
                        decoration: const BoxDecoration(
                          color: MedovaColors.surface,
                          borderRadius: BorderRadius.all(MedovaRadius.x12),
                        ),
                        child: const MedovaIcon(LineIcon.folderLock, size: 24, color: MedovaColors.primary),
                      ),
                      Expanded(
                        child: Text(brand, style: MedovaText.large.copyWith(fontSize: 20, color: MedovaColors.onDark)),
                      ),
                    ],
                  ),
                ),
                for (final (i, item) in destinations.indexed)
                  _SideItem(
                    item.icon,
                    item.label,
                    label: item._spoken,
                    selected: i == current,
                    onTap: () => onSelected(i),
                  ),
                const Spacer(),
                if (name != null)
                  Container(
                    padding: const EdgeInsets.all(12),
                    decoration: const BoxDecoration(
                      color: Color(0x24FFFFFF),
                      borderRadius: BorderRadius.all(MedovaRadius.x16),
                    ),
                    child: Row(
                      spacing: 12,
                      children: [
                        const MedovaAvatar(Drawing.stethoscope, size: 40, color: MedovaColors.surface),
                        Expanded(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text(
                                name!,
                                style: MedovaText.small.copyWith(
                                  color: MedovaColors.onDark,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                              if (organization != null)
                                Text(organization!, style: MedovaText.small.copyWith(color: MedovaColors.onDark)),
                            ],
                          ),
                        ),
                      ],
                    ),
                  ),
                _SideItem(LineIcon.logOut, signOutLabel, onTap: onSignOut),
              ],
            ),
          ),
        ),
      ],
    ),
  );
}

class _SideItem extends StatelessWidget {
  const _SideItem(this.icon, this.text, {required this.onTap, this.selected, this.label});

  final LineIcon icon;
  final String text;
  final String? label;
  final bool? selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final on = selected ?? false;
    final color = on ? MedovaColors.primaryText : MedovaColors.onDark;
    return Pressable(
      onTap: onTap,
      selected: selected,
      label: label,
      onDark: !on,
      decoration: on
          ? const BoxDecoration(
              color: MedovaColors.surface,
              borderRadius: BorderRadius.all(MedovaRadius.x16),
              boxShadow: MedovaElevation.button,
            )
          : null,
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 8),
        child: Row(
          spacing: 12,
          children: [
            MedovaIcon(icon, color: color),
            Expanded(
              child: Text(
                text,
                style: MedovaText.body.copyWith(color: color, fontWeight: on ? FontWeight.w600 : null),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
