<?php

declare(strict_types=1);

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';
    case Manager = 'manager';
    case Inventory = 'inventory';
    case Cashier = 'cashier';
    case Kitchen = 'kitchen';

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isBackOffice(): bool
    {
        return in_array($this, [self::Admin, self::Manager, self::Inventory], true);
    }
}
