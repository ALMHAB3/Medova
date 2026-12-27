<?php

namespace App\Providers;

use App\Console\SeedCommand;
use App\Modules\Shared\TransactionCallbacks;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Database\Console\Migrations\InstallCommand;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use Illuminate\Database\Console\Migrations\RefreshCommand;
use Illuminate\Database\Console\Migrations\ResetCommand;
use Illuminate\Database\Console\Migrations\RollbackCommand;
use Illuminate\Database\Console\Migrations\StatusCommand;
use Illuminate\Database\Console\Seeds\SeedCommand as BaseSeedCommand;
use Illuminate\Database\Console\WipeCommand;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    private const OWNER_COMMANDS = [
        FreshCommand::class,
        InstallCommand::class,
        MigrateCommand::class,
        RefreshCommand::class,
        ResetCommand::class,
        RollbackCommand::class,
        StatusCommand::class,
        WipeCommand::class,
    ];

    public function register(): void
    {
        // The application's role cannot change the schema, so these commands default to the owner.
        // Everything else keeps the default connection, pgsql.
        foreach (self::OWNER_COMMANDS as $class) {
            $this->app->extend($class, function ($command) {
                $command->getDefinition()->getOption('database')->setDefault('pgsql_owner');

                return $command;
            });
        }

        $this->app->extend(BaseSeedCommand::class, fn ($command, $app) => new SeedCommand($app['db']));

        $this->app->singleton('db.transactions', TransactionCallbacks::class);
    }
}
