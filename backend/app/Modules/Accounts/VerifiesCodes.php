<?php

namespace App\Modules\Accounts;

use App\Modules\Shared\Digits;
use Illuminate\Http\Request;

trait VerifiesCodes
{
    /**
     * @param  array<string, list<mixed>>  $rules  of the other fields
     * @return array<string, string>
     */
    private function validateCode(Request $request, array $rules = []): array
    {
        if (is_string($request->input('code'))) {
            $request->merge(['code' => Digits::toAscii($request->input('code'))]);
        }

        return $request->validate($rules + [
            'challenge_id' => ['bail', 'required', 'string', 'uuid'],
            'code' => ['bail', 'required', 'string', 'digits:6'],
        ]);
    }
}
