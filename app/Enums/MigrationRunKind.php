<?php

namespace App\Enums;

/**
 * What a run does (ADR-031). Only Apply and Baseline put steps in the ledger;
 * a Rollback run's steps are the `down` scripts and mark the rolled-back
 * migration through its step's rolled_back_at.
 */
enum MigrationRunKind: string
{
    case Apply = 'apply';
    case Rollback = 'rollback';
    /**
     * A dba marks migrations as applied without running them. The baseline
     * service creates the run as `succeeded` with its steps as `resolved_applied`
     * directly; no state machine transition is involved.
     */
    case Baseline = 'baseline';

    public function label(): string
    {
        return ucfirst($this->value);
    }

    /** Whether the applied steps of a run of this kind count in the ledger. */
    public function writesLedger(): bool
    {
        return $this !== self::Rollback;
    }
}
