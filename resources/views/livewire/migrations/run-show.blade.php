@php
    use App\Enums\MigrationRunKind;
    use App\Enums\MigrationRunStatus;
    use App\Enums\MigrationStatementStatus;
    use App\Livewire\Migrations\RunShow;

    $range = $run->from_sequence === $run->to_sequence
        ? '#'.$run->from_sequence
        : '#'.$run->from_sequence.' – #'.$run->to_sequence;
    $total = $steps->count();
@endphp

<div>
    <div class="mb-5 flex flex-wrap items-start gap-4">
        <div class="min-w-0">
            @if ($inCurrentTeam)
                <a href="{{ route('migrations.projects.show', ['project' => $run->project_id]) }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
                    <x-ui.icon name="arrow-left" :size="14" />
                    {{ $run->project->name }}
                </a>
            @else
                <span class="font-mono text-[11.5px] text-mute-3">{{ $run->project->name }} · {{ $run->project->team->name }}</span>
            @endif
            <h1 class="mt-1.5 flex flex-wrap items-center gap-2.5 font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">
                Run #{{ $run->id }}
                <x-ui.badge :tone="$run->status->tone()">{{ $run->status->label() }}</x-ui.badge>
                <x-ui.badge :tone="$run->kind === MigrationRunKind::Rollback ? 'danger' : 'accent'">{{ $run->kind->label() }}</x-ui.badge>
            </h1>
            <p class="mt-1.5 break-words text-[12.5px] text-mute">
                {{ $run->kind === MigrationRunKind::Rollback ? 'Rollback of' : 'Migrations' }} {{ $range }} on {{ $run->connection->name }}
            </p>
        </div>

        <div class="ml-auto flex shrink-0 flex-wrap items-center gap-2">
            @if ($canReview)
                <x-ui.btn :href="route('migrations.runs.review', $run)" variant="primary" icon="shield">Review</x-ui.btn>
            @endif
            @if ($canCancel)
                <x-ui.btn wire:click="cancel" wire:confirm="Cancel this request?">Cancel request</x-ui.btn>
            @endif
            @if (($canStopAfter || $canKill) && ! $confirmingStop)
                <x-ui.btn wire:click="openStop" variant="danger" icon="x" aria-haspopup="dialog">Stop run…</x-ui.btn>
            @endif
        </div>
    </div>

    <div class="flex flex-col gap-4">
        @if ($notice)
            <x-ui.alert tone="ok" icon="check" role="status">{{ $notice }}</x-ui.alert>
        @endif
        @if ($warning)
            <x-ui.alert tone="danger" icon="alert" role="alert">{{ $warning }}</x-ui.alert>
        @endif
        @error('stop')
            <x-ui.alert tone="danger" icon="alert" role="alert">{{ $message }}</x-ui.alert>
        @enderror

        @if ($confirmingStop && $stopEffects !== null && ($canStopAfter || $canKill))
            <x-ui.panel wire:key="stop-dialog" class="border-danger-line" role="dialog" aria-labelledby="stop-dialog-title"
                        x-data x-init="$nextTick(() => $refs.title.focus())" x-on:keydown.escape.window="$wire.closeStop()">
                <x-slot:header>
                    <h2 id="stop-dialog-title" x-ref="title" tabindex="-1" class="font-display text-[11.5px] font-semibold uppercase tracking-[0.07em] text-ink-4 outline-none">
                        Stop run #{{ $run->id }} on {{ $run->connection->driver->label() }}
                    </h2>
                </x-slot:header>

                <div class="divide-y divide-line">
                    @if ($canStopAfter)
                        <div class="flex flex-col items-start gap-2 p-3.5">
                            <p class="text-[12.5px] leading-[1.55] text-ink-3">{{ $stopEffects['after_statement'] }}</p>
                            <x-ui.btn wire:click="stop('after_statement')" wire:loading.attr="disabled" wire:target="stop" variant="danger">Stop after this statement</x-ui.btn>
                        </div>
                    @endif
                    @if ($canKill)
                        <div class="flex flex-col items-start gap-2 p-3.5">
                            <p class="text-[12.5px] leading-[1.55] text-ink-3">{{ $stopEffects['kill'] }}</p>
                            <x-ui.btn wire:click="stop('kill')" wire:loading.attr="disabled" wire:target="stop" variant="danger">Cancel the running statement</x-ui.btn>
                        </div>
                    @endif
                </div>

                <x-slot:footer>
                    <x-ui.btn wire:click="closeStop" class="ml-auto">Keep running</x-ui.btn>
                </x-slot:footer>
            </x-ui.panel>
        @endif

        @if ($run->status === MigrationRunStatus::Running)
            <x-ui.alert tone="pending" icon="alert">
                <strong class="font-semibold text-ink">A migration is running.</strong>
                Restarting QueryProxy or its migration worker interrupts it; the interruption is recorded and the target is locked until a DBA resolves it.
            </x-ui.alert>
        @endif

        @if ($run->stop_mode !== null)
            <x-ui.alert tone="neutral" icon="clock">
                Stop requested by {{ $run->stopRequester?->name ?? 'a user' }}:
                {{ $run->stop_mode === \App\Enums\MigrationStopMode::Kill ? 'cancel the running statement' : 'stop after the running statement' }}.
            </x-ui.alert>
        @endif

        @if ($run->status === MigrationRunStatus::Pending)
            <x-ui.alert tone="pending" icon="clock">
                Waiting for a DBA to approve. Nothing has run on the database; this page reflects the latest state on refresh.
            </x-ui.alert>
        @endif

        @if ($run->rejection_reason)
            <x-ui.alert tone="danger" icon="x"><span class="font-medium">Rejected:</span> {{ $run->rejection_reason }}</x-ui.alert>
        @endif

        @if ($lockedHere)
            <x-ui.alert tone="danger" icon="lock">
                This run left the target locked. No new run can start until a DBA resolves it.
                @if ($inCurrentTeam)
                    <a href="{{ route('migrations.targets.resolve', ['project' => $run->project_id, 'target' => $target->id]) }}" class="font-medium text-accent underline-offset-2 hover:underline">Open the locked target</a>
                @endif
            </x-ui.alert>
        @endif

        @if ($total > 0)
            <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <x-ui.stat label="Migration" tone="accent"
                           :value="$open ? $position.' / '.$total : $applied.' / '.$total"
                           :sub="$open ? 'current of this run' : 'applied'" />
                <x-ui.stat label="Statement" tone="running"
                           :value="$statementTotal !== null ? $statementOrdinal.' / '.$statementTotal : '—'"
                           :sub="$current?->migration?->sequence !== null ? 'of migration #'.$current->sequence : null" />
                <x-ui.stat label="Elapsed" :value="RunShow::duration(RunShow::elapsed($run->started_at, $run->finished_at))"
                           :sub="$run->started_at === null ? 'not started' : null" />
                <x-ui.stat label="Affected rows" :value="number_format($affectedRows)" />
            </div>
            <p class="sr-only" role="status">
                @if ($open)
                    Migration {{ $position }} of {{ $total }}@if ($statementTotal !== null), statement {{ $statementOrdinal }} of {{ $statementTotal }}@endif
                @else
                    Run {{ $run->status->label() }}: {{ $applied }} of {{ $total }} migrations applied
                @endif
            </p>
        @endif

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
                <x-ui.panel title="Migrations of this run">
                    <x-ui.table>
                        <x-slot:head>
                            <tr>
                                <x-ui.th class="w-14">No.</x-ui.th>
                                <x-ui.th>Title</x-ui.th>
                                <x-ui.th>Status</x-ui.th>
                                <x-ui.th>Transaction</x-ui.th>
                                <x-ui.th>Statements</x-ui.th>
                                <x-ui.th>Rows</x-ui.th>
                                <x-ui.th>Duration</x-ui.th>
                            </tr>
                        </x-slot:head>

                        @foreach ($steps as $step)
                            @php($stepCounts = $counts->get($step->id))
                            <x-ui.tr wire:key="step-{{ $step->id }}" :selected="$current?->id === $step->id" :aria-current="$current?->id === $step->id ? 'step' : null">
                                <x-ui.td class="font-mono">#{{ $step->sequence }}</x-ui.td>
                                <x-ui.td><span class="block max-w-[32ch] truncate" title="{{ $step->migration?->title }}">{{ $step->migration?->title ?? '—' }}</span></x-ui.td>
                                <x-ui.td><x-ui.badge :tone="$step->status->tone()">{{ $step->status->label() }}</x-ui.badge></x-ui.td>
                                <x-ui.td class="whitespace-nowrap text-mute">{{ $step->tx_mode?->label() ?? '—' }}</x-ui.td>
                                <x-ui.td class="whitespace-nowrap font-mono">{{ $stepCounts !== null ? $stepCounts->succeeded.' succeeded' : '—' }}</x-ui.td>
                                <x-ui.td class="font-mono">{{ $stepCounts !== null ? number_format((int) $stepCounts->affected) : '—' }}</x-ui.td>
                                <x-ui.td class="whitespace-nowrap font-mono text-mute">{{ RunShow::duration(RunShow::elapsed($step->started_at, $step->finished_at)) }}</x-ui.td>
                            </x-ui.tr>
                        @endforeach

                        @foreach ($migrations as $migration)
                            <x-ui.tr wire:key="planned-{{ $migration->id }}">
                                <x-ui.td class="font-mono">#{{ $migration->sequence }}</x-ui.td>
                                <x-ui.td><span class="block max-w-[32ch] truncate" title="{{ $migration->title }}">{{ $migration->title }}</span></x-ui.td>
                                <x-ui.td><x-ui.badge tone="neutral">{{ $run->status === MigrationRunStatus::Pending ? 'Waiting' : 'Not run' }}</x-ui.badge></x-ui.td>
                                <x-ui.td class="whitespace-nowrap text-mute">{{ $run->kind === MigrationRunKind::Rollback ? '—' : ($migration->tx_mode?->label() ?? '—') }}</x-ui.td>
                                <x-ui.td class="text-mute">—</x-ui.td>
                                <x-ui.td class="text-mute">—</x-ui.td>
                                <x-ui.td class="text-mute">—</x-ui.td>
                            </x-ui.tr>
                        @endforeach
                    </x-ui.table>
                </x-ui.panel>

                @foreach ($steps as $step)
                    @if ($step->error_message)
                        <x-ui.panel padded wire:key="error-{{ $step->id }}" class="border-danger-line bg-danger-bg">
                            <p class="eyebrow mb-1.5 text-danger">Migration #{{ $step->sequence }}</p>
                            <pre class="overflow-x-auto whitespace-pre-wrap break-words font-mono text-[11.5px] leading-[1.7] text-danger">{{ $step->error_message }}</pre>
                        </x-ui.panel>
                    @endif
                @endforeach

                @if ($statements->isNotEmpty())
                    <x-ui.panel :title="'Statements of migration #'.$current->sequence">
                        @if ($unlisted > 0)
                            <p class="border-b border-line px-3.5 py-2 text-[12px] text-mute-3">{{ number_format($unlisted) }} earlier statement(s) are not listed.</p>
                        @endif
                        <x-ui.table>
                            <x-slot:head>
                                <tr>
                                    <x-ui.th class="w-14">No.</x-ui.th>
                                    <x-ui.th>Status</x-ui.th>
                                    <x-ui.th>Rows</x-ui.th>
                                    <x-ui.th>Duration</x-ui.th>
                                </tr>
                            </x-slot:head>
                            @foreach ($statements as $statement)
                                <x-ui.tr wire:key="statement-{{ $statement->id }}">
                                    <x-ui.td class="font-mono">{{ $statement->ordinal }}</x-ui.td>
                                    <x-ui.td>
                                        <x-ui.badge :tone="$statement->status->tone()">{{ $statement->status === MigrationStatementStatus::Started ? 'Running' : $statement->status->label() }}</x-ui.badge>
                                    </x-ui.td>
                                    <x-ui.td class="font-mono">{{ $statement->affected_rows !== null ? number_format($statement->affected_rows) : '—' }}</x-ui.td>
                                    <x-ui.td class="whitespace-nowrap font-mono text-mute">
                                        @if ($statement->status === MigrationStatementStatus::Started && $open)
                                            {{ RunShow::duration(RunShow::elapsed($statement->started_at, null)) }} so far
                                        @else
                                            {{ RunShow::duration($statement->duration_ms) }}
                                        @endif
                                    </x-ui.td>
                                </x-ui.tr>
                            @endforeach
                        </x-ui.table>
                    </x-ui.panel>
                @endif
            </div>

            <x-ui.panel title="Details" class="self-start" padded>
                <dl class="divide-y divide-line">
                    <x-ui.kv label="Project">{{ $run->project->name }}</x-ui.kv>
                    <x-ui.kv label="Target">{{ $run->connection->name }}</x-ui.kv>
                    <x-ui.kv label="Driver">{{ $run->connection->driver->label() }}</x-ui.kv>
                    <x-ui.kv label="Range">{{ $range }}</x-ui.kv>
                    @if ($run->retry_of_run_id !== null)
                        <x-ui.kv label="Retry of">
                            <a href="{{ route('migrations.runs.show', ['run' => $run->retry_of_run_id]) }}" class="font-mono text-accent hover:brightness-125">#{{ $run->retry_of_run_id }}</a>
                        </x-ui.kv>
                    @endif
                    <x-ui.kv label="Requester">{{ $run->requester->name }}</x-ui.kv>
                    <x-ui.kv label="Requested"><span title="{{ $run->created_at }}">{{ $run->created_at->diffForHumans() }}</span></x-ui.kv>
                    @if ($run->reviewer)
                        <x-ui.kv label="Reviewed by" :hint="$run->review_channel">{{ $run->reviewer->name }}</x-ui.kv>
                    @endif
                    @if ($run->finished_at)
                        <x-ui.kv label="Finished"><span title="{{ $run->finished_at }}">{{ $run->finished_at->diffForHumans() }}</span></x-ui.kv>
                    @endif
                </dl>
                @if ($run->note)
                    <div class="mt-3 border-t border-line pt-3">
                        <div class="eyebrow mb-1.5">Requester's note</div>
                        <p class="whitespace-pre-line break-words text-[12.5px] leading-[1.6] text-ink-3">{{ $run->note }}</p>
                    </div>
                @endif
            </x-ui.panel>
        </div>
    </div>

    @if ($polling)
        <div wire:poll.3s></div>
    @endif
</div>
