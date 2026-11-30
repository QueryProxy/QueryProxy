<div>
    <div class="mb-5">
        <a href="{{ route('migrations.projects.show', ['project' => $project->id]) }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
            <x-ui.icon name="arrow-left" :size="14" />
            {{ $project->name }}
        </a>
        <h1 class="mt-1.5 flex flex-wrap items-center gap-2.5 font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">
            {{ $migrationId ? 'Edit draft' : 'New migration' }}
            @if ($migrationId)
                <x-ui.badge>Draft</x-ui.badge>
            @endif
        </h1>
        <p class="mt-1.5 max-w-[78ch] text-pretty text-[12.5px] leading-[1.55] text-mute">
            Write the script that changes the schema and, optionally, the script that takes it back. A draft can be changed freely. Publishing numbers the migration and freezes it: a published migration is never edited, only replaced by a new one.
        </p>
    </div>

    <div class="flex flex-col gap-3.5">
        @if ($notice)
            <x-ui.alert tone="ok" icon="check" role="status">{{ $notice }}</x-ui.alert>
        @endif

        @if (count($drivers) === 0)
            <x-ui.alert tone="pending" icon="alert">
                This project has no target yet. You can save drafts, but publishing needs a target: the guard checks the scripts against the target's database. Add one on the project page.
            </x-ui.alert>
        @endif

        @if ($hasMysqlFamilyTarget)
            <x-ui.alert tone="pending" icon="alert">
                <strong class="font-semibold text-ink">MySQL and MariaDB commit DDL as they go.</strong>
                These migrations run one statement at a time and cannot be rolled back as a whole. If a statement fails half-way, the earlier ones stay applied and the target is locked until a DBA resolves it. Keep each migration small.
            </x-ui.alert>
        @endif

        @foreach (['migration', 'targets'] as $key)
            @error($key)
                <x-ui.alert tone="danger" icon="alert" role="alert">{{ $message }}</x-ui.alert>
            @enderror
        @endforeach

        <x-ui.panel padded>
            <div class="grid grid-cols-1 gap-3.5 sm:grid-cols-[minmax(0,1fr)_12rem]">
                <x-ui.field label="Title" for="migration-title" :error="$errors->first('title')">
                    <x-ui.input id="migration-title" type="text" wire:model="title" maxlength="255" placeholder="e.g. Add nickname to users" required />
                </x-ui.field>

                <x-ui.field label="Timeout" for="migration-timeout" hint="seconds, optional" :error="$errors->first('timeout_seconds')">
                    <x-ui.input id="migration-timeout" type="number" inputmode="numeric" min="1" max="{{ $timeoutCeiling }}" step="1"
                                wire:model="timeoutSeconds" placeholder="up to {{ $timeoutCeiling }}"
                                aria-describedby="migration-timeout-help" />
                </x-ui.field>
            </div>
            <p id="migration-timeout-help" class="mt-2 text-[11.5px] leading-[1.5] text-mute-3">
                The longest the migration may run on a target. Without one, the ceiling of {{ number_format($timeoutCeiling) }} seconds applies.
            </p>
        </x-ui.panel>

        <div wire:ignore
             x-data="migrationEditor(@js(['driver' => $editorDriver]))"
             class="grid min-w-0 grid-cols-1 gap-3.5 xl:grid-cols-2">
            <x-ui.panel class="min-w-0">
                <x-slot:header>
                    <span class="font-display text-[11.5px] font-semibold uppercase tracking-[0.07em] text-ink-4">Up script</span>
                    <span class="font-mono text-[11px] text-mute-3">required</span>
                    <div class="ml-auto flex items-center gap-1.5">
                        <span x-show="formatNote" x-text="formatNote" role="status" class="font-mono text-[11px]" :class="formatFailed ? 'text-danger' : 'text-ok'"></span>
                        <x-ui.btn size="sm" icon="zap" x-on:click="format('upSql')" title="Format SQL (Ctrl/Cmd+Shift+F while the editor has focus)">Format</x-ui.btn>
                    </div>
                </x-slot:header>
                <div class="min-w-0 bg-panel">
                    <div x-init="mountEditor($el, 'upSql', 'Up script SQL')"></div>
                </div>
            </x-ui.panel>

            <x-ui.panel class="min-w-0">
                <x-slot:header>
                    <span class="font-display text-[11.5px] font-semibold uppercase tracking-[0.07em] text-ink-4">Down script</span>
                    <span class="font-mono text-[11px] text-mute-3">optional, takes the change back</span>
                    <div class="ml-auto flex items-center gap-1.5">
                        <x-ui.btn size="sm" icon="zap" x-on:click="format('downSql')" title="Format SQL (Ctrl/Cmd+Shift+F while the editor has focus)">Format</x-ui.btn>
                    </div>
                </x-slot:header>
                <div class="min-w-0 bg-panel">
                    <div x-init="mountEditor($el, 'downSql', 'Down script SQL')"></div>
                </div>
            </x-ui.panel>
        </div>

        @error('up_sql') <p class="-mt-1 text-[12px] text-danger" role="alert"><span class="font-medium">Up script:</span> {{ $message }}</p> @enderror
        @error('down_sql') <p class="-mt-1 text-[12px] text-danger" role="alert"><span class="font-medium">Down script:</span> {{ $message }}</p> @enderror

        <div class="flex flex-wrap items-center gap-2.5">
            <x-ui.btn wire:click="check" wire:loading.attr="disabled" wire:target="check" icon="shield">Check with guard</x-ui.btn>
            <x-ui.btn wire:click="saveDraft" wire:loading.attr="disabled" wire:target="saveDraft" icon="check">Save draft</x-ui.btn>
            <x-ui.btn wire:click="publish" wire:loading.attr="disabled" wire:target="publish" variant="primary" icon="arrow-right"
                      wire:confirm="Publish this migration? It is numbered and frozen; a published migration cannot be edited.">Publish</x-ui.btn>
            <span wire:loading wire:target="check,saveDraft,publish" class="font-mono text-[11px] text-mute-4" role="status">Working…</span>
        </div>

        @if ($checked && count($violations) > 0)
            <x-ui.panel class="border-danger-line">
                <x-slot:header>
                    <x-ui.icon name="x" :size="15" class="text-danger" />
                    <span class="font-display text-[11.5px] font-semibold uppercase tracking-[0.07em] text-danger">Blocked by guards</span>
                    <span class="ml-auto font-mono text-[11px] text-mute-3">{{ count($violations) }} {{ \Illuminate\Support\Str::plural('violation', count($violations)) }}</span>
                </x-slot:header>

                <ul class="flex flex-col divide-y divide-line" role="alert">
                    @foreach ($violations as $violation)
                        <li class="flex flex-col gap-2 p-3.5">
                            <div class="flex items-start gap-2.5">
                                <x-ui.icon name="x" :size="14" class="mt-0.5 shrink-0 text-danger" />
                                <span class="min-w-0 text-[12px] leading-[1.5] text-ink-3">
                                    <span class="font-medium text-ink-2">{{ $violation['script'] }}.</span>
                                    {{ $violation['message'] }}
                                </span>
                            </div>
                            @if ($violation['statement'] !== null)
                                <x-ui.code class="ml-6">{{ $violation['statement'] }}</x-ui.code>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-ui.panel>
        @elseif ($checked && $txMode !== null)
            @php($mode = \App\Enums\MigrationTxMode::from($txMode))
            <x-ui.panel class="border-ok-line">
                <x-slot:header>
                    <x-ui.icon name="check" :size="15" class="text-ok" />
                    <span class="font-display text-[11.5px] font-semibold uppercase tracking-[0.07em] text-ok">Guards passed</span>
                    <span class="ml-auto font-mono text-[11px] text-mute-3">transaction mode: {{ $mode->label() }}</span>
                </x-slot:header>
                <p class="p-3.5 text-[12px] leading-[1.5] text-ink-3">
                    @switch ($mode)
                        @case (\App\Enums\MigrationTxMode::Transactional)
                            The whole script runs in one transaction. If a statement fails, everything it changed is rolled back.
                            @break
                        @case (\App\Enums\MigrationTxMode::NonTransactional)
                            This script holds a statement that cannot run inside a transaction block, so it runs alone and outside one. If it fails half-way, nothing is rolled back for you.
                            @break
                        @default
                            Statements run one at a time and each commits on its own. If one fails, the earlier ones stay applied.
                    @endswitch
                </p>
            </x-ui.panel>
        @endif
    </div>
</div>
