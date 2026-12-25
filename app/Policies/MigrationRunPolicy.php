<?php

namespace App\Policies;

use App\Enums\MigrationRunStatus;
use App\Models\MigrationRun;
use App\Models\MigrationTarget;
use App\Models\User;

/**
 * Who may request, see, decide and cancel a migration run (PRD 2.3, ADR-031).
 *
 * Permission only for requesting; for a decision the pending state is checked
 * too, but the services do not rely on it: every decision is a conditional
 * UPDATE, which is what keeps a decided run from being decided again. System
 * admins pass through Gate::before and never reach this policy.
 *
 * - request: a dba of the project's team, or a developer holding a write grant
 *   on the target connection (a read grant is not enough, ADR-025).
 * - review: a dba of the team who is not the requester; a system admin may
 *   step in and the service then records an override.
 * - cancel: the requester, while the run is pending.
 * - stop: the requester or a dba of the team, while the run is queued or
 *   running (a system admin passes the permission, the service checks the state).
 * - resolve: a dba of the team, on a locked target: mark as applied, unlock,
 *   retry. A developer, even the requester of the failed run, cannot.
 */
class MigrationRunPolicy
{
    public function view(User $user, MigrationRun $run): bool
    {
        return $user->roleIn($run->project->team) !== null;
    }

    /** Open an apply or rollback run on a target. */
    public function request(User $user, MigrationTarget $target): bool
    {
        $team = $target->project->team;

        if ($user->isDbaIn($team)) {
            return true;
        }

        return $user->isDeveloperIn($team)
            && $target->connection->grantedAccessLevel($user)?->allowsWrite() === true;
    }

    /** Approve or reject. */
    public function review(User $user, MigrationRun $run): bool
    {
        if ($run->status !== MigrationRunStatus::Pending) {
            return false;
        }

        return $user->isDbaIn($run->project->team) && $run->requested_by !== $user->id;
    }

    public function cancel(User $user, MigrationRun $run): bool
    {
        return $run->status === MigrationRunStatus::Pending && $run->requested_by === $user->id;
    }

    /** Stop a queued or running run, after the current statement or by cancelling it. */
    public function stop(User $user, MigrationRun $run): bool
    {
        if (! in_array($run->status, [MigrationRunStatus::Queued, MigrationRunStatus::Running], true)) {
            return false;
        }

        return $run->requested_by === $user->id || $user->isDbaIn($run->project->team);
    }

    /** Resolve a locked target: "mark as applied", unlock a proven one, or retry. */
    public function resolve(User $user, MigrationTarget $target): bool
    {
        return $user->isDbaIn($target->project->team);
    }
}
