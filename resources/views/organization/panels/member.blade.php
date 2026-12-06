{{-- Only ever an existing member: nobody is created here — people join
     through the organization's link, from their own handset. --}}
@php($action = route('organization.members.update', $member))

<x-dialog-header eyebrow="Equipe" closes="panel">{{ $member->name }}</x-dialog-header>

<form id="member-form" class="flex flex-1 flex-col overflow-y-auto px-5 py-5">
    @csrf
    @method('PATCH')

    <div class="flex flex-col gap-4">
        <x-forms.field label="Nome">
            <x-forms.input name="name" value="{{ $member->name }}" />
        </x-forms.field>

        {{-- An address typed here is not one the member proved: changing it
             leaves it unconfirmed, receiving nothing, until they confirm it in
             their own account (UpdateMember). Said before the save, not after. --}}
        <x-forms.field label="E-mail (opcional)" :hint="$member->mailableAddress() ? 'Se você trocar, o novo e-mail fica sem confirmação até a pessoa confirmar na conta dela.' : null">
            <x-forms.input type="email" name="email" icon="envelope" value="{{ $member->email }}" />
        </x-forms.field>

        <x-forms.field label="Papel">
            <x-forms.select name="role">
                @foreach ($roles as $value => $label)
                    <option value="{{ $value }}" @selected($member->role->value === $value)>{{ $label }}</option>
                @endforeach
            </x-forms.select>
        </x-forms.field>

        {{-- Where the member's WhatsApp stands. Connecting is their own act, on
             the handset in their pocket, from their own home in AKOP Pro — the
             number connected has to be the one they sign in with — so there is
             nothing here for an administrator to send. --}}
        @php($firstName = \Illuminate\Support\Str::before($member->name, ' '))
        <div class="rounded-field border border-line bg-raised px-3.5 py-3 text-xs text-muted">
            @if ($member->whatsapp_numbers_count)
                Atende {{ trans_choice(':count número|:count números', $member->whatsapp_numbers_count, ['count' => $member->whatsapp_numbers_count]) }}
                de WhatsApp pela conexão oficial da Meta. Remover a pessoa deixa {{ $member->whatsapp_numbers_count > 1 ? 'esses números' : 'esse número' }} sem responsável.
            @elseif ($linkedDevice)
                {{-- By status, as the number list reads it: a live device is
                     not necessarily one being read. --}}
                @php($linkedPhone = \App\Support\WhatsApp\PhoneNumber::display($linkedDevice->phone))
                @if (in_array($linkedDevice->status, ['connected', 'reconnecting'], true))
                    O WhatsApp {{ $linkedPhone }} está conectado ao AKOP Pro como aparelho.
                @elseif ($linkedDevice->status === \App\Models\WhatsappLinkedDevice::STATUS_PAIRING)
                    O WhatsApp {{ $linkedPhone }} está sendo conectado ao AKOP Pro como aparelho, esperando o celular.
                @elseif ($linkedDevice->isHeldByFleetStop())
                    O WhatsApp {{ $linkedPhone }} está conectado como aparelho, mas a leitura está pausada pelo AKOP Pro.
                    Ela volta quando a pausa for liberada.
                @else
                    O WhatsApp {{ $linkedPhone }} está conectado como aparelho, mas o AKOP Pro parou de ler as conversas dele.
                    A pessoa pode desconectar e conectar de novo pela Visão geral.
                @endif
                Remover a pessoa desconecta esse WhatsApp.
            @elseif (! $member->hasVerifiedWhatsapp())
                {{ $firstName }} ainda não cadastrou o telefone no AKOP Pro. É pela Visão geral, no próprio celular,
                que a pessoa cadastra o número e conecta o WhatsApp.
            @else
                {{ $firstName }} ainda não conectou o WhatsApp. É pela Visão geral do AKOP Pro, no próprio celular,
                com o número {{ \App\Support\WhatsApp\PhoneNumber::display($member->whatsapp_number) }}.
            @endif
        </div>
    </div>
</form>

<div class="flex items-center justify-between gap-2.5 border-t border-line px-5 py-4">
    <div>
        @can('delete', $member)
            <form id="member-delete-form">
                @csrf
                @method('DELETE')
            </form>
            <x-forms.button
                type="button"
                variant="ghost"
                {{-- `!` because the ghost variant already sets text-body:
                     between utilities of equal specificity, what wins is the
                     order in the generated CSS, not the order in the
                     attribute. --}}
                class="text-bad! hover:bg-bad-soft!"
                data-ak-ajax="member-delete-form"
                data-ak-action="{{ route('organization.members.destroy', $member) }}">
                Remover
            </x-forms.button>
        @endcan
    </div>

    <div class="flex items-center gap-2.5">
        <x-forms.button type="button" variant="ghost" data-ak-panel-close>Cancelar</x-forms.button>
        <x-forms.button form="member-form" data-ak-ajax="member-form" data-ak-action="{{ $action }}">
            Salvar
        </x-forms.button>
    </div>
</div>
