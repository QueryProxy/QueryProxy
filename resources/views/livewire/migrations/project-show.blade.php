<div>
    <div class="mb-5 flex flex-wrap items-start gap-4">
        <div class="min-w-0">
            <a href="{{ route('migrations.index') }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
                <x-ui.icon name="arrow-left" :size="14" />
                Migrations
            </a>
            <h1 class="mt-1.5 break-words font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">{{ $project->name }}</h1>
            @if ($project->description)
                <p class="mt-1.5 max-w-[78ch] text-pretty text-[12.5px] leading-[1.55] text-mute">{{ $project->description }}</p>
            @endif
        </div>

        @if ($canWrite)
            <div class="ml-auto flex shrink-0 items-center gap-2">
                <x-ui.btn :href="route('migrations.create', ['project' => $project->id])" variant="primary" icon="plus">New migration</x-ui.btn>
            </div>
        @endif
    </div>

    @if ($notice)
        <x-ui.alert tone="ok" icon="check" class="mb-3.5" role="status">{{ $notice }}</x-ui.alert>
    @endif

    @if ($running)
        <x-ui.alert tone="pending" icon="alert" class="mb-3.5">
            <strong class="font-semibold text-ink">A migration is running.</strong>
            Restarting QueryProxy or its migration worker interrupts it; the interruption is recorded and the target is locked until a DBA resolves it.
        </x-ui.alert>
    @endif

    <div class="grid grid-cols-1 gap-4 xl:grid-cols-[minmax(0,1fr)_minmax(0,26rem)]">
        <x-ui.panel title="Migrations" class="min-w-0">
            <x-ui.table>
                <x-slot:head>
                    <tr>
                        <x-ui.th class="w-16">No.</x-ui.th>
                        <x-ui.th>Title</x-ui.th>
                        <x-ui.th class="w-28">Status</x-ui.th>
                        <x-ui.th class="w-36">Transaction</x-ui.th>
                        <x-ui.th class="w-32">Author</x-ui.th>
                        <x-ui.th class="w-28">Changed</x-ui.th>
                    </tr>
                </x-slot:head>

                @forelse ($migrations as $migration)
                    <x-ui.tr wire:key="migration-{{ $migration->id }}">
                        <x-ui.td class="font-mono">{{ $migration->sequence !== null ? '#'.$migration->sequence : '—' }}</x-ui.td>
                        <x-ui.td>
                            <a href="{{ route('migrations.show', ['project' => $project->id, 'migration' => $migration->id]) }}" class="block max-w-[44ch] truncate text-accent hover:brightness-125">{{ $migration->title }}</a>
                        </x-ui.td>
                        <x-ui.td><x-ui.badge :tone="$migration->status->tone()">{{ $migration->status->label() }}</x-ui.badge></x-ui.td>
                        <x-ui.td class="whitespace-nowrap text-mute">{{ $migration->tx_mode?->label() ?? '—' }}</x-ui.td>
                        <x-ui.td class="whitespace-nowrap text-mute">{{ $migration->creator?->name ?? '—' }}</x-ui.td>
                        <x-ui.td class="whitespace-nowrap font-mono text-mute" title="{{ $migration->updated_at }}">{{ $migration->updated_at?->diffForHumans() }}</x-ui.td>
                    </x-ui.tr>
                @empty
                    <x-ui.empty :colspan="6">
                        No migrations yet.
                        @if ($canWrite)
                            Write the first one with “New migration”.
                        @endif
                    </x-ui.empty>
                @endforelse
            </x-ui.table>

            @if ($migrations->hasPages())
                <x-slot:footer>{{ $migrations->links() }}</x-slot:footer>
            @endif
        </x-ui.panel>

        <div class="flex min-w-0 flex-col gap-4">
            <x-ui.panel title="Targets">
                @foreach (['target', 'migration', 'down_sql'] as $key)
                    @error($key)
                        <x-ui.alert tone="danger" icon="alert" class="m-3.5" role="alert">{{ $message }}</x-ui.alert>
                    @enderror
                @endforeach

                @forelse ($targetRows as $row)
                    @php($target = $row['target'])
                    <div wire:key="target-{{ $target->id }}" class="border-b border-line px-3.5 py-3 last:border-b-0">
                        <div class="flex flex-wrap items-center gap-2">
                            <span class="min-w-0 break-words font-medium text-ink">{{ $target->connection->name }}</span>
                            <span class="font-mono text-[10.5px] text-mute-3">{{ $target->connection->driver->label() }}</span>
                            <x-ui.badge :tone="$target->state->tone()" class="ml-auto">{{ $target->state->label() }}</x-ui.badge>
                        </div>

                        @if ($target->isLocked())
                            <p class="mt-1.5 text-[12px] leading-[1.5] text-danger">
                                Locked{{ $target->locked_reason ? ': '.$target->locked_reason->label() : '' }}. No new run can start until a DBA resolves it.
                                <a href="{{ route('migrations.targets.resolve', ['project' => $project->id, 'target' => $target->id]) }}"
                                   class="font-medium text-accent underline-offset-2 hover:underline"
                                   aria-label="{{ $canResolve ? 'Resolve the lock of' : 'View the lock of' }} {{ $target->connection->name }}">{{ $canResolve ? 'Resolve' : 'View the lock' }}</a>
                            </p>
                        @endif

                        <dl class="mt-2 grid grid-cols-3 gap-2 text-[12px]">
                            <div>
                                <dt class="text-mute-3">Applied</dt>
                                <dd class="font-mono text-ink-2">{{ $row['applied'] }}</dd>
                            </div>
                            <div>
                                <dt class="text-mute-3">Last applied</dt>
                                <dd class="font-mono text-ink-2">{{ $row['lastApplied'] !== null ? '#'.$row['lastApplied'] : '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-mute-3">Pending</dt>
                                <dd class="font-mono text-ink-2">{{ $row['pending'] }}</dd>
                            </div>
                        </dl>

                        @if ($row['latestRun'])
                            <p class="mt-2 flex flex-wrap items-center gap-1.5 text-[12px] text-mute-3">
                                Latest run
                                <a href="{{ route('migrations.runs.show', ['run' => $row['latestRun']->id]) }}" class="font-mono text-accent hover:brightness-125">#{{ $row['latestRun']->id }}</a>
                                {{ $row['latestRun']->kind->label() }}
                                <x-ui.badge :tone="$row['latestRun']->status->tone()">{{ $row['latestRun']->status->label() }}</x-ui.badge>
                            </p>
                        @endif

                        @if ($row['canApply'] || $row['canRollback'])
                            <div class="mt-2.5 flex flex-wrap gap-1.5">
                                @if ($row['canApply'])
                                    <x-ui.btn size="sm" variant="primary" icon="play" wire:click="openApply({{ $target->id }})"
                                              aria-label="Apply migrations to {{ $target->connection->name }}">Apply…</x-ui.btn>
                                @endif
                                @if ($row['canRollback'])
                                    <x-ui.btn size="sm" icon="arrow-left" wire:click="openRollback({{ $target->id }})"
                                              aria-label="Roll back migration #{{ $row['lastApplied'] }} on {{ $target->connection->name }}">Roll back…</x-ui.btn>
                                @endif
                            </div>
                        @endif

                        @if ($applyTargetId === $target->id && $row['canApply'])
                            <form wire:submit="requestApply" class="mt-3 flex flex-col gap-3 rounded-control border border-accent-line bg-canvas p-3">
                                <p class="text-[12px] leading-[1.5] text-mute">
                                    The run starts at the first pending migration, #{{ $row['choices']->first()?->sequence }}, and takes every one up to the number you choose. A DBA has to approve it before anything runs.
                                </p>

                                <x-ui.field label="Apply through" for="apply-through-{{ $target->id }}" :error="$errors->first('sequence')">
                                    <x-ui.select id="apply-through-{{ $target->id }}" wire:model="applyThrough" required>
                                        @foreach ($row['choices'] as $choice)
                                            <option value="{{ $choice->sequence }}">#{{ $choice->sequence }} — {{ \Illuminate\Support\Str::limit($choice->title, 60) }}</option>
                                        @endforeach
                                    </x-ui.select>
                                </x-ui.field>

                                <x-ui.field label="Note" for="apply-note-{{ $target->id }}" hint="optional" :error="$errors->first('note')">
                                    <x-ui.input id="apply-note-{{ $target->id }}" type="text" wire:model="runNote" maxlength="1000" placeholder="Shown to the DBA who reviews the run" />
                                </x-ui.field>

                                <div class="flex flex-wrap gap-2">
                                    <x-ui.btn type="submit" variant="primary" wire:loading.attr="disabled" wire:target="requestApply">Request apply</x-ui.btn>
                                    <x-ui.btn wire:click="closeRunForm">Cancel</x-ui.btn>
                                </div>
                            </form>
                        @endif

                        @if ($rollbackTargetId === $target->id && $row['canRollback'])
                            <form wire:submit="requestRollback" class="mt-3 flex flex-col gap-3 rounded-control border border-danger-line bg-canvas p-3">
                                <p class="text-[12px] leading-[1.5] text-mute">
                                    Runs the down script of migration #{{ $rollbackSequence }}, the one applied last on this database. A DBA has to approve it before anything runs.
                                </p>

                                <x-ui.field label="Note" for="rollback-note-{{ $target->id }}" hint="optional" :error="$errors->first('note')">
                                    <x-ui.input id="rollback-note-{{ $target->id }}" type="text" wire:model="runNote" maxlength="1000" placeholder="Why it has to be taken back" />
                                </x-ui.field>

                                <div class="flex flex-wrap gap-2">
                                    <x-ui.btn type="submit" variant="danger" wire:loading.attr="disabled" wire:target="requestRollback">Request rollback</x-ui.btn>
                                    <x-ui.btn wire:click="closeRunForm">Cancel</x-ui.btn>
                                </div>
                            </form>
                        @endif

                        @if ($canManage)
                            <div class="mt-2.5 flex flex-wrap gap-1.5">
                                @if ($row['canBaseline'])
                                    <x-ui.btn size="sm" icon="check" wire:click="openBaseline({{ $target->id }})"
                                              aria-label="Baseline {{ $target->connection->name }}">Baseline</x-ui.btn>
                                @endif
                                <x-ui.btn size="sm" variant="danger" icon="trash"
                                          wire:click="removeTarget({{ $target->id }})"
                                          wire:confirm="Remove {{ $target->connection->name }} from this project? Migrations are not touched on the database."
                                          aria-label="Remove {{ $target->connection->name }} from this project">Remove</x-ui.btn>
                            </div>
                        @endif

                        @if ($baselineTargetId === $target->id)
                            <form wire:submit="baseline" wire:confirm="Mark these migrations as applied on {{ $target->connection->name }}? Nothing is run on the database." class="mt-3 flex flex-col gap-3 rounded-control border border-accent-line bg-canvas p-3">
                                <p class="text-[12px] leading-[1.5] text-mute">
                                    Mark migrations as applied on this database without running them. Use it for a database that already has this schema. It is possible only while the ledger is empty.
                                </p>

                                <x-ui.field label="Applied through" for="baseline-through-{{ $target->id }}" :error="$errors->first('sequence')">
                                    <x-ui.select id="baseline-through-{{ $target->id }}" wire:model="baselineThrough" required>
                                        <option value="">— choose a migration —</option>
                                        @foreach ($baselineChoices as $choice)
                                            <option value="{{ $choice->sequence }}">#{{ $choice->sequence }} — {{ \Illuminate\Support\Str::limit($choice->title, 60) }}</option>
                                        @endforeach
                                    </x-ui.select>
                                </x-ui.field>

                                <x-ui.field label="Note" for="baseline-note-{{ $target->id }}" hint="optional" :error="$errors->first('note')">
                                    <x-ui.input id="baseline-note-{{ $target->id }}" type="text" wire:model="baselineNote" placeholder="Why this database is taken as up to date" />
                                </x-ui.field>

                                <div class="flex flex-wrap gap-2">
                                    <x-ui.btn type="submit" variant="primary" wire:loading.attr="disabled" wire:target="baseline">Mark as applied</x-ui.btn>
                                    <x-ui.btn wire:click="closeBaseline">Cancel</x-ui.btn>
                                </div>
                            </form>
                        @endif
                    </div>
                @empty
                    <x-ui.empty>
                        No targets yet. A migration can be published only after the project has a target: the guard checks its scripts against the target's database.
                    </x-ui.empty>
                @endforelse

                @if ($canManage)
                    <form wire:submit="addTarget" class="flex flex-col gap-2 border-t border-line bg-header px-3.5 py-3">
                        <x-ui.field label="Add a target" for="add-target" :error="$errors->first('connection')">
                            <div class="flex flex-wrap gap-2">
                                <x-ui.select id="add-target" wire:model="connectionId" class="min-w-0 flex-1" :disabled="$candidates->isEmpty()">
                                    <option value="">
                                        {{ $candidates->isEmpty() ? 'No connection left to add' : '— choose a connection —' }}
                                    </option>
                                    @foreach ($candidates as $candidate)
                                        <option value="{{ $candidate->id }}">{{ $candidate->name }} ({{ $candidate->driver->label() }})</option>
                                    @endforeach
                                </x-ui.select>
                                <x-ui.btn type="submit" icon="plus" wire:loading.attr="disabled" wire:target="addTarget" :disabled="$candidates->isEmpty()">Add</x-ui.btn>
                            </div>
                        </x-ui.field>
                        <p class="text-[11.5px] leading-[1.5] text-mute-3">All targets of a project share one SQL dialect: PostgreSQL, or MySQL and MariaDB. CockroachDB and YugabyteDB are not supported.</p>
                    </form>
                @endif
            </x-ui.panel>
        </div>
    </div>
</div>
