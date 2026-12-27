<?php

namespace App\Modules\Organizations;

use App\Modules\Shared\Actor;
use App\Modules\Shared\ApiError;
use App\Modules\Shared\Audit;
use App\Modules\Shared\RateLimit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

/**
 * organization-role:doctor, or several of which one is enough. The only place that reads X-Organization-Id. It runs inside
 * the transaction of the actor middleware, which begins without an institution, and chooses one only after the database has
 * said, in the same transaction, that the user works there. Whoever does not gets one and the same 404, whether the
 * institution is unknown, suspended or another's.
 */
final class RequireOrganizationRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $id = strtolower((string) $request->header('X-Organization-Id'));

        if (! Str::isUuid($id)) {
            throw new ApiError('organization_required', 'اختر المؤسسة التي تعمل فيها الآن.', 422);
        }
        $list = fn (array $roles) => '{'.implode(',', $roles).'}';
        $is = DB::selectOne('select app.has_organization_role(?, ?) as member, app.has_organization_role(?, ?) as allowed', [$id, $list(StaffMembership::ROLES), $id, $list($roles)]);

        if (! $is->member) {
            $this->refuse($request->user()->id, $id, 'not_staff_here');
        }
        Actor::enterOrganization($id);

        if (! $is->allowed) {
            $this->refuse($request->user()->id, $id, 'organization_role_missing');
        }

        return $next($request);
    }

    /** In the audit once in a while for each institution, and not without end for someone who tries many. */
    private function refuse(string $userId, string $organizationId, string $reason): never
    {
        try {
            RateLimit::take([["refusals-$reason", "$userId:$organizationId", 1, 900], ['refusals', $userId, 20, 900]]);
            Audit::denied('organization_access_refused', null, $reason, 'organization', $organizationId);
        } catch (TooManyRequestsHttpException) {
            // It is there already.
        } catch (ApiError) {
            Audit::denied('organization_access_refused', null, $reason, 'organization', $organizationId); // Without the counter, rather too often than never.
        }

        abort(404);
    }
}
