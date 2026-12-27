<?php

namespace Tests\Support;

use Illuminate\Console\Command;
use Symfony\Component\Console\Tester\CommandTester;

/** Runs a command as someone who types the answers at a terminal. */
trait AnswersCommands
{
    /**
     * @param  class-string<Command>  $class
     * @param  list<string>  $answers
     * @return array{int, string} status and output
     */
    protected function answer(string $class, array $answers, array $options = []): array
    {
        $command = app($class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs($answers);

        return [$tester->execute([], $options), $tester->getDisplay()];
    }
}
