<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\DbDriver;
use App\Enums\MigrationTxMode;
use App\Models\ProjectMigration;
use App\Services\Api\TokenService;
use App\Services\Sql\SqlInspector;
use App\Services\Sql\SqlRedactor;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use InvalidArgumentException;

/**
 * One migration of a project. With scripts, they need a token that carries
 * `migrations:read` (ADR-024 Amendment), whatever scope reached the answer, and
 * then follow the web UI (ADR-009): who writes migrations reads them as written,
 * everyone else who may see the project gets the literals replaced, or nothing
 * when they cannot be redacted with confidence.
 *
 * @mixin ProjectMigration
 */
class ProjectMigrationResource extends JsonResource
{
    private bool $scripts = false;

    private ?DbDriver $driver = null;

    private bool $rollback = false;

    /** @param  DbDriver|null  $driver  the dialect the redactor reads the scripts in */
    public function withScripts(?DbDriver $driver): static
    {
        $this->scripts = true;
        $this->driver = $driver;

        return $this;
    }

    /** In a rollback run the `down` script is what runs, so the transaction mode is that of this script. */
    public function asRollback(DbDriver $driver): static
    {
        $this->rollback = true;
        $this->driver = $driver;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $attributes = $this->resource->getAttributes();

        $data = [
            'id' => $this->id,
            'sequence' => $this->sequence,
            'title' => $this->title,
            'status' => $this->status->value,
            'tx_mode' => ($this->rollback ? $this->downTxMode() : $this->tx_mode)?->value,
            'timeout_seconds' => $this->timeout_seconds,
            // A list selects this flag instead of the script itself.
            'has_down' => array_key_exists('has_down', $attributes)
                ? (bool) $attributes['has_down']
                : trim((string) $this->down_sql) !== '',
            'published_at' => $this->published_at?->toIso8601String(),
            'withdrawn_at' => $this->withdrawn_at?->toIso8601String(),
        ];

        if (! $this->scripts) {
            return $data;
        }

        $reads = $request->user()?->tokenCan(TokenService::SCOPE_MIGRATIONS_READ) === true;
        $raw = $reads && $request->user()->can('viewRawSql', $this->resource);
        $redacted = $reads && ! $raw;
        $redactor = app(SqlRedactor::class);

        return $data + [
            'up_sql' => $raw ? $this->up_sql : null,
            'down_sql' => $raw ? $this->down_sql : null,
            'up_sql_redacted' => $redacted ? $redactor->redact($this->up_sql, $this->driver) : null,
            'down_sql_redacted' => $redacted && $this->down_sql !== null ? $redactor->redact($this->down_sql, $this->driver) : null,
        ];
    }

    /** A down script stores no mode: it is read the way the executor and the web review screen read it. */
    private function downTxMode(): ?MigrationTxMode
    {
        if (trim((string) $this->down_sql) === '') {
            return null;
        }

        try {
            return app(SqlInspector::class)->inspectMigration((string) $this->down_sql, $this->driver)->txMode;
        } catch (InvalidArgumentException) {
            return null;
        }
    }
}
