<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/** The only way to the CodeSender: whatever its provider throws becomes one error that holds nothing private. */
final class Delivery
{
    public function __construct(private readonly CodeSender $sender) {}

    public function code(string $channel, string $to, string $code): void
    {
        $this->try($channel, fn () => $this->sender->send($channel, $to, $code));
    }

    public function notice(string $channel, string $to, string $notice, string $account, ?string $organization = null): void
    {
        $this->try($channel, fn () => $this->sender->notice($channel, $to, $notice, $account, $organization));
    }

    public function invitation(string $phone, string $token, ?string $organization): void
    {
        $this->try('sms', fn () => $this->sender->invitation($phone, $token, $organization));
    }

    private function try(string $channel, Closure $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            // Only the class, and not attached: a provider's message may repeat the phone and the code.
            Log::error('Message not delivered', ['channel' => $channel, 'cause' => $e::class]);

            throw new ApiError('delivery_failed', 'تعذر إرسال الرسالة الآن. حاول مرة أخرى بعد قليل.', 503);
        }
    }
}
