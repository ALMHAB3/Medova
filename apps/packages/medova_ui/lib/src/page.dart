import 'package:material_ui/material_ui.dart';

import 'buttons.dart';
import 'tokens.dart';

/// A phone screen: a header, what it says, the main action at the lower edge, and perhaps the navigation.
///
/// The header and the action stay in place while the middle scrolls. If they would leave too little room for it, because the
/// text is large or the keyboard is open, everything scrolls together.
class MedovaPage extends StatelessWidget {
  const MedovaPage({
    super.key,
    this.header,
    required this.children,
    this.footer = const [],
    this.navigation,
    this.onRefresh,
    this.bodyPadding = const EdgeInsets.fromLTRB(16, 12, 16, 12),
  });

  final Widget? header;

  /// Below each other. The screen puts the space between them, because it belongs to their meaning.
  final List<Widget> children;

  /// The buttons, 12 apart. A [MedovaLink] has its distance in itself.
  final List<Widget> footer;
  final Widget? navigation;

  /// By pulling down.
  final RefreshCallback? onRefresh;
  final EdgeInsets bodyPadding;

  /// Wider than this a line is hard to read, and a button hard to find.
  static const double maxWidth = 560;

  @override
  Widget build(BuildContext context) {
    final large = isLargeText(context);
    return Scaffold(
      bottomNavigationBar: navigation,
      body: LayoutBuilder(
        builder: (context, box) {
          final together = large || box.maxHeight < 560;
          final actions = footer.isEmpty ? null : _Actions(footer, aboveNavigation: navigation != null);
          Widget body = CustomScrollView(
            // What lies on the coloured header is above it, as it is when the header stands still.
            paintOrder: SliverPaintOrder.lastIsTop,
            physics: onRefresh == null ? null : const AlwaysScrollableScrollPhysics(),
            slivers: [
              if (together && header != null) SliverToBoxAdapter(key: const ValueKey('header'), child: header),
              SliverPadding(
                key: const ValueKey('body'),
                padding: bodyPadding,
                sliver: SliverToBoxAdapter(
                  child: _Centered(
                    child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: children),
                  ),
                ),
              ),
              if (together && actions != null)
                SliverFillRemaining(
                  key: const ValueKey('actions'),
                  hasScrollBody: false,
                  child: Align(alignment: Alignment.bottomCenter, child: actions),
                ),
            ],
          );
          if (onRefresh != null) {
            body = RefreshIndicator(onRefresh: onRefresh!, color: MedovaColors.primary, child: body);
          }
          return Column(
            children: [
              if (!together && header != null) header!,
              Expanded(key: const ValueKey('middle'), child: body),
              if (!together && actions != null) actions,
            ],
          );
        },
      ),
    );
  }
}

class _Actions extends StatelessWidget {
  const _Actions(this.children, {required this.aboveNavigation});

  final List<Widget> children;
  final bool aboveNavigation;

  @override
  Widget build(BuildContext context) => Padding(
    padding: EdgeInsets.fromLTRB(16, 12, 16, aboveNavigation ? 24 : 24 + MediaQuery.viewPaddingOf(context).bottom),
    child: _Centered(
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          for (final (i, child) in children.indexed)
            Padding(
              padding: EdgeInsets.only(top: i == 0 || child is MedovaLink ? 0 : 12),
              child: child,
            ),
        ],
      ),
    ),
  );
}

class _Centered extends StatelessWidget {
  const _Centered({required this.child});

  final Widget child;

  @override
  Widget build(BuildContext context) => Center(
    heightFactor: 1,
    child: ConstrainedBox(
      constraints: const BoxConstraints(maxWidth: MedovaPage.maxWidth),
      child: child,
    ),
  );
}

/// The heading above a group: further from what is before it than from what it names.
class MedovaSection extends StatelessWidget {
  const MedovaSection(this.title, {super.key});

  final String title;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.only(top: 24, bottom: 12),
    child: Semantics(header: true, child: Text(title, style: MedovaText.section)),
  );
}

/// The title of a page inside a form or on a computer, with one line below it.
class MedovaTitle extends StatelessWidget {
  const MedovaTitle(this.title, {super.key, this.text});

  final String title;
  final String? text;

  @override
  Widget build(BuildContext context) => Column(
    mainAxisSize: MainAxisSize.min,
    crossAxisAlignment: CrossAxisAlignment.start,
    spacing: 4,
    children: [
      Semantics(header: true, child: Text(title, style: MedovaText.title)),
      if (text != null) Text(text!, style: MedovaText.secondary),
    ],
  );
}
