{{-- Rows sit on the page, separated by a rule — a list of records is not a
     widget to be boxed (see CLAUDE.md, "Content-heavy screens"). The negative
     margin lets the hover state breathe past the text column without moving the
     text itself, same as x-customers.list-row. --}}
<div id="{{ $slotId }}">
    <div>
        @foreach ($members as $member)
            <div class="-mx-2 flex items-center gap-3 rounded-field border-t border-line px-2 py-3.5 transition-colors first:border-t-0 hover:bg-raised">
                <x-avatar :src="$member->avatarUrl()" :initials="$member->initials()"
                    class="h-9 w-9 font-display text-sm" />

                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2">
                        <span class="truncate text-sm font-medium text-ink">{{ $member->name }}</span>
                        @if ($member->is(auth()->user()))
                            <span class="shrink-0 rounded-full bg-raised px-2 py-0.5 text-xs font-medium text-muted">você</span>
                        @endif
                    </div>
                    <div class="mt-0.5 truncate text-xs text-muted">{{ $member->accountLabel() }}</div>
                </div>

                <span @class([
                    'hidden shrink-0 rounded-full px-2.5 py-1 text-xs font-medium sm:inline-block',
                    'bg-accent-soft text-accent' => $member->isAdmin(),
                    'bg-raised text-muted' => ! $member->isAdmin(),
                ])>
                    {{ $member->role->label() }}
                </span>

                <span class="flex shrink-0 items-center gap-1.5 text-xs text-muted [&_svg]:size-icon-xs" title="Números atendidos">
                    <x-heroicon-o-device-phone-mobile />
                    {{ $member->whatsapp_numbers_count }}
                </span>

                @can('manage', $member)
                    <x-forms.button
                        type="button"
                        variant="icon"
                        class="shrink-0"
                        aria-label="Editar {{ $member->name }}"
                        data-ak-panel-open
                        data-ak-panel-url="{{ route('organization.members.edit', $member) }}">
                        <x-heroicon-o-pencil-square />
                    </x-forms.button>
                @endcan
            </div>
        @endforeach
    </div>
</div>
