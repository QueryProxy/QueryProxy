{{-- What a reviewer reads before deciding a run (PRD 3.11), shared by the review
     screen and the approval queue so that neither can show less than the other.
     Expects the values of RunReview::describe(), $run and $showScripts. --}}
@php
    $driver = $run->connection->driver;
    $redacted = $canViewRaw ? '' : ' (literals redacted)';
@endphp

@if ($resume !== null)
    <x-ui.alert tone="pending" icon="refresh">
        <strong class="font-semibold text-ink">Retry of run #{{ $run->retry_of_run_id }}.</strong>
        @if ($resume['from'] > 1)
            Migration #{{ $resume['sequence'] }} resumes at statement {{ $resume['from'] }}; the {{ $resume['from'] - 1 }} statement(s) before it are recorded as succeeded and are not run again.
        @else
            Migration #{{ $resume['sequence'] }} runs again from its first statement.
        @endif
    </x-ui.alert>
@endif

@if ($driver !== \App\Enums\DbDriver::Pgsql)
    <x-ui.alert tone="pending" icon="alert">
        <strong class="font-semibold text-ink">{{ $driver->label() }} runs one statement at a time.</strong>
        Each statement commits on its own. If one fails, the earlier ones stay applied and the target is locked until a DBA resolves it.
        @if ($driver === \App\Enums\DbDriver::Mysql)
            MySQL has no server-side time limit for DDL and DML; QueryProxy cancels the statement when the migration timeout is reached.
        @else
            MariaDB checks its statement time limit only at certain points, so a long DDL statement can run past it.
        @endif
    </x-ui.alert>
@elseif ($items->contains(fn ($item) => $item['txMode'] === \App\Enums\MigrationTxMode::NonTransactional))
    <x-ui.alert tone="pending" icon="alert">
        <strong class="font-semibold text-ink">Part of this run is outside a transaction.</strong>
        Such a statement is not rolled back for you if it fails half-way.
    </x-ui.alert>
@endif

@forelse ($items as $item)
    @php($migration = $item['migration'])
    <x-ui.panel wire:key="run-{{ $run->id }}-migration-{{ $migration->id }}">
        <x-slot:header>
            <span class="font-mono text-[12px] text-mute-3">#{{ $migration->sequence }}</span>
            <h2 class="min-w-0 truncate text-[13px] font-medium text-ink" title="{{ $migration->title }}">{{ $migration->title }}</h2>
            <span class="ml-auto shrink-0"><x-ui.badge tone="accent">{{ $item['txMode']?->label() ?? 'unknown mode' }}</x-ui.badge></span>
        </x-slot:header>

        <p @class(['px-3.5 py-2 font-mono text-[11px] text-mute-3', 'border-b border-line' => $showScripts])>
            Timeout {{ number_format($item['timeout']) }} s · lock wait {{ $lockTimeout }} s
        </p>

        @if ($showScripts)
            <div class="flex flex-col gap-3 p-3.5">
                @foreach (['up' => 'Up script', 'down' => 'Down script'] as $direction => $label)
                    <div>
                        <div class="eyebrow mb-1.5">
                            {{ $label }}{{ $redacted }}
                            @if (($direction === 'down') === $rollback)
                                <span class="normal-case tracking-normal text-accent">— runs on approval</span>
                            @endif
                        </div>
                        @if ($direction === 'down' && ! $item['hasDown'])
                            <p class="text-[12px] text-mute-4">This migration has no down script, so it cannot be rolled back.</p>
                        @elseif ($item[$direction] === null)
                            <p class="text-[12px] text-mute-4">SQL hidden — it could not be redacted safely.</p>
                        @else
                            <x-ui.code class="max-h-[420px] overflow-auto" tabindex="0" role="region" aria-label="{{ $label }} of migration #{{ $migration->sequence }}">{{ $item[$direction] }}</x-ui.code>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif
    </x-ui.panel>
@empty
    <x-ui.panel>
        <x-ui.empty>None of the migrations of this run is published any more.</x-ui.empty>
    </x-ui.panel>
@endforelse
