/// Why a call to the server gave no result.
///
/// None of them has personal data in its [toString], so that a log or a crash report cannot carry any.
sealed class MedovaFailure implements Exception {
  const MedovaFailure();
}

/// The server has refused. Decide by [code]; [message] is Arabic and is shown as it is.
final class ApiFailure extends MedovaFailure {
  const ApiFailure({
    required this.code,
    required this.message,
    this.fields = const {},
    required this.status,
    this.retryAfter,
  });

  final String code;
  final String message;

  /// The messages of each field with a fault, under its name in the request.
  final Map<String, List<String>> fields;
  final int status;

  /// How long to wait after "too_many_requests".
  final Duration? retryAfter;

  @override
  String toString() => 'ApiFailure($status $code)';
}

/// No answer came: no connection, or none in time.
final class OfflineFailure extends MedovaFailure {
  const OfflineFailure({this.mayHaveArrived = true});

  /// The server may have done what was asked. After a registration, a code request or a new allergy the person must look first,
  /// and not simply send again.
  final bool mayHaveArrived;

  @override
  String toString() => 'OfflineFailure(mayHaveArrived: $mayHaveArrived)';
}

/// Something answered, but not as the server does: a proxy, a login page of a network, or a newer server.
final class UnexpectedAnswer extends MedovaFailure {
  const UnexpectedAnswer(this.status);

  final int status;

  @override
  String toString() => 'UnexpectedAnswer($status)';
}

/// Meanwhile the person has signed out, has been signed out, or works in another institution, so the answer belongs to nobody here.
/// There is nothing to show: whoever changed the session has already said so.
final class SessionChanged extends MedovaFailure {
  const SessionChanged();

  @override
  String toString() => 'SessionChanged';
}
