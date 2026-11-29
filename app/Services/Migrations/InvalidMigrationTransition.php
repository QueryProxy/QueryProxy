<?php

namespace App\Services\Migrations;

use BackedEnum;
use LogicException;

/**
 * A state change that the migration state machine does not allow. It is a
 * programming error (the caller asked for a move the graph does not have),
 * distinct from losing a race, which the state machine reports by returning false.
 */
class InvalidMigrationTransition extends LogicException
{
    public static function between(string $subject, BackedEnum $from, BackedEnum $to): self
    {
        return new self("A migration {$subject} cannot go from '{$from->value}' to '{$to->value}'.");
    }

    public static function statementAlreadyRecorded(int $stepId, int $ordinal): self
    {
        return new self("Statement {$ordinal} of migration step {$stepId} is already recorded; it is never run twice.");
    }

    public static function stepNotRunning(int $stepId): self
    {
        return new self("Migration step {$stepId} is not running; no statement can start.");
    }
}
