import 'dart:ui' show CheckedState, Tristate;

import 'package:flutter/semantics.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:material_ui/material_ui.dart';
import 'package:medova_ui/medova_ui.dart';

import 'support.dart';

void main() {
  test('Arabic and Persian digits become 0-9, and nothing else changes', () {
    expect(asciiDigits('٠٩١-٢٣٤ ۵۶۷۸ أ'), '091-234 5678 أ');
    expect(groupedFileNumber('MDV-1234567890'), 'MDV 1234 5678 90');
  });

  group('button', () {
    testWidgets('a second press does nothing while the answer is awaited', (tester) async {
      var presses = 0;
      await show(tester, onPage([MedovaButton('أوافق', busy: true, onPressed: () => presses++)]));
      await tester.tap(find.byType(MedovaButton));
      expect(presses, 0);
      expect(find.semantics.byLabel('أوافق، انتظر قليلًا'), findsOne);
    });

    testWidgets('can be reached and pressed with the keyboard, and shows where the keyboard is', (tester) async {
      var presses = 0;
      await show(tester, onPage([MedovaButton('أوافق', onPressed: () => presses++)]));
      await tester.sendKeyEvent(LogicalKeyboardKey.tab);
      await tester.pump();
      final ring = tester
          .widgetList<DecoratedBox>(find.descendant(of: find.byType(MedovaButton), matching: find.byType(DecoratedBox)))
          .where((box) => box.position == DecorationPosition.foreground)
          .single;
      expect((ring.decoration as BoxDecoration).border, isNotNull);
      await tester.sendKeyEvent(LogicalKeyboardKey.enter);
      expect(presses, 1);
    });

    testWidgets('two answers are the same size, beside each other or below each other', (tester) async {
      const pair = [
        MedovaButtonPair(MedovaButton('أوافق', onPressed: null), MedovaButton.secondary('أرفض', onPressed: null)),
      ];
      await show(tester, onPage(pair));
      Rect of(String text) => tester.getRect(find.widgetWithText(MedovaButton, text));
      expect(of('أوافق').size, of('أرفض').size);
      expect(of('أوافق').left, greaterThan(of('أرفض').right), reason: 'the first is at the right in Arabic');
      await show(tester, onPage(pair), width: 320, scale: 2);
      expect(of('أوافق').width, of('أرفض').width);
      expect(of('أوافق').bottom, lessThan(of('أرفض').top));
    });
  });

  group('field', () {
    testWidgets('says its name and its fault to a screen reader', (tester) async {
      await show(tester, onPage(const [MedovaField(label: 'رقم الهاتف', ltr: true, error: 'الرقم غير صحيح.')]));
      final field = tester.getSemantics(find.byType(TextField)).getSemanticsData();
      expect(field.label, contains('رقم الهاتف'));
      expect(field.label, contains('الرقم غير صحيح.'));
      expect(field.flagsCollection.isTextField, isTrue);
      expect(field.flagsCollection.isLiveRegion, isFalse);
      expect(find.semantics.byFlag(SemanticsFlag.isLiveRegion), findsOne);
    });

    testWidgets('a phone is written from left to right at the right edge, also with Arabic digits', (tester) async {
      final text = TextEditingController();
      addTearDown(text.dispose);
      await show(tester, onPage([MedovaField(label: 'رقم الهاتف', ltr: true, controller: text)]));
      await tester.enterText(find.byType(TextField), '٠٩١٢٣٤٥٦٧٨');
      expect(text.text, '0912345678');
      final field = tester.widget<TextField>(find.byType(TextField));
      expect((field.textDirection, field.textAlign), (TextDirection.ltr, TextAlign.right));
    });

    testWidgets('a password is hidden until the eye is pressed, and is never changed', (tester) async {
      final text = TextEditingController();
      addTearDown(text.dispose);
      await show(tester, onPage([MedovaField.password(label: 'كلمة المرور', controller: text)]));
      await tester.enterText(find.byType(TextField), 'سر١٢٣');
      expect(text.text, 'سر١٢٣');
      bool hidden() => tester.widget<EditableText>(find.byType(EditableText)).obscureText;
      expect(hidden(), isTrue);
      expect(find.semantics.byLabel('إظهار كلمة المرور'), findsOne);
      await tester.tap(_eye);
      await tester.pump();
      expect(hidden(), isFalse);
      expect(find.semantics.byLabel('إخفاء كلمة المرور'), findsOne);
    });
  });

  group('code', () {
    testWidgets('takes a pasted message with Arabic digits, and reports the code once', (tester) async {
      final done = <String>[];
      await show(tester, onPage([MedovaCodeField(label: 'الرمز، 6 أرقام', onCompleted: done.add)]));
      await tester.enterText(find.byType(TextField), 'رمز مدوفا ٤٨٢ ٩١٣ صالح 10 دقائق');
      await tester.pump();
      expect(done, ['482913']);
      final boxes = [for (final digit in '482913'.split('')) tester.getCenter(find.text(digit)).dx];
      expect(boxes, [...boxes]..sort(), reason: 'from left to right');
    });

    testWidgets('is one field for a screen reader and for the code that the system offers', (tester) async {
      await show(tester, onPage(const [MedovaCodeField(label: 'الرمز، 6 أرقام', error: 'الرمز غير صحيح.')]));
      expect(find.byType(TextField), findsOne);
      expect(tester.widget<TextField>(find.byType(TextField)).autofillHints, [AutofillHints.oneTimeCode]);
      final data = tester.getSemantics(find.byType(TextField)).getSemanticsData();
      expect(data.label, allOf(contains('الرمز، 6 أرقام'), contains('الرمز غير صحيح.')));
    });
  });

  testWidgets('a choice is one of several for a screen reader', (tester) async {
    String? chosen = 'male';
    await show(
      tester,
      StatefulBuilder(
        builder: (context, setState) => onPage([
          MedovaChoice(
            label: 'الجنس',
            options: const {'male': 'ذكر', 'female': 'أنثى'},
            value: chosen,
            onChanged: (value) => setState(() => chosen = value),
          ),
        ]),
      ),
    );
    await tester.tap(find.text('أنثى'));
    await tester.pump();
    expect(chosen, 'female');
    final data = find.semantics.byLabel('أنثى').evaluate().single.getSemanticsData();
    expect(data.flagsCollection.isChecked, CheckedState.isTrue);
    expect(data.flagsCollection.isInMutuallyExclusiveGroup, isTrue);
  });

  testWidgets('the navigation says where we are and how many wait', (tester) async {
    int? went;
    await show(
      tester,
      Scaffold(
        bottomNavigationBar: MedovaBottomNavigation(
          destinations: const [
            MedovaDestination(LineIcon.house, 'الرئيسية'),
            MedovaDestination(LineIcon.shieldCheck, 'الموافقات', count: 2),
          ],
          current: 0,
          onSelected: (i) => went = i,
        ),
      ),
    );
    expect(
      find.semantics.byLabel('الرئيسية').evaluate().single.getSemanticsData().flagsCollection.isSelected,
      Tristate.isTrue,
    );
    expect(find.semantics.byLabel('الموافقات، الجديد: 2'), findsOne);
    await tester.tap(find.text('الموافقات'));
    expect(went, 1);
  });

  testWidgets('drawings and icons say nothing', (tester) async {
    await show(
      tester,
      onPage(const [
        MedovaDrawing(Drawing.rose, size: 48),
        MedovaDuoIcon(DuoIcon.alert),
        MedovaIcon(LineIcon.lock),
        SizedBox(width: 200, height: 100, child: MedovaHospital()),
      ]),
    );
    expect(find.semantics.byFlag(SemanticsFlag.isImage), findsNothing);
  });

  testWidgets('loading is said in words and stands still', (tester) async {
    await show(tester, onPage(const [MedovaLoading()]));
    expect(find.semantics.byLabel('جارٍ التحميل'), findsOne);
    expect(tester.hasRunningAnimations, isFalse);
  });

  for (final (width, kind) in [(390.0, BottomSheet), (1280.0, MedovaDialog)]) {
    testWidgets('a confirmation at $width wide answers yes only to its button', (tester) async {
      final answers = <bool>[];
      await show(
        tester,
        Builder(
          builder: (context) => onPage([
            MedovaButton(
              'سحب',
              onPressed: () async => answers.add(
                await confirmMedova(
                  context,
                  title: 'سحب الموافقة؟',
                  text: 'لن ترى الطبيبة ملفك بعد السحب',
                  confirm: 'اسحب الموافقة',
                  cancel: 'رجوع',
                ),
              ),
            ),
          ]),
        ),
        width: width,
      );
      Future<void> open() async {
        await tester.tap(find.text('سحب'));
        await tester.pumpAndSettle();
        expect(find.byType(kind), findsOne);
      }

      await open();
      await tester.tap(find.text('اسحب الموافقة'));
      await tester.pumpAndSettle();
      await open();
      await tester.tap(find.text('رجوع'));
      await tester.pumpAndSettle();
      await open();
      await tester.tapAt(const Offset(5, 5));
      await tester.pumpAndSettle();
      expect(answers, [true, false, false]);
    });
  }

  group('page', () {
    Widget page({int rows = 30}) => MedovaPage(
      header: MedovaHeader(title: 'حساب جديد', onBack: () {}, drawing: Drawing.folder),
      footer: [MedovaButton('التالي', onPressed: () {})],
      children: [for (var i = 0; i < rows; i++) SizedBox(height: 60, child: Text('سطر $i'))],
    );

    testWidgets('keeps the header and the action in place while the middle scrolls', (tester) async {
      await show(tester, page());
      final button = tester.getRect(find.byType(MedovaButton));
      expect(button.bottom, lessThanOrEqualTo(844));
      await tester.drag(find.byType(CustomScrollView), const Offset(0, -300));
      await tester.pump();
      expect(tester.getRect(find.byType(MedovaButton)), button);
      expect(tester.getTopLeft(find.byType(MedovaHeader)).dy, 0);
    });

    testWidgets('with little room or large text everything scrolls, and the action can be reached', (tester) async {
      for (final (height, scale) in [(400.0, 1.0), (640.0, 2.0)]) {
        await show(tester, page(), width: 320, height: height, scale: scale);
        expect(tester.takeException(), isNull);
        await tester.scrollUntilVisible(find.byType(MedovaButton), 400, scrollable: find.byType(Scrollable).first);
        await tester.pump();
        expect(tester.getRect(find.byType(MedovaButton)).bottom, lessThanOrEqualTo(height));
      }
    });

    testWidgets('what lies on the coloured header is above it, whatever the size of the text', (tester) async {
      for (final scale in [1.0, 2.0]) {
        var presses = 0;
        await show(
          tester,
          MedovaPage(
            header: const MedovaGreeting(greeting: 'صباح الخير', name: 'مريم'),
            bodyPadding: EdgeInsets.zero,
            children: [MedovaCard(onTap: () => presses++, child: const Text('رقم ملفك'))],
          ),
          scale: scale,
        );
        await tester.tapAt(tester.getTopLeft(find.byType(MedovaCard)) + const Offset(100, 10));
        expect(presses, 1);
        final layers = tester.widget<CustomScrollView>(find.byType(CustomScrollView));
        expect(layers.paintOrder, SliverPaintOrder.lastIsTop);
      }
    });

    testWidgets('a short page with large text keeps its action at the lower edge', (tester) async {
      await show(tester, page(rows: 1), height: 844, scale: 2);
      expect(tester.getRect(find.byType(MedovaButton)).bottom, closeTo(844 - 24, 1));
    });

    testWidgets('what is typed stays when the keyboard takes the room', (tester) async {
      Widget form() => MedovaPage(
        header: const MedovaHeader(title: 'حساب جديد'),
        footer: [MedovaButton('التالي', onPressed: () {})],
        children: const [MedovaField(label: 'الاسم')],
      );
      await show(tester, form());
      await tester.enterText(find.byType(TextField), 'مريم');
      tester.view.viewInsets = const FakeViewPadding(bottom: 400);
      await tester.pump();
      await tester.pump();
      expect(find.text('مريم'), findsOne);
      expect(tester.widget<EditableText>(find.byType(EditableText)).focusNode.hasFocus, isTrue);
    });
  });
}

final _eye = find.byWidgetPredicate((widget) => widget is MedovaIcon && widget.icon == LineIcon.eye);
