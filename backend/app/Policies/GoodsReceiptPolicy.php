<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Role;
use App\Models\GoodsReceipt;
use App\Models\User;

class GoodsReceiptPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function view(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $this->canOperate($user);
    }

    public function create(User $user): bool
    {
        return $this->canOperate($user);
    }

    public function update(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $this->canOperate($user);
    }

    public function post(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $this->canOperate($user);
    }

    public function cancel(User $user, GoodsReceipt $goodsReceipt): bool
    {
        return $this->canOperate($user);
    }

    private function canOperate(User $user): bool
    {
        return in_array($user->role, [Role::Admin, Role::Manager, Role::Inventory], true);
    }
}
