/// The words and the input rules of the server, for the fake. test/contract holds them against the real ones.
library;

const texts = {
  'unauthenticated': 'سجّل الدخول أولًا.',
  'two_factor_required': 'أكمل التحقق بخطوتين أولًا.',
  'not_found': 'العنصر المطلوب غير موجود.',
  'too_many_requests': 'محاولات كثيرة. انتظر قليلًا ثم حاول مرة أخرى.',
  'server_error': 'حدث خطأ غير متوقع. حاول مرة أخرى لاحقًا.',
  'unavailable': 'الخدمة غير متاحة الآن. حاول مرة أخرى لاحقًا.',
  'validation_failed': 'تحقق من البيانات المدخلة.',
  'invalid_login': 'بيانات الدخول أو كلمة المرور غير صحيحة.',
  'invalid_code': 'الرمز غير صحيح أو انتهت صلاحيته. تأكد منه أو اطلب رمزًا جديدًا.',
  'username_taken': 'اسم المستخدم مستخدم من قبل. اختر اسمًا آخر.',
  'contact_taken': 'يوجد حساب بهذا الهاتف أو البريد. سجّل الدخول بدلًا من إنشاء حساب جديد.',
  'contact_in_use': 'هذا الرقم أو البريد مؤكد في حسابك من قبل.',
  'invalid_invitation': 'رمز الدعوة غير صحيح أو انتهت صلاحيته. تأكد منه أو اطلب دعوة جديدة ممن دعاك.',
  'wrong_password': 'كلمة المرور الحالية غير صحيحة.',
  'same_password': 'اختر كلمة مرور تختلف عن الحالية.',
  'last_manager': 'أنت مدير هذه المؤسسة. اطلب من إدارة مدوفا تعيين مدير آخر أولًا.',
  'organization_required': 'اختر المؤسسة التي تعمل فيها الآن.',
  'request_expired': 'انتهى وقت هذا الطلب. اطلب من الطبيب إرسال طلب جديد.',
  'invalid_file_number': 'رقم الملف غير صحيح. راجع أرقامه مع المريض.',
  'already_withdrawn': 'سُحب هذا التسجيل من قبل. حدّث القائمة ثم حاول مرة أخرى.',
  'already_recorded': 'هذا مسجل من قبل.',
  'allergies_recorded': 'توجد حساسية مسجلة، فلا يمكن تسجيل أنه لا توجد حساسية معروفة.',
  'too_many_allergies': 'وصلت إلى أكبر عدد من التسجيلات. اسحب ما لا تحتاجه أولًا.',
};

const actions = {
  'allergies_read': 'اطلع على الحساسية',
  'allergy_added': 'أضاف حساسية إلى ملفك',
  'allergy_withdrawn': 'سحب تسجيلًا كتبه في ملفك',
  'no_allergies_stated': 'سجل أنه لا توجد حساسية معروفة',
};

const withdrawnByPatient = {
  'allergy': 'سُحب التسجيل. يبقى ظاهرًا، مع تاريخ سحبه، لكل طبيب توافق على فتح ملفك، حتى يسألك عنه عند الحاجة.',
  'none_known': 'سُحب قولك إنه لا توجد حساسية معروفة، ولن يظهر للأطباء بعد الآن.',
};

const guessable = 'يجب ألا تحتوي كلمة المرور على رقم هاتفك أو اسم المستخدم.';

const attributes = {
  'first_name': 'الاسم الأول',
  'father_name': 'اسم الأب',
  'family_name': 'اسم العائلة',
  'birth_date': 'تاريخ الميلاد',
  'sex': 'الجنس',
  'phone': 'رقم الهاتف',
  'username': 'اسم المستخدم',
  'email': 'البريد الإلكتروني',
  'password': 'كلمة المرور',
  'channel': 'طريقة استلام الرمز',
  'device_id': 'معرّف الجهاز',
  'challenge_id': 'معرّف طلب التحقق',
  'code': 'رمز التحقق',
  'login': 'رقم الهاتف أو البريد الإلكتروني',
  'to': 'رقم الهاتف أو البريد الإلكتروني',
  'current': 'كلمة المرور الحالية',
  'new': 'كلمة المرور الجديدة',
  'app': 'نوع التطبيق',
  'token': 'رمز الدعوة',
  'file_number': 'رقم الملف',
  'substance': 'المادة المسببة للحساسية',
  'reaction': 'أثر الحساسية',
  'replaces': 'التسجيل المراد تصحيحه',
  'before': 'موضع الصفحة',
};

String invalidChoice(String field) => 'قيمة ${attributes[field]} المختارة غير صحيحة.';

String tooLong(String field, int max) => 'يجب ألا يزيد عدد حروف ${attributes[field]} على $max.';

String asciiDigits(String text) => text.replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
  final digit = match[0]!.codeUnitAt(0);
  return '${digit - (digit < 0x6F0 ? 0x660 : 0x6F0)}';
});

String _withoutSpaces(String text) =>
    asciiDigits(text).replaceAll(RegExp(r'[\p{Z}\p{Cf}\p{Pd}\s]+', unicode: true), '');

/// +2189XXXXXXXX, or null.
String? normalPhone(String typed) {
  final digits = _withoutSpaces(typed).replaceAll(RegExp('[().-/]'), '');
  final match = RegExp(r'^(?:(?:\+|00)?218)?0?(9[0-9]{8})$').firstMatch(digits);
  return match == null ? null : '+218${match[1]}';
}

/// MDV-0000000000, or null.
String? normalFileNumber(String typed) {
  final digits = _withoutSpaces(typed).replaceFirst(RegExp('^MDV', caseSensitive: false), '');
  return RegExp(r'^[0-9]{10}$').hasMatch(digits) && luhn(digits) % 10 == 0 ? 'MDV-$digits' : null;
}

int luhn(String digits) {
  var sum = 0;
  for (var i = 0; i < digits.length; i++) {
    final digit = int.parse(digits[digits.length - 1 - i]) * (i.isOdd ? 2 : 1);
    sum += digit > 9 ? digit - 9 : digit;
  }
  return sum;
}

/// Codes to be read out: in capitals, with what is easily mistaken as the server takes it.
String normalToken(String typed) =>
    _withoutSpaces(typed).toUpperCase().replaceAll('O', '0').replaceAll(RegExp('[IL]'), '1');

bool isId(String text) => RegExp(r'^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$', caseSensitive: false).hasMatch(text);

bool isDay(String text) {
  final day = RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(text) ? DateTime.tryParse('${text}T00:00:00Z') : null;
  return day != null && day.toIso8601String().startsWith(text);
}

int letters(String text) => RegExp(r'\p{L}', unicode: true).allMatches(text).length;

bool isOneScript(String name) => ['Arabic', 'Latin', 'Tifinagh'].any(
  (script) => RegExp(
    "^\\p{Script=$script}[\\p{Script=$script}\\p{Mn}]*(?:[ '’-]\\p{Script=$script}[\\p{Script=$script}\\p{Mn}]*)*\$",
    unicode: true,
  ).hasMatch(name),
);

String plainText(String text) => text
    .replaceAll(RegExp(r'[\u0640\p{Cf}]+', unicode: true), '')
    .replaceAll(RegExp(r'[\p{Z}\s]+', unicode: true), ' ')
    .trim();

String? plainTextFault(String field, String text, int max) => switch (text.runes.length) {
  < 2 => 'يجب ألا يقل عدد حروف ${attributes[field]} عن 2.',
  _ when letters(text) == 0 => 'صيغة ${attributes[field]} غير صحيحة.',
  final length when length > max => tooLong(field, max),
  _ => null,
};

/// Two spellings of the same word are one entry.
String comparable(String name) {
  const from = 'أإآٱةىیک', to = 'ااااهييك';
  return asciiDigits(name.toLowerCase())
      .replaceAll(RegExp('[\u064B-\u065F\u0670]'), '')
      .split('')
      .map((letter) => from.contains(letter) ? to[from.indexOf(letter)] : letter)
      .join();
}
