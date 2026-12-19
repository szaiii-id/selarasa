<?php

declare(strict_types=1);

namespace App\Contracts\Repositories;

use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;

interface UnitConversionRepositoryInterface
{
    /**
     * Active edges that apply to an ingredient: global rules plus the
     * ingredient-specific rules (null = global rules only).
     *
     * @return Collection<int, UnitConversion>
     */
    public function getActiveForIngredient(?int $ingredientId): Collection;

    /**
     * Every active edge, regardless of scope (used for cycle detection).
     *
     * @return Collection<int, UnitConversion>
     */
    public function getAllActive(): Collection;
}
