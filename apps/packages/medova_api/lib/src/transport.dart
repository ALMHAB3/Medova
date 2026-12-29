/// One request, below everything that the client and the fake have in common.
final class WireRequest {
  const WireRequest(this.method, this.path, {this.query = const {}, this.headers = const {}, this.body});

  final String method;

  /// After /api/v1.
  final String path;
  final Map<String, String> query;

  /// With names in lower case.
  final Map<String, String> headers;

  /// JSON.
  final String? body;
}

final class WireResponse {
  const WireResponse(this.status, {this.headers = const {}, this.body = ''});

  final int status;

  /// With names in lower case.
  final Map<String, String> headers;
  final String body;
}

abstract interface class Transport {
  /// Any answer, whatever its status, or an OfflineFailure. Gives up when [abort] completes.
  Future<WireResponse> send(WireRequest request, {required Future<void> abort});
}
