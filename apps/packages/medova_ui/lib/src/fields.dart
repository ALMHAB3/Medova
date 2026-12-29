import 'package:flutter/services.dart';
import 'package:material_ui/material_ui.dart';

import 'art.dart';
import 'digits.dart';
import 'drawings.g.dart';
import 'pressable.dart';
import 'strings.dart';
import 'tokens.dart';

/// A field with its name above it, and below it what to type or what is wrong.
class MedovaField extends StatefulWidget {
  const MedovaField({
    super.key,
    required this.label,
    this.controller,
    this.focusNode,
    this.optional = false,
    this.labelBelow = false,
    this.placeholder,
    this.hint,
    this.error,
    this.icon,
    this.ltr = false,
    this.arabicDigits = true,
    this.lines = 1,
    this.enabled = true,
    this.keyboardType,
    this.textInputAction = TextInputAction.next,
    this.autofillHints,
    this.inputFormatters = const [],
    this.onChanged,
    this.onSubmitted,
  }) : password = false;

  /// Hidden, with an eye to show it. What is typed goes on as it is.
  const MedovaField.password({
    super.key,
    required this.label,
    this.controller,
    this.focusNode,
    this.placeholder,
    this.hint,
    this.error,
    this.enabled = true,
    this.textInputAction = TextInputAction.done,
    this.autofillHints = const [AutofillHints.password],
    this.onChanged,
    this.onSubmitted,
  }) : password = true,
       optional = false,
       labelBelow = false,
       icon = null,
       ltr = true,
       arabicDigits = false,
       lines = 1,
       keyboardType = TextInputType.visiblePassword,
       inputFormatters = const [];

  final String label;
  final TextEditingController? controller;
  final FocusNode? focusNode;
  final bool optional, password, enabled;

  /// One of several beside each other that share a heading: its name is small and below it.
  final bool labelBelow;
  final String? placeholder, hint, error;
  final LineIcon? icon;

  /// For a phone, email, username, code or number.
  final bool ltr;

  /// Arabic digits become 0-9 in the field.
  final bool arabicDigits;
  final int lines;
  final TextInputType? keyboardType;
  final TextInputAction textInputAction;
  final Iterable<String>? autofillHints;
  final List<TextInputFormatter> inputFormatters;
  final ValueChanged<String>? onChanged, onSubmitted;

  @override
  State<MedovaField> createState() => _MedovaFieldState();
}

class _MedovaFieldState extends State<MedovaField> {
  FocusNode? _own;
  bool _hidden = true;

  FocusNode get _focus => widget.focusNode ?? (_own ??= FocusNode());

  @override
  void dispose() {
    _own?.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final start = Directionality.of(context) == TextDirection.rtl ? TextAlign.right : TextAlign.left;
    final words = MedovaStrings.current;
    final input = TextField(
      controller: widget.controller,
      focusNode: _focus,
      enabled: widget.enabled,
      obscureText: widget.password && _hidden,
      // What people type here is about them, so the keyboard learns nothing from it.
      enableIMEPersonalizedLearning: false,
      autocorrect: !widget.ltr,
      enableSuggestions: !widget.ltr,
      keyboardType: widget.keyboardType ?? (widget.lines > 1 ? TextInputType.multiline : null),
      textInputAction: widget.lines > 1 ? TextInputAction.newline : widget.textInputAction,
      autofillHints: widget.enabled ? widget.autofillHints : null,
      minLines: widget.lines,
      maxLines: widget.lines,
      textDirection: widget.ltr ? TextDirection.ltr : null,
      textAlign: widget.ltr ? start : TextAlign.start,
      style: MedovaText.body,
      inputFormatters: [if (widget.arabicDigits) const AsciiDigitsFormatter(), ...widget.inputFormatters],
      onChanged: widget.onChanged,
      onSubmitted: widget.onSubmitted,
      decoration: InputDecoration(
        border: InputBorder.none,
        isDense: true,
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
        hintText: widget.placeholder,
        hintStyle: MedovaText.body.copyWith(color: MedovaColors.placeholder),
        hintTextDirection: widget.placeholder == null
            ? null
            : (RegExp('[؀-ۿ]').hasMatch(widget.placeholder!) ? TextDirection.rtl : TextDirection.ltr),
      ),
    );
    final below = widget.error ?? widget.hint;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        // The field itself says its name and its fault to a screen reader.
        if (!widget.labelBelow) ...[
          ExcludeSemantics(
            child: Text.rich(
              TextSpan(
                text: widget.label,
                children: [if (widget.optional) TextSpan(text: ' ${words.optional}', style: MedovaText.secondary)],
              ),
              style: MedovaText.strong,
            ),
          ),
          const SizedBox(height: 8),
        ],
        _FieldBox(
          focusNode: _focus,
          error: widget.error != null,
          child: Row(
            crossAxisAlignment: widget.lines > 1 ? CrossAxisAlignment.start : CrossAxisAlignment.center,
            children: [
              Expanded(
                child: MergeSemantics(
                  child: Semantics(
                    label: [widget.label, if (widget.optional) words.optional, ?below].join('، '),
                    child: input,
                  ),
                ),
              ),
              if (widget.password)
                Pressable(
                  onTap: () => setState(() => _hidden = !_hidden),
                  label: _hidden ? words.showPassword : words.hidePassword,
                  child: Center(
                    widthFactor: 1,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 14),
                      child: MedovaIcon(_hidden ? LineIcon.eye : LineIcon.eyeOff, color: MedovaColors.inkSecondary),
                    ),
                  ),
                )
              else if (widget.icon != null)
                IgnorePointer(
                  child: Padding(
                    padding: const EdgeInsetsDirectional.only(end: 16),
                    child: MedovaIcon(widget.icon!, color: MedovaColors.inkSecondary),
                  ),
                ),
            ],
          ),
        ),
        if (widget.labelBelow) ExcludeSemantics(child: _Below(Text(widget.label, style: MedovaText.small))),
        if (widget.error != null)
          FieldError(widget.error!)
        else if (widget.hint != null)
          ExcludeSemantics(child: _Below(Text(widget.hint!, style: MedovaText.small))),
      ],
    );
  }
}

class _Below extends StatelessWidget {
  const _Below(this.child);

  final Widget child;

  @override
  Widget build(BuildContext context) => Padding(padding: const EdgeInsets.only(top: 8), child: child);
}

/// What is wrong with a field, below it, and read out when it appears.
class FieldError extends StatelessWidget {
  const FieldError(this.text, {super.key});

  final String text;

  @override
  Widget build(BuildContext context) => _Below(
    Semantics(
      container: true,
      liveRegion: true,
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: 4,
        children: [
          const Padding(
            padding: EdgeInsets.only(top: 3),
            child: MedovaIcon(LineIcon.circleAlert, size: 16, color: MedovaColors.danger),
          ),
          Expanded(
            child: Text(
              text,
              style: MedovaText.small.copyWith(color: MedovaColors.danger, fontWeight: FontWeight.w600),
            ),
          ),
        ],
      ),
    ),
  );
}

class _FieldBox extends StatelessWidget {
  const _FieldBox({required this.focusNode, required this.error, required this.child});

  final FocusNode focusNode;
  final bool error;
  final Widget child;

  @override
  Widget build(BuildContext context) => ListenableBuilder(
    listenable: focusNode,
    builder: (context, _) => Container(
      constraints: const BoxConstraints(minHeight: 56),
      alignment: Alignment.center,
      decoration: _boxDecoration(focused: focusNode.hasFocus, error: error),
      child: child,
    ),
  );
}

BoxDecoration _boxDecoration({required bool focused, required bool error}) => BoxDecoration(
  color: MedovaColors.surface,
  borderRadius: const BorderRadius.all(MedovaRadius.x16),
  border: Border.all(
    color: error
        ? MedovaColors.danger
        : focused
        ? MedovaColors.primary
        : MedovaColors.border,
    width: error || focused ? 2 : 1.5,
  ),
  boxShadow: focused ? const [BoxShadow(color: MedovaColors.focusRing, spreadRadius: 3)] : null,
);

/// Six digits in six boxes. For the phone it is one field, which takes a paste, Arabic digits and the code that the system offers.
class MedovaCodeField extends StatefulWidget {
  const MedovaCodeField({
    super.key,
    required this.label,
    this.controller,
    this.focusNode,
    this.error,
    this.enabled = true,
    this.autofocus = false,
    this.onChanged,
    this.onCompleted,
  });

  /// Said by a screen reader. The screen shows its own words above.
  final String label;
  final TextEditingController? controller;
  final FocusNode? focusNode;
  final String? error;
  final bool enabled, autofocus;
  final ValueChanged<String>? onChanged;

  /// All six are there.
  final ValueChanged<String>? onCompleted;

  static const length = 6;

  @override
  State<MedovaCodeField> createState() => _MedovaCodeFieldState();
}

class _MedovaCodeFieldState extends State<MedovaCodeField> {
  TextEditingController? _ownController;
  FocusNode? _ownFocus;

  TextEditingController get _controller => widget.controller ?? (_ownController ??= TextEditingController());
  FocusNode get _focus => widget.focusNode ?? (_ownFocus ??= FocusNode());

  @override
  void dispose() {
    _ownController?.dispose();
    _ownFocus?.dispose();
    super.dispose();
  }

  void _changed(String text) {
    widget.onChanged?.call(text);
    if (text.length == MedovaCodeField.length) {
      widget.onCompleted?.call(text);
    }
  }

  @override
  Widget build(BuildContext context) => Column(
    crossAxisAlignment: CrossAxisAlignment.start,
    children: [
      Stack(
        children: [
          ExcludeSemantics(
            child: ListenableBuilder(
              listenable: Listenable.merge([_controller, _focus]),
              builder: (context, _) => Row(
                textDirection: TextDirection.ltr,
                spacing: 8,
                children: [
                  for (var i = 0; i < MedovaCodeField.length; i++)
                    Expanded(
                      child: Container(
                        constraints: const BoxConstraints(minHeight: 64),
                        alignment: Alignment.center,
                        decoration: _boxDecoration(
                          focused: _focus.hasFocus && i == _controller.text.length,
                          error: widget.error != null,
                        ),
                        child: Text(
                          i < _controller.text.length ? _controller.text[i] : '',
                          textDirection: TextDirection.ltr,
                          style: MedovaText.code,
                        ),
                      ),
                    ),
                ],
              ),
            ),
          ),
          Positioned.fill(
            child: MergeSemantics(
              child: Semantics(
                label: [widget.label, ?widget.error].join('، '),
                child: TextField(
                  controller: _controller,
                  focusNode: _focus,
                  enabled: widget.enabled,
                  autofocus: widget.autofocus,
                  expands: true,
                  maxLines: null,
                  showCursor: false,
                  keyboardType: TextInputType.number,
                  textInputAction: TextInputAction.done,
                  autofillHints: const [AutofillHints.oneTimeCode],
                  textDirection: TextDirection.ltr,
                  // The boxes show the digits. These here take the touches, the paste and the voice.
                  style: const TextStyle(color: Color(0x00000000), fontSize: 16),
                  inputFormatters: [const _CodeFormatter()],
                  onChanged: _changed,
                  decoration: const InputDecoration(border: InputBorder.none),
                ),
              ),
            ),
          ),
        ],
      ),
      if (widget.error != null) FieldError(widget.error!),
    ],
  );
}

/// A whole message may be pasted, and the code is the first six digits in it.
class _CodeFormatter extends TextInputFormatter {
  const _CodeFormatter();

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) {
    final digits = asciiDigits(newValue.text).replaceAll(RegExp('[^0-9]'), '');
    final text = digits.length > MedovaCodeField.length ? digits.substring(0, MedovaCodeField.length) : digits;
    return TextEditingValue(
      text: text,
      selection: TextSelection.collapsed(offset: text.length),
    );
  }
}

/// A few choices, all visible, of which one can be chosen.
class MedovaChoice<T> extends StatelessWidget {
  const MedovaChoice({
    super.key,
    required this.label,
    required this.options,
    required this.value,
    required this.onChanged,
    this.error,
  });

  final String label;
  final Map<T, String> options;
  final T? value;
  final ValueChanged<T>? onChanged;
  final String? error;

  @override
  Widget build(BuildContext context) => Semantics(
    container: true,
    explicitChildNodes: true,
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(label, style: MedovaText.strong),
        const SizedBox(height: 8),
        IntrinsicHeight(
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            spacing: 8,
            children: [
              for (final MapEntry(:key, value: text) in options.entries)
                Expanded(
                  child: Pressable(
                    onTap: onChanged == null ? null : () => onChanged!(key),
                    checked: key == value,
                    decoration: key == value
                        ? BoxDecoration(
                            color: MedovaColors.soft,
                            borderRadius: const BorderRadius.all(MedovaRadius.x16),
                            border: Border.all(color: MedovaColors.primary, width: 2),
                          )
                        : _boxDecoration(focused: false, error: error != null),
                    child: Container(
                      constraints: const BoxConstraints(minHeight: 56),
                      padding: const EdgeInsets.all(8),
                      alignment: Alignment.center,
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        spacing: 8,
                        children: [
                          if (key == value) const MedovaIcon(LineIcon.circleCheck, color: MedovaColors.primaryText),
                          Flexible(
                            child: Text(
                              text,
                              style: MedovaText.strong.copyWith(color: key == value ? MedovaColors.primaryText : null),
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
        if (error != null) FieldError(error!),
      ],
    ),
  );
}
