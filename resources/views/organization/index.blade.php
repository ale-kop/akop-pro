@php
    $sections = [
        ['id' => 'organization-business', 'label' => 'O negócio'],
        ['id' => 'organization-team', 'label' => 'Equipe'],
        ['id' => 'organization-whatsapp', 'label' => 'WhatsApp'],
    ];

    $canEdit = auth()->user()->can('update', $organization);
@endphp

<x-layouts.layout title="Sua Organização" :breadcrumbs="[
    ['label' => 'Início', 'href' => route('profile.show', auth()->user())],
    ['label' => 'Sua Organização'],
]">
    {{-- Same three-column skeleton as customers/show: symmetric 1fr flanks keep
         the 680px reading column centered, and the right one holds the section
         rail instead of sitting empty. Below xl it collapses and
         section-nav-mobile takes over. --}}
    <div class="xl:grid xl:grid-cols-[1fr_680px_1fr] xl:gap-10">
        <div class="hidden xl:block"></div>

        <div class="mx-auto max-w-[680px] xl:mx-0 xl:max-w-none">
            {{-- Identity: the same idiom as the account modal — logo and name,
                 each saving on its own the moment it is confirmed, so there is
                 no form wrapping the page's masthead.

                 Side by side once there is width for it; stacked and centered on
                 a phone, where a 96px circle next to two lines of text leaves
                 neither enough room. --}}
            <div class="flex flex-col items-center gap-3 mt-4 text-center sm:flex-row sm:gap-5 sm:text-left">
                @if ($canEdit)
                    <form id="organization-avatar-form" class="shrink-0">
                        @csrf
                        @method('PATCH')

                        <x-forms.avatar name="avatar" :src="$organization->avatarUrl()" :initials="$organization->initials()"
                            :auto-submit-form="'organization-avatar-form'"
                            :auto-submit-action="route('organization.update')"
                            hint="A marca da organização. PNG, JPG ou WEBP, até 2 MB." />
                    </form>

                    <div class="min-w-0 -mt-8">
                        <x-forms.inline-edit name="name" :value="$organization->name"
                            :action="route('organization.update')" form-id="organization-name-form"
                            class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink sm:items-start" />

                        <div class="mt-1 text-sm text-muted">
                            {{ trans_choice(':count pessoa|:count pessoas', $members->count(), ['count' => $members->count()]) }}
                            ·
                            {{ trans_choice(':count número conectado|:count números conectados', $numbers->count(), ['count' => $numbers->count()]) }}
                        </div>
                    </div>
                @else
                    {{-- Same 96px circle x-forms.avatar draws, so the page does
                         not change shape depending on who is reading it. --}}
                    <x-avatar :src="$organization->avatarUrl()" :initials="$organization->initials()"
                        class="h-24 w-24 shrink-0 text-2xl" />

                    <div class="min-w-0">
                        <div class="font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
                            {{ $organization->name }}
                        </div>

                        <div class="mt-1 text-sm text-muted">
                            {{ trans_choice(':count pessoa|:count pessoas', $members->count(), ['count' => $members->count()]) }}
                            ·
                            {{ trans_choice(':count número conectado|:count números conectados', $numbers->count(), ['count' => $numbers->count()]) }}
                        </div>

                        <div class="mt-2 text-xs text-meta">Só um administrador altera os dados da organização.</div>
                    </div>
                @endif
            </div>

            <x-customers.section-nav-mobile :sections="$sections" />

            {{-- No rules at all between sections: the heading and the space are
                 the separation. --}}
            <div class="mt-8 flex flex-col gap-12">
                <div id="organization-business" class="scroll-mt-1">
                    <x-section-title>O negócio</x-section-title>
                    <div class="mt-0.5 text-xs text-muted">
                        O que a IA lê antes de escrever qualquer resumo ou recomendação para a sua equipe.
                    </div>

                    @if ($canEdit)
                        <form id="organization-form" class="mt-4 flex flex-col gap-5">
                            @csrf
                            @method('PATCH')

                            <x-forms.field label="Sobre o negócio"
                                hint="O que a organização faz, seu nicho e para quem vende.">
                                <x-forms.textarea name="business_description">{{ $organization->business_description }}</x-forms.textarea>
                            </x-forms.field>

                            <x-forms.field label="Produtos e serviços" hint="Principais produtos ou serviços oferecidos.">
                                <x-forms.textarea name="products_services">{{ $organization->products_services }}</x-forms.textarea>
                            </x-forms.field>

                            <div>
                                <x-forms.button data-ak-ajax="organization-form" data-ak-action="{{ route('organization.update') }}">
                                    Salvar
                                </x-forms.button>
                            </div>
                        </form>
                    @else
                        <div class="mt-4 flex flex-col gap-4 text-sm text-body">
                            <p class="whitespace-pre-line">{{ $organization->business_description ?: '—' }}</p>
                            <p class="whitespace-pre-line">{{ $organization->products_services ?: '—' }}</p>
                        </div>
                    @endif
                </div>

                <div id="organization-team" class="scroll-mt-1">
                    <div class="flex items-center justify-between gap-4">
                        <div>
                            <x-section-title>Equipe</x-section-title>
                            <div class="mt-0.5 text-xs text-muted">Quem vende por aqui, e o papel de cada um.</div>
                        </div>
                    </div>

                    {{-- First, because it is the only way anybody joins: every
                         account is created from a handset, so there is no "add
                         member" form — the administrator shares this link. It
                         renders nothing for anybody who cannot manage the team,
                         including the code itself, which is a bearer credential
                         and has no business being on a screen its reader cannot
                         act on. --}}
                    @if ($canManageTeam)
                        <x-organization.join-link />
                    @endif

                    <div class="mt-3">
                        <x-organization.member-list :members="$members" />
                    </div>
                </div>

                <div id="organization-whatsapp" class="scroll-mt-1">
                    <x-section-title>WhatsApp</x-section-title>
                    <div class="mt-0.5 text-xs text-muted">
                        Cada número atende por um vendedor: é dele a conversa que entra ou sai por ali.
                    </div>

                    <div class="mt-3">
                        <x-organization.number-list :numbers="$numbers" />
                    </div>

                    {{-- Connecting a number is not done here: each person connects
                         their own from the setup card on the home, and the
                         administrator sends a teammate their link from Equipe.
                         What stays is the organization's side of it — the team's
                         numbers above, and the LGPD decision every connection
                         obeys, editable only by an administrator and legible to
                         whoever manages the team. --}}
                    <x-organization.history-import />
                </div>
            </div>
        </div>

        <aside class="hidden xl:block">
            <x-customers.section-nav-desktop :sections="$sections" />
        </aside>
    </div>
</x-layouts.layout>
