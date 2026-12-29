import 'package:crypto/crypto.dart';

/// What an authenticator shows at [time] for the address of its QR code.
String authenticatorCode(String otpauthUrl, DateTime time) =>
    totp(Uri.parse(otpauthUrl).queryParameters['secret']!, time.millisecondsSinceEpoch ~/ 30000);

/// RFC 6238 with SHA-1, six digits and steps of 30 seconds.
String totp(String secret, int step) {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  final bits = [for (final letter in secret.split('')) alphabet.indexOf(letter).toRadixString(2).padLeft(5, '0')]
      .join();
  final key = [for (var i = 0; i + 8 <= bits.length; i += 8) int.parse(bits.substring(i, i + 8), radix: 2)];
  // By division, because JavaScript shifts only 32 bits.
  final counter = List.filled(8, 0);
  for (var i = 7, rest = step; i >= 0; i--, rest ~/= 256) {
    counter[i] = rest % 256;
  }
  final hash = Hmac(sha1, key).convert(counter).bytes;
  final at = hash.last & 0x0F;
  final number = (hash[at] & 0x7F) * 0x1000000 + hash[at + 1] * 0x10000 + hash[at + 2] * 0x100 + hash[at + 3];
  return (number % 1000000).toString().padLeft(6, '0');
}
