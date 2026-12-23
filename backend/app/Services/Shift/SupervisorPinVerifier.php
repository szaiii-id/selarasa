<?php

declare(strict_types=1);

namespace App\Services\Shift;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\Role;
use App\Exceptions\InvalidSupervisorCredentialsException;
use App\Exceptions\SupervisorApprovalRequiredException;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use SensitiveParameter;

/**
 * Verifies supervisor (admin/manager) credentials for sensitive POS actions.
 *
 * Every failure is generic: the caller must not learn whether the username
 * exists, its role, or which check failed. PINs are #[SensitiveParameter] so
 * they never appear in stack traces or logs.
 */
final class SupervisorPinVerifier
{
    public function __construct(
        private readonly UserRepositoryInterface $users,
    ) {}

    /**
     * @throws SupervisorApprovalRequiredException
     * @throws InvalidSupervisorCredentialsException
     */
    public function verify(?string $username, #[SensitiveParameter] ?string $pin): User
    {
        $username = trim((string) $username);

        if ($username === '' || $pin === null || $pin === '') {
            throw SupervisorApprovalRequiredException::make();
        }

        $user = $this->users->findByUsername($username);

        if ($user === null
            || ! $user->is_active
            || ! in_array($user->role, [Role::Admin, Role::Manager], true)
            || ! Hash::check($pin, (string) $user->pin_code)) {
            throw InvalidSupervisorCredentialsException::make();
        }

        return $user;
    }

    /**
     * Cheap re-check after a lock: the approver may have been deactivated or
     * demoted while this request was waiting.
     */
    public function assertStillAuthorized(User $user): void
    {
        $fresh = $this->users->findById((string) $user->id);

        if ($fresh === null
            || ! $fresh->is_active
            || ! in_array($fresh->role, [Role::Admin, Role::Manager], true)) {
            throw InvalidSupervisorCredentialsException::make();
        }
    }
}
