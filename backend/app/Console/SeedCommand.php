<?php

namespace App\Console;

use Illuminate\Database\Console\Seeds\SeedCommand as BaseSeedCommand;
use Symfony\Component\Console\Attribute\AsCommand;

/** Seeds as the application, even when a migration command passes its owner connection along. */
#[AsCommand(name: 'db:seed')]
class SeedCommand extends BaseSeedCommand
{
    protected function getDatabase(): string
    {
        return 'pgsql';
    }
}
