<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Contracts\Repositories\ModifierOptionRepositoryInterface;
use App\Models\ModifierGroup;
use App\Models\ModifierOption;
use App\Support\BcMath;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Modifier options and their recipe rules.
 *
 * Creating an option also seeds the active outlet's setting row from the
 * option template, exactly like a product variant seeds its outlet price.
 * Updates and rule replacement are optimistic-locked through the option's
 * `version`; the template price is never written back to outlet rows.
 */
final class ModifierOptionService
{
    public const MAX_OPTIONS_PER_GROUP = 50;

    public function __construct(
        private readonly ModifierOptionRepositoryInterface $optionRepository,
        private readonly ModifierGroupRepositoryInterface $groupRepository,
        private readonly OutletModifierOptionService $outletService,
        private readonly ModifierUsageGuard $usageGuard,
        private readonly ModifierRuleUsageGuard $ruleUsageGuard,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(int $groupId, array $data): ModifierOption
    {
        return DB::transaction(function () use ($groupId, $data): ModifierOption {
            // Global lock order: modifier_groups before modifier_options.
            $group = $this->groupRepository->lockById($groupId)
                ?? throw new ModelNotFoundException("Modifier group with ID {$groupId} not found.");

            if ($this->groupRepository->countOptions($groupId) >= self::MAX_OPTIONS_PER_GROUP) {
                throw ValidationException::withMessages([
                    'modifier_group_id' => 'A modifier group can have at most 50 options.',
                ]);
            }

            $data['name'] = trim((string) $data['name']);
            $this->assertNameIsFree($groupId, $data['name']);

            try {
                $option = $this->optionRepository->createForGroup($group, $data);
            } catch (QueryException $exception) {
                throw $this->mapUniqueViolation($exception);
            }

            $this->outletService->seedForOption($option);
            $option->loadCount('rules');
            $option->load('outletSettings');

            return $option;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, int $expectedVersion): ModifierOption
    {
        return DB::transaction(function () use ($id, $data, $expectedVersion): ModifierOption {
            $option = $this->lockOption($id);

            if ((int) $option->version !== $expectedVersion) {
                throw new ConflictHttpException(
                    'The modifier option was changed by someone else. Reload the latest version and try again.'
                );
            }

            unset($data['expected_version']);

            if (array_key_exists('is_active', $data) && ! (bool) $data['is_active'] && $option->is_active) {
                $this->usageGuard->assertOptionCanBeRemoved($option);
            }

            if (array_key_exists('name', $data)) {
                $data['name'] = trim((string) $data['name']);
                $this->assertNameIsFree((int) $option->modifier_group_id, $data['name'], $id);
            }

            try {
                $this->optionRepository->update($option, $data);
            } catch (QueryException $exception) {
                throw $this->mapUniqueViolation($exception);
            }

            $option->increment('version');
            $option->refresh();
            $option->loadCount('rules');
            $option->load('outletSettings');

            return $option;
        });
    }

    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $option = $this->lockOption($id);

            $this->usageGuard->assertOptionCanBeRemoved($option);

            return $this->optionRepository->delete($option);
        });
    }

    public function getRules(int $id): ModifierOption
    {
        return $this->optionRepository->findWithRules($id)
            ?? throw new ModelNotFoundException("Modifier option with ID {$id} not found.");
    }

    public function get(int $id): ModifierOption
    {
        return $this->optionRepository->findById($id)
            ?? throw new ModelNotFoundException("Modifier option with ID {$id} not found.");
    }

    /**
     * Replace every rule of the option and bump its version.
     *
     * @param  list<array<string, mixed>>  $rules
     */
    public function replaceRules(int $id, array $rules, int $expectedVersion): ModifierOption
    {
        return DB::transaction(function () use ($id, $rules, $expectedVersion): ModifierOption {
            $option = $this->lockOption($id);

            if ((int) $option->version !== $expectedVersion) {
                throw new ConflictHttpException(
                    'The modifier option was changed by someone else. Reload the latest version and try again.'
                );
            }

            $group = $option->modifierGroup;

            if (! $group instanceof ModifierGroup) {
                throw new ModelNotFoundException("Modifier option with ID {$id} not found.");
            }

            $this->usageGuard->assertRulesCanBeSaved($group, $rules !== []);
            $this->ruleUsageGuard->lockRuleReferences($group, $rules);

            $this->optionRepository->replaceRules($option, $this->normaliseRules($rules));
            $option->increment('version');
            $option->refresh();

            return $this->getRules($id);
        });
    }

    private function assertNameIsFree(int $groupId, string $name, ?int $exceptId = null): void
    {
        if ($this->optionRepository->existsLiveNameInGroup($groupId, $name, $exceptId)) {
            throw ValidationException::withMessages([
                'name' => 'A modifier option with this name already exists in the group.',
            ]);
        }
    }

    /**
     * Lock the parent group before the option, following the global writer
     * order (modifier_groups -> modifier_options). The group id is read
     * unlocked first; the group lock then makes a concurrent soft delete wait
     * instead of letting the option mutation run against a vanishing parent.
     */
    private function lockOption(int $id): ModifierOption
    {
        $groupId = $this->optionRepository->groupIdOf($id);

        if ($groupId === null) {
            throw new ModelNotFoundException("Modifier option with ID {$id} not found.");
        }

        $group = $this->groupRepository->lockById($groupId)
            ?? throw new ModelNotFoundException("Modifier option with ID {$id} not found.");

        $option = $this->optionRepository->lockById($id)
            ?? throw new ModelNotFoundException("Modifier option with ID {$id} not found.");

        $option->setRelation('modifierGroup', $group);

        return $option;
    }

    /**
     * @param  list<array<string, mixed>>  $rules
     * @return list<array<string, mixed>>
     */
    private function normaliseRules(array $rules): array
    {
        $rows = [];

        foreach ($rules as $rule) {
            $action = (string) $rule['action'];
            $qty = $rule['qty'] ?? null;
            $unitId = $rule['unit_id'] ?? null;

            $rows[] = [
                'action' => $action,
                'target_raw_material_id' => (int) $rule['target_raw_material_id'],
                'replacement_raw_material_id' => $action === 'REPLACE'
                    ? (int) $rule['replacement_raw_material_id']
                    : null,
                'qty' => $action === 'REMOVE' || $qty === null
                    ? null
                    : BcMath::round((string) $qty, BcMath::STORAGE_SCALE),
                'unit_id' => in_array($action, ['ADD', 'REPLACE'], true) && $unitId !== null
                    ? (int) $unitId
                    : null,
            ];
        }

        return $rows;
    }

    private function mapUniqueViolation(QueryException $exception): \Throwable
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        if ($sqlState === '23505') {
            return ValidationException::withMessages([
                'name' => 'A modifier option with this name already exists in the group.',
            ]);
        }

        return $exception;
    }
}
