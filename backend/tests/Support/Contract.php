<?php

namespace Tests\Support;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use stdClass;
use Symfony\Component\Yaml\Yaml;

/** openapi.yaml, and whether what the server takes and answers is what it says. */
final class Contract
{
    private const ID = 'https://medova.example/openapi.json';

    private static ?stdClass $document = null;

    private static ?Validator $validator = null;

    public static function document(): stdClass
    {
        return self::$document ??= Yaml::parseFile(base_path('openapi.yaml'), Yaml::PARSE_OBJECT_FOR_MAP);
    }

    /** What is at this place of the document, such as /components/schemas/Id, and its place if that is only a $ref. */
    public static function at(string $place): array
    {
        $found = array_reduce(array_slice(explode('/', $place), 1), fn (?stdClass $in, string $name) => $in?->{strtr($name, ['~1' => '/', '~0' => '~'])} ?? null, self::document());

        return isset($found->{'$ref'}) ? self::at(substr($found->{'$ref'}, 1)) : [$found, $place];
    }

    /** Where it describes this route, as "GET /me". */
    public static function place(string $method, string $path): string
    {
        return '/paths/'.strtr($path, ['~' => '~0', '/' => '~1']).'/'.strtolower($method);
    }

    /** The path of a route as openapi.yaml writes it. */
    public static function path(Route $route): string
    {
        return '/'.Str::after($route->uri(), 'api/v1/');
    }

    /** What is wrong with this value by the schema at this place, or null. */
    public static function fault(mixed $value, string $place): ?string
    {
        if (self::$validator === null) {
            self::$validator = new Validator;
            self::$validator->resolver()->registerRaw(self::document(), self::ID);
        }
        $error = self::$validator->validate($value, self::ID.'#'.implode('/', array_map(rawurlencode(...), explode('/', $place))))->error();

        return $error === null ? null : json_encode((new ErrorFormatter)->format($error), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Every answer that a test gets from a described address must be one that is described: its status, its form and, if it is an
     * error, its code with its message. What was sent may only have fields that are described, or else a wrong name would go
     * unnoticed, because the server ignores what it does not know. If it was a success, the body must be a described one too.
     *
     * @param  list<string>  $unknown  fields that the test sends although they are not described, such as "contract.id"
     */
    public static function check(Request $request, TestResponse $response, array $unknown = []): void
    {
        $route = $request->route();
        $place = $route instanceof Route ? self::place($request->method(), self::path($route)) : '';

        if ($place === '' || self::at($place)[0] === null) {
            return; // An address of the test itself. That none of the server is missing here is for OpenApiTest.
        }
        $what = "{$request->method()} {$route->uri()} {$response->status()}";
        [$described, $at] = self::at("$place/responses/{$response->status()}");
        if ($described === null) {
            [$described, $at] = self::at("$place/responses/default");
            Assert::assertContains($response->status(), [400, 405, 413, 500, 503], "$what is not in openapi.yaml");
        }

        foreach ($described->headers ?? [] as $header => $rule) {
            Assert::assertTrue($response->headers->has($header) || ! $rule->required, "$what: no $header");
        }

        if (! isset($described->content)) {
            Assert::assertSame('', $response->getContent(), "$what has content, against openapi.yaml");
        } else {
            $answer = json_decode($response->getContent());
            Assert::assertNull(self::fault($answer, "$at/content/application~1json/schema"), "$what is not as in openapi.yaml: {$response->getContent()}");

            if (isset($answer->error)) {
                Assert::assertContains([$answer->error->code, $answer->error->message], self::errors($at), "$what: this code with this message is not among the examples of openapi.yaml");
            }
        }

        $sent = json_decode($request->getContent()) ?: new stdClass; // PHP writes an empty object as [].
        $names = array_diff(self::undescribed($sent, "$place/requestBody/content/application~1json/schema"), $unknown);
        Assert::assertSame([], array_values($names), "$what was sent fields that are not in openapi.yaml");

        if ($response->isSuccessful() && self::at("$place/requestBody")[0] !== null) {
            Assert::assertNull(self::fault($sent, "$place/requestBody/content/application~1json/schema"), "$what took what openapi.yaml does not allow");
        }
    }

    /** @return list<array{string, string}> the code and the message of the errors that the response at this place names */
    private static function errors(string $response): array
    {
        $examples = "$response/content/application~1json/examples";

        return array_map(function (string $name) use ($examples) {
            $error = self::at("$examples/$name")[0]->value->error;

            return [$error->code, $error->message];
        }, array_keys((array) self::at($examples)[0]));
    }

    /** @return list<string> the fields that the schema at this place does not name, at any depth */
    private static function undescribed(mixed $sent, string $place): array
    {
        if (! $sent instanceof stdClass) {
            return [];
        }
        [$schema, $at] = self::at($place);
        $names = [];
        foreach ($sent as $name => $value) {
            $inside = isset($schema->properties->$name) ? self::undescribed($value, "$at/properties/$name") : null;
            array_push($names, ...($inside === null ? [$name] : array_map(fn (string $field) => "$name.$field", $inside)));
        }

        return $names;
    }
}
