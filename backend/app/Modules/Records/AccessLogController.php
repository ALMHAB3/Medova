<?php

namespace App\Modules\Records;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Who has opened the patient's record, where and when, from the audit itself. */
final class AccessLogController
{
    /** @return array{entries: list<array<string, ?string>>, next: ?string} in pages, as in App\Modules\Shared\Page */
    public function __invoke(Request $request): array
    {
        $before = $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']])['before'] ?? null;
        $size = config('medova.page_size');
        $found = DB::select('select * from app.my_access_log(?, ?)', [$before, $size + 1]);
        $page = array_slice($found, 0, $size);

        return [
            'entries' => array_map(fn (object $entry) => [
                'at' => CarbonImmutable::parse($entry->occurred_at)->toIso8601ZuluString(),
                'doctor_name' => $entry->doctor_name,
                'organization' => $entry->organization,
                'action' => __("access.$entry->action"),
            ], $page),
            'next' => count($found) > $size ? end($page)->id : null,
        ];
    }
}
