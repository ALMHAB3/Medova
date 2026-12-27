<?php

namespace App\Modules\Shared;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;

/** A long list comes in pages by id, the newest first: ?before= takes the "next" of the page before it. */
final class Page
{
    /** @return array{Collection, ?string} the rows and "next", which is null on the last page */
    public static function of(Builder $query, Request $request): array
    {
        $before = $request->validate(['before' => ['bail', 'nullable', 'string', 'uuid']])['before'] ?? null;
        $size = config('medova.page_size');
        $found = $query->when($before, fn ($query) => $query->where('id', '<', $before))->orderByDesc('id')->limit($size + 1)->get();
        $page = $found->take($size);

        return [$page, $found->count() > $size ? $page->last()->id : null];
    }
}
