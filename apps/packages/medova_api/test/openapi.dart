import 'dart:convert';
import 'dart:io';

import 'package:yaml/yaml.dart';

/// backend/openapi.yaml, which the server's own tests hold against the server.
final openApi = OpenApi._(jsonDecode(jsonEncode(loadYaml(_file().readAsStringSync()))) as Map<String, dynamic>);

/// Tests run in the folder of the package, or of the workspace.
File _file() {
  for (var folder = Directory.current; ; folder = folder.parent) {
    final file = File('${folder.path}/backend/openapi.yaml');
    if (file.existsSync() || folder.path == folder.parent.path) {
      return file;
    }
  }
}

typedef JsonMap = Map<String, dynamic>;

final class Operation {
  Operation(this.id, this.method, this.path, this.definition);

  final String id, method, path;
  final JsonMap definition;

  late final _pattern = RegExp('^${path.replaceAll(RegExp(r'\{\w+\}'), '[0-9a-fA-F-]{36}')}\$');

  bool fits(String method, String path) => method == this.method && _pattern.hasMatch(path);

  /// Not for managers and administrators, who have no screens yet, and not for monitors.
  bool get isUsed {
    final security = jsonEncode(definition['security']);
    return !path.startsWith('/admin') && path != '/health' && path != '/ready' && security != '[{"staff":["manager"]}]';
  }

  bool get needsToken => (definition['security'] as List).isNotEmpty;

  bool get needsOrganization => jsonEncode(definition['parameters'] ?? '').contains('OrganizationId');

  JsonMap? get requestSchema =>
      (definition['requestBody'] as JsonMap?)?['content']['application/json']['schema'] as JsonMap?;

  Map<int, JsonMap> get responses => {
    for (final MapEntry(:key, :value) in (definition['responses'] as JsonMap).entries)
      // ignore: use_null_aware_elements
      if (int.tryParse(key) case final status?) status: openApi.resolve(value as JsonMap),
  };

  /// Null if that status has no content.
  static JsonMap? schemaOf(JsonMap response) =>
      (response['content'] as JsonMap?)?['application/json']['schema'] as JsonMap?;

  static Map<String, Object?> examplesOf(JsonMap response) => {
    for (final MapEntry(:key, :value)
        in ((response['content'] as JsonMap?)?['application/json']['examples'] as JsonMap? ?? {}).entries)
      key: openApi.resolve(value as JsonMap)['value'],
  };
}

final class OpenApi {
  OpenApi._(this._root);

  final JsonMap _root;

  late final List<Operation> operations = [
    for (final MapEntry(key: path, value: item) in (_root['paths'] as JsonMap).entries)
      for (final MapEntry(key: method, :value) in (item as JsonMap).entries)
        if (const {'get', 'post', 'put', 'patch', 'delete'}.contains(method))
          Operation(value['operationId'] as String, method.toUpperCase(), path, value as JsonMap),
  ];

  Operation operationFor(String method, String path) => operations.firstWhere(
    // "none-known" is not an id, so no two fit.
    (operation) => operation.fits(method, path),
    orElse: () => throw StateError('Not in the description: $method $path'),
  );

  JsonMap resolve(JsonMap value) {
    final ref = value[r'$ref'] as String?;
    if (ref == null) {
      return value;
    }
    dynamic found = _root;
    for (final part in ref.split('/').skip(1)) {
      found = found[part];
    }
    return {...resolve(found as JsonMap), ...value}..remove(r'$ref');
  }

  /// What is wrong with the value, or nothing. It knows the words that the description uses, and refuses others.
  List<String> faults(Object? value, JsonMap definition, [String at = r'$']) {
    final schema = resolve(definition);
    final unknown = schema.keys.toSet().difference(const {
      'type', 'const', 'enum', 'pattern', 'format', 'minLength', 'maxLength', 'minimum', 'maximum', 'properties',
      'required', 'additionalProperties', 'minProperties', 'items', 'minItems', 'maxItems', 'anyOf', 'not', 'if',
      'then', 'else', 'description', //
    });
    if (unknown.isNotEmpty) {
      throw UnimplementedError('$unknown');
    }
    bool isType(String type) => switch (type) {
      'object' => value is Map,
      'array' => value is List,
      'string' => value is String,
      'integer' => value is int,
      'boolean' => value is bool,
      'null' => value == null,
      _ => throw UnimplementedError(type),
    };
    final types = switch (schema['type']) {
      final List<dynamic> list => list.cast<String>(),
      final String type => [type],
      _ => <String>[],
    };
    bool holds(String key) => faults(value, schema[key] as JsonMap, at).isEmpty;
    return [
      if (types.isNotEmpty && !types.any(isType)) '$at: is not $types',
      if (schema.containsKey('const') && value != schema['const']) '$at: is not ${schema['const']}',
      if (schema['enum'] case final List<dynamic> values when !values.contains(value)) '$at: is not one of $values',
      if (value is String) ...[
        if (schema['pattern'] case final String pattern when !RegExp(pattern).hasMatch(value))
          '$at: does not fit $pattern',
        if (value.length < (schema['minLength'] as int? ?? 0)) '$at: is too short',
        if (value.length > (schema['maxLength'] as int? ?? value.length)) '$at: is too long',
        if (switch (schema['format']) {
          null => false,
          'uuid' => !RegExp(r'^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$').hasMatch(value),
          'date' || 'date-time' => DateTime.tryParse(value) == null,
          final other => throw UnimplementedError('$other'),
        })
          '$at: is not a ${schema['format']}',
      ],
      if (value is int) ...[
        if (value < (schema['minimum'] as int? ?? value)) '$at: is too small',
        if (value > (schema['maximum'] as int? ?? value)) '$at: is too large',
      ],
      if (value is Map) ...[
        for (final key in schema['required'] as List? ?? const [])
          if (!value.containsKey(key)) '$at.$key: is missing',
        if (value.length < (schema['minProperties'] as int? ?? 0)) '$at: has too little',
        for (final MapEntry(:key, value: item) in value.entries)
          if ((schema['properties'] as JsonMap? ?? const {})[key] case final JsonMap property)
            ...faults(item, property, '$at.$key')
          else if (schema['additionalProperties'] case final JsonMap others)
            ...faults(item, others, '$at.$key')
          else if (schema['additionalProperties'] == false)
            '$at.$key: is not described',
      ],
      if (value is List) ...[
        if (value.length < (schema['minItems'] as int? ?? 0)) '$at: has too few',
        if (value.length > (schema['maxItems'] as int? ?? value.length)) '$at: has too many',
        if (schema['items'] case final JsonMap items)
          for (final (i, item) in value.indexed) ...faults(item, items, '$at[$i]'),
      ],
      if (schema['anyOf'] case final List<dynamic> any
          when !any.any((item) => faults(value, item as JsonMap, at).isEmpty))
        '$at: fits none: ${any.map((item) => faults(value, item as JsonMap, at)).toList()}',
      if (schema.containsKey('not') && holds('not')) '$at: is what it must not be',
      if (schema.containsKey('if'))
        for (final branch in [holds('if') ? 'then' : 'else'])
          if (schema.containsKey(branch)) ...faults(value, schema[branch] as JsonMap, at),
    ];
  }

  static bool _isSameRefusal(JsonMap one, JsonMap other) =>
      one['code'] == other['code'] && one['message'] == other['message'];

  /// Holds one exchange against the description: the address, the request, the status and the answer.
  List<String> exchangeFaults({
    required String method,
    required String path,
    String? request,
    required int status,
    required String answer,
  }) {
    final operation = operationFor(method, path);
    final response =
        operation.responses[status] ?? resolve((operation.definition['responses'] as JsonMap)['default'] as JsonMap);
    final schema = Operation.schemaOf(response);
    return [
      // A request that is refused may be wrong on purpose.
      if (request != null && status < 400) ...faults(jsonDecode(request), operation.requestSchema!, 'request'),
      if (schema == null) ...[
        if (answer.isNotEmpty) '$status has no content',
      ] else
        ...faults(jsonDecode(answer), schema, '$status'),
      // The words of a refusal are those of an example of this operation. The default answer has none.
      if (status >= 400 && operation.responses.containsKey(status))
        if (!Operation.examplesOf(response).values.any(
          (example) =>
              _isSameRefusal((example! as JsonMap)['error'] as JsonMap, jsonDecode(answer)['error'] as JsonMap),
        ))
          '$status: no example has these words: $answer',
    ].map((fault) => '${operation.id} $fault').toList();
  }
}
