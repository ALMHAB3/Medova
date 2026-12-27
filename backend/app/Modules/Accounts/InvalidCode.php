<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\ApiError;

final class InvalidCode extends ApiError
{
    /** @param  array<string, mixed>  $payload  of the challenge, if it was still open. Never for the client. */
    public function __construct(public readonly array $payload = [])
    {
        parent::__construct('invalid_code', 'الرمز غير صحيح أو انتهت صلاحيته. تأكد منه أو اطلب رمزًا جديدًا.', 422);
    }
}
