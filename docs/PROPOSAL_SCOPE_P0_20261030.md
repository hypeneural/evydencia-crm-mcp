# Propostas Natal — pedido único e conciliação (#24)

## Contrato do operador

Um pedido explícito de enviar a proposta a um telefone identificado autoriza o fluxo saudável.
O gateway verifica internamente a prévia e agenda uma vez, sem solicitar confirmação redundante.
OAuth crm.proposal.write, ability extension:proposal-write e confirmado_pelo_operador=true
continuam obrigatórios. Ambiguidade não autoriza selecionar um destinatário por aproximação.

O parâmetro allow_initial_only é falso por padrão. Somente um pedido explícito para enviar
o WhatsApp inicial sem acompanhamentos permite true. Mudança entre modalidade completa e
inicial retorna os códigos públicos PROPOSAL_INITIAL_ONLY_CONFIRMATION_REQUIRED ou
PROPOSAL_DELIVERY_SCOPE_CHANGED e exige novo pedido; não há segundo POST automático.
send_again e abort_and_resend são recusados neste fluxo. O motor CRM preserva compra,
STOP, opt-out, supressão, cadência, snapshots e idempotência transacional.

## Referência durável

Antes do POST, um journal privado grava intenção e índice por UUID. O diretório raiz deve
ser previamente criado para o usuário do serviço, modo 0700, fora do checkout, e configurado
por EVYD_PROPOSAL_JOURNAL_DIR. Ausência, corrupção, symlink ou erro de escrita bloqueiam
novos agendamentos. A chave HMAC é derivada separadamente da chave operacional existente;
esta folha não a rotaciona nem grava credenciais no journal.

Os arquivos 0600 contêm UUID, hashes HMAC de operador/destinatário/conteúdo, modalidade,
geração e horário. Não contêm nome, telefone, conteúdo comercial ou token em texto aberto.
Publicação por link exclusivo ocorre somente após fsync; o primeiro processo vence e os
demais consultam sua referência. Resultados terminais são imutáveis. Incerteza e confirmação
não expiram para uma nova intenção; somente recusa definitiva permite nova geração.

crm_consultar_solicitacao_proposta_natal(request_id) chama exclusivamente o GET autenticado
do CRM /api/v1/extension/proposals/requests/{requestId}. Resoluções confirmed, rejected e
inconclusive são distintas. Registro ausente, pendente, inconsistente ou resposta perdida
mantém o bloqueio, inclusive após reinício. A confirmação informa modalidade e protocolo;
agendamento não comprova aceitação pelo provedor, entrega ou leitura.

A prévia e o agendamento têm até 25 segundos por chamada ao CRM, ou o prazo
geral se ele for maior. O prazo cobre a sonda de fila e as verificações do
provedor. Consultas comuns e o GET de conciliação conservam o prazo geral.
Um timeout mantém a referência inconclusiva para consulta posterior.

## Rollout e rollback

Base da folha é o SHA produtivo 2f7755ddac2bdb802ffeb43ccf7f9cc7ddf3fa8c, com os demais
recursos operacionais preservados. Não substituir a linha produtiva pela main histórica nem
integrar trabalho Meta paralelo por efeito colateral. Backend #460 deve ser publicado e
comprovar o contrato antes da atualização MCP. Preservar tokens, grants e journal em rollback;
cliente antigo não deve admitir novas propostas enquanto não reconhecer o contrato seguro.

Testes usam rede/provedores sintéticos. Gate canônico e benchmark pertencem ao SHA final
registrado na PR. Teste automático não executa tool de envio LIVE. Canário consentido e
rastreamento de T0 são verificações operacionais separadas, não smoke genérico.

## P0 #512 — aceite durável V2 (candidato, não implantado)

O gateway negocia X-Evydencia-Proposal-Contract: 2 na prévia e na consulta.
Se o CRM devolver contrato V2 válido, somente o worker MCP conserva preview_token
e o inclui no único POST de agendamento. O token não integra a saída MCP.

HTTP 202 significa accepted=true e scheduled=false. O protocolo continua no
journal e a consulta GET recupera accepted/queued/processing até o recibo real.
O backend materializa, faz retry e recupera a primeira etapa; não é necessário
repetir a ferramenta de envio para fazer o worker funcionar. GET não gera POST.

O command_fingerprint HMAC inclui telefone e nome normalizados pelo adaptador,
modalidade, autorização T0 e modo normal. Um UUID não pode devolver como seu o
recibo de outro comando. Históricos sem esse metadado continuam consultáveis,
mas não autorizam replay de escrita por equivalência presumida. O journal
anterior e o aceite OAuth foram preservados; nenhum dado de cliente foi copiado.

Erro HTTP da prévia conserva o código original, status, fase e retryable. Falha
de transporte é distinguida de falha de journal. Nenhum desses erros gera POST
de agendamento. Só autorizações explícitas aceitam T0; V1 permanece compatível.

RED focal: 7 PASS / 4 FAIL antes da correção (causa do 503, comando alterado,
recuperação e 202). Depois, 50 testes focais dos três módulos passaram; os testes
adicionais e validate:local no SHA final serão registrados na PR #32.
Sem merge, deploy ou disparo real. A ativação CRM #512 tem flag OFF e depende
de consumidores compatíveis, RC e GO próprios. Rollback desativa novos aceites,
preservando journal, esquema, consulta e reconciliação; não reabilitar escrita
num build anterior que ignore o command_fingerprint ou a semântica 202.