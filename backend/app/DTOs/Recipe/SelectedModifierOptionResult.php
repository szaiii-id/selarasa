<?php

declare(strict_types=1);

namespace App\DTOs\Recipe;

/**
 * One selected modifier option as shown by the simulator, with the active
 * outlet's explicit price delta (never the option template fallback).
 */
final readonly class SelectedModifierOptionResult
{
    public function __construct(
        public int $id,
        public string $name,
        public int $modifierGroupId,
        public string $modifierGroupName,
        public ?string $priceDelta,
        public ?bool $isAvailable,
        public ?string $unavailableReason,
    ) {}
}
