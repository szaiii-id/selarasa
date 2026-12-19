<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Contracts\Repositories\UnitConversionRepositoryInterface;
use App\Models\UnitConversion;
use Illuminate\Database\Eloquent\Collection;

class UnitConversionRepository implements UnitConversionRepositoryInterface
{
    public function __construct(
        protected UnitConversion $model
    ) {}

    /**
     * @return Collection<int, UnitConversion>
     */
    public function getActiveForIngredient(?int $ingredientId): Collection
    {
        return $this->model->newQuery()
            ->with(['fromUnit', 'toUnit'])
            ->where('is_active', true)
            ->where(function ($query) use ($ingredientId) {
                $query->whereNull('ingredient_id');

                if ($ingredientId !== null) {
                    $query->orWhere('ingredient_id', $ingredientId);
                }
            })
            ->get();
    }

    /**
     * @return Collection<int, UnitConversion>
     */
    public function getAllActive(): Collection
    {
        return $this->model->newQuery()
            ->where('is_active', true)
            ->get();
    }
}
