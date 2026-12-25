@php
    $range = $run->from_sequence === $run->to_sequence
        ? '#'.$run->from_sequence
        : '#'.$run->from_sequence.' – #'.$run->to_sequence;
    $driver = $run->connection->driver;
@endphp

<div>
    <div class="mb-5 min-w-0">
        <a href="{{ route('migrations.runs.show', $run) }}" class="inline-flex items-center gap-1.5 font-mono text-[11.5px] text-mute-3 transition-colors hover:text-ink-3">
            <x-ui.icon name="arrow-left" :size="14" />
            Run #{{ $run->id }}
        </a>
        <h1 class="mt-1.5 flex flex-wrap items-center gap-2.5 font-display text-[19px] font-semibold tracking-[-0.012em] text-ink">
            Review run #{{ $run->id }}
            <x-ui.badge :tone="$run->status->tone()">{{ $run->status->label() }}</x-ui.badge>
            <x-ui.badge :tone="$rollback ? 'danger' : 'accent'">{{ $run->kind->label() }}</x-ui.badge>
        </h1>
        <p class="mt-1.5 break-words text-[12.5px] text-mute">
            {{ $run->project->name }} · {{ $rollback ? 'rollback of' : 'migrations' }} {{ $range }} on {{ $run->connection->name }}
        </p>
    </div>

    <div class="flex flex-col gap-4">
        @if ($notice)
            <x-ui.alert tone="ok" icon="check" role="status">{{ $notice }}</x-ui.alert>
        @endif
        @foreach (['migration', 'target'] as $key)
            @error($key)
                <x-ui.alert tone="danger" icon="alert" role="alert">{{ $message }}</x-ui.alert>
            @enderror
        @endforeach

        <div class="grid grid-cols-1 gap-4 lg:grid-cols-3">
            <div class="flex min-w-0 flex-col gap-4 lg:col-span-2">
                @include('livewire.migrations.partials.run-scripts', ['showScripts' => true])
            </div>

            <div class="flex min-w-0 flex-col gap-4">
                <x-ui.panel title="Details" padded>
                    <dl class="divide-y divide-line">
                        <x-ui.kv label="Target">{{ $run->connection->name }}</x-ui.kv>
                        <x-ui.kv label="Driver">{{ $driver->label() }}</x-ui.kv>
                        <x-ui.kv label="Range">{{ $range }}</x-ui.kv>
                        <x-ui.kv label="Requester">{{ $run->requester->name }}</x-ui.kv>
                        <x-ui.kv label="Requested"><span title="{{ $run->created_at }}">{{ $run->created_at->diffForHumans() }}</span></x-ui.kv>
                        @if ($run->reviewer)
                            <x-ui.kv label="Reviewed by" :hint="$run->review_channel">{{ $run->reviewer->name }}</x-ui.kv>
                        @endif
                    </dl>
                    @if ($run->note)
                        <div class="mt-3 border-t border-line pt-3">
                            <div class="eyebrow mb-1.5">Requester's note</div>
                            <p class="whitespace-pre-line break-words text-[12.5px] leading-[1.6] text-ink-3">{{ $run->note }}</p>
                        </div>
                    @endif
                    @if ($run->rejection_reason)
                        <div class="mt-3 border-t border-line pt-3">
                            <div class="eyebrow mb-1.5 text-danger">Rejection reason</div>
                            <p class="break-words text-[12.5px] leading-[1.6] text-ink-3">{{ $run->rejection_reason }}</p>
                        </div>
                    @endif
                </x-ui.panel>

                @if ($pending)
                    <x-ui.panel title="Decision" padded>
                        <div class="flex flex-col gap-3">
                            @if ($canReview && $isOverride)
                                <form wire:submit="approve" class="flex flex-col gap-3">
                                    <p class="text-[12px] leading-[1.55] text-mute">
                                        You are not a DBA of this team, or this is your own request. Approving it is an override: the written reason is stored in the audit log next to your identity.
                                    </p>
                                    <x-ui.field label="Override reason" for="override-reason" :error="$errors->first('reason')">
                                        <x-ui.textarea id="override-reason" wire:model="reason" rows="4" maxlength="1000"
                                                       placeholder="Why does this run need to be approved outside the normal DBA review?" />
                                    </x-ui.field>
                                    <x-ui.btn type="submit" variant="ok" icon="check" wire:loading.attr="disabled" wire:target="approve">Approve by override &amp; execute</x-ui.btn>
                                </form>
                            @elseif ($canReview)
                                <p class="text-[12px] leading-[1.55] text-mute">Approving queues the run at once. Read every script that runs before you release it.</p>
                                <x-ui.btn wire:click="approve" wire:loading.attr="disabled" wire:target="approve"
                                          wire:confirm="Approve and execute run #{{ $run->id }} on {{ $run->connection->name }}?"
                                          variant="ok" icon="check">Approve &amp; execute</x-ui.btn>
                            @elseif ($isOwn)
                                <p class="text-[12px] leading-[1.55] text-mute">Your own request — a second DBA has to decide.</p>
                            @else
                                <p class="text-[12px] leading-[1.55] text-mute">Waiting for a DBA of the team to decide.</p>
                            @endif

                            @if ($canReview)
                                @if ($showRejectForm)
                                    <form wire:submit="reject" class="flex flex-col gap-2.5 border-t border-line pt-3">
                                        <x-ui.field label="Rejection reason" for="rejection-reason" :error="$errors->first('rejectionReason')">
                                            <x-ui.input id="rejection-reason" type="text" wire:model="rejectionReason" maxlength="1000" autofocus
                                                        placeholder="Why is this run being rejected?" />
                                        </x-ui.field>
                                        <div class="flex flex-wrap gap-2">
                                            <x-ui.btn type="submit" variant="danger">Confirm rejection</x-ui.btn>
                                            <x-ui.btn wire:click="closeReject">Keep it pending</x-ui.btn>
                                        </div>
                                    </form>
                                @else
                                    <x-ui.btn wire:click="startReject" variant="danger" icon="x">Reject</x-ui.btn>
                                @endif
                            @endif

                            @if ($canCancel)
                                <x-ui.btn wire:click="cancel" wire:confirm="Cancel this request?">Cancel request</x-ui.btn>
                            @endif
                        </div>
                    </x-ui.panel>
                @endif
            </div>
        </div>
    </div>
</div>
