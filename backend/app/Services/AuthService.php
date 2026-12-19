<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\DTOs\LoginCredentials;
use App\Enums\Role;
use App\Exceptions\UserDeactivatedException;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

class AuthService
{
    /**
     * Inject the repository via Constructor Property Promotion.
     */
    public function __construct(
        protected UserRepositoryInterface $userRepository
    ) {}

    /**
     * Strictly validate user credentials, account status, and role
     * WITHOUT creating a session/cookie.
     *
     * NOTE: Caching is intentionally NOT used here. The `users` table's
     * unique index on `username` already makes this lookup fast, and
     * caching a full Eloquent Model (including the password hash) proved
     * unsafe under concurrent load — serialized objects could be read
     * back in a corrupted/incomplete state, causing intermittent 500s.
     * See: incident during k6 load testing (Aug 2026).
     *
     * @param  array<int, string|Role>  $allowedRoles
     *
     * @throws AuthenticationException|AccessDeniedHttpException
     */
    public function validateCredentials(LoginCredentials $credentials, array $allowedRoles = []): User
    {
        $user = $this->userRepository->findByUsername($credentials->username);

        if (! $user || ! Hash::check($credentials->password, $user->password)) {
            throw new AuthenticationException('Invalid username or password.');
        }

        if (! $user->is_active) {
            throw new UserDeactivatedException('Your account has been deactivated. Please contact the manager.');
        }

        if (! empty($allowedRoles)) {
            try {
                $roleValue = $user->getAttribute('role');
            } catch (\ValueError) {
                // Enum cast can throw for legacy/malformed raw values (e.g. "MANAGER" or "").
                $roleValue = $user->getRawOriginal('role');
            }

            $userRole = $roleValue instanceof Role
                ? strtolower($roleValue->value)
                : (is_string($roleValue) ? strtolower($roleValue) : null);

            $allowed = array_map(
                static fn (string|Role $role): string => strtolower($role instanceof Role ? $role->value : $role),
                $allowedRoles,
            );

            if ($userRole === null || ! in_array($userRole, $allowed, true)) {
                throw new AccessDeniedHttpException('Invalid credentials or insufficient permissions to access this area.');
            }
        }

        return $user;
    }

    /**
     * Verify the user's PIN code for sensitive actions or lock screen.
     * Ensures the account is still active before validation.
     *
     * @throws AuthenticationException|AccessDeniedHttpException
     */
    public function verifyPin(User $user, string $pinCode): void
    {
        if (! $user->is_active) {
            throw new UserDeactivatedException('Your account has been deactivated. Please contact the manager.');
        }

        if (! Hash::check($pinCode, $user->pin_code)) {
            throw new AuthenticationException('Invalid PIN code.');
        }
    }

    /**
     * Create an authenticated session for a validated user.
     */
    public function createSession(User $user): void
    {
        Auth::login($user);

        $user->update([
            'last_login_at' => now(),
            'last_login_ip' => request()->ip(),
        ]);
    }

    /**
     * Process the logout logic and terminate the current session.
     * Placeholder for future shift-closing logic (e.g. auto close active shift
     * for cashier/inventory roles before the session is destroyed).
     */
    public function logout(Request $request): void
    {
        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }
}
