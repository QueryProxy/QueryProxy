<?php

namespace App\Policies;

use App\Models\MigrationProject;
use App\Models\Team;
use App\Models\User;

/**
 * Who may see and manage a migration project (PRD 2.3, ADR-031). Permission
 * only: whether a state change is still possible (a target with a ledger, a
 * baseline on a filled ledger) is decided by the services with conditional
 * updates. System admins pass through Gate::before.
 *
 * - dba: projects, targets, baseline.
 * - dba, developer, auditor: see the project (the auditor sees SQL redacted).
 */
class MigrationProjectPolicy
{
    /** The project list of a team. */
    public function viewAny(User $user, Team $team): bool
    {
        return $user->roleIn($team) !== null;
    }

    public function view(User $user, MigrationProject $project): bool
    {
        return $user->roleIn($project->team) !== null;
    }

    public function create(User $user, Team $team): bool
    {
        return $user->isDbaIn($team);
    }

    public function update(User $user, MigrationProject $project): bool
    {
        return $user->isDbaIn($project->team);
    }

    /** Add or remove a target connection. */
    public function manageTargets(User $user, MigrationProject $project): bool
    {
        return $user->isDbaIn($project->team);
    }

    /** Mark migrations as applied on a target with an empty ledger. */
    public function baseline(User $user, MigrationProject $project): bool
    {
        return $user->isDbaIn($project->team);
    }
}
