<?php

namespace App\Modules\Platform;

use App\Modules\Shared\Page;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** For administrators only (routes/api.php). */
final class SecurityAlertController
{
    /** @return array{alerts: list<array<string, mixed>>, next: ?string} the newest first */
    public function index(Request $request): array
    {
        [$alerts, $next] = Page::of(SecurityAlert::query(), $request);

        return ['alerts' => $alerts->map(fn (SecurityAlert $alert) => $alert->shown())->all(), 'next' => $next];
    }

    public function seen(Request $request, string $alert): Response
    {
        $data = $request->validate(['changed_at' => ['bail', 'required', 'string', 'date_format:'.SecurityAlert::EXACT]]);
        SecurityAlert::markSeen($alert, $data['changed_at']);

        return response()->noContent();
    }
}
