<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recipe transformation attached to a modifier option.
 *
 * @property int $id
 * @property int $modifier_option_id
 * @property string $action
 * @property int $target_raw_material_id
 * @property int|null $replacement_raw_material_id
 * @property string|null $qty
 * @property int|null $unit_id
 */
class ModifierRecipeRule extends Model
{
    use HasFactory;

    /**
     * Whitelist of rule actions - single source of truth, mirroring the
     * modifier_recipe_rules_action_check constraint.
     */
    public const ACTIONS = ['REMOVE', 'REPLACE', 'SCALE', 'ADD'];

    protected $fillable = [
        'modifier_option_id',
        'action',
        'target_raw_material_id',
        'replacement_raw_material_id',
        'qty',
        'unit_id',
    ];

    protected $casts = [
        'modifier_option_id' => 'integer',
        'target_raw_material_id' => 'integer',
        'replacement_raw_material_id' => 'integer',
        'qty' => 'decimal:4',
        'unit_id' => 'integer',
    ];

    // ==========================================
    // RELATIONS
    // ==========================================

    /**
     * @return BelongsTo<ModifierOption, $this>
     */
    public function modifierOption(): BelongsTo
    {
        return $this->belongsTo(ModifierOption::class);
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function targetRawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'target_raw_material_id');
    }

    /**
     * @return BelongsTo<RawMaterial, $this>
     */
    public function replacementRawMaterial(): BelongsTo
    {
        return $this->belongsTo(RawMaterial::class, 'replacement_raw_material_id');
    }

    /**
     * @return BelongsTo<Unit, $this>
     */
    public function unit(): BelongsTo
    {
        return $this->belongsTo(Unit::class);
    }
}
