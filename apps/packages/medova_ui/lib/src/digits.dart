import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';

/// Turns Arabic and Persian digits into 0-9, as the server does.
String asciiDigits(String text) => text.replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
  final digit = match[0]!.codeUnitAt(0);
  return String.fromCharCode(0x30 + digit - (digit < 0x6F0 ? 0x660 : 0x6F0));
});

/// Digits from an Arabic keyboard become 0-9 while they are typed. Never for a password: the server takes that as it is typed.
class AsciiDigitsFormatter extends TextInputFormatter {
  const AsciiDigitsFormatter();

  @override
  TextEditingValue formatEditUpdate(TextEditingValue oldValue, TextEditingValue newValue) =>
      newValue.copyWith(text: asciiDigits(newValue.text));
}

/// A phone, email, code or file number: from left to right, also inside Arabic text.
class LtrText extends StatelessWidget {
  const LtrText(this.text, {super.key, this.style});

  final String text;
  final TextStyle? style;

  @override
  Widget build(BuildContext context) => Text(text, style: style, textDirection: TextDirection.ltr);
}

/// The same inside a sentence: "أرسلنا رمزًا إلى ${ltr(phone)}".
String ltr(String text) => '\u2066$text\u2069';

/// MDV-0000000000 as people read it out: MDV 0000 0000 00.
String groupedFileNumber(String number) {
  final digits = number.replaceAll(RegExp('[^0-9]'), '');
  return [
    'MDV',
    for (var i = 0; i < digits.length; i += 4) digits.substring(i, i + 4 > digits.length ? digits.length : i + 4),
  ].join(' ');
}
