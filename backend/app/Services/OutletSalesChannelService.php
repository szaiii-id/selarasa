<?php

declare(strict_types=1);

namespace App\Services;

use App\Contracts\Repositories\OutletSalesChannelRepositoryInterface;
use App\Exceptions\SalesChannelConflictException;
use App\Models\OutletSalesChannel;
use App\Models\SalesChannel;
use App\Models\User;
use App\Support\OutletContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Owns the current outlet's configuration of one sales channel.
 *
 * The configuration is optimistic-locked through `version`. A missing row is
 * created on the first explicit write: the client must send version 0, and the
 * created row starts at version 1 so a second client that also saw "no row"
 * cannot overwrite it. Reads never create rows.
 */
final class OutletSalesChannelService
{
    public function __construct(
        private readonly OutletSalesChannelRepositoryInterface $repository,
        private readonly OutletContext $outletContext,
    ) {}

    public function currentForChannel(SalesChannel $channel): OutletSalesChannel
    {
        return $this->repository->findForOutletChannel($this->outletContext->id(), $channel->id)
            ?? throw new ModelNotFoundException(
                "The outlet configuration of sales channel {$channel->id} does not exist."
            );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateForChannel(
        SalesChannel $channel,
        array $data,
        User $user,
        int $expectedVersion,
    ): OutletSalesChannel {
        return DB::transaction(function () use ($channel, $data, $user, $expectedVersion): OutletSalesChannel {
            $outletId = $this->outletContext->id();
            $config = $this->repository->lockForOutletChannel($outletId, $channel->id);

            unset($data['expected_version']);

            $isActiveProvided = array_key_exists('is_active', $data);

            if ($config === null) {
                // A missing row is created explicitly. There is no row to
                // compare against, so the client must send version 0.
                if ($expectedVersion !== 0) {
                    throw new ConflictHttpException(
                        'The outlet channel configuration does not exist yet. Send version 0 to create it.'
                    );
                }

                // The default channel is open by construction; any other
                // channel starts closed.
                $isActive = $isActiveProvided ? (bool) $data['is_active'] : $channel->is_default;

                if ($isActiveProvided && ! $isActive && $channel->is_default) {
                    throw SalesChannelConflictException::cannotDeactivateDefaultOutletConfig($channel->name);
                }

                try {
                    return $this->repository->create([
                        'outlet_id' => $outletId,
                        'sales_channel_id' => $channel->id,
                        'is_active' => $isActive,
                        'commission_percent' => (string) ($data['commission_percent'] ?? '0.00'),
                        'tax_rate_percent' => (string) ($data['tax_rate_percent'] ?? '0.00'),
                        'service_charge_rate_percent' => (string) ($data['service_charge_rate_percent'] ?? '0.00'),
                        'tax_inclusive' => (bool) ($data['tax_inclusive'] ?? false),
                        'service_charge_taxable' => (bool) ($data['service_charge_taxable'] ?? true),
                        // A created row starts at 1 so it can never match
                        // the version 0 a client sends after reading a 404.
                        'version' => 1,
                        'updated_by' => $user->id,
                    ]);
                } catch (QueryException $exception) {
                    // Two concurrent first writes both miss the row; the loser
                    // hits the (outlet, channel) unique index.
                    if ((string) ($exception->errorInfo[0] ?? '') === '23505') {
                        throw new ConflictHttpException(
                            'The outlet channel configuration was created concurrently. Reload and try again.'
                        );
                    }

                    throw $exception;
                }
            }

            if ((int) $config->version !== $expectedVersion) {
                throw new ConflictHttpException(
                    'The outlet channel configuration was changed by someone else. Reload the latest version and try again.'
                );
            }

            // Only an explicit deactivation is guarded: a drifted inactive
            // default row must stay editable so it can be repaired.
            if ($isActiveProvided && ! (bool) $data['is_active'] && $channel->is_default) {
                throw SalesChannelConflictException::cannotDeactivateDefaultOutletConfig($channel->name);
            }

            $this->repository->update($config, [...$data, 'updated_by' => $user->id]);

            if (! $config->wasChanged()) {
                return $config;
            }

            $config->increment('version');

            return $config->refresh();
        });
    }
}
