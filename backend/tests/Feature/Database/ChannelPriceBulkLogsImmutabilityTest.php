<?php

use App\Models\ChannelPriceBulkLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->log = ChannelPriceBulkLog::factory()->create();
});

describe('channel_price_bulk_logs schema', function () {

    it('creates a valid log through its factory without updated_at', function () {
        $log = $this->log->fresh();

        expect($log->exists)->toBeTrue()
            ->and($log->outlet)->not->toBeNull()
            ->and($log->targetSalesChannel)->not->toBeNull()
            ->and($log->executedBy)->toBeInstanceOf(User::class)
            ->and($log->parameters_json)->toBeArray()
            ->and($log->summary_json)->toBeArray()
            ->and($log->created_at)->not->toBeNull()
            ->and($log->updated_at)->toBeNull();
    });

    it('rejects a duplicate idempotency key', function () {
        expect(fn () => ChannelPriceBulkLog::factory()->create([
            'idempotency_key' => $this->log->idempotency_key,
        ]))->toThrow(QueryException::class);
    });

    it('rejects a fingerprint that is not a sha256 hex digest', function (string $fingerprint) {
        expect(fn () => ChannelPriceBulkLog::factory()->create(['request_fingerprint' => $fingerprint]))
            ->toThrow(QueryException::class);
    })->with(['not-a-hash', str_repeat('g', 64), substr(str_repeat('a', 64), 1)]);

    it('rejects a blank reason', function () {
        expect(fn () => ChannelPriceBulkLog::factory()->create(['reason' => '   ']))
            ->toThrow(QueryException::class);
    });
});

describe('channel price bulk log immutability', function () {

    it('rejects an UPDATE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('channel_price_bulk_logs')
                    ->where('id', $this->log->id)
                    ->update(['reason' => 'tampered']);
            });

            $this->fail('The database trigger must reject updates to channel_price_bulk_logs.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        expect(DB::table('channel_price_bulk_logs')->where('id', $this->log->id)->value('reason'))
            ->toBe($this->log->reason);
    });

    it('rejects a DELETE at the database level', function () {
        try {
            DB::transaction(function () {
                DB::table('channel_price_bulk_logs')->where('id', $this->log->id)->delete();
            });

            $this->fail('The database trigger must reject deletes on channel_price_bulk_logs.');
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('immutable');
        }

        expect(DB::table('channel_price_bulk_logs')->where('id', $this->log->id)->exists())->toBeTrue();
    });

    it('blocks updates and deletes at the model level', function () {
        expect(fn () => $this->log->update(['reason' => 'tampered']))
            ->toThrow(RuntimeException::class)
            ->and(fn () => $this->log->delete())
            ->toThrow(RuntimeException::class);
    });
});
