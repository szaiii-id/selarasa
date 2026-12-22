<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Repositories\CashierShiftRepositoryInterface;
use App\Exceptions\NoOpenShiftException;
use App\Support\OutletContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the POS outlet from the authenticated user's open cashier shift.
 *
 * The shift is the only outlet source on the POS side: no default-outlet
 * fallback is allowed, so a missing shift is a 409 `no_open_shift`.
 */
final class ResolvePosOutlet
{
    public function __construct(
        private readonly OutletContext $outletContext,
        private readonly CashierShiftRepositoryInterface $cashierShifts,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $userId = (string) $request->user()?->getAuthIdentifier();
        $shift = $userId !== '' ? $this->cashierShifts->findOpenShiftByUser($userId) : null;

        if ($shift === null || $shift->outlet === null) {
            throw new NoOpenShiftException;
        }

        $this->outletContext->useOutlet($shift->outlet);

        return $next($request);
    }
}
