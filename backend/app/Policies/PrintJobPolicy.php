<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\PrintJob;
use App\Models\User;

class PrintJobPolicy
{
    public function viewAny(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager], true);
    }

    public function view(User $user, PrintJob $job): bool
    {
        return $this->viewAny($user);
    }

    public function reprint(User $user, PrintJob $job): bool
    {
        return $user->role === Role::Admin;
    }

    public function openDrawer(User $user, PrintJob $job): bool
    {
        return $user->role === Role::Admin;
    }

    public function reportResult(User $user, PrintJob $job): bool
    {
        return $job->requested_by === $user->id;
    }
}
