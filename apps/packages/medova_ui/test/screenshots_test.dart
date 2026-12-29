@Tags(['screenshots'])
library;

import 'dart:io';
import 'dart:ui' as ui;

import 'package:flutter/rendering.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

import 'samples.dart';

/// Pictures of the approved drawings put together from the components, to hold beside docs/design/login-consent:
/// flutter test --dart-define=screenshots=/some/folder test/screenshots_test.dart
const _folder = String.fromEnvironment('screenshots');

void _nothing([Object? _]) {}

TextEditingController _typed(String text) => TextEditingController(text: text);

final Map<String, Widget Function()> _phones = {
  '1-login': () => MedovaPage(
    header: const MedovaScene(),
    bodyPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
    footer: const [
      MedovaButton('تسجيل الدخول', onPressed: _nothing),
      MedovaLink('إنشاء حساب جديد', onPressed: _nothing),
    ],
    children: [
      const MedovaTitle('أهلًا بك في مدوفا', text: 'ملفك الصحي، تفتحه أنت لمن تريد'),
      const SizedBox(height: 16),
      MedovaField(
        label: 'رقم الهاتف أو البريد الإلكتروني',
        ltr: true,
        icon: LineIcon.user,
        controller: _typed('091 234 5678'),
      ),
      const SizedBox(height: 16),
      MedovaField.password(label: 'كلمة المرور', controller: _typed('0000000000')),
      const Row(children: [MedovaLink.inline('نسيت كلمة المرور؟', onPressed: _nothing)]),
    ],
  ),
  '1-register': () => MedovaPage(
    header: const MedovaHeader(title: 'حساب جديد', onBack: _nothing, drawing: Drawing.folder),
    footer: const [MedovaButton('التالي', onPressed: _nothing)],
    children: [
      const MedovaSteps(step: 1, of: 3),
      const SizedBox(height: 24),
      const MedovaTitle('بياناتك', text: 'اكتبها كما في بطاقة الهوية'),
      const SizedBox(height: 24),
      Row(
        spacing: 8,
        children: [
          Expanded(
            child: MedovaField(label: 'اسمك', labelBelow: true, controller: _typed('مريم')),
          ),
          Expanded(
            child: MedovaField(label: 'اسم الأب', labelBelow: true, controller: _typed('عادل')),
          ),
          Expanded(
            child: MedovaField(label: 'اللقب', labelBelow: true, controller: _typed('سالم')),
          ),
        ],
      ),
      const SizedBox(height: 24),
      const MedovaChoice(
        label: 'الجنس',
        options: {'male': 'ذكر', 'female': 'أنثى'},
        value: 'female',
        onChanged: _nothing,
      ),
    ],
  ),
  '1-code': () => MedovaPage(
    header: const MedovaHeader(title: 'حساب جديد', onBack: _nothing, drawing: Drawing.folder),
    footer: const [
      MedovaButton('تأكيد وإنشاء الحساب', onPressed: _nothing),
      MedovaLink('تغيير الرقم', onPressed: _nothing),
    ],
    children: [
      const MedovaSteps(step: 3, of: 3),
      const SizedBox(height: 24),
      MedovaTitle('أكّد رقم هاتفك', text: 'أرسلنا رمزًا من 6 أرقام إلى ${ltr('091 234 5678')}'),
      const SizedBox(height: 24),
      MedovaCodeField(label: 'الرمز', controller: _typed('4072')),
      const SizedBox(height: 16),
      const MedovaNote('لا تعطِ الرمز لأحد، حتى لو قال إنه من مدوفا', icon: LineIcon.lock),
    ],
  ),
  '2-home': () => MedovaPage(
    header: const MedovaGreeting(greeting: 'صباح الخير', name: 'مريم'),
    navigation: const MedovaBottomNavigation(destinations: patientPlaces, current: 0, onSelected: _nothing),
    bodyPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
    children: [
      MedovaCard(
        raised: true,
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text('رقم ملفك، قله للطبيب', style: MedovaText.small),
                  LtrText(groupedFileNumber('MDV-4821093752'), style: MedovaText.title.copyWith(height: 1.3)),
                  const MedovaLink.inline('نسخ الرقم', icon: LineIcon.copy, onPressed: _nothing),
                ],
              ),
            ),
            const MedovaDrawing(Drawing.folder, size: 80),
          ],
        ),
      ),
      const SizedBox(height: 12),
      ...samples['MedovaAskCard']!,
      const MedovaSection('ملفك'),
      ...samples['MedovaBlobCard']!,
    ],
  ),
  '2-request': () => MedovaPage(
    header: const MedovaScene(height: 168, onBack: _nothing, avatar: Drawing.stethoscope),
    footer: const [
      MedovaButtonPair(MedovaButton('أوافق', onPressed: _nothing), MedovaButton.secondary('أرفض', onPressed: _nothing)),
    ],
    bodyPadding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
    children: [
      Text('د. عمر فرج', textAlign: TextAlign.center, style: MedovaText.title),
      Text('مستشفى الواحة، فرع المدينة', textAlign: TextAlign.center, style: MedovaText.secondary),
      const SizedBox(height: 24),
      Wrap(
        alignment: WrapAlignment.spaceBetween,
        crossAxisAlignment: WrapCrossAlignment.center,
        children: [
          Text('يطلب رؤية ملفك', style: MedovaText.large),
          const MedovaPill('بقي 13 دقيقة', tone: MedovaTone.warning, icon: LineIcon.clock),
        ],
      ),
      const SizedBox(height: 12),
      ...samples['MedovaTintCard']!,
      const SizedBox(height: 12),
      const MedovaNote('وافق إن كنت عنده أو طلبت منه ذلك. إن رفضت، يعرف أنك رفضت'),
    ],
  ),
  '2-consents': () => MedovaPage(
    header: const MedovaHeader(title: 'من يستطيع رؤية ملفي', drawing: Drawing.shield),
    navigation: const MedovaBottomNavigation(destinations: patientPlaces, current: 1, onSelected: _nothing),
    children: [
      for (final card in samples['MedovaRowCard']!) Padding(padding: const EdgeInsets.only(bottom: 12), child: card),
      const MedovaSection('انتهت'),
      for (final card in samples['MedovaAllergyCard']!)
        Padding(padding: const EdgeInsets.only(bottom: 12), child: card),
    ],
  ),
  '2-empty': () => MedovaPage(
    header: const MedovaHeader(title: 'من يستطيع رؤية ملفي', drawing: Drawing.shield),
    navigation: const MedovaBottomNavigation(destinations: patientPlaces, current: 1, onSelected: _nothing),
    children: [const SizedBox(height: 24), samples['MedovaState']!.first],
  ),
  '4-problems': () => MedovaPage(
    header: const MedovaAccountHeader(
      name: 'د. عمر فرج',
      text: 'مستشفى الواحة',
      drawing: Drawing.stethoscope,
      action: 'تغيير المؤسسة',
      onAction: _nothing,
    ),
    children: [
      for (final notice in samples['MedovaNotice']!) Padding(padding: const EdgeInsets.only(bottom: 12), child: notice),
      const MedovaLoading(),
    ],
  ),
};

final Map<String, Widget Function()> _computers = {
  '7-computer-login': () => Scaffold(
    body: Row(
      children: [
        Expanded(
          child: Center(
            child: SizedBox(
              width: 400,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                spacing: 16,
                children: [
                  const MedovaTitle('تسجيل الدخول', text: 'بالرقم الذي وصلتك عليه الدعوة'),
                  MedovaField(
                    label: 'رقم الهاتف أو البريد الإلكتروني',
                    ltr: true,
                    icon: LineIcon.user,
                    controller: _typed('091 234 5678'),
                  ),
                  MedovaField.password(label: 'كلمة المرور', controller: _typed('0000000000')),
                  const MedovaButton('تسجيل الدخول', onPressed: _nothing),
                ],
              ),
            ),
          ),
        ),
        const Expanded(
          child: MedovaScenePanel(title: 'مدوفا', text: 'للأطباء والعاملين'),
        ),
      ],
    ),
  ),
  '8-computer-record': () => Scaffold(
    body: Row(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        (samples['MedovaSidebar']!.single as SizedBox).child!,
        Expanded(
          child: Padding(
            padding: const EdgeInsets.all(32),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: 16,
              children: [
                const MedovaTitle('الملفات', text: 'الملف يفتحه المريض لك، 24 ساعة في كل مرة'),
                ...samples['MedovaRecordHeader']!,
                ...samples['MedovaAllergyCard']!,
                const MedovaButton('إضافة حساسية', icon: LineIcon.plus, onPressed: _nothing),
              ],
            ),
          ),
        ),
      ],
    ),
  ),
};

void main() {
  for (final (screens, size, scale, suffix) in [
    (_phones, const Size(390, 844), 1.0, ''),
    (_phones, const Size(320, 700), 2.0, '-large'),
    (_computers, const Size(1280, 800), 1.0, ''),
  ]) {
    for (final MapEntry(key: name, value: screen) in screens.entries) {
      testWidgets('$name$suffix', skip: _folder.isEmpty, (tester) async {
        debugDisableShadows = false;
        tester.view.physicalSize = size * 2;
        tester.view.devicePixelRatio = 2;
        tester.view.padding = suffix.isEmpty && size.width < 900
            ? const FakeViewPadding(top: 88)
            : FakeViewPadding.zero;
        tester.platformDispatcher.textScaleFactorTestValue = scale;
        addTearDown(tester.view.reset);
        addTearDown(tester.platformDispatcher.clearAllTestValues);
        const picture = ValueKey('picture');
        await tester.pumpWidget(
          RepaintBoundary(
            key: picture,
            child: MaterialApp(
              debugShowCheckedModeBanner: false,
              theme: medovaTheme(),
              builder: (context, page) => Directionality(textDirection: TextDirection.rtl, child: page!),
              home: screen(),
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 400));
        expect(tester.takeException(), isNull);
        await tester.runAsync(() async {
          final image = await tester.renderObject<RenderRepaintBoundary>(find.byKey(picture)).toImage(pixelRatio: 2);
          final png = (await image.toByteData(format: ui.ImageByteFormat.png))!;
          File('$_folder/$name$suffix.png')
            ..createSync(recursive: true)
            ..writeAsBytesSync(png.buffer.asUint8List());
        });
        debugDisableShadows = true;
      });
    }
  }
}
