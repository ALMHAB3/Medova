<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use RuntimeException;
use Tests\Support\Contract;

abstract class TestCase extends BaseTestCase
{
    /**
     * Runs before any test can migrate or wipe. A cached configuration ignores
     * phpunit.xml and would otherwise point the tests at the development database.
     */
    protected function setUpTraits(): array
    {
        foreach (['pgsql', 'pgsql_owner', 'pgsql_audit'] as $connection) {
            if (config("database.connections.$connection.database") !== 'medova_test') {
                throw new RuntimeException('Tests must use medova_test. Run: php artisan config:clear');
            }
        }

        return parent::setUpTraits();
    }

    /** @var list<string> fields that this test sends although openapi.yaml does not name them (Contract::check) */
    protected array $unknownFields = [];

    /** So all tests together hold the server against openapi.yaml. */
    protected function createTestResponse($response, $request)
    {
        return tap(parent::createTestResponse($response, $request), fn ($answer) => Contract::check($request, $answer, $this->unknownFields));
    }
}
