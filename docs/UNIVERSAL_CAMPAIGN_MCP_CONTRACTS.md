# Evydência CRM MCP — Universal Campaign Intelligence V1: Contratos MCP, OAuth e Exportação

**Data:** 2026-11-30  
**Branch:** `feat/mcp-universal-campaign-intelligence`  
**Base LIVE reconciliada:** `9f08c16b68a920639d4144682923a302fb4706e4` (`origin/codex/24-natal-proposal-reconciliation`, v0.12.0)  
**Feature flags (opt-in explícito):**
- `EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1` — ativa Tools A–D (`crm.read`)
- `EVYD_CAMPAIGN_EXPORT_ENABLED=1` + `EVYD_CAMPAIGN_EXPORT_DIR=/abs/path/outside/repo` — ativa Tool E + rotas autenticadas de download/revogação (`crm.campaigns.export`)

---

## 1. Inventário das 5 Ferramentas Aditivas

Todas as 42 ferramentas LIVE existentes (incluindo `crm_propostas_natal_consultar_lote`, `crm_meta_publico_natal_*`, PrintServer, Gameplay, MCP UI Cards e Z-API) permanecem 100% preservadas e intactas. Com as flags desligadas (`default`), `tools/list` e `legacy_v012_tools_preserved_count` permanecem idênticos ao build LIVE.

| Ferramenta | Acesso / Annotations | Escopo OAuth | Confirmação Extra | Função Principal |
|---|---|---|---|---|
| `crm_campanhas_listar` | `readOnlyHint: true` | `crm.read` | Não | Descoberta universal de qualquer campanha (392+ campanhas, inclusive vazias e multi-ano), classificação em 5 níveis de evidência e contagem de contatos |
| `crm_campanhas_contatos` | `readOnlyHint: true` | `crm.read` | Não | Listagem universal de contatos/leads de 1 ou mais campanhas, período/hoje/multi-ano, busca por telefone/nome/cidade, deduplicação antes do limite e paginação por cursor HMAC |
| `crm_propostas_listar` | `readOnlyHint: true` | `crm.read` + `extension:proposal-read` | Não | Reconciliação 1:1 de propostas modernas (`proposal_dispatches`, `proposal_intents`, `natal_proposal_clicks`, `proposal_group_intents`) e legadas (2022–2026+), cruzamento de compra 3-estados e evidência de entrega |
| `crm_campanhas_estatisticas` | `readOnlyHint: true` | `crm.read` (+ `proposal-read` quando `fonte='propostas'`) | Não | Rankings de campanhas, comparações multi-ano (2024–2026), agrupamentos por mês/dia/hora/cidade/origem/situação comercial e conversão observável com denominadores explícitos |
| `crm_campanhas_exportar_contatos` | `readOnlyHint: false`, `destructiveHint: false`, `idempotentHint: true`, `openWorldHint: false` | `crm.read` + `crm.campaigns.export` (opt-in `scopeChallenge`) | Consentimento OAuth explícito | Exportação privada paginada em streaming (CSV UTF-8 BOM seguro contra formula injection ou JSON) com SHA-256, expiração automática e download autenticado |

---

## 2. Envelope Padrão de Resposta (Tools A–D)

Todas as ferramentas de leitura retornam um envelope estruturado consistente (`structuredContent`) validado por `OUTPUT_SCHEMAS` (Zod v4):

```json
{
  "source": "CRM_UNIVERSAL_CAMPAIGN_READ_ONLY",
  "as_of": "2026-11-30T15:00:00-03:00",
  "timezone": "America/Sao_Paulo",
  "profile": "compacto",
  "coverage": "complete",
  "coverage_by_source": {
    "campaigns": "complete",
    "contacts": "complete",
    "leads": "complete",
    "customers": "complete",
    "deliveries": "available_since_2026_08_13"
  },
  "filters_applied": {},
  "resolved_campaigns": [],
  "total_matching": 1060,
  "total_unique": 1050,
  "returned_count": 200,
  "has_more": true,
  "next_cursor": "c1.<base64url_json>.<base64url_hmac_sha256>",
  "truncated": false,
  "warnings": [],
  "rows": [],
  "bridge_telemetry": {
    "php_ms": 18.2,
    "sql_count": 4,
    "sql_ms": 8.1,
    "cache_hit": false,
    "single_flight_shared": false,
    "response_bytes": 45645
  }
}
```

### Perfis de Projeção (`formato` em Tools B e C / `perfil_campos` em Tool E)

| Perfil | Campos Retornados | Uso Recomendado |
|---|---|---|
| `compacto` (default em B/C) | `nome`, `telefone`, `whatsapp`, `campanha_id`, `campanha_nome`, `ano`, `data_hora`, `status`, `cliente_uuid` (+ `origem`, `envio_estado`, `compra_verificada`, `elegivel_marketing` quando aplicáveis) | Listagens rápidas no chat (até 200 contatos por página) |
| `completo` (default em E) | Todos os campos comerciais + `nome_origem`, `cidade`, `crm_customer_url`, `lead_id`, `lead_status`, datas granulares (`data_solicitacao`, `data_agendamento`, `envio_aceito_em`, `entregue_em`, `lido_em`, `primeira_compra_em`), `ocorrencias`, `identidade_status`, `telefone_compartilhado`, `recipient_match`, `etapa_inicial_aceita`, `supressao_motivo` | Exportação CSV/JSON e análises detalhadas |
| `auditoria` | `completo` + `variantes_telefone`, `divergencias_nome`, `candidatos_cliente`, `fontes_vinculadas`, `evidencia_itens` | Investigação forense de entregas e identidade |

> **Privacidade por padrão:** CPF/CNPJ, data de nascimento, endereço residencial completo, credenciais e lista de participantes menores **nunca** são projetados pelas ferramentas de campanhas.

---

## 3. Contratos Detalhados por Ferramenta

### 3.1 Tool A — `crm_campanhas_listar`
- **Entradas principais:** `busca`, `campanhas_ids`, `produto`, `classe_comunicacao` (`marketing|transactional|operational|unknown`), `categoria` (`proposta|proposal|proposal_candidate|pilot_or_test|billing_ruler|operational_ruler|operational_notification|greeting|marketing_blast|chatbot|general_campaign`), `apenas_propostas`, `somente_com_contatos`, `incluir_vazias` (default `true`), `incluir_contagens` (default `true`), filtros de tempo (`ano`, `anos`, `data_inicio`, `data_fim`, `hoje`, `ultimos_dias`, `periodo_predefinido`), `limite` (`1..200`, default `50`), `cursor`.
- **Invariantes:** Nunca exige que o operador conheça IDs ou slugs; detecta reutilização multi-ano (`reused_across_years`) e ambiguidade nominal (`multiple_campaigns_with_identical_name`).

### 3.2 Tool B — `crm_campanhas_contatos`
- **Entradas principais:** Localizadores de campanha (`campanha_id`, `campanhas_ids`, `campanha_nome`, `campanhas_nomes`, `produto`, `classe_comunicacao`, `categoria`), janelas de tempo BRT half-open `[start, end)` (`ano`, `anos`, `data_inicio`, `data_fim`, `hoje`, `ultimos_dias`, `periodo_predefinido`, `campo_data: cadastro_contato|agendamento|cadastro_cliente`), filtros de contato (`nome`, `telefone`, `cidade`, `status_contato`), filtros comerciais opcionais (`comprou`, `comprou_no_ano`, `escopo_compra: natal|qualquer_produto|produto_especifico`, `produto_compra`, `elegivel_marketing`), deduplicação (`deduplicar`, `modo_deduplicacao: none|exact_phone|verified_identity`), `ordenacao` (`mais_recentes|mais_antigos|primeira_aquisicao`), `formato`, `campos`, `limite` (`1..200`, default `50`), `todos` (`boolean`), `cursor`.
- **Invariantes:**
  - Deduplicação aplicada **antes** do `limite` (ex.: "últimos 200 leads" retorna 200 contatos únicos, não 200 linhas brutas com duplicatas).
  - `todos=true` acima de 200 contatos nunca trunca silenciosamente: devolve página 1 completa + `has_more=true` + `next_cursor` + aviso direcionando para paginação ou `crm_campanhas_exportar_contatos`.
  - Guarda de agendamento coletivo: `campaign_scheduleds.customer_id` só é usado quando o agendamento possui exatamente 1 contato.

### 3.3 Tool C — `crm_propostas_listar`
- **Entradas principais:** Mesmos localizadores/janelas de Tool B + `incluir_candidatas` (default `false`), `incluir_canarios` (default `false`), `campo_data` (`proposta_referencia|intencao_aceita|agendamento|aceite_provedor|entrega|leitura|compra`), `origem` (`extension|manager|natal_click|zapi_group_intent|operator_dispatch|legacy_campaign`), `estado_envio` (`delivered|read|accepted|queued_or_sent|failed|blocked|unknown|legacy_stage_only`), `comprou`, `comprou_no_ano`, `escopo_compra` (default `natal`), `produto_compra`, `elegivel_marketing`, deduplicação, ordenação, projeção e paginação.
- **Invariantes:**
  - Reconciliação 1:1 via `(request_id, proposal_dispatch_id, campaign_scheduled_contact_id)` — 1 solicitação com intent + dispatch + click + contact gera **1 único evento** com `fontes_vinculadas`.
  - Compras em estrito **3-estados (`true | false | null`)**: contatos sem identidade verificada ou com telefone compartilhado ambíguo permanecem `null` e **nunca** entram silenciosamente em `comprou=false`.
  - Entrega honesta: pré-`2026-08-13` reporta `envio_estado='unknown'` e `coverage='partial'`; divergência em `provider_recipient` rejeita crédito de entrega (`recipient_mismatch`).
  - `production_canary` excluído por padrão (`incluir_canarios=false`).

### 3.4 Tool D — `crm_campanhas_estatisticas`
- **Entradas principais:** `fonte` (`propostas|campanhas`), `agrupar_por` (`campanha|ano|mes|dia|hora|cidade|origem|situacao_comercial`), filtros de campanha/tempo/compra, `incluir_compras` (default `true`), `limite` (`1..200`, default `50`).
- **Invariantes:** Sempre explicita `observable_conversion.denominator_definition`, separa `buyer_status_unknown` e `delivery_unknown`, e marca `coverage='partial'` quando houver lacuna histórica ou de identidade.

### 3.5 Tool E — `crm_campanhas_exportar_contatos` + Rotas HTTP Autenticadas
- **Entradas principais:** `fonte` (`contatos|propostas`), `formato` (`csv|json`), `perfil_campos` (`compacto|completo|auditoria`), `campos`, mais todos os filtros de Tools B/C.
- **Saída (`OUT_CAMPAIGNS_EXPORT`):**
  - `export_id` (UUID v4), `format`, `content_type`, `sha256`, `bytes`, `total_matching`, `total_unique`, `exported_rows`, `as_of`, `expires_at`, `coverage`, `download_url`, `revoke_url`, `download_requires_oauth_scope: "crm.campaigns.export"`, `download_homologated_in_chatgpt: false`, `contains_personal_data: true`, `warnings`.
  - **Zero dados pessoais** no texto resumido do chat nem no manifesto `.meta.json`.
- **Rotas HTTP no gateway:**
  - `GET /exports/campaigns/:exportId` (e `HEAD`): exige Host header válido, rate limit, `Authorization: Bearer <token>` com escopo `crm.read` + `crm.campaigns.export`, `auth.extra.canExportCampaigns === true` e `auth.extra.operatorId === manifest.operator_id`. Responde em streaming com `Content-Disposition: attachment`, `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`, `ETag: "<sha256>"`. Retorna `400` para ID inválido/traversal, `401` sem bearer, `403` sem escopo ou outro operador, `404` inexistente, `410` expirado ou revogado.
  - `POST /exports/campaigns/:exportId/revoke`: mesmas exigências de auth/ownership; remove imediatamente o arquivo de dados e marca o manifesto como revogado (`410` em downloads futuros).

---

## 4. Segurança OAuth, Cursor HMAC e Isolamento

1. **Escopo OAuth Opt-In Dedicado (`crm.campaigns.export`):**
   - Totalmente independente de `crm.audience.export` (Meta Ads) e de `print.jobs.write` / `crm.orders.write`.
   - Exige `EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1`, `EVYD_CAMPAIGN_EXPORT_ENABLED=1` e operador listado em `EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS` (subconjunto obrigatório de `EVYD_ALLOWED_OPERATOR_IDS`; fallback para `EVYD_AUDIENCE_ALLOWED_OPERATOR_IDS`).
   - Nunca é concedido automaticamente em tokens `crm.read`; chamadas sem o escopo recebem desafio RFC 6750 (`HTTP 403` + `WWW-Authenticate: Bearer error="insufficient_scope", scope="crm.read crm.campaigns.export", resource_metadata="..."` + `_meta["mcp/www_authenticate"]`).
   - Preservação em `refresh_token`: o token `evr` sela `sc` para preservar `crm.campaigns.export` (e `crm.audience.export`) após refresh **apenas** quando explicitamente consentido, revalidando a allowlist do operador e sem jamais escalar privilégios.
2. **Cursor HMAC-SHA256 (`c1.<payload>.<sig>`):**
   - Assinado com subchave HKDF dedicada (`campaign-cursor-v1`) derivada de `EVYD_GATEWAY_KEY`, injetada apenas no STDIN privado do bridge PHP (nunca em CLI args ou logs).
   - Vinculado a `(op, act, fh, as_of, ts, sr, id, exp)`. Falha fechada com erros tipados (`campaign_cursor_invalid`, `campaign_cursor_expired`, `campaign_cursor_operator_mismatch`, `campaign_cursor_filter_mismatch`).
3. **Banco de Dados Somente Leitura:**
   - `scripts/crm-forensic-bridge.php` garante `SET SESSION TRANSACTION READ ONLY` + verificação `@@transaction_read_only === 1` em cada nova conexão PDO (`spl_object_id($pdo)`), bloqueia qualquer DML/DDL em `DB::beforeExecuting`, desabilita `DB::disableQueryLog()` (zero PII em RAM), executa dentro de transação `REPEATABLE READ` com `DB::rollBack()` no `finally` e emite apenas telemetria agregada (`sql_count`, `sql_ms`).
4. **CSV Seguro & Filesystem Privado:**
   - CSV em UTF-8 com BOM (`\uFEFF`), CRLF, neutralização OWASP de formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`, mesmo precedidos de espaços).
   - Diretório `EVYD_CAMPAIGN_EXPORT_DIR` obrigatório fora do checkout Git (`realpath`), sem symlinks, modo `0700` no Linux, criação exclusiva (`wx`, `0600`) + `rename` atômico + janitor periódico a cada 15 min (TTL configurável via `EVYD_CAMPAIGN_EXPORT_TTL_S`, padrão 3600s).
