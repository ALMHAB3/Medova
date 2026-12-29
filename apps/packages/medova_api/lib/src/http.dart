import 'dart:io' show Platform, SocketException;

import 'package:dio/dio.dart';
import 'package:flutter/foundation.dart' show kIsWeb, visibleForTesting;

import 'api.dart';
import 'failures.dart';
import 'transport.dart';

/// Medova's real server.
final class HttpMedovaApi extends MedovaApi {
  /// [server] is where /api/v1 begins, such as https://medova.example. On the web that is where the page itself came from.
  HttpMedovaApi({required Uri server, required super.kind, required super.store, super.timeLimit, super.pauses})
    : super(transport: HttpTransport(server));
}

final class HttpTransport implements Transport {
  HttpTransport(Uri server, {@visibleForTesting HttpClientAdapter? adapter})
    : _http = Dio(
        BaseOptions(
          baseUrl: '${server.toString().replaceFirst(RegExp(r'/+$'), '')}/api/v1',
          connectTimeout: const Duration(seconds: 8),
          responseType: ResponseType.plain,
          // The token goes to our server only, and every status is an answer.
          followRedirects: false,
          validateStatus: (_) => true,
        ),
      ) {
    if (!_isSafe(server)) {
      throw ArgumentError.value(server.scheme, 'server', 'Only over https');
    }
    if (adapter != null) {
      _http.httpClientAdapter = adapter;
    }
  }

  final Dio _http;

  /// Without https only a server on the same computer, as the emulator of Android sees it too.
  static bool _isSafe(Uri server) =>
      server.scheme == 'https' ||
      server.scheme == 'http' &&
          (server.host == 'localhost' ||
              RegExp(r'^127(\.\d{1,3}){3}$').hasMatch(server.host) ||
              server.host == '10.0.2.2');

  @override
  Future<WireResponse> send(WireRequest request, {required Future<void> abort}) async {
    final cancel = CancelToken();
    // A cancelled request that has ended already is not touched.
    abort.whenComplete(cancel.cancel).ignore();
    try {
      final answer = await _http.request<String>(
        request.path,
        data: request.body,
        queryParameters: request.query,
        cancelToken: cancel,
        options: Options(
          method: request.method,
          headers: {
            ...request.headers,
            // The person finds this device by it in the list of sessions. A browser sends its own.
            if (!kIsWeb) 'user-agent': 'Medova (${Platform.operatingSystem})',
          },
        ),
      );
      return WireResponse(
        answer.statusCode ?? 0,
        headers: {for (final MapEntry(:key, :value) in answer.headers.map.entries) key.toLowerCase(): value.join(', ')},
        body: answer.data ?? '',
      );
    } on DioException catch (e) {
      final neverLeft =
          e.type == DioExceptionType.connectionTimeout ||
          e.type == DioExceptionType.badCertificate ||
          e.type == DioExceptionType.connectionError && !kIsWeb && e.error is SocketException;
      throw OfflineFailure(mayHaveArrived: !neverLeft);
    }
  }
}
