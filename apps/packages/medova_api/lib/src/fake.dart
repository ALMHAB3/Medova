import 'dart:async';
import 'dart:convert';
import 'dart:math';

import 'api.dart';
import 'failures.dart';
import 'fake_text.dart';
import 'session.dart';
import 'totp.dart';
import 'transport.dart';

/// The application on one device, with a [FakeMedovaServer] behind it.
///
/// Several may share a server: a patient and a doctor, or two devices of one person. The same tests run against this and
/// against the real server (test/contract), so that it cannot drift from it.
final class FakeMedovaApi extends MedovaApi {
  factory FakeMedovaApi({
    required AccountKind kind,
    FakeMedovaServer? server,
    SessionStore? store,
    Duration timeLimit = const Duration(seconds: 15),
    List<Duration> pauses = const [Duration.zero, Duration.zero],
  }) {
    final line = FakeLine(server ?? FakeMedovaServer());
    return FakeMedovaApi._(
      line,
      kind: kind,
      store: store ?? MemorySessionStore(),
      timeLimit: timeLimit,
      pauses: pauses,
    );
  }

  FakeMedovaApi._(this.line, {required super.kind, required super.store, super.timeLimit, super.pauses})
    : super(transport: line);

  /// The connection of this device, to break it.
  final FakeLine line;

  FakeMedovaServer get server => line.server;

  @override
  DateTime localNow() => server.now;
}

/// How the connection of a device behaves.
final class FakeLine implements Transport {
  FakeLine(this.server);

  final FakeMedovaServer server;
  static int _devices = 0;
  final String _address = 'device ${_devices++}';

  /// Nothing leaves the device.
  bool offline = false;

  /// So many requests reach the server, and their answers are lost.
  int loseAnswers = 0;

  /// Until this completes, answers stay on the way.
  Future<void>? hold;

  /// Everything that has reached the server, as "POST /auth/login".
  final List<String> arrived = [];

  @override
  Future<WireResponse> send(WireRequest request, {required Future<void> abort}) async {
    await null;
    if (offline) {
      throw const OfflineFailure(mayHaveArrived: false);
    }
    arrived.add('${request.method} ${request.path}');
    final answer = server.handle(request, address: _address);
    if (loseAnswers > 0) {
      loseAnswers--;
      throw const OfflineFailure();
    }
    if (hold case final hold?) {
      await Future.any([hold, abort]);
    }
    return answer;
  }
}

/// A message that the server has sent.
final class FakeMessage {
  const FakeMessage(this.to, {this.code, this.invitation, this.notice});

  final String to;
  final String? code, invitation, notice;
}

/// Medova's server in memory, for the addresses that the applications use, with the rules of backend/.
final class FakeMedovaServer {
  FakeMedovaServer({DateTime? now, int seed = 1}) : now = now ?? DateTime.utc(2026, 12, 1, 10), _random = Random(seed);

  /// Moves only when it is told to.
  DateTime now;

  void advance(Duration time) => now = now.add(time);

  /// Everything sent, the latest last.
  final List<FakeMessage> messages = [];

  /// Answers every request with this status, as during maintenance. Null to work again.
  int? broken;

  final Random _random;
  int _ids = 0;
  final _users = <_User>[];
  final _tokens = <_Token>[];
  final _challenges = <_Challenge>[];
  final _organizations = <_Organization>[];
  final _memberships = <_Membership>[];
  final _requests = <_Request>[];
  final _consents = <_Consent>[];
  final _entries = <_Entry>[];
  final _access = <_Access>[];
  final _limits = <String, List<(DateTime, Object)>>{};

  // What the applications cannot do themselves.

  String addOrganization({
    String name = 'مستشفى المثال',
    String type = 'hospital',
    String city = 'مدينة المثال',
    List<String> branches = const [],
  }) {
    final organization = _Organization(_id(), name, type, city, [
      for (final branch in branches) (id: _id(), name: branch),
    ]);
    _organizations.add(organization);
    return organization.id;
  }

  /// Works from now on in the institution, and gets an invitation if the person has no account yet.
  void addStaff({
    required String organization,
    required String phone,
    required String fullName,
    String role = 'doctor',
    String? branch,
  }) {
    final number = normalPhone(phone)!;
    var user = _users.where((user) => user.kind == 'staff' && user.phone == number).firstOrNull;
    if (user == null) {
      _users.add(user = _User(_id(), 'staff', phone: number));
    }
    final place = _organizations.firstWhere((item) => item.id == organization);
    _memberships.add(
      _Membership(_id(), user, place, role, fullName, place.branches.where((item) => item.name == branch).firstOrNull),
    );
    if (user.password == null) {
      user.invitation = _readable(5, 4);
      user.invitationExpires = now.add(const Duration(hours: 48));
      messages.add(FakeMessage(number, invitation: user.invitation));
    }
  }

  void suspend(String organization, {bool suspended = true}) =>
      _organizations.firstWhere((item) => item.id == organization).suspended = suspended;

  /// Takes every role in the institution from the person.
  void removeStaff({required String organization, required String phone}) {
    for (final item in _memberships) {
      if (item.organization.id == organization && item.user.phone == normalPhone(phone)) {
        item.ended ??= now;
      }
    }
  }

  /// Ends every session of the person, as an administrator or a stolen phone would.
  void endSessions(String phone) => _tokens.removeWhere((token) => token.user.phone == normalPhone(phone));

  /// The latest code sent there.
  String codeFor(String to) =>
      messages.lastWhere((item) => item.to == (normalPhone(to) ?? to) && item.code != null).code!;

  String invitationFor(String phone) =>
      messages.lastWhere((item) => item.to == normalPhone(phone) && item.invitation != null).invitation!;

  // The answers.

  WireResponse handle(WireRequest request, {String address = ''}) {
    final headers = {'content-type': 'application/json', 'date': _httpDate(now)};
    try {
      if (broken case final status?) {
        throw _Refusal(status == 503 ? 'unavailable' : 'server_error', status: status);
      }
      final (status, answer) = _route(request, address);
      return WireResponse(status, headers: headers, body: answer == null ? '' : jsonEncode(answer));
    } on _Refusal catch (e) {
      return WireResponse(
        e.status,
        headers: {...headers, if (e.wait != null) 'retry-after': '${e.wait}'},
        body: jsonEncode({
          'error': {'code': e.code, 'message': e.message, 'fields': ?e.fields},
        }),
      );
    }
  }

  (int, Object?) _route(WireRequest request, String address) {
    final path = request.path.split('/').skip(1).toList();
    final input = _clean(request.body);
    if (path[0] == 'auth' && const {'register', 'login', 'recover', 'invitation'}.contains(path[1])) {
      _take('auth-requests', address, 30, const Duration(minutes: 1));
      return switch ((request.method, request.path)) {
        ('POST', '/auth/register') => _register(input),
        ('POST', '/auth/register/verify') => _verifyRegistration(input, request),
        ('POST', '/auth/login') => _login(input, request, address),
        ('POST', '/auth/recover') => _startRecovery(input),
        ('POST', '/auth/recover/complete') => _completeRecovery(input),
        ('POST', '/auth/invitation/accept') => _acceptInvitation(input),
        _ => throw _Refusal.of('not_found', 404),
      };
    }

    final token = _signedIn(request);
    final user = token.user;
    final isStaff = user.kind == 'staff';
    void only(String kind) => user.kind == kind ? null : throw _Refusal.of('not_found', 404);
    void passed() => isStaff && !token.passed ? throw _Refusal.of('two_factor_required', 403) : null;

    switch ((request.method, path)) {
      case ('POST', ['auth', 'logout']):
        _tokens.remove(token);
        return (204, null);
      case ('POST', ['auth', 'two-factor', final step]):
        only('staff');
        return switch (step) {
          'setup' => _setUpTwoFactor(token, input),
          'confirm' => _confirmTwoFactor(token, input),
          'verify' => _verifyTwoFactor(token, input),
          _ => throw _Refusal.of('not_found', 404),
        };
      case (final method, ['auth', final part, ...final rest]):
        if (part == 'organizations') {
          only('staff');
        }
        passed();
        return switch ((method, part, rest)) {
          ('GET', 'sessions', []) => _listSessions(token),
          ('DELETE', 'sessions', [final id]) => _endSession(user, id),
          ('POST', 'password', []) => _changePassword(token, input),
          ('POST', 'contacts', []) => _startContact(token, input),
          ('POST', 'contacts', ['verify']) => _verifyContact(token, input),
          ('GET', 'organizations', []) => _listOrganizations(user),
          ('DELETE', 'organizations', [final id]) => _leave(user, id),
          _ => throw _Refusal.of('not_found', 404),
        };
      case (final method, ['me', ...final rest]):
        only('patient');
        return switch ((method, rest)) {
          ('GET', []) => _profile(user),
          ('GET', ['consent-requests']) => _received(user),
          ('POST', ['consent-requests', final id, 'approve']) => _answer(user, id, 'approved'),
          ('POST', ['consent-requests', final id, 'decline']) => _answer(user, id, 'declined'),
          ('GET', ['consents']) => _given(user),
          ('DELETE', ['consents', final id]) => _revoke(user, id),
          ('GET', ['allergies']) => (200, _overview(user, user)),
          ('POST', ['allergies']) => _ownChange(user, () => (201, {'id': _addAllergy(user, user, null, input)})),
          ('POST', ['allergies', 'none-known']) => _ownChange(
            user,
            () => (201, {'id': _stateNoneKnown(user, user, null)}),
          ),
          ('DELETE', ['allergies', final id]) => _ownChange(user, () => _withdrawOwn(user, id)),
          ('GET', ['access-log']) => _accessLog(user, request.query['before']),
          _ => throw _Refusal.of('not_found', 404),
        };
      case (final method, ['organization', ...final rest]):
        only('staff');
        passed();
        final work = _workplace(user, request.headers['x-organization-id'], anyRole: rest.isEmpty);
        return switch ((method, rest)) {
          ('GET', []) => (
            200,
            {
              'id': work.organization.id,
              'name': work.organization.name,
              'type': work.organization.type,
              'city': work.organization.city,
              'branches': [
                for (final branch in [...work.organization.branches]..sort((a, b) => a.name.compareTo(b.name)))
                  {'id': branch.id, 'name': branch.name},
              ],
            },
          ),
          ('POST', ['consent-requests']) => _ask(work, input),
          ('GET', ['consent-requests']) => (
            200,
            {
              'requests': [
                for (final item in _requests.reversed)
                  if (_isAskedBy(item, work) && (_status(item) == 'pending' || _open(item) != null))
                    {'id': item.id, ..._shownRequest(item)},
              ],
            },
          ),
          ('GET', ['consent-requests', final id]) => (
            200,
            _shownRequest(
              _requests.where((item) => item.id == id && _isAskedBy(item, work)).firstOrNull ??
                  (throw _Refusal.of('not_found', 404)),
            ),
          ),
          ('GET', ['patients', final id, 'allergies']) => _record(
            work,
            id,
            'allergies_read',
            (patient) => (200, _overview(patient, user)),
          ),
          ('POST', ['patients', final id, 'allergies']) => _record(
            work,
            id,
            'allergy_added',
            (patient) => (201, {'id': _addAllergy(patient, user, work, input)}),
          ),
          ('POST', ['patients', final id, 'allergies', 'none-known']) => _record(
            work,
            id,
            'no_allergies_stated',
            (patient) => (201, {'id': _stateNoneKnown(patient, user, work)}),
          ),
          ('DELETE', ['patients', final id, 'allergies', final entry]) => _record(
            work,
            id,
            'allergy_withdrawn',
            (patient) => _withdraw(patient, user, entry) ? (204, null) : (204, 'unchanged'),
          ),
          _ => throw _Refusal.of('not_found', 404),
        };
    }
    throw _Refusal.of('not_found', 404);
  }

  // Registration, sign-in and recovery.

  (int, Object?) _register(Map<String, String?> input) {
    final clean = {
      ...input,
      'birth_date': input['birth_date'] == null ? null : asciiDigits(input['birth_date']!),
      'phone': normalPhone(input['phone'] ?? '') ?? input['phone'],
      'username': input['username']?.toLowerCase(),
      'email': input['email']?.toLowerCase(),
    };
    final phone = normalPhone(clean['phone'] ?? '');
    final tripoli = now.add(const Duration(hours: 2));
    final youngest = '${'${tripoli.year - 16}'.padLeft(4, '0')}-${_two(tripoli.month)}-${_two(tripoli.day)}';
    _check(
      clean,
      {
        for (final field in ['first_name', 'father_name', 'family_name'])
          field: (value) => switch (letters(value)) {
            < 2 || > 50 => 'يجب أن يكون عدد حروف ${attributes[field]} بين 2 و 50.',
            _ => isOneScript(value) ? null : 'اكتب ${attributes[field]} بالحروف فقط، وبلغة واحدة.',
          },
        'birth_date': (value) => !isDay(value)
            ? 'اكتب تاريخ الميلاد بالسنة ثم الشهر ثم اليوم، مثل 1990-05-31.'
            : value.compareTo('1900-01-01') < 0
            ? 'تاريخ الميلاد غير صحيح.'
            : value.compareTo(youngest) > 0
            ? 'يجب أن يكون عمرك 16 سنة أو أكثر لإنشاء حساب.'
            : null,
        'sex': (value) => const {'male', 'female'}.contains(value) ? null : invalidChoice('sex'),
        'phone': _phoneFault,
        'username': (value) => RegExp(r'^[a-z][a-z0-9_]{3,29}$').hasMatch(value)
            ? null
            : 'اكتب اسم المستخدم بحروف إنجليزية وأرقام، من 4 إلى 30، ويبدأ بحرف.',
        'password': (value) => _passwordFault('password', value, phone, clean['username']),
        'channel': (value) => const {'sms', 'email'}.contains(value) ? null : invalidChoice('channel'),
      },
      {
        if (clean['email'] != null)
          'email': _emailFault('email', clean['email']!)
        else if (clean['channel'] == 'email')
          'email': 'اكتب بريدك الإلكتروني ليصلك الرمز عليه.',
      },
    );
    if (_users.any((user) => user.username == clean['username'])) {
      throw _Refusal.of('username_taken');
    }
    final channel = clean['channel']!;
    final to = channel == 'sms' ? phone! : clean['email']!;
    return _issue('registration', channel, to, {...clean, 'phone': phone}, _verified('patient', channel, to));
  }

  (int, Object?) _verifyRegistration(Map<String, String?> input, WireRequest request) {
    final data = _consume('registration', _codeInput(input));
    if (_users.any((user) => user.username == data['username'])) {
      throw _Refusal.of('username_taken');
    }
    final channel = data['channel']!;
    if (_verified('patient', channel, data[channel == 'sms' ? 'phone' : 'email']!) != null) {
      throw _Refusal.of('contact_taken');
    }
    final user = _User(_id(), 'patient', phone: data['phone']!)
      ..username = data['username']
      ..email = data['email']
      ..password = data['password']
      ..phoneVerified = channel == 'sms'
      ..emailVerified = channel == 'email'
      ..patientId = _id()
      ..fileNumber = _newFileNumber()
      ..names = [data['first_name']!, data['father_name']!, data['family_name']!];
    _users.add(user);
    return (
      201,
      {
        'token': _start(user, data['device_id']!, request),
        'patient': {'file_number': user.fileNumber},
      },
    );
  }

  (int, Object?) _login(Map<String, String?> input, WireRequest request, String address) {
    _check(input, {'app': _kindFault, 'login': (_) => null, 'password': (_) => null, 'device_id': (_) => null});
    final kind = input['app']!;
    final (channel, to) = _contact(input['login']!);
    final user = _verified(kind, channel, to);
    final known = user != null && user.devices.contains(input['device_id']);
    final giveBack = known
        ? _countPassword(user, input['device_id']!)
        : _takeAll([
            ('password-failures', 'login:$kind:$channel:$to', 10, const Duration(minutes: 15)),
            ('password-failures-by', '$kind:$address', 50, const Duration(minutes: 15)),
          ]);
    if (user == null || user.password != input['password']) {
      throw _Refusal.of('invalid_login', 401);
    }
    giveBack();
    return (
      200,
      {
        'token': _start(user, input['device_id']!, request),
        if (kind == 'staff') 'two_factor': user.secret == null ? 'setup' : 'verify',
      },
    );
  }

  (int, Object?) _startRecovery(Map<String, String?> input) {
    _check(input, {'app': _kindFault, 'login': (_) => null});
    final kind = input['app']!;
    final (channel, to) = _contact(input['login']!);
    final user = _verified(kind, channel, to);
    return _issue(
      '${kind}_recovery',
      channel,
      to,
      {'user': user?.id, 'credentials': user?.credentials},
      null,
      exists: user != null,
    );
  }

  (int, Object?) _completeRecovery(Map<String, String?> input) {
    final code = {...input, 'code': asciiDigits(input['code'] ?? '')};
    _check(code, {'app': _kindFault, 'password': (value) => _lengthFault('password', value), ..._codeRules});
    _User? user;
    final payload = _consume('${input['app']}_recovery', code, (payload) {
      user = _users.firstWhere((item) => item.id == payload['user']);
      if (_isGuessable(input['password']!, user!.phone, user!.username)) {
        throw _Refusal.fields({'password': guessable});
      }
    });
    if (user!.credentials != payload['credentials']) {
      throw _Refusal.of('invalid_code');
    }
    user!.password = input['password'];
    _tokens.removeWhere((token) => token.user == user);
    return (204, null);
  }

  (int, Object?) _acceptInvitation(Map<String, String?> input) {
    _check(input, {'token': (_) => null, 'password': (value) => _lengthFault('password', value)});
    final typed = normalToken(input['token']!);
    final user = _users
        .where(
          (user) =>
              user.invitation != null &&
              normalToken(user.invitation!) == typed &&
              now.isBefore(user.invitationExpires!),
        )
        .firstOrNull;
    if (user == null || !_memberships.any((item) => item.user == user && item.ended == null)) {
      throw _Refusal.of('invalid_invitation');
    }
    if (_isGuessable(input['password']!, user.phone, null)) {
      throw _Refusal.fields({'password': guessable});
    }
    if (_verified('staff', 'sms', user.phone) != null) {
      throw _Refusal(
        'contact_taken',
        message: 'هذا الرقم مؤكد في حساب عمل آخر. سجّل الدخول إليه، أو تواصل مع من دعاك.',
      );
    }
    user
      ..password = input['password']
      ..phoneVerified = true
      ..invitation = null;
    return (204, null);
  }

  // The own account.

  (int, Object?) _listSessions(_Token current) => (
    200,
    {
      'sessions': [
        for (final token in _tokens.reversed)
          if (token.user == current.user && now.isBefore(token.expires))
            {
              'id': token.id,
              'device': token.device,
              'created_at': _time(token.created),
              'last_used_at': token.lastUsed == null ? null : _time(token.lastUsed!),
              'current': token == current,
            },
      ],
    },
  );

  (int, Object?) _endSession(_User user, String id) {
    final before = _tokens.length;
    _tokens.removeWhere((token) => token.user == user && token.id == id);
    return _tokens.length < before ? (204, null) : throw _Refusal.of('not_found', 404);
  }

  (int, Object?) _changePassword(_Token token, Map<String, String?> input) {
    final user = token.user;
    _check(input, {'current': (_) => null, 'new': (value) => _passwordFault('new', value, user.phone, user.username)});
    _confirmPassword(token, input['current']);
    if (input['new'] == input['current']) {
      throw _Refusal.of('same_password');
    }
    user.password = input['new'];
    _endOthers(token);
    return (204, null);
  }

  (int, Object?) _startContact(_Token token, Map<String, String?> input) {
    _check(input, {
      'channel': (value) => const {'sms', 'email'}.contains(value) ? null : invalidChoice('channel'),
      'password': (_) => null,
    });
    final channel = input['channel']!;
    final to = channel == 'sms' ? normalPhone(input['to'] ?? '') ?? input['to'] : input['to']?.toLowerCase();
    _check({'to': to}, {'to': channel == 'sms' ? _phoneFault : (value) => _emailFault('to', value)});
    _confirmPassword(token, input['password']);
    final user = token.user;
    final owner = _verified(user.kind, channel, to!);
    if (owner == user) {
      throw _Refusal.of('contact_in_use');
    }
    return _issue('${user.kind}_contact', channel, to, {'user': user.id, 'channel': channel, 'to': to}, owner);
  }

  (int, Object?) _verifyContact(_Token token, Map<String, String?> input) {
    final user = token.user;
    final data = _consume('${user.kind}_contact', _codeInput(input), (payload) {
      if (payload['user'] != user.id) {
        throw _Refusal.of('invalid_code');
      }
    });
    final (channel, to) = (data['channel']!, data['to']!);
    if (_verified(user.kind, channel, to) != null) {
      throw _Refusal('contact_taken', message: 'هذا الرقم أو البريد مؤكد في حساب آخر.');
    }
    final sms = channel == 'sms';
    final replaces = sms ? user.phoneVerified && user.phone != to : user.emailVerified && user.email != to;
    if (sms) {
      user
        ..phone = to
        ..phoneVerified = true;
    } else {
      user
        ..email = to
        ..emailVerified = true;
    }
    if (replaces) {
      _endOthers(token);
    }
    return (204, null);
  }

  // The second step.

  (int, Object?) _setUpTwoFactor(_Token token, Map<String, String?> input) {
    final user = token.user;
    if (_mustHavePassed(token)) {
      _confirmPassword(token, input['password'] ?? '');
    }
    const letters = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    user.pendingSecret = [for (var i = 0; i < 32; i++) letters[_random.nextInt(32)]].join();
    return (
      200,
      {
        'otpauth_url':
            'otpauth://totp/Medova:${Uri.encodeComponent(_mask('sms', user.phone)).replaceAll('*', '%2A')}?secret=${user.pendingSecret}&issuer=Medova&algorithm=SHA1&digits=6&period=30',
      },
    );
  }

  (int, Object?) _confirmTwoFactor(_Token token, Map<String, String?> input) {
    _check(input, {'code': (value) => value.length > 50 ? tooLong('code', 50) : null});
    final user = token.user;
    _mustHavePassed(token);
    _tryTwoFactor(user, () {
      final step = _step(user.pendingSecret, input['code']!, 0);
      if (step == null) {
        return false;
      }
      user
        ..secret = user.pendingSecret
        ..pendingSecret = null
        ..lastStep = step;
      return true;
    });
    user.recoveryCodes = [for (var i = 0; i < 10; i++) _readable(2, 5)];
    _endOthers(token);
    token.passed = true;
    return (
      200,
      {
        'recovery_codes': [...user.recoveryCodes],
      },
    );
  }

  (int, Object?) _verifyTwoFactor(_Token token, Map<String, String?> input) {
    _check(input, {'code': (value) => value.length > 50 ? tooLong('code', 50) : null});
    final user = token.user;
    final typed = normalToken(input['code']!);
    _tryTwoFactor(user, () {
      if (!RegExp(r'^[0-9]{6}$').hasMatch(typed)) {
        final before = user.recoveryCodes.length;
        user.recoveryCodes.removeWhere((code) => normalToken(code) == typed);
        return user.recoveryCodes.length < before;
      }
      final step = _step(user.secret, typed, user.lastStep);
      user.lastStep = step ?? user.lastStep;
      return step != null;
    });
    token.passed = true;
    return (204, null);
  }

  bool _mustHavePassed(_Token token) {
    final isSetUp = token.user.secret != null;
    return isSetUp && !token.passed ? throw _Refusal.of('two_factor_required', 403) : isSetUp;
  }

  void _tryTwoFactor(_User user, bool Function() isRight) {
    final giveBack = _take('two-factor-failures', user.id, 5, const Duration(minutes: 15));
    if (!isRight()) {
      throw _Refusal(
        'invalid_code',
        message: 'الرمز غير صحيح أو استُخدم من قبل. اكتب الرمز الظاهر الآن في تطبيق التحقق، أو انتظر الرمز التالي.',
      );
    }
    giveBack();
  }

  int? _step(String? secret, String code, int last) {
    final current = now.millisecondsSinceEpoch ~/ 30000;
    return secret == null
        ? null
        : [
            for (var step = current - 1; step <= current + 1; step++)
              if (step > last && totp(secret, step) == normalToken(code)) step,
          ].firstOrNull;
  }

  // Institutions.

  (int, Object?) _listOrganizations(_User user) => (
    200,
    {
      'organizations': [
        for (final organization in _organizations)
          if (_memberships
                  .where((item) => item.user == user && item.organization == organization && item.ended == null)
                  .toList()
              case [final first, ...] && final roles)
            {
              'id': organization.id,
              'name': organization.name,
              'type': organization.type,
              'city': organization.city,
              'status': organization.suspended ? 'suspended' : 'active',
              'full_name': first.fullName,
              'roles': [
                for (final item in roles) {'role': item.role, 'branch_id': item.branch?.id},
              ],
            },
      ],
    },
  );

  (int, Object?) _leave(_User user, String id) {
    final own = _memberships
        .where((item) => item.user == user && item.organization.id == id && item.ended == null)
        .toList();
    if (own.isEmpty) {
      throw _Refusal.of('not_found', 404);
    }
    if (own.any((item) => item.role == 'manager')) {
      throw _Refusal.of('last_manager');
    }
    for (final item in own) {
      item.ended = now;
    }
    return (204, null);
  }

  _Membership _workplace(_User user, String? id, {required bool anyRole}) {
    if (id == null || !isId(id)) {
      throw _Refusal.of('organization_required');
    }
    return _memberships
            .where(
              (item) =>
                  item.user == user &&
                  item.organization.id == id.toLowerCase() &&
                  item.ended == null &&
                  !item.organization.suspended &&
                  (anyRole || item.role == 'doctor'),
            )
            .firstOrNull ??
        (throw _Refusal.of('not_found', 404));
  }

  // The patient.

  (int, Object?) _profile(_User user) => (
    200,
    {
      'username': user.username,
      'phone': {'masked': _mask('sms', user.phone), 'verified': user.phoneVerified},
      'email': user.email == null ? null : {'masked': _mask('email', user.email!), 'verified': user.emailVerified},
      'patient': {
        'file_number': user.fileNumber,
        'first_name': user.names[0],
        'father_name': user.names[1],
        'family_name': user.names[2],
      },
    },
  );

  (int, Object?) _received(_User user) => (
    200,
    {
      'requests': [
        for (final item in _requests.reversed)
          if (item.patient == user && _status(item) == 'pending' && _atWork(item.by))
            {
              'id': item.id,
              'doctor_name': item.doctorName,
              'organization': item.by.organization.name,
              'branch': item.by.branch?.name,
              'expires_at': _time(item.expires),
            },
      ],
    },
  );

  (int, Object?) _answer(_User user, String id, String answer) {
    final item =
        _requests.where((item) => item.id == id && item.patient == user).firstOrNull ??
        (throw _Refusal.of('not_found', 404));
    final earlier = item.answer;
    if (earlier == 'approved' || earlier == 'declined') {
      return earlier == answer
          ? (204, null)
          : throw _Refusal(
              'already_answered',
              message: earlier == 'approved'
                  ? 'وافقت على هذا الطلب من قبل. لمنع الاطلاع اسحب الموافقة من قائمة الموافقات.'
                  : 'رفضت هذا الطلب من قبل. إن غيّرت رأيك فاطلب من الطبيب إرسال طلب جديد.',
            );
    }
    if (earlier != null || !now.isBefore(item.expires) || !_atWork(item.by)) {
      throw _Refusal.of('request_expired');
    }
    item.answer = answer;
    if (answer == 'approved') {
      _consents.add(_Consent(_id(), item, now));
    }
    return (204, null);
  }

  (int, Object?) _given(_User user) {
    String status(_Consent item) => item.revoked != null
        ? 'revoked'
        : item.request.by.ended?.isBefore(item.expires) ?? false
        ? 'ended'
        : now.isBefore(item.expires)
        ? 'active'
        : 'expired';
    final own = _consents.reversed.where((item) => item.request.patient == user).toList();
    return (
      200,
      {
        'consents': [
          for (final item in [
            ...own.where((item) => status(item) == 'active'),
            ...own.where((item) => status(item) != 'active'),
          ].take(50))
            {
              'id': item.id,
              'doctor_name': item.request.doctorName,
              'organization': item.request.by.organization.name,
              'branch': item.request.by.branch?.name,
              'status': status(item),
              'granted_at': _time(item.granted),
              'expires_at': _time(item.expires),
              'revoked_at': item.revoked == null ? null : _time(item.revoked!),
            },
        ],
      },
    );
  }

  (int, Object?) _revoke(_User user, String id) {
    final named =
        _consents.where((item) => item.id == id && item.request.patient == user).firstOrNull ??
        (throw _Refusal.of('not_found', 404));
    for (final item in _consents) {
      if (item.request.patient == user &&
          item.request.by.user == named.request.by.user &&
          item.request.by.organization == named.request.by.organization &&
          now.isBefore(item.expires)) {
        item.revoked ??= now;
      }
    }
    return (204, null);
  }

  (int, Object?) _accessLog(_User user, String? before) {
    if (before != null && !isId(before)) {
      throw _Refusal.fields({'before': 'يجب أن يكون ${attributes['before']} معرّف UUID صحيحًا.'});
    }
    final found = [
      for (final item in _access.reversed)
        if (item.patient == user && (before == null || item.id.compareTo(before) < 0)) item,
    ];
    return (
      200,
      {
        'entries': [
          for (final item in found.take(50))
            {
              'at': _time(item.at),
              'doctor_name': item.by.fullName,
              'organization': item.by.organization.name,
              'action': actions[item.action],
            },
        ],
        'next': found.length > 50 ? found[49].id : null,
      },
    );
  }

  (int, Object?) _ownChange(_User user, (int, Object?) Function() change) {
    _take('own-record-changes', user.id, 60, const Duration(hours: 1));
    return change();
  }

  (int, Object?) _withdrawOwn(_User user, String id) {
    _withdraw(user, user, id);
    final kind = _entries.firstWhere((item) => item.id == id).substance == null ? 'none_known' : 'allergy';
    return (200, {'message': withdrawnByPatient[kind]});
  }

  // Requests and records.

  (int, Object?) _ask(_Membership work, Map<String, String?> input) {
    _check(input, {'file_number': (value) => value.length > 50 ? tooLong('file_number', 50) : null});
    final number = normalFileNumber(input['file_number']!);
    final doctor = work.user.id;
    const hour = Duration(hours: 1);
    if (number == null) {
      _take('mistyped-file-numbers', doctor, 20, hour);
      throw _Refusal.of('invalid_file_number');
    }
    _takeAll([
      ('consent-requests', doctor, 20, hour),
      ('doctor-file-number-requests', '$doctor:$number', 3, hour),
      ('file-number-requests', number, 15, hour),
    ]);
    for (final item in _requests) {
      if (item.by == work && item.fileNumber == number) {
        item.answer ??= 'replaced';
      }
    }
    final request = _Request(_id(), work, number, _users.where((user) => user.fileNumber == number).firstOrNull, now);
    _requests.add(request);
    return (202, {'request_id': request.id, 'expires_at': _time(request.expires)});
  }

  bool _isAskedBy(_Request item, _Membership work) =>
      item.by.user == work.user && item.by.organization == work.organization && _atWork(item.by);

  bool _atWork(_Membership item) => item.ended == null && !item.organization.suspended;

  String _status(_Request item) => switch (item.answer) {
    'approved' || 'declined' => item.answer!,
    null when now.isBefore(item.expires) => 'pending',
    _ => 'expired',
  };

  _Consent? _open(_Request request) => _consents
      .where((item) => item.request == request && item.revoked == null && now.isBefore(item.expires))
      .firstOrNull;

  Map<String, Object?> _shownRequest(_Request item) {
    final consent = _open(item);
    return {
      'status': _status(item),
      'expires_at': _time(item.expires),
      'patient': consent == null ? null : {'id': item.patient!.patientId, 'name': item.patient!.names.join(' ')},
      'consent_expires_at': consent == null ? null : _time(consent.expires),
    };
  }

  /// Opens the record of someone else, or says that it is closed. The patient sees every opening, also if the work failed.
  (int, Object?) _record(_Membership work, String patientId, String action, (int, Object?) Function(_User) open) {
    _take('record-requests', work.user.id, 60, const Duration(minutes: 1));
    final patient = _users.where((user) => user.patientId == patientId).firstOrNull;
    final consents = _consents.where(
      (item) =>
          item.request.patient == patient &&
          patient != null &&
          item.request.by.user == work.user &&
          item.request.by.organization == work.organization,
    );
    if (!consents.any((item) => item.revoked == null && now.isBefore(item.expires) && _atWork(item.request.by))) {
      throw _Refusal(
        'record_closed',
        status: 404,
        message: consents.isEmpty
            ? 'هذا الملف مغلق. اطلب من المريض الموافقة على فتحه.'
            : 'انتهت الموافقة على فتح هذا الملف. اطلب من المريض موافقة جديدة.',
      );
    }
    void log(String action) => _access.add(_Access(_id(), patient!, work, action, now));
    try {
      final (status, answer) = open(patient!);
      log(answer == 'unchanged' ? 'allergies_read' : action);
      return (status, answer == 'unchanged' ? null : answer);
    } on _Refusal {
      log('allergies_read');
      rethrow;
    }
  }

  Map<String, Object?> _overview(_User patient, _User reader) {
    final own = patient == reader;
    final all = _entries.reversed.where((item) => item.patient == patient).toList();
    final active = all.where((item) => item.withdrawn == null);
    final allergies = active.where((item) => item.substance != null);
    final noneKnown = active.where((item) => item.substance == null);
    final withdrawn = all.where((item) => item.withdrawn != null && (own || item.substance != null)).toList()
      ..sort(
        (a, b) =>
            b.withdrawn!.compareTo(a.withdrawn!) != 0 ? b.withdrawn!.compareTo(a.withdrawn!) : b.id.compareTo(a.id),
      );
    Map<String, Object?> shown(_Entry item) => {
      'id': item.id,
      if (item.withdrawn != null) 'kind': item.substance == null ? 'none_known' : 'allergy',
      if (item.substance != null) ...{'substance': item.substance, 'reaction': item.reaction},
      'source': item.by == null ? 'patient' : 'doctor',
      'author': item.by?.fullName,
      'organization': item.by?.organization.name,
      'recorded_at': _time(item.at),
      if (item.withdrawn != null) ...{'withdrawn_at': _time(item.withdrawn!), 'withdrawn_by': item.withdrawnBy},
      'can_withdraw': item.withdrawn == null && item.author == reader,
    };
    return {
      'status': allergies.isNotEmpty
          ? 'listed'
          : noneKnown.isNotEmpty
          ? 'none_known'
          : 'not_recorded',
      'allergies': [...allergies.map(shown)],
      'none_known': [...noneKnown.map(shown)],
      'withdrawn_total': withdrawn.length,
      'withdrawn': [...withdrawn.take(200).map(shown)],
    };
  }

  String _addAllergy(_User patient, _User author, _Membership? work, Map<String, String?> input) {
    final clean = {
      ...input,
      for (final field in ['substance', 'reaction'])
        if (input[field] != null) field: plainText(input[field]!),
    };
    _check(
      clean,
      {'substance': (value) => plainTextFault('substance', value, 120)},
      {
        if ((clean['reaction'] ?? '').isNotEmpty) 'reaction': ?plainTextFault('reaction', clean['reaction']!, 300),
        if (clean['replaces'] != null && !isId(clean['replaces']!))
          'replaces': 'يجب أن يكون ${attributes['replaces']} معرّف UUID صحيحًا.',
      },
    );
    final corrected = clean['replaces'];
    if (corrected != null && !_withdraw(patient, author, corrected)) {
      throw _Refusal.of('already_withdrawn');
    }
    try {
      final reaction = clean['reaction'];
      final id = _insert(patient, author, work, clean['substance'], (reaction ?? '').isEmpty ? null : reaction);
      if (corrected != null && work != null) {
        _access.add(_Access(_id(), patient, work, 'allergy_withdrawn', now));
      }
      return id;
    } on _Refusal {
      // Nothing at all has happened.
      if (corrected != null) {
        _entries.firstWhere((item) => item.id == corrected)
          ..withdrawn = null
          ..withdrawnBy = null;
      }
      rethrow;
    }
  }

  String _stateNoneKnown(_User patient, _User author, _Membership? work) => _insert(patient, author, work, null, null);

  String _insert(_User patient, _User author, _Membership? work, String? substance, String? reaction) {
    final active = _entries.where((item) => item.patient == patient && item.withdrawn == null).toList();
    if (active.any(
      (item) =>
          item.author == author &&
          (item.substance == null) == (substance == null) &&
          comparable(item.substance ?? '') == comparable(substance ?? '') &&
          comparable(item.reaction ?? '') == comparable(reaction ?? ''),
    )) {
      throw _Refusal.of('already_recorded');
    }
    if (substance == null && active.any((item) => item.substance != null)) {
      throw _Refusal.of('allergies_recorded');
    }
    if (substance != null &&
        author == patient &&
        active.where((item) => item.author == patient && item.substance != null).length >= 100) {
      throw _Refusal.of('too_many_allergies');
    }
    if (substance != null) {
      for (final item in active.where((item) => item.substance == null)) {
        item
          ..withdrawn = now
          ..withdrawnBy = author == patient ? 'patient' : 'doctor';
      }
    }
    final entry = _Entry(_id(), patient, author, work, substance, reaction, now);
    _entries.add(entry);
    return entry.id;
  }

  /// False if it was withdrawn already.
  bool _withdraw(_User patient, _User author, String id) {
    final entry =
        _entries.where((item) => item.id == id && item.patient == patient).firstOrNull ??
        (throw _Refusal.of('not_found', 404));
    if (entry.author != author) {
      throw _Refusal(
        'not_your_entry',
        message: entry.by == null
            ? 'كتب المريض هذا التسجيل، ولا يسحبه غيره. أضف تسجيلًا جديدًا بما تعرفه.'
            : 'كتب هذا التسجيل طبيب، ولا يسحبه غيره. إن كان فيه خطأ فيصححه من كتبه، أو يضيف طبيب آخر تسجيلًا جديدًا.',
      );
    }
    if (entry.withdrawn != null) {
      return false;
    }
    entry
      ..withdrawn = now
      ..withdrawnBy = author == patient ? 'patient' : 'doctor';
    return true;
  }

  // Sessions, codes and limits.

  _Token _signedIn(WireRequest request) {
    final secret = request.headers['authorization']?.replaceFirst('Bearer ', '');
    final token = _tokens.where((token) => token.secret == secret && now.isBefore(token.expires)).firstOrNull;
    return (token ?? (throw _Refusal.of('unauthenticated', 401)))..lastUsed = now;
  }

  String _start(_User user, String device, WireRequest request) {
    user.devices.add(device);
    _tokens.removeWhere((token) => token.user == user && token.deviceId == device);
    final id = _id();
    final token = _Token(
      id,
      '$id|fake-${_readable(4, 8).toLowerCase()}',
      user,
      device,
      request.headers['user-agent'] ?? 'Medova (fake)',
      now,
      now.add(user.kind == 'staff' ? const Duration(hours: 12) : const Duration(days: 90)),
    );
    _tokens.add(token);
    return token.secret;
  }

  void _endOthers(_Token token) => _tokens.removeWhere((other) => other.user == token.user && other != token);

  void Function() _countPassword(_User user, String device) =>
      _take('password-failures', 'device:${user.id}:$device:${user.credentials}', 10, const Duration(minutes: 15));

  void _confirmPassword(_Token token, String? password) {
    final giveBack = _countPassword(token.user, token.deviceId);
    if (password != token.user.password) {
      throw _Refusal.of('wrong_password');
    }
    giveBack();
  }

  _User? _verified(String kind, String channel, String to) => _users
      .where(
        (user) =>
            user.kind == kind &&
            (channel == 'sms' ? user.phoneVerified && user.phone == to : user.emailVerified && user.email == to),
      )
      .firstOrNull;

  (int, Object?) _issue(
    String purpose,
    String channel,
    String to,
    Map<String, String?> payload,
    _User? owner, {
    bool exists = true,
  }) {
    _take('sends-to', '$purpose:$channel:$to', 3, const Duration(hours: 1));
    final code = owner == null && exists ? '${_random.nextInt(1000000)}'.padLeft(6, '0') : null;
    final challenge = _Challenge(_id(), purpose, code, payload, now.add(const Duration(minutes: 10)));
    _challenges.add(challenge);
    if (code != null) {
      messages.add(FakeMessage(to, code: code));
    } else if (owner != null) {
      messages.add(FakeMessage(to, notice: 'account_exists'));
    }
    return (202, {'challenge_id': challenge.id});
  }

  Map<String, String?> _consume(
    String purpose,
    Map<String, String?> input, [
    void Function(Map<String, String?>)? check,
  ]) {
    final challenge = _challenges
        .where(
          (item) =>
              item.id == input['challenge_id'] &&
              item.purpose == purpose &&
              item.tries < 5 &&
              now.isBefore(item.expires),
        )
        .firstOrNull;
    if (challenge == null) {
      throw _Refusal.of('invalid_code');
    }
    challenge.tries++;
    if (challenge.code == null || challenge.code != input['code']) {
      throw _Refusal.of('invalid_code');
    }
    check?.call(challenge.payload);
    _challenges.remove(challenge);
    return challenge.payload;
  }

  Map<String, String?> _codeInput(Map<String, String?> input) {
    final code = {...input, if (input['code'] != null) 'code': asciiDigits(input['code']!)};
    _check(code, _codeRules);
    return code;
  }

  void Function() _take(String name, String whom, int max, Duration window) => _takeAll([(name, whom, max, window)]);

  /// Counts against all of them, or against none and refuses if one is full. The result takes it back.
  void Function() _takeAll(List<(String, String, int, Duration)> limits) {
    var wait = Duration.zero;
    final event = Object();
    final counters = [
      for (final (name, whom, max, window) in limits)
        if (_limits.putIfAbsent('$name:$whom', () => []) case final counter)
          () {
            counter.removeWhere((item) => !now.isBefore(item.$1.add(window)));
            if (counter.length >= max) {
              final rest = counter.first.$1.add(window).difference(now);
              wait = rest > wait ? rest : wait;
            }
            return counter;
          }(),
    ];
    if (wait > Duration.zero) {
      throw _Refusal('too_many_requests', status: 429, wait: (wait.inMilliseconds / 1000).ceil());
    }
    for (final counter in counters) {
      counter.add((now, event));
    }
    return () {
      for (final counter in counters) {
        counter.removeWhere((item) => identical(item.$2, event));
      }
    };
  }

  // Input.

  /// Trimmed, except passwords, and empty as null.
  static Map<String, String?> _clean(String? body) => {
    for (final MapEntry(:key, :value) in (jsonDecode(body ?? '{}') as Map<String, Object?>).entries)
      key: switch (value) {
        final String text when const {'password', 'current', 'new'}.contains(key) => text.isEmpty ? null : text,
        final String text when text.trim().isNotEmpty => text.trim(),
        _ => null,
      },
  };

  /// Every field with a fault at once. All of [rules] are required; [more] are faults of others.
  static void _check(
    Map<String, String?> input,
    Map<String, String? Function(String)> rules, [
    Map<String, String?> more = const {},
  ]) {
    final faults = {
      for (final MapEntry(key: field, value: rule) in rules.entries)
        field: input[field] == null ? 'حقل ${attributes[field]} مطلوب.' : rule(input[field]!),
      ...more,
    }..removeWhere((_, fault) => fault == null);
    if (faults.isNotEmpty) {
      throw _Refusal.fields(faults.cast<String, String>());
    }
  }

  static final _codeRules = <String, String? Function(String)>{
    'challenge_id': (value) => isId(value) ? null : 'يجب أن يكون ${attributes['challenge_id']} معرّف UUID صحيحًا.',
    'code': (value) =>
        RegExp(r'^[0-9]{6}$').hasMatch(value) ? null : 'يجب أن يكون عدد أرقام ${attributes['code']} هو 6.',
  };

  static String? _kindFault(String value) => const {'patient', 'staff'}.contains(value) ? null : invalidChoice('app');

  static String? _phoneFault(String value) =>
      normalPhone(value) == null ? 'اكتب رقم هاتف محمول ليبي صحيحًا، مثل 0912345678.' : null;

  static String? _emailFault(String field, String value) => RegExp(r'^[^@\s]+@[^@\s.]+(\.[^@\s.]+)+$').hasMatch(value)
      ? null
      : 'يجب أن يكون ${attributes[field]} بريدًا إلكترونيًا صحيحًا.';

  static String? _lengthFault(String field, String value) => value.runes.length < 10 || value.runes.length > 128
      ? 'يجب أن يكون عدد حروف ${attributes[field]} بين 10 و 128.'
      : null;

  static String? _passwordFault(String field, String value, String? phone, String? username) =>
      _lengthFault(field, value) ?? (_isGuessable(value, phone, username) ? guessable : null);

  static bool _isGuessable(String password, String? phone, String? username) {
    final text = asciiDigits(password).toLowerCase();
    return phone != null && text.replaceAll(RegExp('[^0-9]'), '').contains(phone.substring(phone.length - 9)) ||
        username != null && username.length >= 4 && text.contains(username);
  }

  static (String, String) _contact(String login) => switch (normalPhone(login)) {
    final phone? => ('sms', phone),
    null => ('email', login.toLowerCase()),
  };

  static String _mask(String channel, String contact) => channel == 'sms'
      ? '${contact.substring(0, 6)}*****${contact.substring(11)}'
      : '${contact[0]}***${contact.substring(contact.lastIndexOf('@'))}';

  // Making things.

  /// In the order in which they are made, as the server's.
  String _id() {
    final time = now.millisecondsSinceEpoch.toRadixString(16).padLeft(12, '0');
    final count = (_ids++).toRadixString(16).padLeft(12, '0');
    // The number before the random part, so that two of the same moment keep their order.
    return '${time.substring(0, 8)}-${time.substring(8)}-7${count.substring(1, 4)}-8${count.substring(4, 7)}-${count.substring(7)}${_random.nextInt(0x1000000).toRadixString(16).padLeft(7, '0')}';
  }

  String _readable(int groups, int size) => [
    for (var i = 0; i < groups; i++)
      [for (var j = 0; j < size; j++) '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[_random.nextInt(32)]].join(),
  ].join('-');

  String _newFileNumber() {
    final digits = '${_random.nextInt(1000000000)}'.padLeft(9, '0');
    return 'MDV-$digits${(10 - luhn('${digits}0') % 10) % 10}';
  }

  static String _two(int number) => '$number'.padLeft(2, '0');

  static String _time(DateTime time) => '${time.toUtc().toIso8601String().substring(0, 19)}Z';

  static String _httpDate(DateTime time) {
    const days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return '${days[time.weekday - 1]}, ${_two(time.day)} ${months[time.month - 1]} ${time.year} '
        '${_two(time.hour)}:${_two(time.minute)}:${_two(time.second)} GMT';
  }
}

final class _Refusal implements Exception {
  _Refusal(this.code, {this.status = 422, String? message, this.fields, this.wait}) : message = message ?? texts[code]!;

  _Refusal.of(String code, [int status = 422]) : this(code, status: status);

  _Refusal.fields(Map<String, String> faults)
    : this(
        'validation_failed',
        fields: {
          for (final MapEntry(:key, :value) in faults.entries) key: [value],
        },
      );

  final int status;
  final String code, message;
  final Map<String, List<String>>? fields;
  final int? wait;
}

final class _User {
  _User(this.id, this.kind, {required this.phone});

  final String id, kind;
  String phone;
  String? username, email, password, patientId, fileNumber, invitation, secret, pendingSecret;
  DateTime? invitationExpires;
  bool phoneVerified = false, emailVerified = false;
  List<String> names = const [], recoveryCodes = [];
  final devices = <String>{};
  int lastStep = 0;

  /// Changes with whatever a recovery or a counter depends on.
  String get credentials => '$password $phone $phoneVerified $email $emailVerified';
}

final class _Token {
  _Token(this.id, this.secret, this.user, this.deviceId, this.device, this.created, this.expires);

  final String id, secret, deviceId, device;
  final _User user;
  final DateTime created, expires;
  DateTime? lastUsed;
  bool passed = false;
}

final class _Challenge {
  _Challenge(this.id, this.purpose, this.code, this.payload, this.expires);

  final String id, purpose;
  final String? code;
  final Map<String, String?> payload;
  final DateTime expires;
  int tries = 0;
}

final class _Organization {
  _Organization(this.id, this.name, this.type, this.city, this.branches);

  final String id, name, type, city;
  final List<({String id, String name})> branches;
  bool suspended = false;
}

final class _Membership {
  _Membership(this.id, this.user, this.organization, this.role, this.fullName, this.branch);

  final String id, role, fullName;
  final _User user;
  final _Organization organization;
  final ({String id, String name})? branch;
  DateTime? ended;
}

final class _Request {
  _Request(this.id, this.by, this.fileNumber, this.patient, DateTime made)
    : expires = made.add(const Duration(minutes: 15)),
      doctorName = by.fullName;

  final String id, fileNumber, doctorName;
  final _Membership by;
  final _User? patient;
  final DateTime expires;
  String? answer;
}

final class _Consent {
  _Consent(this.id, this.request, this.granted) : expires = granted.add(const Duration(hours: 24));

  final String id;
  final _Request request;
  final DateTime granted, expires;
  DateTime? revoked;
}

final class _Entry {
  _Entry(this.id, this.patient, this.author, this.by, this.substance, this.reaction, this.at);

  final String id;
  final _User patient, author;

  /// Null for the patient.
  final _Membership? by;
  final String? substance, reaction;
  final DateTime at;
  DateTime? withdrawn;
  String? withdrawnBy;
}

final class _Access {
  _Access(this.id, this.patient, this.by, this.action, this.at);

  final String id, action;
  final _User patient;
  final _Membership by;
  final DateTime at;
}
