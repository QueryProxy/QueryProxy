<div>
    <x-ui.page-header
        title="Migrations"
        subtitle="Versioned schema changes for this team's databases. A project holds an ordered list of migrations and the connections they are applied to; each connection keeps its own ledger.">
        @if ($canCreate)
            <x-slot:actions>
                <x-ui.btn wire:click="openForm" variant="primary" icon="plus">New project</x-ui.btn>
            </x-slot:actions>
        @endif
    </x-ui.page-header>

    @if ($showForm)
        <x-ui.panel padded class="mb-3.5 border-accent-line">
            <h2 class="mb-3.5 font-display text-[13px] font-semibold text-ink">New project</h2>

            <form wire:submit="create" class="grid grid-cols-1 gap-3.5 sm:grid-cols-2">
                <x-ui.field label="Name" for="project-name" :error="$errors->first('name')">
                    <x-ui.input id="project-name" type="text" wire:model="name" placeholder="e.g. orders-schema" maxlength="255" required />
                </x-ui.field>

                <x-ui.field label="Description" for="project-description" hint="optional" :error="$errors->first('description')">
                    <x-ui.input id="project-description" type="text" wire:model="description" placeholder="What this project's migrations change" />
                </x-ui.field>

                <div class="flex items-center gap-2 sm:col-span-2">
                    <x-ui.btn type="submit" variant="primary" wire:loading.attr="disabled" wire:target="create">Create project</x-ui.btn>
                    <x-ui.btn wire:click="closeForm">Cancel</x-ui.btn>
                </div>
            </form>
        </x-ui.panel>
    @endif

    <x-ui.panel>
        <x-ui.table>
            <x-slot:head>
                <tr>
                    <x-ui.th>Project</x-ui.th>
                    <x-ui.th class="w-24">Targets</x-ui.th>
                    <x-ui.th class="w-28">Published</x-ui.th>
                    <x-ui.th class="w-24">Drafts</x-ui.th>
                    <x-ui.th class="w-28">Attention</x-ui.th>
                </tr>
            </x-slot:head>

            @forelse ($projects as $project)
                <x-ui.tr wire:key="project-{{ $project->id }}">
                    <x-ui.td>
                        <a href="{{ route('migrations.projects.show', ['project' => $project->id]) }}" class="font-medium text-accent hover:brightness-125">{{ $project->name }}</a>
                        @if ($project->description)
                            <p class="mt-0.5 max-w-[60ch] truncate text-[12px] text-mute-3">{{ $project->description }}</p>
                        @endif
                    </x-ui.td>
                    <x-ui.td class="font-mono">{{ $project->targets_count }}</x-ui.td>
                    <x-ui.td class="font-mono">{{ $project->published_count }}</x-ui.td>
                    <x-ui.td class="font-mono">{{ $project->drafts_count }}</x-ui.td>
                    <x-ui.td>
                        @if ($project->locked_targets_count > 0)
                            <x-ui.badge tone="danger">{{ $project->locked_targets_count }} locked</x-ui.badge>
                        @else
                            <span class="text-mute-4">—</span>
                        @endif
                    </x-ui.td>
                </x-ui.tr>
            @empty
                <x-ui.empty :colspan="5">
                    No migration projects yet.
                    @if ($canCreate)
                        Create one to start writing migrations.
                    @else
                        Ask a DBA to create one.
                    @endif
                </x-ui.empty>
            @endforelse
        </x-ui.table>

        @if ($projects->hasPages())
            <x-slot:footer>{{ $projects->links() }}</x-slot:footer>
        @endif
    </x-ui.panel>
</div>
