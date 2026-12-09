// Phase 4 — Mandatory 15-scenario synthetic test suite for ANY_VALID_NATAL_PURCHASE_2026,
// dual preview on consistent snapshot, complementary buyers exclusion list,
// MCP schema/gateway/expiry/revalidation/OAuth scopes, and PHP adapter contracts.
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
  assertMetaAudienceUploadReady,
  PURCHASE_RULE_ANY_2026,
  PURCHASE_RULE_NATAL_2026,
  AUDIENCE_MODE_NON_BUYERS,
  AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
} from '../src/meta-audience-csv.mjs';
import {validateMetaCustomerListCsv} from '../src/meta-audience-csv-validator.mjs';
import {auditLocalMetaCsv} from '../src/meta-audience-csv-audit.mjs';

const ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const KEY = randomBytes(32).toString('base64');
const REDIR = 'https://chatgpt.com/connector_platform_oauth_redirect';
const INTERNAL_TOK = 'fake-internal-crm-natal-only-000001';
const TEST_DIR = resolve(tmpdir(), 'evyd-meta-natal-only-synth-' + process.pid + '-' + Date.now());

const mkCoverage = (records, over = {}) => ({
  snapshot_id: 'snapshot-natal-only-20261209',
  as_of: '2026-12-09T02:00:00-03:00',
  target_year: 2026,
  purchase_rule: PURCHASE_RULE_ANY_2026,
  supported_purchase_rules: [PURCHASE_RULE_ANY_2026, PURCHASE_RULE_NATAL_2026],
  customers_complete: true,
  proposals_complete: true,
  purchases_2026_complete: true,
  purchases_natal_2026_complete: true,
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

test('Scenarios 1–13: ANY_VALID_NATAL_PURCHASE_2026 dual preview & complementary exclusion', () => {
  const records = [
    // 1. Cliente sem compra Natal 2026 -> ENTRA
    mkRow({source_id: 'c-no-buy', phone: '+5548991000001', email: 'c1@example.invalid', name: 'Ana Sem Compra'}),
    // 2. Comprador Natal 2025 (nao comprou em 2026) -> ENTRA
    mkRow({source_id: 'c-natal-2025', phone: '+5548991000002', email: 'c2@example.invalid', name: 'Bia Natal25',
      bought_2026: false, bought_natal_2026: false}),
    // 3. Comprador de aniversario em 2026 -> ENTRA no Natal-only, SAI na regra ampla
    mkRow({source_id: 'c-bday-2026', phone: '+5548991000003', email: 'c3@example.invalid', name: 'Carla Aniversario',
      bought_2026: true, bought_natal_2026: false}),
    // 4. Comprador de outro produto (gestante) em 2026 -> ENTRA no Natal-only, SAI na regra ampla
    mkRow({source_id: 'c-other-2026', phone: '+5548991000004', email: 'c4@example.invalid', name: 'Duda Gestante',
      bought_2026: true, bought_natal_2026: false}),
    // 5. Comprador Natal 2026 com pagamento parcial valido -> SAI (entra na exclusao de compradores)
    mkRow({source_id: 'c-natal-partial', phone: '+5548991000005', email: 'c5@example.invalid', name: 'Eva Parcial',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 6. Comprador Natal 2026 sem sessao agendada -> SAI (entra na exclusao de compradores)
    mkRow({source_id: 'c-natal-unsched', phone: '+5548991000006', email: 'c6@example.invalid', name: 'Fabi Sem Agenda',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 7. Comprador Natal 2026 com sessao realizada -> SAI (entra na exclusao de compradores)
    mkRow({source_id: 'c-natal-done', phone: '+5548991000007', email: 'c7@example.invalid', name: 'Gabi Realizada',
      bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false,
      marketing_allowed: false, exclusion_allowed: true}),
    // 8. Pedido Natal cancelado/estornado (regra canonica: nao e compra valida) -> ENTRA
    mkRow({source_id: 'c-natal-cancelled', phone: '+5548991000008', email: 'c8@example.invalid', name: 'Helena Cancelado',
      bought_2026: false, bought_natal_2026: false}),
    // 9. Comprador Natal associado por e-mail verificado (cliente sem telefone + proposta com telefone) -> SAI
    mkRow({source_id: 'c-natal-email-only', phone: null, email: 'comprador9@example.invalid', name: 'Iara Email',
      bought_2026: true, bought_natal_2026: true}),
    mkRow({source: 'proposal_2026', source_id: 'p-linked-buyer', phone: '+5548991000009',
      email: 'comprador9@example.invalid', name: '', bought_2026: false, bought_natal_2026: false}),
    // 10. Lead Natal 2026 sem customer_id (apenas proposal_2026) -> ENTRA
    mkRow({source: 'proposal_2026', source_id: 'p-lead-only', phone: '+5548991000010',
      email: null, name: '', bought_2026: false, bought_natal_2026: false}),
    // 11. Pessoa com supressao / opt-out humano -> SAI (inclusive da exclusao de compradores!)
    mkRow({source_id: 'c-optout-lead', phone: '+5548991000011', email: 'optout11@example.invalid',
      suppressed: true, opt_out_suppressed: true, marketing_allowed: false, exclusion_allowed: false}),
    mkRow({source_id: 'c-optout-buyer', phone: '+5548991000018', email: 'optoutbuyer@example.invalid',
      bought_2026: true, bought_natal_2026: true,
      suppressed: true, opt_out_suppressed: true, marketing_allowed: false, exclusion_allowed: false}),
    // 12. Identidades conflitantes (dois customer_ids no mesmo telefone) -> BLOQUEADAS
    mkRow({source_id: 'c-conflict-a', phone: '+5548991000012', email: 'ca@example.invalid'}),
    mkRow({source_id: 'c-conflict-b', phone: '+5548991000012', email: 'cb@example.invalid'}),
    // 13a. Cadastro e proposta da mesma pessoa -> NAO duplicam
    mkRow({source_id: 'c-overlap', phone: '+5548991000013', email: 'overlap@example.invalid', name: 'Julia Overlap'}),
    mkRow({source: 'proposal_2026', source_id: 'p-overlap', phone: '+5548991000013', email: null, name: ''}),
    // 13b. Telefones distintos com mesmos ultimos 8 digitos (DDD diferente 47 vs 48) -> NAO colapsados!
    mkRow({source_id: 'c-ddd48', phone: '+5548988887777', email: 'ddd48@example.invalid', name: 'Karla SC48'}),
    mkRow({source_id: 'c-ddd47', phone: '+5547988887777', email: 'ddd47@example.invalid', name: 'Livia SC47'}),
  ];

  const cov = mkCoverage(records);
  const dual = buildDualMetaAudiencePreview({records, coverage: cov});

  // Broad rule excludes birthday + maternity + 5 Natal buyers = 7 buyers
  assert.equal(dual.broad_2026.counts.excluded_2026_buyer, 7);
  // Natal-only rule excludes ONLY the 5 Natal buyers (partial, unsched, done, email-linked, optout-buyer)
  assert.equal(dual.natal_only_2026.counts.excluded_natal_2026_buyer, 5);
  assert.equal(dual.natal_only_2026.counts.other_2026_product_buyers_reeligible, 2);
  assert.equal(dual.comparison.delta_eligible_people_natal_vs_broad, 2);

  // Eligible in Natal-only:
  // c-no-buy, c-natal-2025, c-bday-2026, c-other-2026, c-natal-cancelled,
  // p-lead-only, c-overlap+p-overlap (1 person!), c-ddd48, c-ddd47 = 9 people, 9 rows!
  assert.equal(dual.natal_only_2026.counts.eligible_people, 9);
  assert.equal(dual.natal_only_2026.counts.export_rows, 9);
  assert.equal(dual.comparison.exclusive_leads_without_customer, 1);
  assert.equal(dual.comparison.customer_lead_overlap, 2); // p-linked-buyer+c-natal-email-only AND p-overlap+c-overlap
  assert.equal(dual.comparison.suppressions_excluded_natal_only, 1);
  assert.equal(dual.comparison.conflicting_identities_excluded_natal_only, 1);
  assert.equal(dual.natal_only_2026.counts.duplicate_phone_rows_collapsed, 1);

  const csv = dual.natal_only_2026.csv;
  // Must INCLUDE:
  for (const ph of ['5548991000001','5548991000002','5548991000003','5548991000004',
                    '5548991000008','5548991000010','5548991000013','5548988887777','5547988887777']) {
    assert.ok(csv.includes(ph), 'expected eligible phone ' + ph);
  }
  // Must EXCLUDE:
  for (const ph of ['5548991000005','5548991000006','5548991000007','5548991000009',
                    '5548991000011','5548991000012','5548991000018']) {
    assert.ok(!csv.includes(ph), 'must exclude phone ' + ph);
  }

  // Complementary buyers exclusion list (derived from EXACT same snapshot!):
  // Includes c-natal-partial (005), c-natal-unsched (006), c-natal-done (007), p-linked-buyer (009) = 4 people.
  // Excludes c-optout-buyer (018) due to human opt-out!
  const exCsv = dual.natal_buyers_exclusion.csv;
  assert.equal(dual.natal_buyers_exclusion.counts.eligible_people, 4);
  assert.equal(dual.natal_buyers_exclusion.counts.export_rows, 4);
  assert.equal(dual.natal_buyers_exclusion.counts.excluded_suppressed, 1);
  for (const ph of ['5548991000005','5548991000006','5548991000007','5548991000009']) {
    assert.ok(exCsv.includes(ph), 'expected buyer exclusion phone ' + ph);
  }
  assert.ok(!exCsv.includes('5548991000018'), 'human opt-out buyer must stay out of exclusion upload');
  assert.ok(!exCsv.includes('5548991000003'), 'birthday-only 2026 buyer must NOT enter Natal exclusion list');
  // Validate exclusion CSV with minRows: 1 (no artificial 1,000 floor!)
  const exCheck = validateMetaCustomerListCsv(exCsv, {minRows: 1});
  assert.equal(exCheck.ready, true);
  assert.equal(exCheck.rows, 4);
  const exAudit = auditLocalMetaCsv(exCsv, {
    sha256: exCheck.sha256,
    rows: exCheck.rows,
    eligible_people: 4,
    rows_with_email: exCheck.rows_with_email,
  }, {minRows: 1});
  assert.equal(exAudit.status, 'PASS');
});

test('Scenario 14: Leads from other seasons and non-2026 target years are blocked (contract + formatter)', async () => {
  const phpSource = await readFile(resolve(ROOT, 'scripts/crm-meta-audience-read.php'), 'utf8');
  assert.match(phpSource, /NatalValidOrdersQuery::class/);
  assert.match(phpSource, /getValidCustomerIds\(\$at, 2026, 'natal'\)/);
  assert.match(phpSource, /evyMetaAudienceClassifyNatalPurchases2026/);
  assert.match(phpSource, /->where\('p\.slug', 'natal'\)/);
  assert.match(phpSource, /->where\('created_at', '>=', '2026-01-01 00:00:00'\)/);
  assert.match(phpSource, /->where\('created_at', '<', '2027-01-01 00:00:00'\)/);
  assert.match(phpSource, /purchases_natal_2026_complete/);
  assert.match(phpSource, /modern_lead_sources_audit/);

  const records = [mkRow()];
  const wrongYearCov = mkCoverage(records, {target_year: 2025});
  assert.throws(
    () => buildMetaAudienceCsv({records, coverage: wrongYearCov, purchaseRule: PURCHASE_RULE_NATAL_2026}),
    /INCOMPLETE_OR_UNVERIFIED_COVERAGE/
  );
  // Rejects unknown sources (e.g. proposal_2025)
  assert.throws(
    () => buildMetaAudienceCsv({
      records: [mkRow({source: 'proposal_2025'})],
      coverage: mkCoverage([mkRow()]),
      purchaseRule: PURCHASE_RULE_NATAL_2026,
    }),
    /INVALID_RECORD_CONTRACT/
  );
});

test('Scenario 15: Incomplete Natal coverage or mismatched rule fails closed', () => {
  const records = [mkRow()];
  const missingNatalCov = mkCoverage(records, {purchases_natal_2026_complete: false});
  assert.throws(
    () => buildMetaAudienceCsv({records, coverage: missingNatalCov, purchaseRule: PURCHASE_RULE_NATAL_2026}),
    /INCOMPLETE_OR_UNVERIFIED_COVERAGE/
  );
  // Broad rule cannot request exclusion list of Natal buyers
  assert.throws(
    () => buildMetaAudienceCsv({
      records,
      coverage: mkCoverage(records),
      purchaseRule: PURCHASE_RULE_ANY_2026,
      audienceMode: AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
    }),
    /EXCLUSION_REQUIRES_NATAL_RULE/
  );
  // Missing bought_natal_2026 boolean on a record blocks Natal-only build
  const badRow = mkRow();
  delete badRow.bought_natal_2026;
  assert.throws(
    () => buildMetaAudienceCsv({records: [badRow], coverage: mkCoverage([badRow]), purchaseRule: PURCHASE_RULE_NATAL_2026}),
    /INVALID_NATAL_RECORD_CONTRACT/
  );
});

// End-to-end MCP Gateway tests (schema, dual preview, cross-rule protection,
// snapshot revalidation, private export for both inclusion & exclusion, and OAuth scope)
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

function buildGatewaySnapshot(eligibleCount = 105) {
  const records = [
    // 2 non-Natal 2026 buyers (birthday & maternity) -> eligible ONLY under Natal-only
    mkRow({source_id: 'c-bday', phone: '+5548992000001', email: 'bday@example.invalid', bought_2026: true, bought_natal_2026: false}),
    mkRow({source_id: 'c-mat', phone: '+5548992000002', email: 'mat@example.invalid', bought_2026: true, bought_natal_2026: false}),
    // 3 valid Natal 2026 buyers (with automatic post-purchase suppression) -> excluded from inclusion, included in exclusion CSV
    mkRow({source_id: 'c-nb1', phone: '+5548992000003', email: 'nb1@example.invalid', bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false, marketing_allowed: false, exclusion_allowed: true}),
    mkRow({source_id: 'c-nb2', phone: '+5548992000004', email: 'nb2@example.invalid', bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false, marketing_allowed: false, exclusion_allowed: true}),
    mkRow({source_id: 'c-nb3', phone: '+5548992000005', email: 'nb3@example.invalid', bought_2026: true, bought_natal_2026: true, suppressed: true, opt_out_suppressed: false, marketing_allowed: false, exclusion_allowed: true}),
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
  const cov = mkCoverage(records, {snapshot_id: 'snapshot-gw-natal-20261209'});
  return {
    source: 'CRM_META_AUDIENCE_READ_ONLY',
    snapshot_id: cov.snapshot_id,
    as_of: cov.as_of,
    coverage: cov,
    records,
  };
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
    state: 'st-n', resource: 'http://localhost/mcp', scope: scopes.join(' '),
  }));
  const txn = /name="txn" value="([^"]+)"/.exec(await pg.text())[1];
  const post = await call('/authorize', form({txn, crm_token: opToken, action: 'approve'}));
  const code = new URL(post.headers.get('location')).searchParams.get('code');
  const t = await call('/token', form({
    grant_type: 'authorization_code', code, redirect_uri: REDIR,
    client_id, code_verifier: verifier, resource: 'http://localhost/mcp',
  }));
  const {access_token} = await t.json();
  const client = new Client({name: 'test-natal-only', version: '1.0.0'});
  const transport = new StreamableHTTPClientTransport(new URL('http://localhost/mcp'), {
    requestInit: {headers: {Authorization: `Bearer ${access_token}`}},
    fetch: (url, init) => gw.handle(new Request(url, init), {ip: '10.0.0.1', host: 'localhost'}),
  });
  await client.connect(transport);
  return client;
}

test('MCP Gateway: Natal-only dual preview, cross-rule export block, exclusion export and revalidation', async () => {
  let mutateOnRead = false;
  const legacyReader = {
    metaAudienceRead: async () => {
      const snap = buildGatewaySnapshot(105);
      if (mutateOnRead) snap.records[5].bought_natal_2026 = true;
      return snap;
    },
  };
  const gw = createGateway({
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

  const client = await connectClient(gw, 'fake-op7-export');

  // 1. Preview Natal-only non-buyers -> returns dual comparison on SAME snapshot
  const prevNatal = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {regra_compra: PURCHASE_RULE_NATAL_2026, modo_publico: 'nao_compradores'},
  });
  assert.equal(prevNatal.isError, undefined);
  assert.equal(prevNatal.structuredContent.purchase_rule, PURCHASE_RULE_NATAL_2026);
  assert.equal(prevNatal.structuredContent.audience_mode, 'nao_compradores');
  assert.equal(prevNatal.structuredContent.counts.eligible_people, 107); // 105 + 2 non-Natal 2026 buyers!
  assert.equal(prevNatal.structuredContent.comparativo_regras.eligible_people_broad_2026, 105);
  assert.equal(prevNatal.structuredContent.comparativo_regras.eligible_people_natal_only_2026, 107);
  assert.equal(prevNatal.structuredContent.comparativo_regras.other_2026_product_buyers_reeligible, 2);
  assert.equal(prevNatal.structuredContent.comparativo_regras.natal_buyers_exclusion_eligible_people, 3);
  assert.doesNotMatch(prevNatal.content[0].text, /4899200|@example\.invalid/);

  // 2. Cross-rule export attempt (previewed Natal-only, trying to export broad) -> BLOCKED!
  const crossRule = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {
      confirmado_pelo_operador: true,
      snapshot_id: prevNatal.structuredContent.snapshot_id,
      regra_compra: PURCHASE_RULE_ANY_2026,
      modo_publico: 'nao_compradores',
    },
  });
  assert.equal(crossRule.isError, true);
  assert.equal(JSON.parse(crossRule.content[0].text).error, 'crm_meta_audience_snapshot_missing_or_expired');

  // 3. Export Natal-only non-buyers -> SUCCESS, writes 107 rows private CSV
  const expNatal = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {
      confirmado_pelo_operador: true,
      snapshot_id: prevNatal.structuredContent.snapshot_id,
      regra_compra: PURCHASE_RULE_NATAL_2026,
      modo_publico: 'nao_compradores',
    },
  });
  assert.equal(expNatal.isError, undefined);
  assert.equal(expNatal.structuredContent.purchase_rule, PURCHASE_RULE_NATAL_2026);
  assert.equal(expNatal.structuredContent.audience_mode, 'nao_compradores');
  assert.equal(expNatal.structuredContent.rows, 107);

  // 4. Preview & export complementary Natal buyers exclusion list (3 rows — no 1,000 floor!)
  const prevExcl = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {
      forcar_atualizacao: true,
      regra_compra: PURCHASE_RULE_NATAL_2026,
      modo_publico: 'exclusao_compradores_natal',
    },
  });
  assert.equal(prevExcl.isError, undefined);
  assert.equal(prevExcl.structuredContent.ready_for_export, true);
  assert.equal(prevExcl.structuredContent.counts.export_rows, 3);

  const expExcl = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {
      confirmado_pelo_operador: true,
      snapshot_id: prevExcl.structuredContent.snapshot_id,
      regra_compra: PURCHASE_RULE_NATAL_2026,
      modo_publico: 'exclusao_compradores_natal',
    },
  });
  assert.equal(expExcl.isError, undefined);
  assert.equal(expExcl.structuredContent.audience_mode, 'exclusao_compradores_natal');
  assert.equal(expExcl.structuredContent.rows, 3);

  // Verify both CSVs on disk inside TEST_DIR
  const files = await readdir(TEST_DIR);
  assert.ok(files.includes(`meta-audience-natal2026-${expNatal.structuredContent.arquivo_id}.csv`));
  assert.ok(files.includes(`meta-audience-natal2026-${expExcl.structuredContent.arquivo_id}.csv`));

  // 5. Revalidation detects new Natal buyer after preview and blocks export!
  const prev2 = await client.callTool({
    name: 'crm_meta_publico_natal_previa',
    arguments: {forcar_atualizacao: true, regra_compra: PURCHASE_RULE_NATAL_2026},
  });
  mutateOnRead = true;
  const blockedStale = await client.callTool({
    name: 'crm_meta_publico_natal_exportar',
    arguments: {
      confirmado_pelo_operador: true,
      snapshot_id: prev2.structuredContent.snapshot_id,
      regra_compra: PURCHASE_RULE_NATAL_2026,
    },
  });
  assert.equal(blockedStale.isError, true);
  assert.equal(JSON.parse(blockedStale.content[0].text).error, 'crm_meta_audience_snapshot_changed_review_again');

  await client.close();
});
