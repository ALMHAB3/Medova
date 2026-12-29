import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

void _nothing([Object? _]) {}

const patientPlaces = [
  MedovaDestination(LineIcon.house, 'الرئيسية'),
  MedovaDestination(LineIcon.shieldCheck, 'الموافقات', count: 1),
  MedovaDestination(LineIcon.triangleAlert, 'الحساسية'),
  MedovaDestination(LineIcon.userRound, 'حسابي'),
];

const staffPlaces = [
  MedovaDestination(LineIcon.folderLock, 'الملفات'),
  MedovaDestination(LineIcon.building2, 'مؤسساتي'),
  MedovaDestination(LineIcon.userRound, 'حسابي'),
];

/// Every component in each of its forms, with made-up names and numbers. The tests look at each of them, and a test that is not
/// here for one is a component that nobody has looked at.
final Map<String, List<Widget>> samples = {
  'MedovaButton': const [
    MedovaButton('تسجيل الدخول', onPressed: _nothing),
    MedovaButton('إضافة حساسية', icon: LineIcon.plus, onPressed: _nothing),
    MedovaButton.secondary('إعادة المحاولة', icon: LineIcon.refreshCw, onPressed: _nothing),
    MedovaButton.danger('سحب الموافقة', onPressed: _nothing),
    MedovaButton('لا يمكن الآن', onPressed: null),
    MedovaButton('تسجيل الدخول', busy: true, onPressed: _nothing),
  ],
  'MedovaButtonPair': const [
    MedovaButtonPair(MedovaButton('أوافق', onPressed: _nothing), MedovaButton.secondary('أرفض', onPressed: _nothing)),
  ],
  'MedovaLink': const [
    MedovaLink('إنشاء حساب جديد', onPressed: _nothing),
    MedovaLink('تسجيل الخروج', icon: LineIcon.logOut, danger: true, onPressed: _nothing),
    MedovaLink.inline('نسخ الرقم', icon: LineIcon.copy, onPressed: _nothing),
    MedovaLink('لا يمكن الآن', onPressed: null),
  ],
  'MedovaCardButton': const [MedovaCardButton('عرض الطلب', onPressed: _nothing)],
  'MedovaBackButton': const [MedovaBackButton(onPressed: _nothing)],
  'MedovaTile': [for (final tint in MedovaTint.values) MedovaTile(DuoIcon.clock, tint: tint)],
  'MedovaAvatar': const [MedovaAvatar(Drawing.rose), MedovaAvatar(Drawing.stethoscope, color: MedovaAvatar.doctor)],
  'MedovaCard': const [
    MedovaCard(raised: true, child: Text('بطاقة')),
    MedovaCard(onTap: _nothing, child: Text('بطاقة تُضغط')),
  ],
  'MedovaRowCard': const [
    MedovaRowCard(
      leading: MedovaTile(DuoIcon.call, tint: MedovaTint.green),
      title: '+21891*****01',
      titleLtr: true,
      subtitle: 'رقم الهاتف، مؤكد',
      onTap: _nothing,
    ),
    MedovaRowCard(
      leading: MedovaTile(DuoIcon.stethoscope),
      title: 'د. سارة منصور',
      subtitle: 'عيادة النخيل، انتهت أمس',
      trailing: MedovaPill('انتهت', tone: MedovaTone.neutral),
    ),
    MedovaRowCard(
      leading: MedovaTile(DuoIcon.device),
      title: 'هاتف iPhone',
      subtitle: 'آخر استعمال أمس 20:15',
      trailing: MedovaLink.inline('إنهاء', danger: true, onPressed: _nothing),
    ),
  ],
  'MedovaBlobCard': const [
    MedovaCardGrid(
      children: [
        MedovaBlobCard(
          title: 'حساسيتان مسجلتان',
          text: 'البنسلين، الفول السوداني',
          icon: DuoIcon.alert,
          tint: MedovaTint.red,
          onTap: _nothing,
        ),
        MedovaBlobCard(
          title: 'من فتح ملفي',
          text: 'د. سارة منصور، أمس',
          icon: DuoIcon.eye,
          tint: MedovaTint.blue,
          onTap: _nothing,
        ),
      ],
    ),
  ],
  'MedovaTintCard': const [
    MedovaCardGrid(
      children: [
        MedovaTintCard(text: 'يرى اسمك وحساسيتك', icon: DuoIcon.eye, tint: MedovaTint.violet),
        MedovaTintCard(text: 'يستطيع إضافة حساسية', icon: DuoIcon.add, tint: MedovaTint.green),
        MedovaTintCard(text: '24 ساعة، ثم يُغلق وحده', icon: DuoIcon.clock, tint: MedovaTint.orange),
        MedovaTintCard(text: 'تسحب موافقتك متى شئت', icon: DuoIcon.lock, tint: MedovaTint.pink),
      ],
    ),
  ],
  'MedovaCardGrid': const [
    MedovaCardGrid(
      children: [
        MedovaCard(child: Text('واحدة')),
        MedovaCard(child: Text('اثنتان')),
        MedovaCard(child: Text('ثلاث')),
      ],
    ),
  ],
  'MedovaAskCard': const [
    MedovaAskCard(
      title: 'د. عمر فرج يطلب رؤية ملفك',
      text: 'مستشفى الواحة، فرع المدينة',
      drawing: Drawing.stethoscope,
      action: 'عرض الطلب',
      timeLeft: 'بقي 13 دقيقة',
      onPressed: _nothing,
    ),
  ],
  'MedovaAllergyCard': const [
    MedovaAllergyCard(
      substance: 'البنسلين',
      reaction: 'طفح جلدي وحكة',
      recorded: 'سجلتها أنت، 3 نوفمبر',
      action: 'سحب',
      onAction: _nothing,
    ),
    MedovaAllergyCard(substance: 'الفول السوداني', recorded: 'سجلها د. عمر فرج، اليوم'),
  ],
  'MedovaRecordHeader': const [
    MedovaRecordHeader(
      name: 'مريم عادل سالم',
      text: 'الموافقة حتى غدًا، 7:41',
      pill: MedovaPill('بقي 22 ساعة', tone: MedovaTone.success, icon: LineIcon.clock),
    ),
  ],
  'MedovaPill': [for (final tone in MedovaTone.values) MedovaPill('بقي 13 دقيقة', tone: tone, icon: LineIcon.clock)],
  'MedovaNotice': const [
    MedovaNotice(
      icon: LineIcon.shieldCheck,
      title: 'بعد التغيير',
      text: 'تنتهي الجلسات على كل الأجهزة، وتدخل بكلمة المرور الجديدة',
    ),
    MedovaNotice(
      icon: LineIcon.wifiOff,
      title: 'لا يوجد اتصال',
      text: 'ما تراه قُرئ في 9:30',
      tone: MedovaTone.warning,
    ),
    MedovaNotice(icon: LineIcon.circleAlert, title: 'بيانات الدخول أو كلمة المرور غير صحيحة', tone: MedovaTone.danger),
    MedovaNotice(icon: LineIcon.circleCheck, title: 'تغيرت كلمة المرور', tone: MedovaTone.success),
  ],
  'MedovaNote': const [MedovaNote('لا تعطِ الرمز لأحد، حتى لو قال إنه من مدوفا', icon: LineIcon.lock)],
  'MedovaState': const [
    MedovaState(
      drawing: Drawing.lockedFolder,
      title: 'لا أحد يرى ملفك الآن',
      text: 'عندما توافق على طلب طبيب، يظهر هنا اسمه والوقت الباقي وزر السحب',
    ),
    MedovaState(drawing: Drawing.hourglass, tint: MedovaTint.orange, title: 'انتهى وقت هذا الطلب'),
  ],
  'MedovaLoading': const [MedovaLoading(card: true)],
  'MedovaSkeleton': const [MedovaSkeleton(height: 48)],
  'MedovaSteps': const [MedovaSteps(step: 2, of: 3)],
  'MedovaField': const [
    MedovaField(label: 'رقم الهاتف', ltr: true, icon: LineIcon.phone, placeholder: '091 234 5678'),
    MedovaField(
      label: 'البريد الإلكتروني',
      optional: true,
      ltr: true,
      icon: LineIcon.mail,
      placeholder: 'name@example.com',
    ),
    MedovaField(label: 'رقم ملف المريض', ltr: true, error: 'رقم الملف غير صحيح. راجع أرقامه مع المريض.'),
    MedovaField(label: 'اسم الأب', labelBelow: true),
    MedovaField(label: 'ممَّ تتحسس؟', hint: 'دواء أو طعام أو غيره'),
    MedovaField(label: 'ماذا يحدث لك؟', optional: true, lines: 3),
    MedovaField.password(label: 'كلمة المرور', hint: '10 أحرف أو أكثر'),
  ],
  'MedovaCodeField': const [
    MedovaCodeField(label: 'الرمز، 6 أرقام'),
    MedovaCodeField(label: 'الرمز، 6 أرقام', error: 'الرمز غير صحيح أو انتهت صلاحيته.'),
  ],
  'MedovaChoice': const [
    MedovaChoice(label: 'الجنس', options: {'male': 'ذكر', 'female': 'أنثى'}, value: 'female', onChanged: _nothing),
  ],
  'MedovaHeader': const [
    MedovaHeader(title: 'حساب جديد', onBack: _nothing, drawing: Drawing.folder),
    MedovaHeader(title: 'نسيت كلمة المرور', onBack: _nothing),
    MedovaHeader(title: 'من يستطيع رؤية ملفي', drawing: Drawing.shield),
  ],
  'MedovaAccountHeader': const [
    MedovaAccountHeader(
      name: 'د. عمر فرج',
      text: 'مستشفى الواحة',
      drawing: Drawing.stethoscope,
      action: 'تغيير المؤسسة',
      onAction: _nothing,
    ),
  ],
  'MedovaGreeting': const [MedovaGreeting(greeting: 'صباح الخير', name: 'مريم')],
  'MedovaScene': const [MedovaScene(), MedovaScene(height: 168, onBack: _nothing, avatar: Drawing.stethoscope)],
  'MedovaScenePanel': const [
    SizedBox(
      height: 500,
      child: MedovaScenePanel(title: 'مدوفا', text: 'للأطباء والعاملين'),
    ),
  ],
  'MedovaBottomNavigation': const [
    MedovaBottomNavigation(destinations: patientPlaces, current: 0, onSelected: _nothing),
    MedovaBottomNavigation(destinations: staffPlaces, current: 1, onSelected: _nothing),
  ],
  'MedovaSidebar': const [
    SizedBox(
      height: 800,
      child: MedovaSidebar(
        brand: 'مدوفا',
        destinations: staffPlaces,
        current: 0,
        onSelected: _nothing,
        signOutLabel: 'تسجيل الخروج',
        onSignOut: _nothing,
        name: 'د. عمر فرج',
        organization: 'مستشفى الواحة',
      ),
    ),
  ],
  'MedovaDialog': const [
    MedovaDialog(
      child: MedovaState(drawing: Drawing.clock, tint: MedovaTint.orange, title: 'هل ما زلت هنا؟'),
    ),
  ],
  'MedovaSection': const [MedovaSection('انتهت')],
  'MedovaTitle': const [MedovaTitle('بياناتك', text: 'اكتبها كما في بطاقة الهوية')],
  'LtrText': const [LtrText('091 234 5678')],
};
