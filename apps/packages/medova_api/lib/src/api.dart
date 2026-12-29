import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';

import 'failures.dart';
import 'models.dart';
import 'session.dart';
import 'transport.dart';

/// What the applications ask of the server, one method for each address, and the session.
///
/// Every method gives its result or throws a [MedovaFailure]. What is the same for all of them is only here, for the real server
/// and for the fake: the time limit, what may be sent again, and what happens when a session ends.
abstract class MedovaApi {
  MedovaApi({
    required this._transport,
    required this.kind,
    required this._store,
    this.timeLimit = const Duration(seconds: 15),
    this.pauses = const [Duration(milliseconds: 500), Duration(milliseconds: 1500)],
  });

  /// Whose application this is.
  final AccountKind kind;

  /// For one try. A call that may be repeated can take as many of them as there are [pauses], and one more.
  final Duration timeLimit;

  /// Between the tries of a call that may be repeated.
  final List<Duration> pauses;

  final Transport _transport;
  final SessionStore _store;
  final _session = ValueNotifier<Session?>(null);
  final _ended = StreamController<void>.broadcast(sync: true);
  Future<void> _saving = Future.value();
  Duration _clockDifference = Duration.zero;

  /// Who is signed in. Everything read from the server belongs to this session and, for staff, to its institution: drop it
  /// when either changes.
  ValueListenable<Session?> get session => _session;

  /// The server has ended the session: it is over, or was ended elsewhere. Once for each session, however many calls find out.
  Stream<void> get sessionEnded => _ended.stream;

  /// The time of the server as far as we know it. The clock of a phone may be wrong, and a consent ends by the server's.
  DateTime now() => localNow().add(_clockDifference);

  /// The clock of this device.
  @protected
  DateTime localNow() => DateTime.now().toUtc();

  /// Reads the session of the last time. Call this before anything else.
  Future<void> restore() async {
    final saved = await _store.read();
    _session.value = saved?.kind == kind ? saved : null;
  }

  // Before signing in.

  /// Begins the account of a patient, and returns the id for [verifyRegistration].
  ///
  /// Never repeated by itself: each time sends a message.
  Future<String> register({
    required String firstName,
    required String fatherName,
    required String familyName,

    /// As 1990-05-31.
    required String birthDate,
    required Sex sex,
    required String phone,
    required String username,
    String? email,
    required String password,
    required Channel channel,
  }) async => _challenge('/auth/register', {
    'first_name': firstName,
    'father_name': fatherName,
    'family_name': familyName,
    'birth_date': birthDate,
    'sex': sex.name,
    'phone': phone,
    'username': username,
    'email': email,
    'password': password,
    'channel': channel.name,
    'device_id': await _store.deviceId(),
  }, signedIn: false);

  /// Finishes the account, signs in, and returns the file number.
  ///
  /// Never repeated by itself, because a code works once. After an [OfflineFailure] that may have arrived, the account may exist:
  /// then another try gets "invalid_code", and the way on is to sign in.
  Future<String> verifyRegistration({required String challengeId, required String code}) async {
    final json = await _json(
      'POST',
      '/auth/register/verify',
      body: {'challenge_id': challengeId, 'code': code},
      signedIn: false,
      read: (json) => (json.text('token'), json.object('patient').text('file_number')),
    );
    await _change(Session(token: json.$1, kind: kind));
    return json.$2;
  }

  /// Never repeated by itself: every try with a wrong password counts.
  Future<Session> login({required String login, required String password}) async {
    final session = await _json(
      'POST',
      '/auth/login',
      body: {'app': kind.name, 'login': login, 'password': password, 'device_id': await _store.deviceId()},
      signedIn: false,
      read: (json) => Session(token: json.text('token'), kind: kind, twoFactor: readTwoFactor(json, kind)),
    );
    await _change(session);
    return session;
  }

  /// Returns the id for [completeRecovery], the same whether or not there is such an account.
  ///
  /// Never repeated by itself: each time sends a message.
  Future<String> startRecovery({required String login}) =>
      _challenge('/auth/recover', {'app': kind.name, 'login': login}, signedIn: false);

  /// Sets the new password and ends every session. The person signs in afterwards.
  Future<void> completeRecovery({required String challengeId, required String code, required String password}) => _send(
    'POST',
    '/auth/recover/complete',
    body: {'app': kind.name, 'challenge_id': challengeId, 'code': code, 'password': password},
    signedIn: false,
  );

  /// Staff set their first password. They sign in afterwards.
  Future<void> acceptInvitation({required String token, required String password}) =>
      _send('POST', '/auth/invitation/accept', body: {'token': token, 'password': password}, signedIn: false);

  // The own account.

  /// Signs out. Everything on this device goes at once, whether or not the server can be reached. Returns whether the session has
  /// ended there too; otherwise it ends when its time is over, or from another device.
  Future<bool> logout() async {
    final session = _session.value;
    if (session == null) {
      return true;
    }
    final cleared = _change(null);
    try {
      await _exchange('POST', '/auth/logout', headers: {'authorization': 'Bearer ${session.token}'}, repeatable: true);
      return true;
    } on ApiFailure catch (e) {
      return e.status == 401;
    } on MedovaFailure {
      return false;
    } finally {
      await cleared;
    }
  }

  Future<List<DeviceSession>> listSessions() =>
      _get('/auth/sessions', (json) => json.list('sessions', DeviceSession.fromJson));

  /// Ends the session of another device.
  Future<void> endSession(String id) => _send('DELETE', '/auth/sessions/${_id(id)}');

  /// The other sessions end.
  Future<void> changePassword({required String current, required String password}) =>
      _send('POST', '/auth/password', body: {'current': current, 'new': password});

  /// Confirms the phone or email, or replaces it. Returns the id for [verifyContact].
  ///
  /// Never repeated by itself: each time sends a message.
  Future<String> startContact({required Channel channel, required String to, required String password}) =>
      _challenge('/auth/contacts', {'channel': channel.name, 'to': to, 'password': password});

  /// If it takes the place of a verified one, the other sessions end.
  Future<void> verifyContact({required String challengeId, required String code}) =>
      _send('POST', '/auth/contacts/verify', body: {'challenge_id': challengeId, 'code': code});

  // Staff: the second step and the institution.

  /// The address for the QR code of an authenticator. Replacing one that is in use needs the password.
  Future<String> setUpTwoFactor({String? password}) =>
      _json('POST', '/auth/two-factor/setup', body: {'password': password}, read: (json) => json.text('otpauth_url'));

  /// Puts the authenticator in use, and returns the recovery codes, which are never shown again.
  Future<List<String>> confirmTwoFactor({required String code}) async {
    final codes = await _json(
      'POST',
      '/auth/two-factor/confirm',
      body: {'code': code},
      read: (json) => json.texts('recovery_codes'),
    );
    await _change(_session.value?.passed());
    return codes;
  }

  /// With a code of the authenticator, or a recovery code.
  Future<void> verifyTwoFactor({required String code}) async {
    await _send('POST', '/auth/two-factor/verify', body: {'code': code});
    await _change(_session.value?.passed());
  }

  Future<List<Workplace>> listOwnOrganizations() =>
      _get('/auth/organizations', (json) => json.list('organizations', Workplace.fromJson));

  /// From now on every request says that the person works there, and what was asked for the earlier one gives [SessionChanged].
  /// Null to choose again.
  Future<void> chooseOrganization(String? id) => _change(_session.value?.inOrganization(id == null ? null : _id(id)));

  Future<void> leaveOrganization(String id) async {
    await _send('DELETE', '/auth/organizations/${_id(id)}');
    if (_session.value?.organizationId == id) {
      await chooseOrganization(null);
    }
  }

  /// Where the person works now.
  Future<Organization> getOrganization() => _get('/organization', Organization.fromJson, inOrganization: true);

  // The patient.

  Future<Profile> getProfile() => _get('/me', Profile.fromJson);

  /// Those that can still be answered.
  Future<List<ReceivedRequest>> listReceivedRequests() =>
      _get('/me/consent-requests', (json) => json.list('requests', ReceivedRequest.fromJson));

  /// The same answer again changes nothing, so this may be repeated.
  Future<void> approveRequest(String id) => _send('POST', '/me/consent-requests/${_id(id)}/approve', repeatable: true);

  /// The same answer again changes nothing, so this may be repeated.
  Future<void> declineRequest(String id) => _send('POST', '/me/consent-requests/${_id(id)}/decline', repeatable: true);

  /// The active ones first.
  Future<List<GivenConsent>> listGivenConsents() =>
      _get('/me/consents', (json) => json.list('consents', GivenConsent.fromJson));

  /// Ends every consent of that doctor in that institution. May be repeated.
  Future<void> revokeConsent(String id) => _send('DELETE', '/me/consents/${_id(id)}', repeatable: true);

  Future<Allergies> listOwnAllergies() => _get('/me/allergies', Allergies.fromJson);

  /// Returns the id of the entry. With [replaces] it corrects an own one.
  ///
  /// Never repeated by itself: after an [OfflineFailure] that may have arrived, read the list first.
  Future<String> addOwnAllergy({required String substance, String? reaction, String? replaces}) =>
      _addAllergy('/me/allergies', substance, reaction, replaces);

  Future<String> stateOwnNoneKnown() => _json('POST', '/me/allergies/none-known', read: (json) => json.text('id'));

  /// Returns what the server says about what doctors still see. May be repeated.
  Future<String> withdrawOwnAllergy(String id) =>
      _json('DELETE', '/me/allergies/${_id(id)}', repeatable: true, read: (json) => json.text('message'));

  /// Who has opened the record, the newest first. [before] is "next" of the page before.
  Future<AccessPage> listAccess({String? before}) =>
      _get('/me/access-log', AccessPage.fromJson, query: {'before': ?before});

  // The doctor, in the chosen institution.

  /// Never repeated by itself: a request takes the place of the one before, which the patient may be reading.
  Future<SentRequest> askForConsent({required String fileNumber}) => _json(
    'POST',
    '/organization/consent-requests',
    body: {'file_number': fileNumber},
    inOrganization: true,
    read: SentRequest.fromJson,
  );

  /// The own ones that are pending, or approved and still open.
  Future<List<AskedRequest>> listAskedRequests() => _get(
    '/organization/consent-requests',
    (json) => json.list('requests', AskedRequest.fromJson),
    inOrganization: true,
  );

  Future<AskedRequest> getAskedRequest(String id) => _get(
    '/organization/consent-requests/${_id(id)}',
    (json) => AskedRequest.fromJson(json, id: id),
    inOrganization: true,
  );

  /// The patient sees that it was read.
  Future<Allergies> listAllergies(String patientId) =>
      _get('${_record(patientId)}/allergies', Allergies.fromJson, inOrganization: true);

  /// Returns the id of the entry. With [replaces] it corrects an own one.
  ///
  /// Never repeated by itself: after an [OfflineFailure] that may have arrived, read the list first.
  Future<String> addAllergy(String patientId, {required String substance, String? reaction, String? replaces}) =>
      _addAllergy('${_record(patientId)}/allergies', substance, reaction, replaces, inOrganization: true);

  Future<String> stateNoneKnown(String patientId) => _json(
    'POST',
    '${_record(patientId)}/allergies/none-known',
    inOrganization: true,
    read: (json) => json.text('id'),
  );

  /// May be repeated.
  Future<void> withdrawAllergy(String patientId, String id) =>
      _send('DELETE', '${_record(patientId)}/allergies/${_id(id)}', inOrganization: true, repeatable: true);

  // What they have in common.

  static String _record(String patientId) => '/organization/patients/${_id(patientId)}';

  /// An id goes into the address, so nothing else may.
  static String _id(String id) => RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(id)
      ? id
      : throw ArgumentError('Not an id'); // Without the value: it may be private.

  Future<String> _challenge(String path, Map<String, Object?> body, {bool signedIn = true}) =>
      _json('POST', path, body: body, signedIn: signedIn, read: (json) => json.text('challenge_id'));

  Future<String> _addAllergy(
    String path,
    String substance,
    String? reaction,
    String? replaces, {
    bool inOrganization = false,
  }) => _json(
    'POST',
    path,
    body: {'substance': substance, 'reaction': reaction, 'replaces': ?replaces},
    inOrganization: inOrganization,
    read: (json) => json.text('id'),
  );

  Future<T> _get<T>(
    String path,
    T Function(Json) read, {
    Map<String, String> query = const {},
    bool inOrganization = false,
  }) => _json('GET', path, query: query, inOrganization: inOrganization, repeatable: true, read: read);

  Future<T> _json<T>(
    String method,
    String path, {
    required T Function(Json) read,
    Map<String, String> query = const {},
    Map<String, Object?>? body,
    bool signedIn = true,
    bool inOrganization = false,
    bool repeatable = false,
  }) async {
    final answer = await _send(
      method,
      path,
      query: query,
      body: body,
      signedIn: signedIn,
      inOrganization: inOrganization,
      repeatable: repeatable,
    );
    try {
      return read(Json(jsonDecode(answer.body)));
    } on Object {
      // The fault itself may quote what the answer said.
      throw UnexpectedAnswer(answer.status);
    }
  }

  /// Every request goes through here, except the one that signs out.
  Future<WireResponse> _send(
    String method,
    String path, {
    Map<String, String> query = const {},
    Map<String, Object?>? body,
    bool signedIn = true,
    bool inOrganization = false,
    bool repeatable = false,
  }) async {
    final asked = _session.value;
    if (signedIn && asked == null || inOrganization && asked!.organizationId == null) {
      throw const SessionChanged();
    }
    bool isOver() =>
        signedIn && _session.value?.token != asked!.token ||
        inOrganization && _session.value?.organizationId != asked!.organizationId;
    try {
      final answer = await _exchange(
        method,
        path,
        query: query,
        body: body,
        headers: {
          if (signedIn) 'authorization': 'Bearer ${asked!.token}',
          if (inOrganization) 'x-organization-id': asked!.organizationId!,
        },
        repeatable: repeatable,
        isOver: isOver,
      );
      return isOver() ? throw const SessionChanged() : answer;
    } on MedovaFailure catch (e) {
      if (isOver()) {
        throw const SessionChanged();
      }
      if (signedIn && e is ApiFailure && e.status == 401 && e.code == 'unauthenticated') {
        // The only place that ends a session because of an answer. Whatever else is on its way finds it gone.
        final cleared = _change(null);
        _ended.add(null);
        await cleared.catchError((Object _) {}); // It opens nothing any more.
      }
      rethrow;
    }
  }

  /// Tries again only what may be repeated, and only if nothing was heard or the server cannot work at the moment.
  Future<WireResponse> _exchange(
    String method,
    String path, {
    Map<String, String> query = const {},
    Map<String, Object?>? body,
    required Map<String, String> headers,
    bool repeatable = false,
    bool Function()? isOver,
  }) async {
    final request = WireRequest(
      method,
      path,
      query: query,
      headers: {'accept': 'application/json', if (body != null) 'content-type': 'application/json', ...headers},
      body: body == null ? null : jsonEncode(body),
    );
    for (var tries = 0; ; tries++) {
      try {
        return await _try(request);
      } on MedovaFailure catch (e) {
        final passing = switch (e) {
          OfflineFailure() => true,
          ApiFailure(:final status) || UnexpectedAnswer(:final status) => const {502, 503, 504}.contains(status),
          SessionChanged() => false,
        };
        if (!repeatable || !passing || tries >= pauses.length) {
          rethrow;
        }
      }
      await Future<void>.delayed(pauses[tries]);
      if (isOver?.call() ?? false) {
        throw const SessionChanged();
      }
    }
  }

  Future<WireResponse> _try(WireRequest request) async {
    final abort = Completer<void>();
    final WireResponse answer;
    try {
      answer = await _transport.send(request, abort: abort.future).timeout(timeLimit);
    } on TimeoutException {
      abort.complete();
      throw const OfflineFailure();
    }
    _setClock(answer.headers['date']);
    if (answer.status >= 200 && answer.status < 300) {
      return answer;
    }
    throw _failure(answer);
  }

  static MedovaFailure _failure(WireResponse answer) {
    try {
      final error = Json(jsonDecode(answer.body)).object('error');
      final code = error.text('code');
      final wait = int.tryParse(answer.headers['retry-after'] ?? '');
      return ApiFailure(
        code: code,
        message: error.text('message'),
        fields: code == 'validation_failed' ? error.object('fields').toTexts() : const {},
        status: answer.status,
        retryAfter: wait == null ? null : Duration(seconds: wait),
      );
    } on Object {
      return UnexpectedAnswer(answer.status);
    }
  }

  void _setClock(String? date) {
    final time = date == null ? null : parseHttpDate(date);
    if (time != null) {
      _clockDifference = time.difference(localNow());
    }
  }

  /// Changes what this device knows at once, and then what it keeps, in the same order.
  ///
  /// A session that cannot be kept lasts until the application ends, which is no reason to refuse it. One that cannot be
  /// removed is an error.
  Future<void> _change(Session? session) {
    _session.value = session;
    return _saving = _saving
        .catchError((Object _) {})
        .then((_) => session == null ? _store.clear() : _store.write(session).catchError((Object _) {}));
  }
}

/// "Tue, 01 Dec 2026 10:00:00 GMT", or null.
DateTime? parseHttpDate(String text) {
  const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  final match = RegExp(r'^\w{3}, (\d{2}) (\w{3}) (\d{4}) (\d{2}):(\d{2}):(\d{2}) GMT$').firstMatch(text);
  final month = months.indexOf(match?[2] ?? '') + 1;
  if (match == null || month == 0) {
    return null;
  }
  int part(int i) => int.parse(match[i]!);
  return DateTime.utc(part(3), month, part(1), part(4), part(5), part(6));
}
