<?php

namespace App\Services\Migrations;

use App\Enums\MigrationStepStatus;
use App\Models\MigrationStep;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * One migration at a time per connection, across projects (ADR-031, K-3).
 *
 * The slot is a row of connection_migration_slots taken with a conditional
 * UPDATE: it is free, already this step's, or its lease ran out and the step
 * that held it is no longer running. A holder that is still `running` or
 * `committing` keeps the slot even after its lease expired: its statement may
 * still be executing on the target, and only the step's own outcome (or the
 * reaper's classification) releases it. Nothing here depends on a cache lock.
 *
 * Migrations do not use the connection's query slots (LimitConnectionConcurrency).
 */
class ConnectionMigrationSlot
{
    private const TABLE = 'connection_migration_slots';

    /** Take the slot for $stepId; false when another step holds it. */
    public function acquire(int $connectionId, int $stepId, int $leaseSeconds): bool
    {
        $this->ensureRow($connectionId);

        $taken = $this->takeableBy($connectionId, $stepId)
            ->update([
                'step_id' => $stepId,
                'acquired_at' => now(),
                'lease_expires_at' => now()->addSeconds($leaseSeconds),
                'updated_at' => now(),
            ]);

        // MySQL counts changed rows, not matched ones: taking a slot again within
        // the same second changes nothing. The row says whose it is.
        return $taken > 0 || $this->holder($connectionId) === $stepId;
    }

    /** Whether acquire() would refuse $stepId now: another step holds the connection's slot. Takes nothing. */
    public function isTakenFrom(int $connectionId, int $stepId): bool
    {
        return $this->holder($connectionId) !== null && ! $this->takeableBy($connectionId, $stepId)->exists();
    }

    /** The connection's slot row, matched only while $stepId may take it. */
    private function takeableBy(int $connectionId, int $stepId): Builder
    {
        return DB::table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->where(function ($query) use ($stepId) {
                $query->whereNull('step_id')
                    ->orWhere('step_id', $stepId)
                    ->orWhere(function ($stale) {
                        $stale->where('lease_expires_at', '<', now())
                            ->whereNotIn('step_id', MigrationStep::query()
                                ->select('id')
                                ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value]));
                    });
            });
    }

    /** Push the lease of the slot $stepId holds; false when it no longer holds it. */
    public function extend(int $connectionId, int $stepId, int $leaseSeconds): bool
    {
        $extended = DB::table(self::TABLE)
            ->where('connection_id', $connectionId)
            ->where('step_id', $stepId)
            ->update(['lease_expires_at' => now()->addSeconds($leaseSeconds), 'updated_at' => now()]);

        // See acquire(): an unchanged row is not a lost slot.
        return $extended > 0 || $this->holder($connectionId) === $stepId;
    }

    /** Let go of the slot $stepId holds; false when it held none. */
    public function release(int $stepId): bool
    {
        return DB::table(self::TABLE)
            ->where('step_id', $stepId)
            ->update(['step_id' => null, 'acquired_at' => null, 'lease_expires_at' => null, 'updated_at' => now()]) > 0;
    }

    /**
     * Let go of the slot $stepId holds, unless that step is running or
     * committing. For a copy of a job that lost the claim of its step: the slot
     * it "took" may be the one the winning copy runs under (taking it is a
     * no-op for the step that already holds it), and freeing that one would let
     * a second migration start on the connection.
     */
    public function releaseIfIdle(int $stepId): bool
    {
        return DB::table(self::TABLE)
            ->where('step_id', $stepId)
            ->whereNotIn('step_id', MigrationStep::query()
                ->select('id')
                ->whereIn('status', [MigrationStepStatus::Running->value, MigrationStepStatus::Committing->value]))
            ->update(['step_id' => null, 'acquired_at' => null, 'lease_expires_at' => null, 'updated_at' => now()]) > 0;
    }

    /** The step that holds the connection's slot, if any. */
    public function holder(int $connectionId): ?int
    {
        $holder = DB::table(self::TABLE)->where('connection_id', $connectionId)->value('step_id');

        return $holder === null ? null : (int) $holder;
    }

    /** The row is created on first use; two workers creating it at once leave one. */
    private function ensureRow(int $connectionId): void
    {
        if (DB::table(self::TABLE)->where('connection_id', $connectionId)->exists()) {
            return;
        }

        try {
            DB::table(self::TABLE)->insert([
                'connection_id' => $connectionId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another worker created it first.
        }
    }
}
