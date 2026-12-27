@php
    use App\Enums\MigrationRunKind;
    use App\Enums\MigrationStatementStatus;
    use App\Livewire\Migrations\RunShow;
@endphp

<div>
    <div class="mb-5 min-w-0">
        <a href="{{ route('migrations.projects.show', ['project' => $project->id]) }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
            <x-ui.icon name="arrow-left" :size="14" />
            {{ $project->name }}
        </a>
        <h1 class="mt-1.5 flex flex-wrap items-center gap-2.5 font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">
            <span class="min-w-0 break-words">{{ $target->connection->name }}</span>
            <x-ui.badge :tone="$target->state->tone()">{{ $target->state->label() }}</x-ui.badge>
        </h1>
    </div>

    <div class="flex flex-col gap-4">
        @if ($notice)
            <x-ui.alert tone="ok" icon="check" role="status">{{ $notice }}</x-ui.alert>
        @endif
        @if ($errors->any())
            <x-ui.alert tone="danger" icon="alert" role="alert">
                @foreach ($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </x-ui.alert>
        @endif

        @if ($step === null)
            <x-ui.panel>
                <x-ui.empty>This target is not locked, so there is nothing to resolve.</x-ui.empty>
            </x-ui.panel>
        @else
            <x-ui.alert tone="danger" icon="lock">
                <strong class="font-semibold text-ink">Locked{{ $target->locked_reason ? ': '.$target->locked_reason->label() : '' }}.</strong>
                Migration #{{ $step->sequence }} did not finish{{ $applied ? ' its run' : '' }}. No new run can start on this target until a DBA resolves it.
                QueryProxy does not see the database: check it before you choose.
            </x-ui.alert>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
                    <x-ui.panel title="The migration that locked the target" padded>
                        <dl class="divide-y divide-line">
                            <x-ui.kv label="Migration">
                                <a href="{{ route('migrations.show', ['project' => $project->id, 'migration' => $step->migration_id]) }}" class="text-accent hover:brightness-125">#{{ $step->sequence }} {{ $step->migration?->title }}</a>
                            </x-ui.kv>
                            <x-ui.kv label="Outcome"><x-ui.badge :tone="$step->status->tone()">{{ $step->status->label() }}</x-ui.badge></x-ui.kv>
                            <x-ui.kv label="Run">
                                <a href="{{ route('migrations.runs.show', ['run' => $step->run_id]) }}" class="font-mono text-accent hover:brightness-125">#{{ $step->run_id }}</a>
                                {{ $step->run->kind->label() }}
                            </x-ui.kv>
                            @if ($target->locked_at)
                                <x-ui.kv label="Locked"><span title="{{ $target->locked_at }}">{{ $target->locked_at->diffForHumans() }}</span></x-ui.kv>
                            @endif
                        </dl>
                        @if ($step->error_message)
                            <pre class="mt-3 overflow-x-auto whitespace-pre-wrap break-words rounded-control border border-danger-line bg-danger-bg px-3 py-2.5 font-mono text-[11.5px] leading-[1.7] text-danger">{{ $step->error_message }}</pre>
                        @endif
                    </x-ui.panel>

                    @if ($statements->isNotEmpty())
                        <x-ui.panel title="Recorded statements">
                            <x-ui.table>
                                <x-slot:head>
                                    <tr>
                                        <x-ui.th class="w-14">No.</x-ui.th>
                                        <x-ui.th>Outcome</x-ui.th>
                                        <x-ui.th>Rows</x-ui.th>
                                        <x-ui.th>Duration</x-ui.th>
                                    </tr>
                                </x-slot:head>
                                @foreach ($statements as $statement)
                                    <x-ui.tr wire:key="statement-{{ $statement->id }}">
                                        <x-ui.td class="font-mono">{{ $statement->ordinal }}</x-ui.td>
                                        <x-ui.td><x-ui.badge :tone="$statement->status->tone()">{{ $statement->status === MigrationStatementStatus::Started ? 'No outcome' : $statement->status->label() }}</x-ui.badge></x-ui.td>
                                        <x-ui.td class="font-mono">{{ $statement->affected_rows !== null ? number_format($statement->affected_rows) : '—' }}</x-ui.td>
                                        <x-ui.td class="whitespace-nowrap font-mono text-mute">{{ RunShow::duration($statement->duration_ms) }}</x-ui.td>
                                    </x-ui.tr>
                                @endforeach
                            </x-ui.table>
                        </x-ui.panel>
                    @endif
                </div>

                <div class="flex min-w-0 flex-col gap-4">
                    @if ($heldRunId !== null)
                        <x-ui.alert tone="pending" icon="clock">
                            <a href="{{ route('migrations.runs.show', ['run' => $heldRunId]) }}" class="font-medium text-accent underline-offset-2 hover:underline">Retry run #{{ $heldRunId }}</a>
                            is open on this target. The lock can be resolved another way only after it is cancelled or rejected.
                        </x-ui.alert>
                    @elseif (! $canResolve)
                        <x-ui.alert tone="neutral" icon="lock">Only a DBA of this team can resolve a locked target.</x-ui.alert>
                    @elseif ($applied)
                        <x-ui.panel title="Proven as applied" padded>
                            <div class="flex flex-col items-start gap-3">
                                <p class="text-[12px] leading-[1.55] text-mute">
                                    Migration #{{ $step->sequence }} is recorded as applied, but the rest of its run did not execute. Unlocking keeps it applied and lets a new run start.
                                </p>
                                <x-ui.btn wire:click="unlock" wire:loading.attr="disabled" wire:target="unlock"
                                          wire:confirm="Unlock {{ $target->connection->name }}?" variant="primary" icon="key">Unlock the target</x-ui.btn>
                            </div>
                        </x-ui.panel>
                    @else
                        @if ($canRetry)
                            <x-ui.panel title="Retry" padded>
                                <form wire:submit="retry" class="flex flex-col gap-3">
                                    <p class="text-[12px] leading-[1.55] text-mute">
                                        Opens a new run that needs approval.
                                        @if ($resumeAt > 1)
                                            It resumes migration #{{ $step->sequence }} at statement {{ $resumeAt }}; the statements recorded as succeeded are not run again.
                                        @else
                                            It runs migration #{{ $step->sequence }} from its first statement.
                                        @endif
                                    </p>
                                    @if ($step->run->kind === MigrationRunKind::Apply)
                                        <x-ui.field label="Apply through" for="retry-through">
                                            <x-ui.select id="retry-through" wire:model="retryThrough">
                                                @foreach ($retryChoices as $choice)
                                                    <option value="{{ $choice->sequence }}">#{{ $choice->sequence }} — {{ \Illuminate\Support\Str::limit($choice->title, 60) }}</option>
                                                @endforeach
                                            </x-ui.select>
                                        </x-ui.field>
                                    @endif
                                    <x-ui.field label="Note" for="retry-note" hint="optional">
                                        <x-ui.input id="retry-note" type="text" wire:model="retryNote" maxlength="1000" placeholder="What was fixed" />
                                    </x-ui.field>
                                    <x-ui.btn type="submit" variant="primary" icon="refresh" wire:loading.attr="disabled" wire:target="retry">Request retry</x-ui.btn>
                                </form>
                            </x-ui.panel>
                        @endif

                        @if ($canWithdraw)
                            <x-ui.panel title="Withdraw the migration" padded>
                                <div class="flex flex-col items-start gap-3">
                                    <p class="text-[12px] leading-[1.55] text-mute">
                                        Use this when the script itself is wrong. Migration #{{ $step->sequence }} was not applied, so it can be withdrawn: that lifts this lock{{ $otherUnlocks->isEmpty() ? '' : ' and the lock of '.$otherUnlocks->implode(', ') }}, and a new migration can take its place.
                                    </p>
                                    <x-ui.btn :href="route('migrations.show', ['project' => $project->id, 'migration' => $step->migration_id])" icon="x">Open the migration to withdraw it</x-ui.btn>
                                </div>
                            </x-ui.panel>
                        @endif

                        <x-ui.panel title="Mark as applied" padded>
                            <form wire:submit="markApplied" wire:confirm="Record migration #{{ $step->sequence }} as applied on {{ $target->connection->name }}? Nothing is run on the database." class="flex flex-col gap-3">
                                <p class="text-[12px] leading-[1.55] text-mute">
                                    Use this when the migration is fully in place on the database. Nothing is run; the lock is lifted and the decision is written to the audit log.
                                </p>
                                <x-ui.field label="Note" for="mark-note" hint="optional">
                                    <x-ui.input id="mark-note" type="text" wire:model="markNote" maxlength="1000" placeholder="How you checked the database" />
                                </x-ui.field>
                                <x-ui.btn type="submit" icon="check" wire:loading.attr="disabled" wire:target="markApplied">Mark as applied</x-ui.btn>
                            </form>
                        </x-ui.panel>
                    @endif
                </div>
            </div>
        @endif
    </div>
</div>
