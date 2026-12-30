<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A team's ordered list of migrations and the connections they are applied
 * to (ADR-031). Each (project, connection) pair has its own ledger.
 */
#[Fillable(['team_id', 'name', 'description', 'created_by'])]
class MigrationProject extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'team_id' => 'integer',
            'created_by' => 'integer',
            'last_sequence' => 'integer',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by')->withTrashed();
    }

    public function targets(): HasMany
    {
        return $this->hasMany(MigrationTarget::class, 'project_id');
    }

    public function connections(): BelongsToMany
    {
        return $this->belongsToMany(Connection::class, 'migration_targets', 'project_id', 'connection_id');
    }

    public function migrations(): HasMany
    {
        return $this->hasMany(ProjectMigration::class, 'project_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(MigrationRun::class, 'project_id');
    }

    public function scopeForTeam(Builder $query, Team $team): Builder
    {
        return $query->where('team_id', $team->id);
    }
}
