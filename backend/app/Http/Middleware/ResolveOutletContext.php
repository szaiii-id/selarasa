<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Outlet;
use App\Services\OutletAccessService;
use App\Support\OutletContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the Back Office outlet context from the X-Outlet-Id header
 * (PRD-SR-MLT-001 FR-MLT-04).
 */
final class ResolveOutletContext
{
    public function __construct(
        private readonly OutletContext $outletContext,
        private readonly OutletAccessService $access,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        $header = $request->header('X-Outlet-Id');

        if ($header !== null && $header !== '') {
            if (! ctype_digit((string) $header) || (int) $header <= 0) {
                abort(422, 'invalid_outlet_header');
            }

            $outlet = Outlet::query()->find((int) $header);

            if ($outlet === null) {
                abort(404, 'outlet_not_found');
            }

            // Check assignment without the active filter so an assigned but
            // inactive outlet reaches the dedicated 409 outlet_inactive guard
            // below (admin GET audit remains allowed).
            if (! $this->access->hasAccess($user, (int) $outlet->id, false)) {
                abort(403, 'outlet_access_denied');
            }

            $this->outletContext->useOutlet($outlet);

            if (! $outlet->is_active && ! $this->isAllowedOnInactiveOutlet($request, $user)) {
                abort(409, 'outlet_inactive');
            }

            return $next($request);
        }

        // Fallback: primary / first active outlet.
        if ($user->roleValue() === 'admin') {
            $defaultCode = (string) config('outlet.default_code', Outlet::DEFAULT_CODE);
            $outlet = Outlet::query()->where('code', $defaultCode)->first();

            if ($outlet === null || ! $outlet->is_active) {
                $outlet = Outlet::query()->where('is_active', true)->orderBy('code')->first();
            }
        } else {
            $primaryId = $user->userOutlets()
                ->where('is_primary', true)
                ->whereHas('outlet', fn ($q) => $q->where('is_active', true))
                ->value('outlet_id');

            if ($primaryId !== null) {
                $outlet = Outlet::query()->find($primaryId);
            } else {
                $firstId = $user->userOutlets()
                    ->whereHas('outlet', fn ($q) => $q->where('is_active', true))
                    ->orderBy('outlet_id')
                    ->value('outlet_id');

                $outlet = $firstId !== null ? Outlet::query()->find($firstId) : null;
            }
        }

        if ($outlet === null) {
            abort(403, 'no_assigned_outlet');
        }

        $this->outletContext->useOutlet($outlet);

        if (! $outlet->is_active && ! $this->isAllowedOnInactiveOutlet($request, $user)) {
            abort(409, 'outlet_inactive');
        }

        return $next($request);
    }

    private function isAllowedOnInactiveOutlet(Request $request, $user): bool
    {
        if ($request->isMethod('GET') && $user->roleValue() === 'admin') {
            return true;
        }

        return $request->is('api/v1/backoffice/outlets') || $request->is('api/v1/backoffice/outlets/*') || $request->is('api-test/v1/backoffice/outlets') || $request->is('api-test/v1/backoffice/outlets/*');
    }
}
