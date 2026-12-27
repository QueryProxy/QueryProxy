<div>
    <div class="mb-5 flex flex-wrap items-start gap-4">
        <div class="min-w-0">
            <a href="{{ route('migrations.projects.show', ['project' => $project->id]) }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
                <x-ui.icon name="arrow-left" :size="14" />
                {{ $project->name }}
            </a>
            <h1 class="mt-1.5 flex flex-wrap items-center gap-2.5 font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">
                <span class="min-w-0 break-words">
                    @if ($migration->sequence !== null)<span class="font-mono text-mute-3">#{{ $migration->sequence }}</span>@endif
                    {{ $migration->title }}
                </span>
                <x-ui.badge :tone="$migration->status->tone()">{{ $migration->status->label() }}</x-ui.badge>
                @if ($migration->tx_mode)
                    <x-ui.badge tone="accent">{{ $migration->tx_mode->label() }}</x-ui.badge>
                @endif
            </h1>
        </div>

        <div class="ml-auto flex shrink-0 flex-wrap items-center gap-2">
            @if ($migration->isDraft() && $canWrite)
                <x-ui.btn :href="route('migrations.edit', ['project' => $project->id, 'migration' => $migration->id])" variant="primary" icon="edit">Edit draft</x-ui.btn>
            @endif
            @if ($canWithdraw)
                <x-ui.btn wire:click="withdraw" variant="danger" icon="x"
                          wire:confirm="Withdraw this migration? It can no longer be applied and its number is not reused.{{ $unlocks->isEmpty() ? '' : ' This also lifts the lock of: '.$unlocks->implode(', ').'.' }}">Withdraw</x-ui.btn>
            @endif
        </div>
    </div>

    <div class="flex flex-col gap-4">
        @if ($notice)
            <x-ui.alert tone="ok" icon="check" role="status">{{ $notice }}</x-ui.alert>
        @endif

        @error('migration')
            <x-ui.alert tone="danger" icon="alert" role="alert">{{ $message }}</x-ui.alert>
        @enderror

        @if ($unlocks->isNotEmpty())
            <x-ui.alert tone="pending" icon="lock">
                <strong class="font-semibold text-ink">Not applied, and locking {{ $unlocks->implode(', ') }}.</strong>
                If the script is at fault, withdraw it: that lifts the lock, and a new migration can take its place.
            </x-ui.alert>
        @endif

        @if ($migration->tx_mode === \App\Enums\MigrationTxMode::PerStatement)
            <x-ui.alert tone="pending" icon="alert">
                <strong class="font-semibold text-ink">Runs one statement at a time.</strong>
                On MySQL and MariaDB each statement commits on its own. If one fails, the earlier ones stay applied and the target is locked until a DBA resolves it.
            </x-ui.alert>
        @elseif ($migration->tx_mode === \App\Enums\MigrationTxMode::NonTransactional)
            <x-ui.alert tone="pending" icon="alert">
                <strong class="font-semibold text-ink">Runs outside a transaction.</strong>
                This statement cannot run in a transaction block, so a failure half-way is not rolled back for you.
            </x-ui.alert>
        @endif

        @if ($migration->status === \App\Enums\ProjectMigrationStatus::Withdrawn)
            <x-ui.alert tone="neutral" icon="lock">This migration was withdrawn{{ $migration->withdrawn_at ? ' '.$migration->withdrawn_at->diffForHumans() : '' }}. It is never applied.</x-ui.alert>
        @endif

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
                <x-ui.panel :title="$canViewRaw ? 'Up script' : 'Up script (literals redacted)'">
                    @if ($upSql === null)
                        <p class="px-4 py-3 text-[13px] text-mute-4">SQL hidden — it could not be redacted safely.</p>
                    @else
                        <x-ui.code class="rounded-none border-0 bg-canvas">{{ $upSql }}</x-ui.code>
                    @endif
                </x-ui.panel>

                <x-ui.panel :title="$canViewRaw ? 'Down script' : 'Down script (literals redacted)'">
                    @if ($migration->down_sql === null)
                        <p class="px-4 py-3 text-[13px] text-mute-4">This migration has no down script, so it cannot be rolled back.</p>
                    @elseif ($downSql === null)
                        <p class="px-4 py-3 text-[13px] text-mute-4">SQL hidden — it could not be redacted safely.</p>
                    @else
                        <x-ui.code class="rounded-none border-0 bg-canvas">{{ $downSql }}</x-ui.code>
                    @endif
                </x-ui.panel>
            </div>

            <x-ui.panel title="Details" class="self-start">
                <dl class="px-3.5 py-2.5">
                    <x-ui.kv label="Status">{{ $migration->status->label() }}</x-ui.kv>
                    <x-ui.kv label="Number">{{ $migration->sequence !== null ? '#'.$migration->sequence : 'not numbered yet' }}</x-ui.kv>
                    <x-ui.kv label="Transaction">{{ $migration->tx_mode?->label() ?? 'decided at publish' }}</x-ui.kv>
                    <x-ui.kv label="Timeout">{{ $migration->timeout_seconds !== null ? $migration->timeout_seconds.' s' : 'project ceiling' }}</x-ui.kv>
                    <x-ui.kv label="Written by">{{ $migration->creator?->name ?? '—' }}</x-ui.kv>
                    @if ($migration->published_at)
                        <x-ui.kv label="Published by">{{ $migration->publisher?->name ?? '—' }}</x-ui.kv>
                        <x-ui.kv label="Published"><span title="{{ $migration->published_at }}">{{ $migration->published_at->diffForHumans() }}</span></x-ui.kv>
                    @endif
                    @if ($migration->checksum)
                        <x-ui.kv label="Checksum"><span class="font-mono" title="{{ $migration->checksum }}">{{ \Illuminate\Support\Str::limit($migration->checksum, 12, '') }}</span></x-ui.kv>
                    @endif
                </dl>
            </x-ui.panel>
        </div>
    </div>
</div>
