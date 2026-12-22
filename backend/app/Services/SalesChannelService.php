<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletSalesChannelRepositoryInterface;
use App\Contracts\Repositories\SalesChannelRepositoryInterface;
use App\Exceptions\SalesChannelConflictException;
use App\Models\SalesChannel;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Owns sales channel master data and the current outlet's configuration row.
 *
 * Channels are soft deleted and their code is never reused, so history keeps
 * pointing at a meaningful identifier. Writes are transaction-wrapped and
 * optimistic-locked through `version`, and `is_default` is a system anchor
 * that only seeds and migrations may set.
 */
final class SalesChannelService
{
    public function __construct(
        private readonly SalesChannelRepositoryInterface $repository,
        private readonly OutletSalesChannelRepositoryInterface $outletConfigs,
        private readonly OutletContext $outletContext,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     */
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginate($filters, max(1, $perPage), $this->outletContext->id());
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, SalesChannel>
     */
    public function all(array $filters): Collection
    {
        return $this->repository->all($filters, $this->outletContext->id());
    }

    public function getById(int $id): SalesChannel
    {
        return $this->repository->findByIdForOutlet($id, $this->outletContext->id())
            ?? throw new ModelNotFoundException("Sales channel with ID {$id} not found.");
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $user): SalesChannel
    {
        return DB::transaction(function () use ($data, $user): SalesChannel {
            // is_default is a system anchor: never accepted from the API.
            $data['is_default'] = false;

            try {
                $channel = $this->repository->create($data);
            } catch (QueryException $exception) {
                throw $this->mapUniqueViolation($exception);
            }

            // Every channel starts closed for the current outlet with zero
            // rates; the admin opens it explicitly.
            $this->outletConfigs->create([
                'outlet_id' => $this->outletContext->id(),
                'sales_channel_id' => $channel->id,
                'is_active' => false,
                'commission_percent' => '0.00',
                'tax_rate_percent' => '0.00',
                'service_charge_rate_percent' => '0.00',
                'tax_inclusive' => false,
                'service_charge_taxable' => true,
                'version' => 0,
                'updated_by' => $user->id,
            ]);

            return $this->getById($channel->id);
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(int $id, array $data, int $expectedVersion): SalesChannel
    {
        return DB::transaction(function () use ($id, $data, $expectedVersion): SalesChannel {
            $channel = $this->repository->lockById($id)
                ?? throw new ModelNotFoundException("Sales channel with ID {$id} not found.");

            if ((int) $channel->version !== $expectedVersion) {
                throw new ConflictHttpException(
                    'The sales channel was changed by someone else. Reload the latest version and try again.'
                );
            }

            unset($data['expected_version']);

            // Identity fields are immutable: the request rejects them, and
            // direct service callers cannot mutate them either.
            unset($data['code'], $data['channel_type'], $data['is_default'], $data['version']);

            if (array_key_exists('is_active', $data)
                && ! (bool) $data['is_active']
                && $channel->is_default) {
                throw SalesChannelConflictException::cannotDeactivateDefault($channel->name);
            }

            $this->repository->update($channel, $data);

            if (! $channel->wasChanged()) {
                return $this->getById($channel->id);
            }

            $channel->increment('version');

            return $this->getById($channel->id);
        });
    }

    public function delete(int $id): bool
    {
        return DB::transaction(function () use ($id): bool {
            $channel = $this->repository->lockById($id)
                ?? throw new ModelNotFoundException("Sales channel with ID {$id} not found.");

            if ($channel->is_default) {
                throw SalesChannelConflictException::cannotDeleteDefault($channel->name);
            }

            if ($this->repository->hasPriceRows($channel->id)
                || $this->repository->hasBulkLogs($channel->id)) {
                throw SalesChannelConflictException::inUse($channel->name);
            }

            // Outlet configuration rows are intentionally retained: they are
            // inert while the channel is soft deleted and keep a restore
            // possible without re-entering every rate.
            return (bool) $this->repository->delete($channel);
        });
    }

    private function mapUniqueViolation(QueryException $exception): \Throwable
    {
        if ((string) ($exception->errorInfo[0] ?? '') === '23505') {
            return ValidationException::withMessages([
                'code' => 'This channel code is already taken, including by a retired channel.',
            ]);
        }

        return $exception;
    }
}
