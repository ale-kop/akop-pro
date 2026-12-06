<x-layouts.marketing title="Política de Privacidade — AKOP Pro">

    <article class="mx-auto max-w-2xl px-6 py-16">
        <div class="text-[11px] font-bold uppercase tracking-[0.18em] text-m-blue">Legal</div>
        <h1 class="mt-3 text-3xl font-bold tracking-[-0.02em] text-m-ink sm:text-4xl">Política de Privacidade</h1>
        <p class="mt-2 text-sm text-m-muted">Última atualização: {{ now()->translatedFormat('d \d\e F \d\e Y') }}</p>

        <div class="prose-akop mt-10 space-y-8 text-slate-600 [&_h2]:text-lg [&_h2]:font-bold [&_h2]:tracking-[-0.01em] [&_h2]:text-m-ink [&_p]:mt-3 [&_p]:leading-relaxed [&_li]:leading-relaxed [&_ul]:mt-3 [&_ul]:list-disc [&_ul]:space-y-1.5 [&_ul]:pl-5">
            <section>
                <p>Esta política descreve como o <strong>AKOP Pro</strong> ("nós") coleta, usa e protege dados pessoais, em conformidade com a Lei Geral de Proteção de Dados (LGPD — Lei 13.709/2018). Ao usar nosso site ou produto, você concorda com o descrito abaixo.</p>
            </section>

            <section>
                <h2>1. Quem é o controlador dos dados</h2>
                <p>O AKOP Pro é o controlador dos dados pessoais tratados através do site <strong>akop.pro</strong> e da plataforma. Dúvidas ou solicitações relacionadas a dados pessoais podem ser enviadas para <a href="mailto:contato@akop.pro" class="text-m-blue hover:underline">contato@akop.pro</a>.</p>
            </section>

            <section>
                <h2>2. Quais dados coletamos</h2>
                <ul>
                    <li><strong>Lista de espera:</strong> nome e e-mail informados voluntariamente no formulário de cadastro do site.</li>
                    <li><strong>Conta de usuário:</strong> nome, e-mail e senha (armazenada de forma criptografada) ao criar uma conta na plataforma.</li>
                    <li><strong>Dados de clientes cadastrados por você:</strong> informações que você insere sobre seus próprios clientes (nome, contatos, histórico de interações) para uso da plataforma.</li>
                    <li><strong>Mensagens de WhatsApp:</strong> quando você conecta o seu WhatsApp ao AKOP Pro, as mensagens trocadas com seus clientes são processadas para gerar briefings, alertas e sugestões — apenas com sua autorização explícita na conexão, em que você também escolhe as conversas pessoais que ficam de fora. Veja a seção 7.</li>
                </ul>
            </section>

            <section>
                <h2>3. Para que usamos esses dados</h2>
                <ul>
                    <li>Avisar sobre o lançamento e novidades do produto (lista de espera).</li>
                    <li>Autenticar e dar acesso à sua conta na plataforma.</li>
                    <li>Gerar as funcionalidades de inteligência do produto (briefings, alertas, sugestões de abordagem), processadas com apoio de provedores de IA sob contrato.</li>
                    <li>Cumprir obrigações legais e responder a solicitações dos titulares dos dados.</li>
                </ul>
            </section>

            <section>
                <h2>4. Com quem compartilhamos</h2>
                <p>Não vendemos dados pessoais. Compartilhamos dados apenas com prestadores de serviço estritamente necessários à operação (ex.: provedores de infraestrutura em nuvem, provedores de IA para geração de briefings e a Meta, para os números conectados pela API oficial do WhatsApp Business), sempre sob obrigação contratual de confidencialidade.</p>
            </section>

            <section>
                <h2>5. Retenção</h2>
                <p>Mantemos os dados enquanto sua conta estiver ativa ou pelo tempo necessário para cumprir finalidades legais. Dados da lista de espera são mantidos até o lançamento do produto ou até você solicitar a remoção.</p>
            </section>

            <section>
                <h2>6. Seus direitos</h2>
                <p>Você pode solicitar a qualquer momento: confirmação de tratamento, acesso, correção, anonimização, portabilidade ou eliminação dos seus dados. Veja como solicitar exclusão na nossa <a href="{{ route('marketing.data-deletion') }}" class="text-m-blue hover:underline">página de Exclusão de Dados</a>.</p>
            </section>

            <section>
                <h2>7. O seu WhatsApp conectado como aparelho</h2>
                <p>Para ler as suas conversas, o AKOP Pro conecta o seu WhatsApp — o normal ou o Business — como um aparelho conectado, do mesmo jeito que o WhatsApp Web, mantido nos nossos servidores. Você faz a conexão a partir do seu próprio celular, com um QR Code ou um código, e o aparelho aparece como "Google Chrome (macOS)" em <strong>Aparelhos conectados</strong>. Antes de conectar, mostramos os riscos descritos abaixo e registramos a sua concordância.</p>
                <ul>
                    <li><strong>Só leitura:</strong> a conexão nunca envia mensagens, nunca marca nada como lido e nunca mostra você como online.</li>
                    <li><strong>O que entra:</strong> as conversas individuais. Grupos, Status, listas de transmissão e canais são descartados sem serem guardados. De conversas com mensagens temporárias entra o texto, nunca as fotos, áudios e arquivos.</li>
                    <li><strong>Histórico:</strong> ao conectar, o celular envia até 90 dias de conversas. Elas ficam guardadas de forma criptografada no servidor da conexão, fora da plataforma, até você escolher quais são pessoais, por até 24 horas. Sem essa escolha, o histórico é descartado e só entram as mensagens a partir da conexão. Se a sua organização decidiu não importar as conversas antigas, o histórico não entra em nenhum caso.</li>
                    <li><strong>Conversas pessoais:</strong> as que você marca como pessoais não entram, nem agora nem depois. Para continuar deixando-as de fora, guardamos apenas um código calculado a partir do número, protegido como o resto da conexão. Marcar uma conversa como pessoal depois apaga o que já tinha entrado dela.</li>
                    <li><strong>O que a conexão guarda para funcionar:</strong> as chaves de criptografia da sessão e os dados de contato que o protocolo do WhatsApp exige, inclusive de quem não é seu cliente. Ficam criptografados, acessíveis apenas ao processo da conexão, nunca são copiados para a plataforma e são apagados quando a conexão termina.</li>
                    <li><strong>Nomes:</strong> aparece o nome que cada pessoa escolheu no próprio WhatsApp, não o da sua agenda.</li>
                    <li><strong>Inteligência artificial:</strong> as conversas que entram são processadas por provedores de IA sob contrato, para as finalidades da seção 3.</li>
                    <li><strong>Risco:</strong> essa forma de conexão não é oficial do WhatsApp, e existe o risco de o WhatsApp restringir o seu número.</li>
                    <li><strong>Desconectar:</strong> a qualquer momento, na plataforma ou no celular, em Aparelhos conectados. Ao desconectar, as chaves da sessão são apagadas.</li>
                </ul>
            </section>

            <section>
                <h2>8. Contato</h2>
                <p>Para exercer seus direitos ou tirar dúvidas sobre esta política, escreva para <a href="mailto:contato@akop.pro" class="text-m-blue hover:underline">contato@akop.pro</a>.</p>
            </section>
        </div>
    </article>

</x-layouts.marketing>
