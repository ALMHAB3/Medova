import 'package:material_ui/material_ui.dart';

import 'tokens.dart';

/// Anything that can be pressed: at least 48 high, one name for a screen reader, and a ring when the keyboard is on it.
class Pressable extends StatefulWidget {
  const Pressable({
    super.key,
    required this.onTap,
    required this.child,
    this.radius = MedovaRadius.x16,
    this.decoration,
    this.label,
    this.selected,
    this.checked,
    this.enabled = true,
    this.onDark = false,
  });

  final VoidCallback? onTap;
  final Widget child;
  final Radius radius;
  final BoxDecoration? decoration;

  /// Said in place of the words inside.
  final String? label;
  final bool? selected;

  /// For one of several choices.
  final bool? checked;
  final bool enabled;
  final bool onDark;

  @override
  State<Pressable> createState() => _PressableState();
}

class _PressableState extends State<Pressable> {
  bool _focused = false;

  @override
  Widget build(BuildContext context) {
    final shape = BorderRadius.all(widget.radius);
    final onTap = widget.enabled ? widget.onTap : null;
    final content = ConstrainedBox(constraints: const BoxConstraints(minHeight: 48, minWidth: 48), child: widget.child);
    return MergeSemantics(
      child: Semantics(
        button: widget.checked == null,
        enabled: onTap != null,
        label: widget.label,
        selected: widget.selected,
        checked: widget.checked,
        inMutuallyExclusiveGroup: widget.checked == null ? null : true,
        child: DecoratedBox(
          decoration: widget.decoration ?? const BoxDecoration(),
          child: DecoratedBox(
            position: DecorationPosition.foreground,
            decoration: BoxDecoration(
              borderRadius: shape,
              border: _focused && FocusManager.instance.highlightMode == FocusHighlightMode.traditional
                  ? Border.all(color: widget.onDark ? MedovaColors.onDark : MedovaColors.ink, width: 3)
                  : null,
            ),
            child: Material(
              type: MaterialType.transparency,
              child: InkWell(
                borderRadius: shape,
                onTap: onTap,
                onFocusChange: (focused) => setState(() => _focused = focused),
                child: widget.label == null ? content : ExcludeSemantics(child: content),
              ),
            ),
          ),
        ),
      ),
    );
  }
}
