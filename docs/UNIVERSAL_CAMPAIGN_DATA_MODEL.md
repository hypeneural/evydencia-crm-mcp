# Evydência CRM MCP — Modelo de Dados Universal de Campanhas e Propostas (P0-A)

> **Base Canônica:** MySQL `8.0.46` (`evyd25`) + Laravel `de5fb5e1584c69605f0b2354a5479cb0a4ee4bd7`  
> **Timezone de Armazenamento e Apresentação:** `America/Sao_Paulo` (`-03:00`)

---

## 1. Mapa de Entidades e Relacionamentos

```mermaid
erDiagram
    campaigns ||--o{ campaign_stages : "hasMany"
    campaigns ||--o{ campaign_scheduleds : "hasMany"
    campaigns ||--o{ products_notifications : "operational_link"
    campaigns ||--o{ proposal_flows : "with_or_without_name"
    campaign_scheduleds ||--o{ campaign_scheduled_contacts : "hasMany"
    leads ||--o{ campaign_scheduled_contacts : "optional LEFT JOIN"
    campaign_scheduled_contacts ||--o{ scheduled_contact_stage : "legacy_stage_marker"
    campaign_scheduled_contacts ||--o{ campaign_contact_stage_runs : "modern_runs"
    campaign_scheduled_contacts ||--o{ campaign_stage_action_deliveries : "deliveries_since_2026_08_13"
    campaign_stage_action_deliveries ||--o{ campaign_stage_action_delivery_items : "items"
    campaign_stage_action_delivery_items ||--o{ provider_request_attempts : "http_attempts"
    campaign_scheduled_contacts ||--o{ communication_events : "webhook_events"
    proposal_flows ||--o{ proposal_dispatches : "dispatches"
    proposal_flows ||--o{ proposal_intents : "durable_intents"
    proposal_flows ||--o{ natal_proposal_clicks : "spontaneous_clicks"
    proposal_dispatches ||--o| campaign_scheduled_contacts : "campaign_scheduled_contact_id"
    proposal_intents ||--o| proposal_dispatches : "proposal_dispatch_id"
    natal_proposal_clicks ||--o| proposal_dispatches : "proposal_dispatch_id"
    customers ||--o{ orders : "orders"
    orders ||--o{ orders_items : "items"
    products ||--o{ orders_items : "product_id"
    orders ||--o{ orders_status : "status_history"
    orders ||--o{ orders_installments : "payments"
    customers }o--o| cities : "city_id (7.6%)"
```

---

## 2. Regras de Reconciliação entre Fontes Legadas e Modernas

### 2.1 Campanhas e Contatos Legados (`2022–2026`)
- Caminho canônico: `campaigns.id → campaign_scheduleds.campaign_id → campaign_scheduled_contacts.campaign_scheduled_id`.
- `LEFT JOIN leads ON leads.id = campaign_scheduled_contacts.lead_id` é **sempre opcional** (99,3% dos contatos não têm `lead_id`).
- `campaign_scheduleds.customer_id` **nunca** é propagado automaticamente para contatos de agendamentos coletivos (`COUNT(contacts) > 1`).
- `campaign_scheduled_contacts.content` nunca é projetado no retorno (texto bruto em 452.877 linhas).

### 2.2 Propostas Oficiais Modernas e Deduplicação de Eventos (`2026-08-13+`)
Um único pedido de proposta comercial pode existir simultaneamente em:
1. `proposal_intents` (intenção durável, `request_id`, `origin IN ('extension','manager')`, `state IN ('accepted','pending','processing','scheduled','expired','failed','blocked','cancelled')`, `command` criptografado);
2. `natal_proposal_clicks` (clique espontâneo no menu WhatsApp, `request_id`, `proposal_dispatch_id`, `status IN ('scheduled','review','blocked',...)`);
3. `proposal_dispatches` (`request_id`, `proposal_flow_id`, `campaign_scheduled_id`, `campaign_scheduled_contact_id`, `phone_e164`, `phone_lookup_hash`, `personalization_name`, `resolved_customer_id`, `status`, `eligibility_status`);
4. `proposal_group_intents` (`request_id`, `uuid`, `action`, `state`);
5. `campaign_scheduled_contacts` (`id`, `campaign_scheduled_id`, `lead_id`, `whatsapp`, `name`).

**Chave de Reconciliação 1:1 (Anti-Triplicação):**
- Vinculam-se via `request_id` (quando presente), `proposal_dispatch_id` e `campaign_scheduled_contact_id`.
- Uma solicitação presente em `intent` + `dispatch` + `contact` produz **exatamente 1 evento comercial unificado** com `sources_linked: ["proposal_intent", "proposal_dispatch", "campaign_scheduled_contact"]`.
- `proposal_intents` ainda não materializados (`proposal_dispatch_id IS NULL`) aparecem como eventos de proposta com `proposal_status` correspondente ao `state` real da tabela e `name`/`phone` extraídos com segurança via cast `encrypted:array` do Model `ProposalIntent` (jamais retornando `command` bruto ou falhando silenciosamente se a descriptografia estiver indisponível).

### 2.3 Origem Comercial (`origin`) — Derivada de Evidência Persistida
| Valor de `origin` | Fonte Factual Comprovada |
|---|---|
| `natal_click` | Presença em `natal_proposal_clicks` ou `suppression_snapshot->natal_proposal_click` |
| `extension` | `proposal_intents.origin = 'extension'` |
| `manager` | `proposal_intents.origin = 'manager'` |
| `zapi_group_intent` | Presença em `proposal_group_intents` |
| `chatbot` | Campanha associada em `chatbot.campaign_id` sem dispatch/click moderno |
| `legacy_campaign` | `campaign_scheduled_contacts` sem registro nas tabelas modernas |

Agendamentos marcados com `suppression_snapshot->production_canary` recebem `is_production_canary = true` e são excluídos por padrão das consultas comerciais (`incluir_canarios=false`).

---

## 3. Classificação Hierárquica de Campanhas (`CampaignResolver`)

1. **`confirmed_flow`**: vinculada a `proposal_flows` (`with_name_campaign_id` / `without_name_campaign_id`) ou `suppression_snapshot->natal_proposal=true` → `category = "proposal"`.
2. **`confirmed_lead_integration`**: `campaigns.lead_integration = 1` → `category = "proposal"`.
3. **Exclusões operacionais e de massa:**
   - `products_notifications` ou `communication_class = 'operational'` → `category = "operational_notification"`.
   - `campaign_scheduleds.kind IN ('schedule_ruler','cake_delivery_ruler')` → `category = "operational_ruler"`.
   - Padrões de saudação/chatbot (`Saudação`, `Feliz Natal`, `whatsapp_greeting`) → `category = "greeting"`.
   - Padrões de teste/piloto (`PILOTO`, `tst de bkp`) → `category = "pilot_or_test"`.
   - Campanhas de disparo/lançamento/remarketing sem `lead_integration` → `category = "marketing_blast"`.
4. **`proposal_candidate`**: menção textual a `proposta`/`orçamento` com `lead_integration = 0` (ex.: `#285 PRÉ VENDA ORÇAMENTO NATAL`, `#69 Proposta NATAL - Sem Nome`). Reportada explicitamente como candidata, nunca misturada silenciosamente às propostas oficiais.

**Reuso Multi-Ano:** Ao filtrar por `ano` ou `anos`, o motor seleciona toda campanha que teve contatos naquele ano **e** aplica intervalo semiaberto `[YYYY-01-01 00:00:00, (YYYY+1)-01-01 00:00:00)` diretamente sobre os contatos/dispatches.

---

## 4. Identidade, Telefones, Chaves HMAC e Nomes

- **Normalização única:** `scripts/crm-proposal-history-phones.php` (`evyProposalPhoneVariants`) + `src/proposal-phone-variants.mjs`. DDD BR válido obrigatório; nunca faz match por `last-8`.
- **Separação rigorosa de chaves HMAC:**
  - `proposal_dispatches` / `proposal_intents` / `natal_proposal_clicks` → `config('proposals.hash_key')`.
  - `communication_suppressions` → `App\Services\CommunicationSuppression\CommunicationSuppressionHasher` (validado contra linhas persistidas; falha fechada em divergência).
- **Modos de deduplicação (aplicados ANTES do `LIMIT` final):**
  - `none`: todos os registros brutos;
  - `exact_phone`: chave por `input_e164` exato (variante 8 vs 9 dígitos permanece candidata, nunca fundida automaticamente);
  - `verified_identity`: chave por `customer_id` inequívoco (quando único e não compartilhado) ou `input_e164` exato.
- **Hierarquia de nome:** `customer_verified` → `proposal_dispatch_input` / `proposal_intent_projection` → `campaign_contact` → `lead` → `null`. Divergências preservadas em `name_divergences` no perfil `auditoria`.

---

## 5. Evidência de Envio, Compras e Supressões

### 5.1 Evidência de Envio
- Etapa inicial real de `#415/#416` é resolvida via `GetProposalExecutionProgress` (lendo `suppression_snapshot->natal_execution_plan` e `campaign_contact_stage_runs.stage_snapshot`), lidando com múltiplas revisões de etapa `01` (`#563`, `#676`, `#716`).
- Estados ordenados por força de prova: `read_confirmed` (`read_at`) > `delivered_confirmed` (`delivered_at`) > `provider_accepted` (`accepted_at` + `provider_message_id` + `provider_recipient` compatível) > `submitted_unconfirmed` (`sent_at` sem aceite) > `outcome_unknown` > `failed` > `scheduled` > `legacy_stage_done_unverified` (`scheduled_contact_stage` sem delivery) > `unknown` (pré-`2026-08-13`).
- `provider_recipient` divergente (`mismatch`) bloqueia a atribuição do comprovante ao telefone consultado.

### 5.2 Compras (3 Estados: `true | false | null`)
- `escopo_compra = "natal"`: delega para `App\Services\Reports\NatalValidOrdersQuery::validNatalOrders()` usando `productSlug = 'natal'` (correspondente real de todos os pacotes Natal 2021–2026).
- `escopo_compra = "qualquer_produto"` / `"produto_especifico"`: aplica o classificador canônico (`evyClassifyPurchasesForPeriod`, derivado de `crm-meta-audience-purchase-classifier.php`), excluindo `order_aborted`, `payment_chargeback`, `payment_refunded` e `waiting_payment` sem parcela paga positiva.
- Contato sem `customer_id` inequívoco (ou com telefone compartilhado ambíguo) retorna `purchased = null` (**nunca** `false`).
- `compra_apos_proposta = true` exige `first_confirmed_at >= proposal_reference_at`.

### 5.3 Supressões e Elegibilidade de Marketing
- Avaliada em lote via `CommunicationSuppressionEvaluator` + `CommunicationContext` (`channel`, `communicationClass = 'marketing'`, `scopeType`, `scopeKey`).
- `marketing_eligible` é projeção independente (`true | false | null`). Contatos históricos com opt-out continuam auditáveis em consultas históricas autorizadas, mas são **estritamente excluídos** quando `elegivel_marketing = true`.

---

## 6. Regras Temporais

- Todos os intervalos comerciais utilizam `America/Sao_Paulo` e são **semiabertos `[início, fim)`** (ex.: ano 2026 = `2026-01-01 00:00:00` inclusivo até `2027-01-01 00:00:00` exclusivo; "hoje" = `YYYY-MM-DD 00:00:00` até `(YYYY-MM-DD + 1 dia) 00:00:00`).
- Eventos temporais nunca são fundidos: `customer_created_at`, `contact_created_at`, `request_created_at`, `intent_accepted_at`, `scheduled_at`, `attempted_at`, `provider_accepted_at`, `delivered_at`, `read_at`, `first_purchase_at` são mantidos separados, e `campo_data` controla explicitamente qual data é filtrada/ordenada.
