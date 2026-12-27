<?php

namespace Tests\Support;

use App\Modules\Accounts\CodeDeliveryFailed;
use App\Modules\Accounts\CodeSender;
use Illuminate\Support\Facades\DB;
use LogicException;

class FakeCodeSender implements CodeSender
{
    /** @var list<array{string, string, string}> */
    public array $codes = [];

    /** @var list<array{string, string, string}> */
    public array $notices = [];

    public bool $down = false;

    public function send(string $channel, string $to, string $code): void
    {
        $this->deliver();
        $this->codes[] = [$channel, $to, $code];
    }

    public function notice(string $channel, string $to, string $notice): void
    {
        $this->deliver();
        $this->notices[] = [$channel, $to, $notice];
    }

    public function lastCode(): string
    {
        return end($this->codes)[2];
    }

    private function deliver(): void
    {
        if (DB::transactionLevel() > 0) {
            throw new LogicException('Sent inside a transaction.');
        }
        if ($this->down) {
            throw new CodeDeliveryFailed('The provider is down.');
        }
    }
}
