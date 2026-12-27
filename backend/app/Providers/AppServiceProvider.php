<?php

namespace App\Providers;

use App\Console\SeedCommand;
use App\Modules\Accounts\CodeSender;
use App\Modules\Accounts\LogCodeSender;
use App\Modules\Accounts\PersonalAccessToken;
use App\Modules\Accounts\User;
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
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;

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

        // It refuses to start in production, where a real provider must take its place.
        $this->app->bind(CodeSender::class, LogCodeSender::class);
    }

    public function boot(): void
    {
        Relation::enforceMorphMap(['user' => User::class]);
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
    }
}
