<x-layouts.layout title="WhatsApp">
    <div class="flex items-center gap-2.5">
        <span class="inline-flex items-center gap-1.5 rounded-field border border-accent-line bg-accent-soft px-2.5 py-1 font-mono text-xs font-bold uppercase tracking-[0.08em] text-accent">
            <x-heroicon-o-chat-bubble-left-right class="size-icon-xs" />
            Cloud API
        </span>
        <span class="text-sm text-muted">Conexão da conta e envio de mensagens</span>
    </div>

    <div class="mt-2 font-display text-2xl font-semibold leading-[1.15] tracking-[-0.02em] text-ink">
        WhatsApp Business
    </div>
    <div class="mt-1.5 max-w-2xl text-sm text-muted">
        Conecte a conta do WhatsApp Business da sua empresa, envie mensagens aos clientes e gerencie os
        modelos usados nas conversas iniciadas por você.
    </div>

    @if (session('status'))
        <div class="mt-4 rounded-field border border-good-line bg-good-soft px-4 py-3 text-sm text-good">
            {{ session('status') }}
        </div>
    @endif

    @if (session('error'))
        <div class="mt-4 rounded-field border border-bad-line bg-bad-soft px-4 py-3 text-sm text-bad">
            {{ session('error') }}
        </div>
    @endif

    @unless ($configured)
        <div class="mt-4 rounded-field border border-hot-soft bg-hot-soft px-4 py-3 text-sm text-hot">
            Defina <code class="font-mono text-xs">WHATSAPP_ACCESS_TOKEN</code>,
            <code class="font-mono text-xs">WHATSAPP_WABA_ID</code> e
            <code class="font-mono text-xs">WHATSAPP_PHONE_NUMBER_ID</code> no <code class="font-mono text-xs">.env</code>
            para conectar a conta.
        </div>
    @endunless

    {{-- The Cloud API refused the read: the screen opens anyway and says what to do. --}}
    @if ($apiError)
        <div class="mt-4 flex items-start gap-3 rounded-card border border-bad-line bg-bad-soft p-card">
            <x-heroicon-o-exclamation-triangle class="mt-0.5 size-icon shrink-0 text-bad" />
            <div class="min-w-0">
                <div class="font-display text-lg font-semibold tracking-[-0.01em] text-ink">
                    {{ $tokenInvalid ? 'O token do WhatsApp expirou ou foi revogado' : 'A Cloud API recusou a chamada' }}
                </div>
                <p class="mt-1 text-sm text-body">{{ $apiError }}</p>

                @if ($tokenInvalid)
                    <ol class="mt-3 flex list-decimal flex-col gap-1.5 pl-4 text-sm text-body marker:text-faint">
                        <li>
                            No painel da Meta, abra <span class="text-ink">WhatsApp → Configuração da API</span>
                            e gere um novo token de acesso.
                        </li>
                        <li>
                            Grave o valor em <code class="font-mono text-xs text-body">WHATSAPP_ACCESS_TOKEN</code>
                            — em produção, pelo <code class="font-mono text-xs text-body">php artisan env:encrypt</code>.
                        </li>
                        <li>
                            Rode <code class="font-mono text-xs text-body">php artisan config:clear</code> e
                            recarregue esta página.
                        </li>
                    </ol>
                    <p class="mt-3 text-sm text-muted">
                        Este token é o da conta configurada no ambiente. As contas que os clientes conectam
                        pelo Cadastro Incorporado têm token próprio e voltam a enviar refazendo a
                        conexão em
                        @can('viewAny', App\Models\User::class)
                            <a href="{{ route('organization.index') }}" class="font-semibold text-accent hover:text-accent-press">Organização</a>.
                        @else
                            Organização.
                        @endcan
                    </p>
                @else
                    <p class="mt-3 text-sm text-muted">
                        Nada foi enviado. Confira a configuração em
                        <span class="text-body">WhatsApp → Configuração da API</span> e recarregue a página.
                    </p>
                @endif
            </div>
        </div>
    @endif

    <x-whatsapp.connect-card />

    <div class="mt-4 flex flex-wrap items-center gap-x-5 gap-y-1.5 text-xs text-meta">
        <span>WABA <code class="font-mono text-body">{{ $wabaId ?: '—' }}</code></span>
        <span>Phone number <code class="font-mono text-body">{{ $phoneId ?: '—' }}</code></span>
        <span>Webhook <code class="font-mono text-body">{{ route('whatsapp.webhook.verify') }}</code></span>
    </div>

    <div class="mt-6 grid gap-gutter lg:grid-cols-2">
        {{-- Direct send — whatsapp_business_messaging --}}
        <div class="rounded-card border border-line bg-surface p-card">
            <div class="flex h-10 w-10 items-center justify-center rounded-field bg-accent-soft text-accent">
                <x-heroicon-o-paper-airplane class="h-5 w-5" />
            </div>
            <div class="mt-3 font-display text-lg font-semibold tracking-[-0.01em] text-ink">Enviar mensagem</div>
            <p class="mt-1 text-sm text-muted">
                Envie uma mensagem para um cliente pelo número conectado. A conversa entra na linha do tempo
                do contato automaticamente.
            </p>

            <form id="whatsapp-send-form" class="mt-4 flex flex-col gap-3.5">
                @csrf

                <x-forms.field label="Destinatário" for="wa-to" hint="Formato internacional, ex.: +55 20 98888-0001">
                    <x-forms.input id="wa-to" name="to" icon="phone" placeholder="+55 20 98888-0001" />
                </x-forms.field>

                <x-forms.field label="Mensagem" for="wa-body">
                    <x-forms.textarea id="wa-body" name="body" rows="3"
                        placeholder="Olá! Esta mensagem foi enviada pelo AKOP Pro via WhatsApp Cloud API." />
                </x-forms.field>

                <div>
                    <x-forms.button data-ak-ajax="whatsapp-send-form"
                        data-ak-action="{{ route('whatsapp.demo.messages.store') }}">
                        <x-heroicon-o-paper-airplane />
                        Enviar pelo AKOP Pro
                    </x-forms.button>
                </div>
            </form>
        </div>

        {{-- Templates — whatsapp_business_management --}}
        <div class="rounded-card border border-line bg-surface p-card">
            <div class="flex h-10 w-10 items-center justify-center rounded-field bg-accent-soft text-accent">
                <x-heroicon-o-document-text class="h-5 w-5" />
            </div>
            <div class="mt-3 font-display text-lg font-semibold tracking-[-0.01em] text-ink">Criar modelo de mensagem</div>
            <p class="mt-1 text-sm text-muted">
                Modelos são obrigatórios para iniciar uma conversa fora da janela de 24 horas. Cada um passa
                por aprovação da Meta antes de poder ser usado.
            </p>

            <form id="whatsapp-template-form" class="mt-4 flex flex-col gap-3.5">
                @csrf

                <div class="grid gap-3.5 sm:grid-cols-2">
                    <x-forms.field label="Nome" for="wa-tpl-name" hint="minúsculas, números e underscore — a Meta recusa nome repetido">
                        <x-forms.input id="wa-tpl-name" name="name" :value="$suggestedTemplateName" />
                    </x-forms.field>

                    <x-forms.field label="Idioma" for="wa-tpl-language">
                        <x-forms.select id="wa-tpl-language" name="language">
                            <option value="pt_BR">pt_BR</option>
                            <option value="en_US">en_US</option>
                        </x-forms.select>
                    </x-forms.field>
                </div>

                <x-forms.field label="Categoria" for="wa-tpl-category">
                    <x-forms.select id="wa-tpl-category" name="category">
                        <option value="UTILITY">UTILITY</option>
                        <option value="MARKETING">MARKETING</option>
                        <option value="AUTHENTICATION">AUTHENTICATION</option>
                    </x-forms.select>
                </x-forms.field>

                {{-- The hint text contains double braces: assembled here so it never reaches the echo compiler. --}}
                @php ($bodyHint = 'Use '.'{'.'{1}'.'}'.' para variáveis')

                <x-forms.field label="Corpo" for="wa-tpl-body" :hint="$bodyHint">
                    <x-forms.textarea id="wa-tpl-body" name="body" rows="3">Olá, @{{1}}! Seu cadastro no AKOP Pro está ativo.</x-forms.textarea>
                </x-forms.field>

                <x-forms.field label="Exemplos das variáveis" for="wa-tpl-example" hint="separados por |">
                    <x-forms.input id="wa-tpl-example" name="example" value="Ana" />
                </x-forms.field>

                <div>
                    <x-forms.button data-ak-ajax="whatsapp-template-form"
                        data-ak-action="{{ route('whatsapp.demo.templates.store') }}">
                        <x-heroicon-o-plus />
                        Criar modelo
                    </x-forms.button>
                </div>
            </form>
        </div>
    </div>

    <div class="mt-gutter grid gap-gutter">
        <x-whatsapp.message-log />
        <x-whatsapp.template-list :templates="$templates" :error="$apiError" />
        <x-whatsapp.api-log />
    </div>
</x-layouts.layout>
