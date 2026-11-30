# Evydência CRM MCP — Universal Campaign Intelligence V1: Release & Rollback Runbook

**Data:** 2026-11-30  
**Branch:** `feat/mcp-universal-campaign-intelligence`  
**Base LIVE reconciliada:** `9f08c16b68a920639d4144682923a302fb4706e4` (`origin/codex/24-natal-proposal-reconciliation`, PR #32)  
**Status atual:** **PRONTO PARA REVISÃO (Draft PR) — NÃO IMPLANTADO EM PRODUÇÃO**

> [!CAUTION]
> Este runbook documenta o procedimento seguro de rollout futuro após revisão e aprovação do PR. **Nenhum deploy, reinício de serviço ou alteração na VPS foi executado durante esta implementação.**

---

## 1. Reconciliação de Branches e Hotfixes Paralelos Antes do Rollout

Antes de promover esta branch para produção (`/opt/evydencia-mcp/app`), reconciliar conscientemente os dois trabalhos paralelos observados na auditoria P0-A:

1. **Hotfix local não commitado na VPS (`crm_pdv_contexto` + `scripts/crm-pdv-fast-worker.php`):**
   - Existe uma alteração local no working tree de `/opt/evydencia-mcp/app` fora do Git.
   - **Ação obrigatória antes de qualquer `git pull`/deploy:** fazer backup/patch ou commitar o hotfix PDV em branch dedicada para não sobrescrevê-lo nem perdê-lo.
2. **PR #30 (`origin/codex/29-campaign-forensic-tools-prep`):**
   - Draft PR paralelo focado em rotas HTTP CRM #470 / SmartVoice sob flag separada `EVYD_CAMPAIGN_AUDIT_TOOLS_ENABLED=0`.
   - As 5 ferramentas de Universal Campaign Intelligence V1 usam nomes e flags totalmente independentes (`EVYD_CAMPAIGN_INTELLIGENCE_ENABLED`, `EVYD_CAMPAIGN_EXPORT_ENABLED`) — sem conflito de nomes ou escopos.
3. **Branch `main` desatualizada (`f34680f9`):**
   - Produção LIVE está 402 commits à frente de `main` (via `codex/24-natal-proposal-reconciliation`). Este PR parte diretamente do SHA LIVE (`9f08c16b`) e deve ser revisado/reconciliado com a linha de produção antes de qualquer atualização de `main`.

---

## 2. Pré-Requisitos de Infraestrutura (VPS MCP)

Nenhum serviço compartilhado (CRM Laravel, MySQL, PrintServer, Z-API, Gameplay) precisa ser alterado ou reiniciado. **Nenhuma migration de banco é necessária.**

### 2.1 Provisionamento do Diretório Privado de Exportação (apenas se habilitar Tool E)
Criar diretório dedicado **fora** do checkout Git (`/opt/evydencia-mcp/app`), pertencente exclusivamente ao usuário do serviço `evydencia-mcp` com permissão `0700`:

```bash
sudo install -d -m 0700 -o evydencia-mcp -g evydencia-mcp /var/lib/evydencia-mcp/campaign-exports
```

> O gateway recusa iniciar exportações se `EVYD_CAMPAIGN_EXPORT_DIR` estiver dentro do checkout Git, for relativo, for symlink ou tiver permissões de grupo/outros (`mode & 0o077 !== 0`).

### 2.2 Variáveis de Ambiente (Rollout Gradual em 2 Estágios)

**Estágio 1 — Somente Leitura (Tools A–D, sem exportação de arquivos):**
```ini
EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1
EVYD_CAMPAIGN_EXPORT_ENABLED=0
```

**Estágio 2 — Habilitar Exportação Privada + Escopo OAuth Opt-In (Tool E + `/exports/campaigns/:id`):**
```ini
EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1
EVYD_CAMPAIGN_EXPORT_ENABLED=1
EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS=2
EVYD_CAMPAIGN_EXPORT_DIR=/var/lib/evydencia-mcp/campaign-exports
EVYD_CAMPAIGN_EXPORT_TTL_S=3600
```

> Nunca adicionar variáveis proibidas (`CRM_READ_TOKEN`, `CRM_TOKEN`, `CRM_WRITE_TOKEN`, etc.). `EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS` deve ser estritamente um subconjunto de `EVYD_ALLOWED_OPERATOR_IDS`.

---

## 3. Procedimento Oficial de Implantação (Quando Autorizado)

1. **Snapshot pré-deploy:**
   - Registrar SHA atual e copiar snapshot do `/opt/evydencia-mcp/app` + `.env` (sem logar segredos).
   - Preservar patch do hotfix local `crm_pdv_contexto` caso ainda não tenha sido integrado.
2. **Deploy exclusivo do serviço MCP:**
   - Atualizar código, executar `npm ci --omit=dev --ignore-scripts` e validar sintaxe (`php -l scripts/crm-forensic-bridge.php scripts/lib/campaigns/*.php` e `npm run check`).
   - Habilitar inicialmente **Estágio 1** (`EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1`, `EVYD_CAMPAIGN_EXPORT_ENABLED=0`).
   - Reiniciar **apenas** a unidade systemd do gateway MCP.
3. **Smoke pós-release (Estágio 1 — somente leitura):**
   - `GET /healthz`: confirmar `ok: true`, `campaign_intelligence_enabled: true`, zero paths/PII no payload.
   - `crm_capacidades`: confirmar `campaign_intelligence_enabled: true`, `legacy_v012_tools_preserved_count` inalterado, todas as 42 ferramentas existentes ativas + 4 novas tools (`crm_campanhas_listar`, `crm_campanhas_contatos`, `crm_propostas_listar`, `crm_campanhas_estatisticas`).
   - Testar no ChatGPT com os Golden Prompts de leitura (sem disparar mensagens):
     - *"Liste todas as campanhas cadastradas."*
     - *"Quais campanhas de proposta de Natal 2024 existem?"*
     - *"Quais leads entraram hoje?"*
     - *"Quem recebeu proposta em 2024 e não comprou em 2026?"*
     - *"Compare as propostas dos últimos 3 anos."*
4. **Ativação do Estágio 2 (Exportação Privada + Homologação ChatGPT):**
   - Habilitar `EVYD_CAMPAIGN_EXPORT_ENABLED=1`, `EVYD_CAMPAIGN_EXPORT_DIR` e `EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS`.
   - Reiniciar gateway MCP e validar `/healthz` (`campaign_export_retention_janitor_enabled: true`).
   - Validar que `/.well-known/oauth-authorization-server` anuncia `crm.campaigns.export` sem afetar `crm.audience.export`.
   - **Checklist de Homologação de Download no ChatGPT:**
     - [ ] Chamar `crm_campanhas_exportar_contatos` com sessão antiga (`crm.read` apenas) → confirmar desafio OAuth incremental `insufficient_scope` solicitando `crm.campaigns.export`.
     - [ ] Reconectar/consentir explicitamente com `crm.campaigns.export` e verificar em `crm_capacidades`: `campaigns_export_scope_granted: true`, `campaigns_export_tool_enabled: true`, nenhum escopo comercial adicional concedido indevidamente.
     - [ ] Executar exportação CSV sintética/pequena e testar se o cliente ChatGPT efetua download autenticado em `download_url` (ou se requer uso via navegador/CLI autenticado do gestor).
     - [ ] Somente após comprovação prática real no ChatGPT, atualizar o flag documental `download_homologated_in_chatgpt` em revisão futura.
     - [ ] Confirmar que `POST /exports/campaigns/:exportId/revoke` invalida imediatamente o arquivo (`HTTP 410`) e que nenhum log contém nomes, telefones, tokens ou paths absolutos.

---

## 4. Procedimento de Rollback Imediato

### Rollback Instantâneo por Feature Flag (< 10 segundos, sem reverter código)
Definir no `.env` do serviço MCP e reiniciar o gateway:
```ini
EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=0
EVYD_CAMPAIGN_EXPORT_ENABLED=0
```
- Oculta imediatamente as 5 novas ferramentas e desativa `/exports/campaigns/*`.
- Restaura exatamente o catálogo original de 42 ferramentas LIVE e `scopes_supported` sem `crm.campaigns.export`.
- Limpar quaisquer arquivos temporários remanescentes em `/var/lib/evydencia-mcp/campaign-exports` (`rm -f /var/lib/evydencia-mcp/campaign-exports/campaign-export-*`).

### Rollback Completo de Código
- Restaurar o snapshot pré-deploy do checkout `/opt/evydencia-mcp/app` (SHA `9f08c16b68a920639d4144682923a302fb4706e4` + hotfix PDV preservado) e reiniciar apenas o serviço MCP.
- Como não houve migrations nem alterações no CRM Laravel, o rollback é 100% stateless e reversível.
