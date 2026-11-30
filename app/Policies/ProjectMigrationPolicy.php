<?php

namespace App\Policies;

use App\Models\MigrationProject;
use App\Models\ProjectMigration;
use App\Models\User;

/**
 * Who may read and write the migrations of a project (PRD 2.3, ADR-031).
 * Permission only: whether a migration is still a draft, or can still be
 * withdrawn, is decided by MigrationAuthoringService with conditional updates.
 * System admins pass through Gate::before.
 *
 * - dba, developer: write, publish and withdraw; see the raw SQL.
 * - auditor: sees the migration but only literal-redacted SQL, and writes nothing.
 */
class ProjectMigrationPolicy
{
    public function view(User $user, ProjectMigration $migration): bool
    {
        return $user->roleIn($migration->project->team) !== null;
    }

    /** Write a new draft in the project. */
    public function create(User $user, MigrationProject $project): bool
    {
        return $this->writes($user, $project);
    }

    /** Edit a draft. */
    public function update(User $user, ProjectMigration $migration): bool
    {
        return $this->writes($user, $migration->project);
    }

    public function publish(User $user, ProjectMigration $migration): bool
    {
        return $this->writes($user, $migration->project);
    }

    public function withdraw(User $user, ProjectMigration $migration): bool
    {
        return $this->writes($user, $migration->project);
    }

    /** The scripts carry literal values: only those who write them see them as written. */
    public function viewRawSql(User $user, ProjectMigration $migration): bool
    {
        return $this->writes($user, $migration->project);
    }

    private function writes(User $user, MigrationProject $project): bool
    {
        return $user->isDbaIn($project->team) || $user->isDeveloperIn($project->team);
    }
}
