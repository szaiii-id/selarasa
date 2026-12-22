<?php

declare(strict_types=1);

namespace App\Support;

use App\Exceptions\OutletNotAvailableException;
use App\Models\Outlet;

/**
 * Request-scoped access to the outlet the current request operates on.
 *
 * The outlet is resolved once per scope from the configured code and cached
 * for the rest of that scope. Registered as a scoped binding (not a
 * singleton) so every request starts from a fresh resolution.
 */
class OutletContext
{
    private ?Outlet $outlet = null;

    public function outlet(): Outlet
    {
        if ($this->outlet instanceof Outlet) {
            return $this->outlet;
        }

        $code = (string) config('outlet.default_code');
        $outlet = Outlet::query()->where('code', $code)->first();

        if (! $outlet instanceof Outlet) {
            throw OutletNotAvailableException::missing($code);
        }

        if (! $outlet->is_active) {
            throw OutletNotAvailableException::inactive($code);
        }

        return $this->outlet = $outlet;
    }

    public function id(): int
    {
        return (int) $this->outlet()->id;
    }

    /**
     * Point the context at an already resolved outlet (POS resolves it from
     * the open cashier shift instead of the configured default).
     */
    public function useOutlet(Outlet $outlet): void
    {
        $this->outlet = $outlet;
    }
}
