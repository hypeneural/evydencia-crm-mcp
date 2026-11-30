# Evydência CRM MCP — Universal Campaign Intelligence V1: Relatório de Validação e Benchmarks

**Data:** 2026-11-30  
**Branch:** `feat/mcp-universal-campaign-intelligence`  
**Base LIVE reconciliada:** `9f08c16b68a920639d4144682923a302fb4706e4` (`origin/codex/24-natal-proposal-reconciliation`)  
**Runtime local:** Node.js `v24.22.1`, PHP `8.3.36`, Windows 11 (Illuminate Capsule `:memory:` SQLite via `EVYD_CRM_APP_PATH`) + sondagem MySQL `8.0.46` somente leitura na auditoria P0-A.

> **Honestidade de evidência:** Todos os testes funcionais abaixo foram executados contra bancos SQLite `:memory:` e servidores HTTP/OAuth locais sintéticos (**zero PII real**, **zero escrita em produção**, **zero mensagens disparadas**). Latências SQL sobre 525k registros reais foram medidas exclusivamente em modo `READ ONLY` na fase P0-A (documentadas em `docs/UNIVERSAL_CAMPAIGN_FORENSIC_AUDIT.md`). A homologação de download autenticado na interface ChatGPT permanece **`SKIPPED / PENDENTE`** (`download_homologated_in_chatgpt: false`) até rollout autorizado.

---

## 1. Resumo das Portas de Validação Executadas

| Gate / Comando | Resultado | Contagem / Métrica | Escopo |
|---|---|---|---|
| `php -l` (13 arquivos PHP) | **PASS** | 13/13 sem erros de sintaxe | Sintaxe PHP 8.3 |
| `php test/campaign-engine-pure.php` | **PASS** | **43 passed, 0 failed** | Unitário puro (CI-safe sem Laravel) |
| `EVYD_CRM_APP_PATH=... php test/campaign-engine-scenarios.php` | **PASS** | **42 passed, 0 failed** | Integração Illuminate Capsule `:memory:` SQLite |
| `npm run doctor` | **PASS** | 0 warnings | Regras de segurança e higiene |
| `npm run check` | **PASS** | Todos os módulos `.mjs` (incluindo novos) | Sintaxe Node.js ESM |
| `npm test` (`test/*.test.mjs`) | **PASS** | **404 passed, 0 failed** (9,88 s) | Toda a suíte Node (legado + campanhas + export + OAuth + Golden Prompts) |
| `npm run gateway:test` (`test/live-gateway.test.mjs`) | **PASS** | **32 passed, 0 failed** | Regressão LIVE Gateway / OAuth / PrintServer / Gameplay / Propostas |
| `npm run smoke` | **PASS** | PASS | Smoke MCP stdio |
| `npm run conversation:smoke` | **PASS** | 15 chamadas MCP PASS | Fluxo conversacional mock |
| `npm run startup:smoke` | **PASS** | PASS | Startup seguro e recusa de segredo inválido |
| `npm run vps:preflight` | **PASS** | PASS (offline config) | Preflight de configuração VPS |
| `npm run gateway:bench -- --calls=200 --concurrency=4` | **PASS** | 0 erros, p50 `27,31 ms`, p95 `35,42 ms`, `160,4 rps` | Regressão de throughput do gateway |
| `node scripts/bench-campaigns.mjs` | **PASS** | 0 erros, cache hit `95,24%`, export 1.500 linhas em `151,56 ms` | Benchmark cold vs warm das 5 novas tools |
| Varredura de segredos / PII (`Select-String`) | **PASS** | 0 matches | Zero tokens/PII/segredos em código e docs |
| Homologação ChatGPT UI (download autenticado) | **SKIPPED** | `download_homologated_in_chatgpt: false` | Pendente de rollout autorizado em produção |

---

## 2. Matriz dos 44 Cenários Obrigatórios (Seção 21)

| Grupo | Cenários Cobertos | Evidência Executada | Status |
|---|---|---|---|
| **Descoberta & Catálogo (1–4)** | Campanha vazia (`#500`), filtro `somente_com_contatos`, campanhas Natal 2024 confirmadas (`#293`) vs candidatas textuais (`#505`), exclusão de operacionais/pilotos/cobrança, ambiguidade de nomes idênticos (`#501/#502`) | `test/campaign-engine-pure.php` + `test/campaign-engine-scenarios.php` (`S1–S4`) | **PASS** |
| **Contatos, Agendamentos & Multi-Ano (5–9)** | Contatos sem `lead_id` e sem cliente, guarda de agendamento coletivo (`cs.customer_id` ignorado com >1 contato), reutilização multi-ano (`#416` em 2025 vs 2026), fronteira BRT `2024-12-31 23:59:59` vs `2025-01-01 00:00:00`, `hoje=true` + telefone fixo | `test/campaign-engine-pure.php` + `test/campaign-engine-scenarios.php` (`S5–S9`) | **PASS** |
| **Propostas, Reconciliação 1:1 & Evidência (10–16)** | Reconciliação 1:1 (`intent+dispatch+click+contact = 1 evento`), origem factual (`natal_click`), revisão Stage-01 `#716` via `stage_runs`, exclusão padrão de `production_canary` (`incluir_canarios`), intent não materializado sem vazar ciphertext, telefone compartilhado (`ambiguous_shared_phone`), divergência `provider_recipient`, variante 8/9 dígitos como candidata não confirmada | `test/campaign-engine-pure.php` + `test/campaign-engine-scenarios.php` (`S10–S16`) | **PASS** |
| **Compras 3-Estados, Opt-Out & Legado (17–24)** | Proposta 2024 × não comprou Natal 2026 (`comprou=false`, `comprou_no_ano=2026`), pedido abortado não conta como comprador, compra de outro produto (`dia-das-maes`) separada entre `natal` vs `qualquer_produto`, identidade desconhecida permanece `null` (jamais `false`), supressão/opt-out ativo excluído por `elegivel_marketing=true`, pré-`2026-08-13` reportado como `unknown`/`partial` | `test/campaign-engine-pure.php` + `test/campaign-engine-scenarios.php` (`S17–S24`) | **PASS** |
| **Deduplicação, Escala >1.000, Empates & Concorrência (25–30)** | Deduplicação ANTES do limite (`1.060` → `1.050` únicos), últimos 200 únicos, `todos=true` com aviso e cursor, varredura completa de 6 páginas com empates de timestamp (0 duplicatas, 0 perdas), inserção concorrente pós-`as_of` isolada, cursor HMAC cross-operator/tamper/filter/expiry bloqueados | `test/campaign-engine-pure.php` + `test/campaign-engine-scenarios.php` (`S25–S30`) | **PASS** |
| **Estatísticas & Degradação Graciosa (31–35, 39)** | Comparação multi-ano 2024–2026, denominador explícito em `observable_conversion`, ranking de campanhas por leads, agrupamento por cidade com aviso de esparsidade, tabela opcional ausente (`proposal_group_intents`) com `coverage_by_source: unavailable` | `test/campaign-engine-scenarios.php` (`S31–S34, S39`) | **PASS** |
| **Exportação CSV/JSON & Filesystem (36–38, 42)** | CSV UTF-8 BOM com acentuação PT-BR, neutralização OWASP de formula injection (`=`, `+`, `-`, `@`, `\t`, `\r`, espaços iniciais), streaming >1.250 linhas em chunks + SHA-256 exato, JSON estruturado, expiração (`410`), revogação (`410`), isolamento entre operadores (`403`), path traversal (`400`), checkout Git recusado, symlink recusado, janitor periódico, zero PII em manifestos e logs | `test/campaign-export-files.test.mjs` | **PASS** |
| **MCP E2E, OAuth, Golden Prompts & Preservação (40–44)** | Registro e chamada das 5 tools via `@modelcontextprotocol/client`, preservação exata das 42 tools existentes (`legacy_v012_tools_preserved_count=18` no modo base) e ocultação com flag off, desafio RFC 6750 `insufficient_scope` (`crm.campaigns.export`), preservação em `refresh_token` sem escalada, operador fora da allowlist negado, `crm.audience.export` preservado, zero side effects upstream, 10 novos Golden Prompts | `test/campaign-intelligence-mcp.test.mjs` + `test/golden-prompts-chatgpt.test.mjs` + `test/live-gateway.test.mjs` | **PASS** |

---

## 3. Benchmarks Medidos

### 3.1 Gateway Sintético — Cold vs Warm (`node scripts/bench-campaigns.mjs`)

| Ferramenta / Operação | Cold (`gateway_ms`) | Warm p50 (`ms`) | Warm p95 (`ms`) | Cache Hit (Warm) | Payload MCP (`bytes`) |
|---|---:|---:|---:|---|---:|
| `crm_campanhas_listar` (50 campanhas) | `22,11` | `8,99` | `15,11` | `true` | `4.479` |
| `crm_campanhas_contatos` (200 contatos compactos) | `14,66` | `8,60` | `16,65` | `true` | `45.715` |
| `crm_propostas_listar` (50 propostas) | `9,29` | `7,21` | `10,14` | `true` | `15.614` |
| `crm_campanhas_estatisticas` (3 anos) | `12,11` | `6,93` | `21,27` | `true` | `609` |
| `crm_campanhas_exportar_contatos` (1.500 linhas CSV streaming) | `151,56` | — (sempre `fresh`) | — | `false` | `765` (arquivo `139.960 B`) |

- Memória do processo de benchmark: RSS `259,40 MB`, Heap usado `37,92 MB`, taxa de erro `0%`, taxa de cache hit nas leituras `95,24%`.

### 3.2 Benchmark Oficial do Gateway (`npm run gateway:bench -- --calls=200 --concurrency=4`)
- `calls`: `200`, `concurrency`: `4`, `errors`: `0` (`error_rate: 0`)
- Latência total: `p50 = 27,31 ms`, `p95 = 35,42 ms`, `p99 = 38,27 ms`, `max = 40,08 ms`
- Throughput: `160,4 rps`, CPU por chamada: `7,575 ms`, RSS: `167,7 MB`, Heap: `59,2 MB`

### 3.3 Latências SQL Reais em Produção (`READ ONLY`, MySQL `8.0.46`, 525.452 contatos — Auditoria P0-A)
- Catálogo completo das 392 campanhas com contagens e anos: `586 ms`
- Últimos 250 leads de Natal 2026 (`#415/#416`): `23 ms`
- Todos os 1.206 contatos de Natal 2024 (`#293/#294`): `23 ms`
- Leads cadastrados hoje (com pré-filtro `cs.created_at`): `7 ms`
- Estatísticas multi-ano 2024–2026: `67 ms`
- Busca global por telefone em 525k linhas: `487 ms`

---

## 4. Nota de Ambiente Local (Windows)
- `test/live-gateway.test.mjs` utiliza `src/proposal-intent-journal.mjs`, que valida `resolve(realpath(path)) === resolve(path)`. Em Windows quando `TEMP` utiliza caminho curto 8.3 (`ANNAHE~1`), deve-se usar `TEMP` em caminho longo (em Linux/VPS e GitHub Actions não ocorre).
- `src/proposal-intent-journal.mjs` não foi alterado neste PR (fora do escopo).
