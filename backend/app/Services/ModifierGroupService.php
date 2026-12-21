<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\ModifierGroupRepositoryInterface;
use App\Models\ModifierGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Modifier group master data.
 *
 * Updates are optimistic-locked through `version`: the caller must send the
 * version it read, and a stale one is a 409 instead of a lost update. The
 * row is locked before the version is compared so two concurrent writers
 * cannot both pass.
 */
final class ModifierGroupService
{
    public function __construct(
        private readonly ModifierGroupRepositoryInterface $repository,
        private readonly ModifierUsageGuard $usageGuard,
    ) {}

    public function paginate(int $perPage, array $filters = []): LengthAwarePaginator
    {
        $paginator = $this->repository->getAll($filters, max(1, $perPage));

        /** @var LengthAwarePaginator $paginator */
        return $paginator;
    }

    /**
     * @return Collection<int, ModifierGroup>
     */
    public function all(array $filters = []): Collection
    {
        $result = $this->repository->getAll($filters);

        /** @var Collection<int, ModifierGroup> $result */
        return $result;
    }

    public function get(int $id): ModifierGroup
    {
        return $this->repository->findById($id)
            ?? throw new ModelNotFoundException("Modifier group with ID {$id} not found.");
    }

    public function getDetail(int $id): ModifierGroup
    {
        return $this->repository->findDetail($id)
            ?? throw new ModelNotFoundException("Modifier group with ID {$id} not found.");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data): ModifierGroup
    {
        $data['name'] = trim((string) $data['name']);

        $this->assertNameIsFree($data['name']);
        $this->assertSelectionSettings(
            (string) ($data['selection_type'] ?? 'single'),
            (int) ($data['min_select'] ?? 0),
            (int) ($data['max_select'] ?? 1),
        );

        try {
            return $this->repository->create($data);
        } catch (QueryException $exception) {
            throw $this->mapUniqueViolation($exception);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, int $expectedVersion): ModifierGroup
    {
        return DB::transaction(function () use ($id, $data, $expectedVersion): ModifierGroup {
            $group = $this->repository->lockById($id)
                ?? throw new ModelNotFoundException("Modifier group with ID {$id} not found.");

            if ((int) $group->version !== $expectedVersion) {
                throw new ConflictHttpException(
                    'The modifier group was changed by someone else. Reload the latest version and try again.'
                );
            }

            unset($data['expected_version']);

            if (array_key_exists('name', $data)) {
                $data['name'] = trim((string) $data['name']);
                $this->assertNameIsFree($data['name'], $id);
            }

            $this->assertSelectionSettings(
                (string) ($data['selection_type'] ?? $group->selection_type),
                (int) ($data['min_select'] ?? $group->min_select),
                (int) ($data['max_select'] ?? $group->max_select),
            );

            $this->usageGuard->assertGroupUpdateIsValid(
                $group,
                (string) ($data['selection_type'] ?? $group->selection_type),
                (int) ($data['min_select'] ?? $group->min_select),
                (int) ($data['max_select'] ?? $group->max_select),
                array_key_exists('is_active', $data) ? (bool) $data['is_active'] : $group->is_active,
            );

            try {
                $this->repository->update($group, $data);
            } catch (QueryException $exception) {
                throw $this->mapUniqueViolation($exception);
            }

            $group->increment('version');
            $group->refresh();

            return $group;
        });
    }

    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $group = $this->repository->lockById($id)
                ?? throw new ModelNotFoundException("Modifier group with ID {$id} not found.");

            $this->usageGuard->assertGroupCanBeDeleted($group);

            return $this->repository->delete($group);
        });
    }

    private function assertNameIsFree(string $name, ?int $exceptId = null): void
    {
        if ($this->repository->existsLiveName($name, $exceptId)) {
            throw ValidationException::withMessages([
                'name' => 'A modifier group with this name already exists.',
            ]);
        }
    }

    private function assertSelectionSettings(string $selectionType, int $minimum, int $maximum): void
    {
        if (! in_array($selectionType, ModifierGroup::SELECTION_TYPES, true)) {
            throw ValidationException::withMessages([
                'selection_type' => 'The selection type must be single or multiple.',
            ]);
        }

        if ($minimum < 0) {
            throw ValidationException::withMessages([
                'min_select' => 'The minimum selection must not be negative.',
            ]);
        }

        if ($maximum < $minimum) {
            throw ValidationException::withMessages([
                'max_select' => 'The maximum selection must be greater than or equal to the minimum.',
            ]);
        }

        if ($selectionType === 'single' && $maximum > 1) {
            throw ValidationException::withMessages([
                'max_select' => 'A single-select group allows at most one option.',
            ]);
        }
    }

    private function mapUniqueViolation(QueryException $exception): \Throwable
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? '');

        if ($sqlState === '23505') {
            return ValidationException::withMessages([
                'name' => 'A modifier group with this name already exists.',
            ]);
        }

        return $exception;
    }
}
