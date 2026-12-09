// Phase 5 — Comprehensive synthetic regression suite for isolated release
// release/meta-natal-only-isolated-20261209 (Corrections 5.1–5.6 + Section 7).
import test, {before, after} from 'node:test';
import assert from 'node:assert/strict';
import {createServer} from 'node:http';
import {randomBytes, createHash} from 'node:crypto';
import {rm, readFile, readdir} from 'node:fs/promises';
import {resolve, dirname} from 'node:path';
import {fileURLToPath} from 'node:url';
import {tmpdir} from 'node:os';
import {Client, StreamableHTTPClientTransport} from '@modelcontextprotocol/client';
import {createGateway} from '../src/live-gateway.mjs';
import {GATEWAY_SCOPE, SCOPE_AUDIENCE_EXPORT} from '../src/oauth-gateway.mjs';
import {
  buildMetaAudienceCsv,
  buildDualMetaAudiencePreview,
  verifyInclusionExclusionDisjoint,
  PURCHASE_RULE_ANY_2026,
  PURCHASE_RULE_NATAL_2026,
  AUDIENCE_MODE_NON_BUYERS,
  AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
} from '../src/meta-audience-csv.mjs';
import {validateMetaCustomerListCsv} from '../src/meta-audience-csv-validator.mjs';
import {auditLocalMetaCsv, reconcileInclusionAndExclusionCsvs} from '../src/meta-audience-csv-audit.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const KEY = randomBytes(32).toString('base64');
const REDIR = 'https://chatgpt.com/connector_platform_oauth_redirect';
const INTERNAL_TOK = 'fake-internal-crm-natal-only-000001';
const TEST_DIR = resolve(tmpdir(), 'evyd-meta-natal-isolated-' + process.pid + '-' + Date.now());

const mkCoverage = (records, over = {}) => ({
  snapshot_id: 'snapshot-natal-iso-20261209',
  as_of: '2026-12-09T10:00:00-03:00',
  target_year: 2026,
  purchase_rule: PURCHASE_RULE_ANY_2026,
  supported_purchase_rules: [PURCHASE_RULE_ANY_2026, PURCHASE_RULE_NATAL_2026],
  customers_complete: true,
  proposals_complete: true,
  purchases_2026_complete: true,
  purchases_natal_2026_complete: true,
  natal_2026_unavailable_reason: null,
  suppression_complete: true,
  marketing_permission_complete: true,
  identity_crosscheck_complete: true,
  source_counts: {
    customers: records.filter(r => r.source === 'customer').length,
    proposals: records.filter(r => r.source === 'proposal_2026').length,
  },
  ...over,
});

const mkRow = (over = {}) => ({
  source: 'customer',
  source_id: 'customer-1',
  phone: '+5548999900001',
  email: 'cliente1@example.invalid',
  name: 'Maria Exemplo',
  bought_2026: false,
  purchase_check_status: 'verified',
  bought_natal_2026: false,
  natal_purchase_check_status: 'verified',
  natal_identity_status: 'verified',
  suppressed: false,
  opt_out_suppressed: false,
  suppression_check_status: 'verified',
  marketing_allowed: true,
  exclusion_allowed: true,
  marketing_permission_status: 'verified',
  identity_status: 'verified',
  ...over,
});

test('Phase 5: Natal-only dual preview, other-product suppression, coexisting opt-out, and disjoint verification', () => {
  const records = [
    // 1. Cliente sem compra -> entra
    mkRow({source_id: 'c-no-buy', phone: '+5548991000001', email: 'c1@example.invalid'}),
    // 2. Comprador Natal 2025 -> entra
    mkRow({source_id: 'c-natal-2025', phone: '+5548991000002', email: 'c2@example.invalid'}),
    // 3. Comprador aniversario 2026 sem opt-out Natal -> entra no Natal-only, sai na regra ampla
    mkRow({source_id: 'c-bday-2026', phone: '+5548991000003', email: 'c3@example.invalid',
      bought_2026: true, bought_natal_2026: false, suppressed: false, opt_out_suppressed: false}),
    // 4. Comprador outro produto 2026 com supressao global/humana -> SAI em ambas regras
    mkRow({source_id: 'c-other-suppressed', phone: '+5548991000004', email: 'c4@example.invalid',
      bought_2026: true, bought_natal_2026: false, suppressed: true, opt_out_suppressed: true,
      marketing_allowed: false, exclusion_allowed: false}),
    // 5. Comprador Natal 2026 pagamento parcial valido (so supressao automatica purchase_completed) -> sai da inclusao, entra na exclusao
    mkRow({source_id: 'c-natal-partial', phone: '+5548991000005', email: 'c5@example.invalid',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 6. Comprador Natal 2026 sem sessao agendada -> sai da inclusao, entra na exclusao
    mkRow({source_id: 'c-natal-unsched', phone: '+5548991000006', email: 'c6@example.invalid',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 7. Comprador Natal 2026 com sessao realizada -> sai da inclusao, entra na exclusao
    mkRow({source_id: 'c-natal-done', phone: '+5548991000007', email: 'c7@example.invalid',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 8. Opt-out humano COEXISTINDO com purchase_completed -> SAI da inclusao E SAI da exclusao!
    mkRow({source_id: 'c-coexist-optout', phone: '+5548991000008', email: 'c8@example.invalid',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: true,
      marketing_allowed: false, exclusion_allowed: false}),
    // 9. Comprador Natal associado por e-mail verificado -> sai da inclusao, entra na exclusao
    mkRow({source_id: 'c-email-buyer', phone: null, email: 'link9@example.invalid',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    mkRow({source: 'proposal_2026', source_id: 'p-email-buyer', phone: '+5548991000009',
      email: 'link9@example.invalid', bought_2026: false, bought_natal_2026: false}),
    // 10. Lead sem customer_id -> entra
    mkRow({source: 'proposal_2026', source_id: 'p-lead-only', phone: '+5548991000010', email: null, name: ''}),
    // 11. Divergencia/quarentena Natal (canonical rejected commercial status) -> bloqueado individualmente
    mkRow({source_id: 'c-divergent', phone: '+5548991000011', email: 'div@example.invalid',
      bought_2026: true, bought_natal_2026: false, natal_purchase_check_status: 'unavailable',
      natal_identity_status: 'ambiguous'}),
    // 12. Identidades conflitantes -> bloqueadas
    mkRow({source_id: 'c-conf-a', phone: '+5548991000012', email: 'ca@example.invalid'}),
    mkRow({source_id: 'c-conf-b', phone: '+5548991000012', email: 'cb@example.invalid'}),
    // 13. Cadastro e proposta da mesma pessoa -> dedup exato, 1 pessoa
    mkRow({source_id: 'c-overlap', phone: '+5548991000013', email: 'ov@example.invalid'}),
    mkRow({source: 'proposal_2026', source_id: 'p-overlap', phone: '+5548991000013', email: null, name: ''}),
    // 14. Mesmos 8 digitos finais com DDD diferente -> NAO colapsados
    mkRow({source_id: 'c-ddd48', phone: '+5548988887777', email: 'd48@example.invalid'}),
    mkRow({source_id: 'c-ddd47', phone: '+5547988887777', email: 'd47@example.invalid'}),
  ];

  const dual = buildDualMetaAudiencePreview({records, coverage: mkCoverage(records)});
  assert.equal(dual.disjoint.disjoint_verified, true);
  assert.equal(dual.disjoint.intersection_count, 0);
  assert.equal(dual.disjoint.same_snapshot_id, true);

  // Inclusion: c-no-buy, c-natal-2025, c-bday-2026, p-lead-only, c-overlap, c-ddd48, c-ddd47 = 7
  assert.equal(dual.natal_only_2026.counts.eligible_people, 7);
  assert.equal(dual.natal_only_2026.counts.other_2026_product_buyers_reeligible, 1);
  assert.equal(dual.natal_only_2026.counts.excluded_suppressed, 1); // c-other-suppressed
  assert.equal(dual.natal_only_2026.counts.excluded_ambiguous_or_unknown, 1); // c-divergent
  assert.equal(dual.natal_only_2026.counts.excluded_conflicting_customer_ids, 1);
  assert.ok(dual.natal_only_2026.csv.includes('5548991000003'));
  assert.ok(!dual.natal_only_2026.csv.includes('5548991000004'));
  assert.ok(!dual.natal_only_2026.csv.includes('5548991000008'));
  assert.ok(!dual.natal_only_2026.csv.includes('5548991000011'));

  // Exclusion: c-natal-partial (005), c-natal-unsched (006), c-natal-done (007), p-email-buyer (009) = 4
  // c-coexist-optout (008) MUST be excluded because human opt-out coexists with purchase_completed!
  assert.equal(dual.natal_buyers_exclusion.counts.eligible_people, 4);
  assert.equal(dual.natal_buyers_exclusion.counts.excluded_suppressed, 1);
  assert.ok(!dual.natal_buyers_exclusion.csv.includes('5548991000008'));

  // Offline file reconciliation passes for disjoint CSVs
  const rec = reconcileInclusionAndExclusionCsvs(
    dual.natal_only_2026.csv,
    dual.natal_buyers_exclusion.csv,
    {minInclusionRows: 1, minExclusionRows: 1}
  );
  assert.equal(rec.disjoint_verified, true);
  assert.equal(rec.intersection_count, 0);
});

test('Phase 5: Different snapshots & phone intersection between inclusion and exclusion fail closed', () => {
  const snap1Rows = [
    mkRow({source_id: 'c1', phone: '+5548993000001', email: 'c1-snap@example.invalid', bought_2026: false, bought_natal_2026: false}),
    mkRow({source_id: 'c2', phone: '+5548993000002', email: 'c2-snap@example.invalid', bought_2026: true, bought_natal_2026: true}),
  ];
  // In snapshot 2, c1 bought Natal! If someone mixes snap1 inclusion with snap2 exclusion, c1 overlaps!
  const snap2Rows = [
    mkRow({source_id: 'c1', phone: '+5548993000001', email: 'c1-snap@example.invalid', bought_2026: true, bought_natal_2026: true}),
    mkRow({source_id: 'c2', phone: '+5548993000002', email: 'c2-snap@example.invalid', bought_2026: true, bought_natal_2026: true}),
  ];
  const incSnap1 = buildMetaAudienceCsv({
    records: snap1Rows,
    coverage: mkCoverage(snap1Rows, {snapshot_id: 'snapshot-one-20261209'}),
    purchaseRule: PURCHASE_RULE_NATAL_2026,
    audienceMode: AUDIENCE_MODE_NON_BUYERS,
  });
  const excSnap2 = buildMetaAudienceCsv({
    records: snap2Rows,
    coverage: mkCoverage(snap2Rows, {snapshot_id: 'snapshot-two-20261209'}),
    purchaseRule: PURCHASE_RULE_NATAL_2026,
    audienceMode: AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
  });
  assert.throws(
    () => verifyInclusionExclusionDisjoint(incSnap1, excSnap2),
    /EXPORT_BLOCKED_INCLUSION_EXCLUSION_INTERSECTION/
  );
  assert.throws(
    () => reconcileInclusionAndExclusionCsvs(incSnap1.csv, excSnap2.csv, {minInclusionRows: 1, minExclusionRows: 1}),
    /META_CSV_AUDIT_INCLUSION_EXCLUSION_INTERSECTION/
  );

  // Even when disjoint, different snapshot IDs must report same_snapshot_id = false (never lie!)
  const excSnap2Clean = buildMetaAudienceCsv({
    records: snap1Rows,
    coverage: mkCoverage(snap1Rows, {snapshot_id: 'snapshot-two-clean-20261209'}),
    purchaseRule: PURCHASE_RULE_NATAL_2026,
    audienceMode: AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
  });
  const check = verifyInclusionExclusionDisjoint(incSnap1, excSnap2Clean);
  assert.equal(check.disjoint_verified, true);
  assert.equal(check.same_snapshot_id, false);
});

test('Phase 5: PHP adapter contract checks (canonical authority, real coverage, on-demand isolation, suppression sources)', async () => {
  const phpSource = await readFile(resolve(ROOT, 'scripts/crm-meta-audience-read.php'), 'utf8');
  assert.match(phpSource, /\$includeNatalOnly\s*=\s*!empty\(\$payload\['include_natal_only'\]\)/);
  assert.match(phpSource, /natal_valid_orders_query_unavailable/);
  assert.match(phpSource, /natal_2026_enrichment_failed/);
  assert.match(phpSource, /'purchases_natal_2026_complete'\s*=>\s*\$natalCoverageComplete/);
  assert.match(phpSource, /order_purchase_projector/);
  assert.match(phpSource, /natal_purchase_reconciliation/);
  assert.doesNotMatch(phpSource, /&&\s*!\$canonicalNatalQueryUsed/);
});

// End-to-end MCP Gateway tests:
// - legacy rule unaffected when Natal-only coverage fails or canonical query absent
// - coordinated inclusion+exclusion export from same preview snapshot
// - buyer appearing between preview & export blocked
// - cross-rule & cross-mode blocked
// - missing OAuth scope blocked (403)
// - expired snapshot (past 5m TTL) blocked
let crm, crmUrl;
const R = ['extension:bootstrap', 'extension:customer-read'];
const OPS = {
  'fake-op7-read': {id: 7, ab: R},
  'fake-op7-export': {id: 7, ab: [...R, 'extension:proposal-read']},
};
const env1 = data => JSON.stringify({schema_version: '1.0', generated_at: new Date().toISOString(), data});

before(async () => {
  crm = createServer((req, res) => {
    const u = new URL(req.url, 'http://localhost');
    const tok = (req.headers.authorization || '').replace(/^Bearer /, '');
    const send = (status, body) => {
      res.writeHead(status, {'Content-Type': 'application/json'});
      res.end(body);
    };
    if (u.pathname === '/api/v1/extension/bootstrap') {
      const op = OPS[tok];
      if (!op) return send(401, JSON.stringify({message: 'Unauthenticated.'}));
      return send(200, env1({
        operator: {id: op.id, name: 'Operador Teste'},
        server: {timezone: 'America/Sao_Paulo', api_version: '1.0', minimum_extension_version: '1.0.0'},
        features: {proposals: {enabled: true}, natal_2026: {enabled: true, reference_year: 2026}},
        token: {abilities: op.ab, expires_at: '2099-01-01T00:00:00Z'},
      }));
    }
    send(404, JSON.stringify({error: 'not_found'}));
  });
  await new Promise(r => crm.listen(0, '127.0.0.1', r));
  crmUrl = 'http://127.0.0.1:' + crm.address().port;
});

after(async () => {
  await new Promise(r => crm.close(r));
  await rm(TEST_DIR, {recursive: true, force: true}).catch(() => {});
});

function buildGatewaySnapshot({eligibleCount = 105, natalComplete = true, includeNatalFields = true, snapId = 'snapshot-gw-iso-20261209'} = {}) {
  const records = [
    mkRow({source_id: 'c-bday', phone: '+5548992000001', email: 'bday@example.invalid', bought_2026: true, bought_natal_2026: false}),
    mkRow({source_id: 'c-nb1', phone: '+5548992000002', email: 'nb1@example.invalid', bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false, marketing_allowed: false, exclusion_allowed: true}),
    mkRow({source_id: 'c-nb2', phone: '+5548992000003', email: 'nb2@example.invalid', bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false, marketing_allowed: false, exclusion_allowed: true}),
  ];
  for (let i = 1; i <= eligibleCount; i++) {
    const isCust = i <= 60;
    records.push(mkRow({
      source: isCust ? 'customer' : 'proposal_2026',
      source_id: (isCust ? 'cust-' : 'prop-') + i,
      phone: '+55489' + String(20000000 + i),
      email: isCust ? `el${i}@example.invalid` : null,
      name: isCust ? `Pessoa ${i}` : '',
      bought_2026: false,
      bought_natal_2026: false,
    }));
  }
  if (!includeNatalFields) {
    for (const r of records) {
      delete r.bought_natal_2026;
      delete r.natal_purchase_check_status;
      delete r.natal_identity_status;
      delete r.opt_out_suppressed;
      delete r.exclusion_allowed;
    }
  }
  const cov = mkCoverage(records, {
    snapshot_id: snapId,
    supported_purchase_rules: natalComplete ? [PURCHASE_RULE_ANY_2026, PURCHASE_RULE_NATAL_2026] : [PURCHASE_RULE_ANY_2026],
    purchases_natal_2026_complete: natalComplete,
    natal_2026_unavailable_reason: natalComplete ? null : 'natal_valid_orders_query_unavailable',
  });
  return {source: 'CRM_META_AUDIENCE_READ_ONLY', snapshot_id: cov.snapshot_id, as_of: cov.as_of, coverage: cov, records};
}

function makeTestGw(legacyReader) {
  return createGateway({
    EVYD_PUBLIC_URL: 'http://localhost',
    CRM_BASE_URL: crmUrl,
    EVYD_GATEWAY_KEY: KEY,
    EVYD_ALLOWED_OPERATOR_IDS: '7',
    EVYD_AUDIENCE_ALLOWED_OPERATOR_IDS: '7',
    EVYD_ENABLE_OPERATOR_FULL_CRM: '1',
    EVYD_META_AUDIENCE_ENABLED: '1',
    EVYD_AUDIENCE_EXPORT_ENABLED: '1',
    EVYD_INTERNAL_READ_TOKEN: INTERNAL_TOK,
    META_PRIVATE_CSV_DIR: TEST_DIR,
    CRM_REQUEST_TIMEOUT_MS: '400',
  }, {legacyReader});
}

async function connectClient(gw, opToken, scopes = [GATEWAY_SCOPE, SCOPE_AUDIENCE_EXPORT]) {
  const call = (path, init) => gw.handle(new Request(new URL(path, 'http://localhost'), init), {ip: '10.0.0.1', host: 'localhost'});
  const form = o => ({method: 'POST', headers: {'content-type': 'application/x-www-form-urlencoded'}, body: new URLSearchParams(o).toString()});
  const reg = await call('/register', {
    method: 'POST', headers: {'content-type': 'application/json'},
    body: JSON.stringify({redirect_uris: [REDIR], token_endpoint_auth_method: 'none', client_name: 'ChatGPT'}),
  });
  const {client_id} = await reg.json();
  const verifier = randomBytes(32).toString('base64url');
  const challenge = createHash('sha256').update(verifier).digest('base64url');
  const pg = await call('/authorize?' + new URLSearchParams({
    response_type: 'code', client_id, redirect_uri: REDIR,
    code_challenge: challenge, code_challenge_method: 'S256',
    state: 'st-iso', resource: 'http://localhost/mcp', scope: scopes.join(' '),
  }));
  const txn = /name="txn" value="([^"]+)"/.exec(await pg.text())[1];
  const post = await call('/authorize', form({txn, crm_token: opToken, action: 'approve'}));
  const code = new URL(post.headers.get('location')).searchParams.get('code');
  const t = await call('/token', form({
    grant_type: 'authorization_code', code, redirect_uri: REDIR,
    client_id, code_verifier: verifier, resource: 'http://localhost/mcp',
  }));
  const {access_token} = await t.json();
  const client = new Client({name: 'test-iso', version: '1.0.0'});
  const transport = new StreamableHTTPClientTransport(new URL('http://localhost/mcp'), {
    requestInit: {headers: {Authorization: `Bearer ${access_token}`}},
    fetch: (url, init) => gw.handle(new Request(url, init), {ip: '10.0.0.1', host: 'localhost'}),
  });
  await client.connect(transport);
  return client;
}

test('Phase 5 MCP: Natal-only failure does NOT break legacy rule; legacy does not query Natal-only by default', async () => {
  const calls = [];
  const gw = makeTestGw({
    metaAudienceRead: async (opts) => {
      calls.push(opts);
      return buildGatewaySnapshot({natalComplete: false, includeNatalFields: false});
    },
  });
  const client = await connectClient(gw, 'fake-op7-export');

  // 1. Default legacy call passes include_natal_only: false and SUCCEEDS!
  const legacy = await client.callTool({name: 'crm_meta_publico_natal_previa', arguments: {}});
  assert.equal(legacy.isError, undefined);
  assert.equal(legacy.structuredContent.purchase_rule, PURCHASE_RULE_ANY_2026);
  assert.equal(legacy.structuredContent.counts.eligible_people, 105);
  assert.equal(calls[0].include_natal_only, false);

  // 2. Legacy call with incluir_comparativo_duplo=true still SUCCEEDS even if Natal-only unavailable!
  const legacyDualFail = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_ANY_2026, incluir_comparativo_duplo: true},
  });
  assert.equal(legacyDualFail.isError, undefined);
  assert.equal(legacyDualFail.structuredContent.comparativo_regras, null);
  assert.equal(legacyDualFail.structuredContent.natal_only_unavailable_reason, 'natal_valid_orders_query_unavailable');

  // 3. Explicit Natal-only preview fails closed when canonical query unavailable!
  const natalBlocked = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_NATAL_2026},
  });
  assert.equal(natalBlocked.isError, true);
  assert.equal(JSON.parse(natalBlocked.content[0].text).error, 'crm_meta_audience_natal_only_coverage_unavailable');

  await client.close();
});

test('Phase 5 MCP: Coordinated inclusion + exclusion export, buyer drift block, cross-rule/mode block, OAuth 403, and 5m expiry', async () => {
  let mutateBuyer = false;
  let readSeq = 0;
  const gw = makeTestGw({
    metaAudienceRead: async () => {
      readSeq++;
      const snap = buildGatewaySnapshot({snapId: 'snapshot-gw-coord-20261209-' + readSeq});
      if (mutateBuyer) snap.records[3].bought_natal_2026 = true;
      return snap;
    },
  });

  // OAuth scope missing -> 403 challenge on Natal-only export!
  const readOnlyClient = await connectClient(gw, 'fake-op7-read', [GATEWAY_SCOPE]);
  await assert.rejects(
    async () => readOnlyClient.callTool({
      name: 'crm_meta_publico_natal_exportar',
      arguments: {
        confirmado_pelo_operador: true,
        snapshot_id: 'snapshot-gw-coord-20261209-1',
        regra_compra: PURCHASE_RULE_NATAL_2026,
      },
    }),
    err => /403|insufficient.scope|Audience export/i.test(String(err))
  );
  await readOnlyClient.close();

  const client = await connectClient(gw, 'fake-op7-export');

  // 1. Single Natal-only preview caches BOTH nao_compradores and exclusao_compradores_natal under SAME snapshot_id!
  const prev = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(prev.isError, undefined);
  assert.equal(prev.structuredContent.coordinated_companion_cached, true);
  assert.equal(prev.structuredContent.counts.eligible_people, 106); // 105 + 1 bday
  assert.equal(prev.structuredContent.comparativo_regras.inclusion_exclusion_phone_intersection, 0);
  const sid = prev.structuredContent.snapshot_id;

  // Cross-rule export attempt -> BLOCKED
  const badRule = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: sid, regra_compra: PURCHASE_RULE_ANY_2026},
  });
  assert.equal(badRule.isError, true);
  assert.equal(JSON.parse(badRule.content[0].text).error, 'crm_meta_audience_snapshot_missing_or_expired');

  // Cross-mode with broad rule -> BLOCKED
  const badMode = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {
      confirmado_pelo_operador: true, snapshot_id: sid,
      regra_compra: PURCHASE_RULE_ANY_2026, modo_publico: 'exclusao_compradores_natal',
    },
  });
  assert.equal(badMode.isError, true);
  assert.equal(JSON.parse(badMode.content[0].text).error, 'crm_meta_audience_exclusion_requires_natal_rule');

  // 2. Export inclusion, then export companion exclusion using the SAME preview snapshot_id!
  const expInc = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: sid, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(expInc.isError, undefined);
  assert.equal(expInc.structuredContent.rows, 106);
  assert.equal(expInc.structuredContent.reconciliation.disjoint_verified, true);
  assert.equal(expInc.structuredContent.reconciliation.inclusion_exclusion_phone_intersection, 0);

  const expExc = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: sid, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'exclusao_compradores_natal'},
  });
  assert.equal(expExc.isError, undefined);
  assert.equal(expExc.structuredContent.rows, 2);
  assert.equal(expExc.structuredContent.reconciliation.disjoint_verified, true);

  // Offline audit of both saved files proves zero overlap!
  const incCsv = await readFile(resolve(TEST_DIR, `meta-audience-natal2026-${expInc.structuredContent.arquivo_id}.csv`), 'utf8');
  const excCsv = await readFile(resolve(TEST_DIR, `meta-audience-natal2026-${expExc.structuredContent.arquivo_id}.csv`), 'utf8');
  const offlineRec = reconcileInclusionAndExclusionCsvs(incCsv, excCsv);
  assert.equal(offlineRec.status, 'PASS');
  assert.equal(offlineRec.intersection_count, 0);

  // 3. New buyer appearing between preview and export -> BLOCKED
  const prevDrift = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_NATAL_2026},
  });
  mutateBuyer = true;
  const blockedDrift = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: prevDrift.structuredContent.snapshot_id, regra_compra: PURCHASE_RULE_NATAL_2026},
  });
  assert.equal(blockedDrift.isError, true);
  assert.equal(JSON.parse(blockedDrift.content[0].text).error, 'crm_meta_audience_snapshot_changed_review_again');
  mutateBuyer = false;

  // 4. Expired snapshot (past 5-minute TTL) -> BLOCKED
  const prevExp = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_NATAL_2026},
  });
  const realDateNow = Date.now;
  try {
    Date.now = () => realDateNow() + (6 * 60 * 1000);
    const blockedExpired = await client.callTool({
      name: 'crm_meta_publico_natal_exportar',
      arguments: {confirmado_pelo_operador: true, snapshot_id: prevExp.structuredContent.snapshot_id, regra_compra: PURCHASE_RULE_NATAL_2026},
    });
    assert.equal(blockedExpired.isError, true);
    assert.equal(JSON.parse(blockedExpired.content[0].text).error, 'crm_meta_audience_snapshot_missing_or_expired');
  } finally {
    Date.now = realDateNow;
  }

  await client.close();
});

test('Phase 6 (3A, 3B, 3D): Companion drift invalidates coordinated session, suppression reasons breakdown, and release identity exposed', async () => {
  // 3B: Non-buyer suppression breakdown by reason (cancelled buyer with stale purchase_completed, opt_out, manual, other)
  const reasonRecords = [
    mkRow({source_id: 'c-ok', phone: '+5548994000001', email: 'ok@example.invalid'}),
    mkRow({source_id: 'c-stale-pc', phone: '+5548994000002', email: 'stale@example.invalid',
      bought_2026: false, bought_natal_2026: false, suppressed: true, opt_out_suppressed: false,
      suppression_reasons: ['purchase_completed_auto'], marketing_allowed: false}),
    mkRow({source_id: 'c-optout', phone: '+5548994000003', email: 'opt@example.invalid',
      suppressed: true, opt_out_suppressed: true, suppression_reasons: ['opt_out'], marketing_allowed: false}),
    mkRow({source_id: 'c-manual', phone: '+5548994000004', email: 'man@example.invalid',
      suppressed: true, opt_out_suppressed: true, suppression_reasons: ['manual'], marketing_allowed: false}),
    mkRow({source_id: 'c-other-sup', phone: '+5548994000005', email: 'oth@example.invalid',
      suppressed: true, opt_out_suppressed: true, suppression_reasons: [], marketing_allowed: false}),
  ];
  const dualReasons = buildDualMetaAudiencePreview({records: reasonRecords, coverage: mkCoverage(reasonRecords)});
  assert.equal(dualReasons.natal_only_2026.counts.excluded_suppressed, 4);
  assert.deepEqual(dualReasons.natal_only_2026.counts.excluded_suppressed_by_reason, {
    purchase_completed_auto: 1,
    opt_out: 1,
    manual: 1,
    other: 1,
  });
  assert.deepEqual(dualReasons.comparison.suppressions_excluded_by_reason_natal_only, {
    purchase_completed_auto: 1,
    opt_out: 1,
    manual: 1,
    other: 1,
  });

  // 3A + 3D: Companion population drift between preview and export MUST fail closed & invalidate both keys!
  let mutateCompanionOnly = false;
  let seq = 0;
  const gw = makeTestGw({
    metaAudienceRead: async () => {
      seq++;
      const snap = buildGatewaySnapshot({snapId: 'snapshot-p6-coord-20261209-' + seq});
      if (mutateCompanionOnly) {
        // Opt-out buyer #1 (records[1]): inclusion CSV is UNCHANGED, ONLY companion exclusion CSV changes!
        snap.records[1].opt_out_suppressed = true;
        snap.records[1].exclusion_allowed = false;
      }
      return snap;
    },
  });
  const client = await connectClient(gw, 'fake-op7-export');

  // 3D: crm_capacidades exposes sanitized meta_audience_release with file SHA-256 prefixes (zero paths!)
  const cap = await client.callTool({name: 'crm_capacidades', arguments: {}});
  assert.equal(cap.structuredContent.meta_audience_release.release_tag, 'meta-natal-only-isolated-20261209-v2');
  assert.equal(cap.structuredContent.meta_audience_release.coordinated_revalidation_strict, true);
  assert.equal(cap.structuredContent.meta_audience_release.suppression_reason_breakdown, true);
  assert.match(cap.structuredContent.meta_audience_release.file_integrity_sha256_prefix.meta_audience_csv_mjs, /^[0-9a-f]{12}$/);
  assert.match(cap.structuredContent.meta_audience_release.file_integrity_sha256_prefix.crm_meta_audience_read_php, /^[0-9a-f]{12}$/);

  const prev = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(prev.isError, undefined);
  assert.equal(prev.structuredContent.release_identity.release_tag, 'meta-natal-only-isolated-20261209-v2');
  const sid = prev.structuredContent.snapshot_id;

  // Now mutate ONLY the companion exclusion population; inclusion export MUST FAIL CLOSED!
  mutateCompanionOnly = true;
  const blockedComp = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: sid, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(blockedComp.isError, true);
  assert.equal(JSON.parse(blockedComp.content[0].text).error, 'crm_meta_audience_coordinated_companion_changed_review_again');

  // Companion cache key MUST also have been invalidated!
  const blockedCompKey = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: sid, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'exclusao_compradores_natal'},
  });
  assert.equal(blockedCompKey.isError, true);
  assert.equal(JSON.parse(blockedCompKey.content[0].text).error, 'crm_meta_audience_snapshot_missing_or_expired');

  // Fresh preview after drift succeeds and records revalidated_at + disjoint_alone_not_full_eligibility_proof=true
  const prevFresh = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  const expOk = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {confirmado_pelo_operador: true, snapshot_id: prevFresh.structuredContent.snapshot_id, regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(expOk.isError, undefined);
  assert.equal(typeof expOk.structuredContent.reconciliation.revalidated_at, 'string');
  assert.equal(expOk.structuredContent.reconciliation.disjoint_alone_not_full_eligibility_proof, true);
  assert.equal(expOk.structuredContent.release_identity.release_tag, 'meta-natal-only-isolated-20261209-v2');

  await client.close();
});
