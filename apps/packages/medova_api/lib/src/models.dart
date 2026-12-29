import 'session.dart';

/// Reads an answer strictly: a field that is missing or of another kind is a [FormatException], and never a silent default. An
/// allergy list that could not be read must not look like an empty one.
final class Json {
  Json(Object? value)
    : _map = value is Map<String, Object?> ? value : throw const FormatException('An object was expected');

  final Map<String, Object?> _map;

  T _get<T>(String key) => switch (_map[key]) {
    final T value when _map.containsKey(key) => value,
    _ => throw FormatException('Unexpected value', key),
  };

  String text(String key) => _get(key);

  String? textOrNull(String key) => _get(key);

  bool flag(String key) => _get(key);

  int number(String key) => _get(key);

  DateTime time(String key) => DateTime.parse(text(key));

  DateTime? timeOrNull(String key) => _get<String?>(key) == null ? null : time(key);

  Json object(String key) => Json(_get<Object?>(key));

  T? objectOrNull<T>(String key, T Function(Json) read) => _get<Object?>(key) == null ? null : read(object(key));

  List<T> list<T>(String key, T Function(Json) read) =>
      List.unmodifiable(_get<List<Object?>>(key).map((item) => read(Json(item))));

  List<String> texts(String key) => List.unmodifiable(_get<List<Object?>>(key).cast<String>());

  /// All of it, as lists of texts under their names.
  Map<String, List<String>> toTexts() => Map.unmodifiable({for (final key in _map.keys) key: texts(key)});

  T oneOf<T extends Enum>(String key, List<T> values) =>
      values.asNameMap()[text(key).replaceAllMapped(RegExp('_([a-z])'), (match) => match[1]!.toUpperCase())] ??
      (throw FormatException('Unknown value', key));
}

/// Where a code goes.
enum Channel { sms, email }

enum Sex { male, female }

/// A session on some device.
final class DeviceSession {
  DeviceSession.fromJson(Json json)
    : id = json.text('id'),
      device = json.textOrNull('device'),
      createdAt = json.time('created_at'),
      lastUsedAt = json.timeOrNull('last_used_at'),
      current = json.flag('current');

  final String id;
  final String? device;
  final DateTime createdAt;
  final DateTime? lastUsedAt;

  /// The one that asks.
  final bool current;
}

final class MaskedContact {
  MaskedContact.fromJson(Json json) : masked = json.text('masked'), verified = json.flag('verified');

  final String masked;
  final bool verified;
}

final class Profile {
  Profile.fromJson(Json json)
    : username = json.text('username'),
      phone = MaskedContact.fromJson(json.object('phone')),
      email = json.objectOrNull('email', MaskedContact.fromJson),
      fileNumber = json.object('patient').text('file_number'),
      firstName = json.object('patient').text('first_name'),
      fatherName = json.object('patient').text('father_name'),
      familyName = json.object('patient').text('family_name');

  final String username;
  final MaskedContact phone;
  final MaskedContact? email;
  final String fileNumber, firstName, fatherName, familyName;
}

/// A doctor who waits for the answer of the patient.
final class ReceivedRequest {
  ReceivedRequest.fromJson(Json json)
    : id = json.text('id'),
      doctorName = json.text('doctor_name'),
      organization = json.text('organization'),
      branch = json.textOrNull('branch'),
      expiresAt = json.time('expires_at');

  final String id, doctorName, organization;
  final String? branch;
  final DateTime expiresAt;
}

/// [ended]: the doctor has left the institution.
enum ConsentStatus { active, expired, revoked, ended }

final class GivenConsent {
  GivenConsent.fromJson(Json json)
    : id = json.text('id'),
      doctorName = json.text('doctor_name'),
      organization = json.text('organization'),
      branch = json.textOrNull('branch'),
      status = json.oneOf('status', ConsentStatus.values),
      grantedAt = json.time('granted_at'),
      expiresAt = json.time('expires_at'),
      revokedAt = json.timeOrNull('revoked_at');

  final String id, doctorName, organization;
  final String? branch;
  final ConsentStatus status;
  final DateTime grantedAt, expiresAt;
  final DateTime? revokedAt;
}

enum RequestStatus { pending, approved, declined, expired }

final class PatientName {
  PatientName.fromJson(Json json) : id = json.text('id'), name = json.text('name');

  /// For the record. It is not the file number.
  final String id;
  final String name;
}

/// A request of the doctor.
final class AskedRequest {
  AskedRequest.fromJson(Json json, {String? id})
    : id = id ?? json.text('id'),
      status = json.oneOf('status', RequestStatus.values),
      expiresAt = json.time('expires_at'),
      patient = json.objectOrNull('patient', PatientName.fromJson),
      consentExpiresAt = json.timeOrNull('consent_expires_at');

  final String id;
  final RequestStatus status;
  final DateTime expiresAt;

  /// Only while the consent is active: "approved" without it was withdrawn or is over.
  final PatientName? patient;
  final DateTime? consentExpiresAt;
}

/// A request that has just gone out. It is the same whether or not anyone has the number.
final class SentRequest {
  SentRequest.fromJson(Json json) : id = json.text('request_id'), expiresAt = json.time('expires_at');

  final String id;
  final DateTime expiresAt;
}

/// [notRecorded] means that nobody has said anything. It never means that there is no allergy, and must not look like
/// [noneKnown].
enum AllergyStatus { listed, noneKnown, notRecorded }

/// Who wrote or withdrew an entry.
enum RecordSource { patient, doctor }

/// An allergy, or with [substance] null the statement that none is known.
final class AllergyEntry {
  AllergyEntry._(Json json, {required bool isAllergy, required bool isWithdrawn})
    : id = json.text('id'),
      substance = isAllergy ? json.text('substance') : null,
      reaction = isAllergy ? json.textOrNull('reaction') : null,
      source = json.oneOf('source', RecordSource.values),
      author = json.textOrNull('author'),
      organization = json.textOrNull('organization'),
      recordedAt = json.time('recorded_at'),
      canWithdraw = json.flag('can_withdraw'),
      withdrawnAt = isWithdrawn ? json.time('withdrawn_at') : null,
      withdrawnBy = isWithdrawn ? json.oneOf('withdrawn_by', RecordSource.values) : null;

  factory AllergyEntry.withdrawn(Json json) => AllergyEntry._(
    json,
    isAllergy: switch (json.text('kind')) {
      'allergy' => true,
      'none_known' => false,
      _ => throw const FormatException('Unknown value', 'kind'),
    },
    isWithdrawn: true,
  );

  final String id;
  final String? substance, reaction;
  final RecordSource source;

  /// The doctor who wrote it and where, or null for the patient.
  final String? author, organization;
  final DateTime recordedAt;

  /// Whether the one who asks wrote it, and may so withdraw it.
  final bool canWithdraw;
  final DateTime? withdrawnAt;
  final RecordSource? withdrawnBy;
}

final class Allergies {
  Allergies.fromJson(Json json)
    : status = json.oneOf('status', AllergyStatus.values),
      allergies = json.list('allergies', (item) => AllergyEntry._(item, isAllergy: true, isWithdrawn: false)),
      noneKnown = json.list('none_known', (item) => AllergyEntry._(item, isAllergy: false, isWithdrawn: false)),
      withdrawnTotal = json.number('withdrawn_total'),
      withdrawn = json.list('withdrawn', AllergyEntry.withdrawn) {
    // A state that its own lists contradict is no answer to show to a doctor.
    final expected = allergies.isNotEmpty
        ? AllergyStatus.listed
        : noneKnown.isNotEmpty
        ? AllergyStatus.noneKnown
        : AllergyStatus.notRecorded;
    if (status != expected) {
      throw const FormatException('The status does not fit the entries', 'status');
    }
  }

  final AllergyStatus status;
  final List<AllergyEntry> allergies;

  /// Who has stated that none is known.
  final List<AllergyEntry> noneKnown;
  final int withdrawnTotal;

  /// The latest 200.
  final List<AllergyEntry> withdrawn;
}

/// Someone who has opened or changed the record of the patient.
final class AccessEntry {
  AccessEntry.fromJson(Json json)
    : at = json.time('at'),
      doctorName = json.text('doctor_name'),
      organization = json.text('organization'),
      action = json.text('action');

  final DateTime at;
  final String doctorName, organization;

  /// Arabic, for the patient.
  final String action;
}

final class AccessPage {
  AccessPage.fromJson(Json json) : entries = json.list('entries', AccessEntry.fromJson), next = json.textOrNull('next');

  final List<AccessEntry> entries;

  /// The "before" of the next page, or null on the last one.
  final String? next;
}

enum OrganizationType { hospital, clinic, dentalClinic, laboratory, pharmacy }

enum OrganizationStatus { active, suspended }

enum StaffRole { manager, reception, doctor, laboratory, pharmacist }

final class WorkRole {
  WorkRole.fromJson(Json json) : role = json.oneOf('role', StaffRole.values), branchId = json.textOrNull('branch_id');

  final StaffRole role;
  final String? branchId;
}

/// An institution where the person works. In a suspended one nothing works.
final class Workplace {
  Workplace.fromJson(Json json)
    : id = json.text('id'),
      name = json.text('name'),
      type = json.oneOf('type', OrganizationType.values),
      city = json.text('city'),
      status = json.oneOf('status', OrganizationStatus.values),
      fullName = json.text('full_name'),
      roles = json.list('roles', WorkRole.fromJson);

  final String id, name, city;
  final OrganizationType type;
  final OrganizationStatus status;

  /// The name of the person, as this institution writes it.
  final String fullName;
  final List<WorkRole> roles;
}

final class Branch {
  Branch.fromJson(Json json) : id = json.text('id'), name = json.text('name');

  final String id, name;
}

final class Organization {
  Organization.fromJson(Json json)
    : id = json.text('id'),
      name = json.text('name'),
      type = json.oneOf('type', OrganizationType.values),
      city = json.text('city'),
      branches = json.list('branches', Branch.fromJson);

  final String id, name, city;
  final OrganizationType type;
  final List<Branch> branches;
}

/// "two_factor" of a sign-in. Staff always get it, and patients never.
TwoFactorStep? readTwoFactor(Json json, AccountKind kind) =>
    kind == AccountKind.staff ? json.oneOf('two_factor', TwoFactorStep.values) : null;
