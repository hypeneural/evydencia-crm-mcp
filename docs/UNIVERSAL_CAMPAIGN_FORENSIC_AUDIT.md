# Evydência CRM MCP — Auditoria Forense Universal de Campanhas (P0-A)

> **Data da Auditoria:** 30/11/2026 (`America/Sao_Paulo`)  
> **Repositório MCP:** `hypeneural/evydencia-crm-mcp` (branch base reconciliada: `codex/24-natal-proposal-reconciliation`, SHA `9f08c16b68a920639d4144682923a302fb4706e4`)  
> **Repositório CRM (Somente Leitura):** `hypeneural/evydencia-crm` (release LIVE: `de5fb5e1584c69605f0b2354a5479cb0a4ee4bd7`)  
> **Política de Privacidade:** Somente metadados estruturais e contagens agregadas. **Zero dados pessoais reais (PII), zero credenciais e zero alterações no banco ou no Laravel.**

---

## 1. Reconciliação de Branches, PRs e Produção (Fase Zero)

| Origem | Branch / Referência | SHA Confirmado | Relação / Observação |
|---|---|---|---|
| **VPS MCP LIVE** (`/opt/evydencia-mcp/app`) | `codex/24-natal-proposal-reconciliation` (PR #32) | `9f08c16b68a920639d4144682923a302fb4706e4` | **Dirty em LIVE:** contém patch local não comitado (`scripts/crm-pdv-fast-worker.php` + ajustes em `scripts/start-gateway.mjs`, `src/legacy-api-read.mjs`, `src/live-gateway.mjs` adicionando `crm_pdv_contexto`, 43ª tool). |
| **GitHub MCP `main`** | `refs/heads/main` | `f34680f95ba462558fd4909c2ebb494a1370bb0c` | 402 commits atrás da linha LIVE; **não utilizada como base** para não regredir 402 commits de produção. |
| **GitHub MCP PR #28** | `feat/p0-oauth-print-incremental-auth-issue-27` | `d2d160e571664df2bc46b9e165d220e640555f46` | Ancestral direto da PR #32 (`9f08c16b`). |
| **GitHub MCP PR #30 (DRAFT)** | `codex/29-campaign-forensic-tools-prep` | `59ac5f9733abdc0b47fc7a2d82d54e8eee949df0` | Trabalho paralelo de outra frente (6 tools HTTP para CRM #470 / SmartVoice com `EVYD_CAMPAIGN_AUDIT_TOOLS_ENABLED=0`). Preservada sem colisão. |
| **Worktree desta Missão** | `feat/mcp-universal-campaign-intelligence` | Derivada de `9f08c16b` | Base limpa com todas as 42 ferramentas comitadas; reconciliação do hotfix PDV documentada separadamente no Runbook. |
| **VPS Laravel LIVE** (`/var/www/evydencia/current`) | `de5fb5e1-crm517-20261117-drain` | `de5fb5e1584c69605f0b2354a5479cb0a4ee4bd7` | Referência canônica somente leitura. |

### 1.1 Inventário de Ferramentas na Base `9f08c16b`
- Core LIVE (`LIVE_TOOL_NAMES`): **7**
- Direct CRM (`DIRECT_CRM_TOOL_NAMES`): **7**
- Forensic CRM (`FORENSIC_CRM_TOOL_NAMES`): **2** (`crm_clientes_buscar`, `crm_propostas_natal_consultar_lote`)
- Proposals (`PROPOSAL_CRM_TOOL_NAMES`): **3**
- Meta Audience (`META_AUDIENCE_TOOL_NAMES`): **2**
- PrintServer (`PRINTSERVER_TOOL_NAMES`): **3**
- Malotes (`crm_marcar_disponivel_retirada`, `crm_processar_malotes_retirada`): **2**
- UI Card (`UI_CRM_TOOL_NAMES`): **1**
- Gameplay (`GAMEPLAY_CRM_TOOL_NAMES`): **3**
- Z-API Diagnostics (`ZAPI_INSTANCE_TOOL_NAMES`): **2**
- Z-API MCP (`ZAPI_MCP_TOOL_NAMES`): **10**
- **Total comitado em `9f08c16b`:** **42 ferramentas** (+ `crm_pdv_contexto` no patch não comitado da VPS = **43** em LIVE).
- **Novas ferramentas desta missão (`CAMPAIGN_INTELLIGENCE_TOOL_NAMES`, opt-in via `EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1`):** **5** (`crm_campanhas_listar`, `crm_campanhas_contatos`, `crm_propostas_listar`, `crm_campanhas_estatisticas`, `crm_campanhas_exportar_contatos`).

---

## 2. Inventário Forense Agregado do Banco Real

### 2.1 Ambiente MySQL, Timezone e Isolamento
- **Versão MySQL:** `8.0.46-0ubuntu0.24.04.5`
- **Isolamento:** `REPEATABLE-READ`
- **Timezones verificados:** `@@global.time_zone = SYSTEM`, `@@session.time_zone = SYSTEM`, `NOW() = 2026-11-30 14:40:15` vs `UTC_TIMESTAMP() = 2026-11-30 17:40:15` (`-03:00`). `config('app.timezone') = America/Sao_Paulo`, `date_default_timezone_get() = America/Sao_Paulo`.
- **Convenção real de armazenamento:** Todas as colunas `timestamp` e `datetime` auditadas (`campaign_scheduled_contacts.created_at`, `proposal_dispatches.created_at`, `proposal_intents.accepted_at`, `leads.created_at`, `campaign_stage_action_delivery_items.accepted_at`) armazenam horário local **`America/Sao_Paulo` (-03:00)**, **não UTC**.
- **Achado de privilégios SQL:** O usuário MySQL configurado no `.env` do Laravel possui `ALL PRIVILEGES` no schema da aplicação. O isolamento read-only do bridge PHP é garantido por `SET SESSION TRANSACTION READ ONLY` + verificação `@@transaction_read_only = 1` + reaplicação automática em reconexões PDO + guard `beforeExecuting`. Recomenda-se provisionamento futuro de usuário MySQL estritamente `SELECT`-only (ver Seção 6).

### 2.2 Volumetria, Qualidade e Integridade Referencial

| Tabela | Linhas Reais | Data Mínima (BRT) | Data Máxima (BRT) | Achados Críticos |
|---|---:|---|---|---|
| `campaigns` | 392 | 2022-07-22 | 2026-11-06 | 40 sem contatos; 55 reutilizadas em múltiplos anos; 14 com `lead_integration=1`; 6 marcadas `operational`; 48 em `products_notifications`; 19 em `chatbot`. |
| `campaign_stages` | 626 | 2022-07-22 | 2026-11-08 | `#415` e `#416` possuem múltiplas revisões ativas da etapa `01 — Proposta` (`#563`, `#676`, `#716` em `#416`) além de etapas inativas de 2025 (`N25SN-*`). |
| `campaign_scheduleds` | 30.887 | 2022-08-06 | 2026-11-30 | `kind`: `campaign` (27.864), `schedule_ruler` (3.000), `cake_delivery_ruler` (23); 0 órfãos sem `campaign`; 690 com `customer_id`; **0 agendamentos coletivos com `customer_id`**; 3.930 com `suppression_snapshot`. |
| `campaign_scheduled_contacts` | 525.452 | 2022-08-06 | 2026-11-30 | 0 órfãos sem `scheduled`; **521.880 sem `lead_id` (99,3%)**; 3.571 com `lead_id` (0 órfãos); **467.660 sem `name` (89%)**; 12 sem `whatsapp`; `type=enum('commom','lead')`; `status=enum('active','inactive','done')`; 452.877 com `content` texto bruto (0 JSON). |
| `scheduled_contact_stage` | 764.534 | 2022-08-06 | 2026-11-30 | Não possui coluna `status` — apenas `(scheduled_contact_id, campaign_stage_id, created_at, updated_at)`. |
| `leads` | 3.571 | 2024-08-24 | 2026-11-30 | `status=enum('recent','working','converted','losted')`; 100% vinculados a `campaign_scheduled_contacts.lead_id`. |
| `customers` | 2.998 | 2021-09-29 | 2026-11-30 | 2.649 com `whatsapp_e164` indexado; 2.878 com `email`; **apenas 228 (7,6%) com `city_id`**; **67 grupos de telefone compartilhado (134 clientes)**. |
| `proposal_flows` | 1 | 2026-08-13 | 2026-08-13 | `id=1`, `slug='natal'`, `with_name_campaign_id=415`, `without_name_campaign_id=416`, `product_slug='natal-2026'`, `status='active'`. |
| `proposal_dispatches` | 1.013 | 2026-08-13 | 2026-11-30 | `scheduled/allowed`: 1.006; `scheduled/not_checked`: 1; `blocked/allowed`: 5; `blocked/suppressed`: 1. |
| `proposal_intents` | 116 | 2026-11-14 | 2026-11-30 | `scheduled/extension`: 93; `scheduled/manager`: 20; `expired/extension`: 2; `blocked/extension`: 1. `evydmcp` consegue projetar `name`/`phone` via Eloquent `command` (chaves `phone`, `name`, `resend_mode`) sem expor o payload. |
| `natal_proposal_clicks` | 321 | 2026-11-10 | 2026-11-30 | `scheduled`: 284 (1 `historical=1`); `review`: 36; `blocked`: 1. `natal_proposal_click_messages`: 356. |
| `proposal_group_intents` | 9 | 2026-10-10 | 2026-11-18 | Intenções originadas em grupos WhatsApp Z-API. |
| `campaign_contact_stage_runs` | 18.639 | 2026-10-08 | 2026-11-30 | Contém `stage_snapshot` JSON fiel ao momento da execução. |
| `campaign_stage_action_deliveries` | 21.790 | 2026-08-13 | 2026-11-30 | 4.212 contatos distintos (exclusivamente 2026). |
| `campaign_stage_action_delivery_items` | 29.811 | 2026-08-13 | 2026-11-30 | `read`: 11.416; `delivered`: 10.898; `failed`: 5.541; `provider_accepted`: 939; `unknown`: 320; `replied`: 309; `sent`: 226; `suppressed`: 88; `pending`: 39; `cancelled`: 39. 100% com `provider_recipient`. |
| `provider_request_attempts` | 31.134 | 2026-08-13 | 2026-11-30 | Metadados de transporte HTTP; não substituem aceite/entrega. |
| `communication_events` | 177.425 | 2026-08-13 | 2026-11-30 | Eventos granulares de webhook/provedor. |
| `communication_suppressions` | 241 | 2026-10-08 | 2026-11-30 | 233 `purchase_completed` (232 ativas), 8 `not_interested` (7 ativas), escopo `season:natal:2026`. |
| `products` | 84 | 2021-09-29 | 2026-09-11 | Pacotes Natal 2021–2026 compartilham **`slug='natal'`** (`#1 hohoho`, `#2 enatal`, `#3 boasfestas`, `#33 jinglebell`). |
| `orders` / `orders_status` / `orders_installments` | 5.256 / 40.374 / 10.609 | 2021-10-06 | 2026-11-30 | Base canônica para `NatalValidOrdersQuery` e classificador multi-produto. |

### 2.3 Qualidade de Telefones em `campaign_scheduled_contacts`
- Celular moderno (11 dígitos): **255.405**
- Celular legado sem 9º dígito (10 dígitos): **246.968 (47,0%)**
- Telefone fixo: **22.324**
- Inválido ou vazio: **754**
- Telefones E.164 canônicos distintos: **70.381** (de 85.733 strings brutas distintas)

---

## 3. Cobertura Histórica por Ano e Mapa Real de Campanhas de Natal (2022–2026)

### 3.1 Cobertura Anual Geral (`campaign_scheduled_contacts`)

| Ano | Contatos Brutos | Telefones Brutos Distintos | Campanhas Ativas | Com `lead_id` | Evidência de Envio (`deliveries`) |
|---|---:|---:|---:|---:|---|
| 2022 | 69.784 | 21.156 | 52 | 0 | Ausente (`unknown` / `partial`) |
| 2023 | 223.577 | 60.342 | 128 | 0 | Ausente (`unknown` / `partial`) |
| 2024 | 142.529 | 39.925 | 95 | 1.207 | Ausente (`unknown` / `partial`) |
| 2025 | 82.767 | 24.696 | 101 | 1.310 | Ausente (`unknown` / `partial`) |
| 2026 | 6.795 | 2.889 | 69 | 1.054 | **Completa a partir de `2026-08-13`** |

### 3.2 Mapa Real das Campanhas de Proposta de Natal (Reuso Multi-Ano Comprovado)

> **Achado Crítico:** As campanhas de proposta foram reutilizadas e renomeadas entre temporadas. `#415` e `#416` (atualmente nomeadas `"Proposta Natal 2026"`) foram criadas em `2025-10-20` e concentram **1.242 contatos da temporada 2025**. Da mesma forma, `#293` e `#294` (`"Natal 2024 - Proposta"`) têm registros em **2024 e 2025**, e `#75` (`"Proposta NATAL - COM NOME"`) abrange **2022 e 2023**. Portanto, o filtro de temporada deve atuar **sempre** sobre os timestamps das execuções/contatos, nunca apenas sobre o nome atual da campanha.

| Temporada | IDs Oficiais de Proposta (`lead_integration=1` / `proposal_flows`) | Contatos no Ano | Período Observado | Candidatas Textuais (`lead_integration=0`) | Campanhas Natal NÃO-Proposta (Excluídas de `crm_propostas_listar`) | Confiança |
|---|---|---|---|---|---|---|
| **Natal 2026** | **#415** (448), **#416** (614) + `proposal_dispatches` (1.013), `proposal_intents` (116), `natal_proposal_clicks` (321) | **1.062** | `2026-08-13 .. 2026-11-30` | — | Saudações `#453` (1.021), `#454` (478); Pilotos `#455–#461`; Notificações `#76,#78,#79,#80,#82,#83,#84,#86,#291,#292,#417`; Disparos `#451,#464` | **Alta (`confirmed_flow`)** |
| **Natal 2025** | **#416** (1.217), **#415** (25), **#294** (18), **#293** (11) | **1.271** | `2025-01-15 .. 2025-12-20` (pico `10-20..12-20`) | — | Disparos `#406` (4.891), `#414` (1.598), `#404` (251), `#408` (111); Notificações `#76,#78,#82,#86,...` | **Alta (`confirmed_lead_integration` + corte anual)** |
| **Natal 2024** | **#294** (1.067), **#293** (139) | **1.206** | `2024-10-15 .. 2024-12-26` | **#285** (`PRÉ VENDA ORÇAMENTO NATAL`, 32, `09-12..10-10`) | Disparos `#282` (8.487), `#330` (2.362), `#296` (2.346), `#329` (10.728), `#314,#326,#311,#324,#303`; Notificações | **Alta (`confirmed_lead_integration`)** |
| **Natal 2023** | **#179** (`Natal 23 - Campanha`, 847), **#75** (1) | **848** | `2023-10-29 .. 2023-12-26` | — | Disparos `#177,#208,#155,#161,#136,#137,#175,#159,#157`; Notificações | **Alta (`confirmed_lead_integration`)** |
| **Natal 2022** | **#75** (`Proposta NATAL - COM NOME`, 1.213) | **1.213** | `2022-10-17 .. 2022-12-19` | **#69** (`Proposta NATAL - Sem Nome`, 1) | Disparos `#89` (15.904), `#74` (15.374), `#68` (3.932); Histórias `#92,#94`; Notificações | **Alta (`confirmed_lead_integration`)** |

### 3.3 Outras Campanhas de Proposta (`lead_integration=1`, Não-Natal)
- `#339` (`Proposta - Gestante`, 6 contatos em 2025), `#343` (`Proposta Sessão Externa/Estúdio`, 1), `#345` (`Proposta Aniversário Infantil`, 1), e campanhas vazias `#337`, `#340`, `#341`, `#342`, `#344`.

---

## 4. Medições Reais de Latência SQL e `EXPLAIN` (MySQL `8.0.46`)

| Probe Read-Only | Linhas | Tempo Real | Observação `EXPLAIN` |
|---|---:|---:|---|
| `Q1` Listar 392 campanhas com contagens | 392 | **586,25 ms** | Full scan agrupado; sem contagens `< 5 ms`. |
| `Q2` Últimos 250 contatos `#415,#416` (2026) | 250 | **22,96 ms** | `range` em `cs.campaign_id` (2.219) → `ref` em `cc.campaign_scheduled_id` (avg 37). |
| `Q3` Todos contatos `#293,#294` (2024) | 1.206 | **23,20 ms** | Mesmo plano indexado. |
| `Q4` Leads de hoje via tabela `leads` | 25 | **7,33 ms** | `leads` possui apenas 3.571 linhas. |
| `Q5/Q6` Contatos de hoje em todas campanhas | 140 | **446,13 ms** | `campaign_scheduled_contacts` não tem índice em `created_at`. `Q9` provou **0 registros com drift > 24h** entre `cs.created_at` e `cc.created_at` em 525.452 linhas, permitindo pré-filtro seguro em `cs.created_at >= start - 1 day`. |
| `Q7` Busca por telefone em todos 525k contatos | 0 | **487,29 ms** | Sem índice em `cc.whatsapp`, mas já `< 500 ms`. |
| `Q8` Agregação comparativa 2024–2026 (`#293,#294,#415,#416`) | 8 grupos | **66,88 ms** | Sub-70 ms. |

---

## 5. Limitações Observadas nos Dados Reais

1. **Evidência de entrega pré-`2026-08-13`:** Campanhas de 2022–2025 e início de 2026 não possuem linhas em `campaign_stage_action_deliveries` / `_items` / `communication_events`. O motor retorna `delivery_state = "unknown"` e `coverage = "partial"` (jamais assumindo que `scheduled_contact_stage` ou `status='done'` provam recebimento).
2. **Cobertura esparsa de `cidade`:** Apenas **228 de 2.998 clientes (7,6%)** possuem `city_id`; `leads` e `campaign_scheduled_contacts` não armazenam cidade. Qualquer filtro ou agrupamento por `cidade` emite `warning: "city_coverage_sparse"`.
3. **Telefones legados e compartilhados:** 47% dos contatos históricos usam celular de 8 dígitos sem o 9º dígito; 67 grupos de clientes compartilham telefone. Variantes sem 9º dígito são sinalizadas como `legacy_variant` e telefones compartilhados como `ambiguous_shared_phone` (sem mesclagem silenciosa).
4. **Nomes ausentes em contatos brutos:** 89% de `campaign_scheduled_contacts` têm `name` vazio; o motor resolve em cadeia (`customer_verified` → `proposal_dispatch_input` → `campaign_contact` → `lead` → `null`) sem nunca fabricar nomes.

---

## 6. Propostas Separadas de Infraestrutura (Fora do Escopo desta Missão — Sem Alterações em Produção)

1. **Índices MySQL recomendados (futura migration dedicada no CRM Laravel):**
   - `campaign_scheduled_contacts(whatsapp)` — reduz busca histórica por telefone de ~487 ms para `< 2 ms`.
   - `campaign_scheduled_contacts(created_at, id)` — acelera listagens cronológicas globais e paginação keyset.
   - `campaign_scheduleds(campaign_id, created_at, id)` — elimina filesort em consultas multi-campanha.
   - `leads(created_at, id)` — acelera busca de leads recentes conforme a tabela cresce.
2. **Usuário MySQL Read-Only dedicado para o MCP:** criar conta MySQL com apenas `GRANT SELECT ON evyd25.*` para o bridge forense, adicionando defesa em profundidade além de `SET SESSION TRANSACTION READ ONLY` + `beforeExecuting`.
3. **Reconciliação do hotfix PDV não comitado na VPS:** versionar `scripts/crm-pdv-fast-worker.php` e o diff de `crm_pdv_contexto` em PR própria antes do deploy unificado.
