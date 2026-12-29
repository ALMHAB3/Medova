/// The few words that the components say by themselves, nearly all to a screen reader. To add a language, set another [current].
class MedovaStrings {
  const MedovaStrings({
    this.back = 'رجوع',
    this.showPassword = 'إظهار كلمة المرور',
    this.hidePassword = 'إخفاء كلمة المرور',
    this.loading = 'جارٍ التحميل',
    this.waiting = 'انتظر قليلًا',
    this.optional = '(اختياري)',
    this.step = _step,
    this.badge = _badge,
  });

  final String back, showPassword, hidePassword, loading, waiting, optional;
  final String Function(int step, int of) step;
  final String Function(String item, int count) badge;

  static String _step(int step, int of) => 'الخطوة $step من $of';
  static String _badge(String item, int count) => '$item، الجديد: $count';

  static MedovaStrings current = const MedovaStrings();
}
