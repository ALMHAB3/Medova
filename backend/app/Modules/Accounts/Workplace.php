<?php

namespace App\Modules\Accounts;

use Illuminate\Support\Str;

/** An institution, as messages about work in it need it. */
final class Workplace
{
    public function __construct(public readonly string $id, private readonly string $name) {}

    /** For the text of a message: nothing invisible, no quotes, nothing that a phone makes a link of, and short. */
    public function plainName(): string
    {
        $name = preg_replace(['/\p{Cf}+/u', '#[\p{Cc}«»:/\\\\@]+|[.。](?=\S)#u', '/\s+/u'], ['', ' ', ' '], $this->name);

        return Str::limit(trim($name), 60, '…');
    }
}
