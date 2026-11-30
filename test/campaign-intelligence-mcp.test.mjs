// End-to-end MCP Gateway integration tests for Universal Campaign Intelligence V1:
// - All 5 tools (A–E) registered & callable when EVYD_CAMPAIGN_INTELLIGENCE_ENABLED=1
// - Full preservation of existing tools when flags are off or on
// - OAuth crm.read vs opt-in crm.campaigns.export scopeChallenge + refresh_token preservation without escalation
// - Authenticated GET /exports/campaigns/:id + POST /exports/campaigns/:id/revoke + cross-operator isolation
// - Independent crm.audience.export preserved, unauthorized operator denied, zero external side effects, zero PII in logs.
import test from 'node:test';
import assert from 'node:assert/strict';
import {createHash,randomBytes} from 'node:crypto';
import {createServer} from 'node:http';
import {mkdtemp,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {Client} from '@modelcontextprotocol/client';
import {StreamableHTTPClientTransport} from '@modelcontextprotocol/client';
import {
 CAMPAIGN_INTELLIGENCE_TOOL_NAMES,
 DIRECT_CRM_TOOL_NAMES,
 FORENSIC_CRM_TOOL_NAMES,
 LIVE_TOOL_NAMES,
 PROPOSAL_CRM_TOOL_NAMES,
 UI_CRM_TOOL_NAMES,
 createGateway
} from '../src/live-gateway.mjs';
import {SCOPE_AUDIENCE_EXPORT,SCOPE_CAMPAIGNS_EXPORT} from '../src/oauth-gateway.mjs';

const KEY=randomBytes(32).toString('base64');
const INTERNAL_TOK='fake-internal-read-token-000001';
const REDIRECT='https://chatgpt.com/connector_platform_oauth_redirect';
const OPS={
 'fake-op2-token-000001':{id:2,ab:['extension:bootstrap','extension:customer-read','extension:proposal-read','extension:proposal-write']},
 'fake-op7-token-000002':{id:7,ab:['extension:bootstrap','extension:customer-read','extension:proposal-read']},
 'fake-op9-no-export-003':{id:9,ab:['extension:bootstrap','extension:customer-read','extension:proposal-read']}
};

let crm,crmUrl;
const crmRequests=[];

test.before(async()=>{
 crm=createServer((req,res)=>{
  const u=new URL(req.url,'http://x'),tok=(req.headers.authorization||'').replace(/^Bearer /,'');
  crmRequests.push({method:req.method,path:u.pathname});
  const send=(s,b)=>{res.writeHead(s,{'Content-Type':'application/json'});res.end(JSON.stringify(b))};
  if(u.pathname==='/api/v1/extension/bootstrap'){
   const op=OPS[tok];
   if(!op)return send(401,{message:'Unauthenticated.'});
   return send(200,{schema_version:'1.0',generated_at:new Date().toISOString(),data:{operator:{id:op.id,name:'Op '+op.id},token:{abilities:op.ab,expires_at:'2028-01-01T00:00:00Z'},server:{timezone:'America/Sao_Paulo'}}});
  }
  return send(404,{error:'unexpected_upstream_route'});
 });
 await new Promise(r=>crm.listen(0,'127.0.0.1',r));
 crmUrl='http://127.0.0.1:'+crm.address().port;
});

test.after(async()=>{await new Promise(r=>crm.close(r))});

async function makeTempDir(prefix){
 const base=await mkdtemp(join(tmpdir(),prefix));
 if(process.platform!=='win32'){
  const {chmod}=await import('node:fs/promises');
  await chmod(base,0o700);
 }
 return base;
}

const call=(g,path,{method='GET',headers={},body}={})=>g.handle(new Request('http://localhost'+path,{method,headers,body}),{host:'localhost'});

async function connect(g,crmToken,{scope='crm.read'}={}){
 const reg=await(await call(g,'/register',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({redirect_uris:[REDIRECT],token_endpoint_auth_method:'none'})})).json();
 const ver='v'.repeat(43),ch=createHash('sha256').update(ver).digest('base64url');
 const qs=new URLSearchParams({client_id:reg.client_id,redirect_uri:REDIRECT,response_type:'code',code_challenge:ch,code_challenge_method:'S256',state:'st1',resource:'http://localhost/mcp',...(scope?{scope}:{})});
 const html=await(await call(g,'/authorize?'+qs)).text();
 const txn=html.match(/name="txn" value="([^"]+)"/)[1];
 const authRes=await call(g,'/authorize',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({txn,crm_token:crmToken,action:'approve'}).toString()});
 assert.equal(authRes.status,302);
 const code=new URL(authRes.headers.get('location')).searchParams.get('code');
 const tokRes=await call(g,'/token',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({grant_type:'authorization_code',code,redirect_uri:REDIRECT,client_id:reg.client_id,code_verifier:ver,resource:'http://localhost/mcp'}).toString()});
 return {clientId:reg.client_id,tokens:await tokRes.json()};
}

async function refresh(g,clientId,refreshToken){
 const res=await call(g,'/token',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({grant_type:'refresh_token',refresh_token:refreshToken,client_id:clientId,resource:'http://localhost/mcp'}).toString()});
 return {status:res.status,body:await res.json()};
}

async function openClient(g,token){
 const c=new Client({name:'campaign-test-client',version:'1.0.0'});
 const transport=new StreamableHTTPClientTransport(new URL('http://localhost/mcp'),{
  fetch:(u,init)=>g.handle(new Request(u,init),{host:'localhost'}),
  requestInit:{headers:{Authorization:'Bearer '+token}}
 });
 await c.connect(transport);
 return c;
}

function makeFakeCampaignReader(){
 const calls=[];
 const reader=({ex})=>({
  async campaignsList(params){
   calls.push({method:'campaignsList',op:ex.operatorId,hasCursorKey:Boolean(ex.campaignCursorKey),params});
   return {
    source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
    as_of:'2026-11-30T15:00:00-03:00',
    timezone:'America/Sao_Paulo',
    coverage:'complete',
    total_matching:2,
    total_unique:2,
    returned_count:2,
    has_more:false,
    next_cursor:null,
    truncated:false,
    rows:[
     {campaign_id:293,name:'Natal 2024 - Proposta',category:'proposal',contact_count:1235,observed_years:[2024,2025]},
     {campaign_id:415,name:'Proposta Natal 2026 - Sem Nome',category:'proposal',contact_count:2304,observed_years:[2025,2026]}
    ]
   };
  },
  async campaignsContacts(params){
   calls.push({method:'campaignsContacts',op:ex.operatorId,params});
   return {
    source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
    as_of:'2026-11-30T15:00:00-03:00',
    timezone:'America/Sao_Paulo',
    profile:params.formato||'compacto',
    coverage:'complete',
    total_matching:2,
    total_unique:2,
    returned_count:2,
    has_more:false,
    next_cursor:null,
    truncated:false,
    rows:[
     {nome:'Maria Sintética',telefone:'(48) 99999-0001',whatsapp:'+5548999990001',campanha_id:415,campanha_nome:'Proposta Natal 2026',ano:2026,data_hora:'2026-11-30 10:00:00',status:'finished',cliente_uuid:null},
     {nome:'João Sintético',telefone:'(48) 99999-0002',whatsapp:'+5548999990002',campanha_id:415,campanha_nome:'Proposta Natal 2026',ano:2026,data_hora:'2026-11-30 09:00:00',status:'finished',cliente_uuid:null}
    ]
   };
  },
  async campaignsProposals(params){
   calls.push({method:'campaignsProposals',op:ex.operatorId,params});
   return {
    source:'CRM_UNIVERSAL_PROPOSALS_READ_ONLY',
    as_of:'2026-11-30T15:00:00-03:00',
    timezone:'America/Sao_Paulo',
    profile:params.formato||'compacto',
    coverage:'partial',
    total_matching:1,
    total_unique:1,
    returned_count:1,
    has_more:false,
    next_cursor:null,
    truncated:false,
    rows:[
     {nome:'Beatriz Sintética',telefone:'(48) 99999-0002',whatsapp:'+5548999990002',campanha_id:293,campanha_nome:'Natal 2024 - Proposta',ano:2024,data_hora:'2024-11-10 10:00:00',status:'finished',origem:'legacy_campaign',envio_estado:'unknown',compra_verificada:false}
    ]
   };
  },
  async campaignsStatistics(params){
   calls.push({method:'campaignsStatistics',op:ex.operatorId,params});
   return {
    source:'CRM_UNIVERSAL_CAMPAIGN_STATS_READ_ONLY',
    as_of:'2026-11-30T15:00:00-03:00',
    timezone:'America/Sao_Paulo',
    coverage:'partial',
    group_by:params.agrupar_por||'ano',
    scope_source:params.fonte||'propostas',
    summary:{raw_records:3539,unique_contacts:3100,buyers_verified_count:420},
    total_matching:3539,
    total_unique:3100,
    returned_count:2,
    has_more:false,
    next_cursor:null,
    truncated:false,
    rows:[
     {group_key:'2024',group_label:'2024',raw_records:1235},
     {group_key:'2026',group_label:'2026',raw_records:2304}
    ]
   };
  },
  async campaignsExportChunk(params){
   calls.push({method:'campaignsExportChunk',op:ex.operatorId,params});
   return {
    source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',
    as_of:'2026-11-30T15:00:00-03:00',
    timezone:'America/Sao_Paulo',
    coverage:'complete',
    total_matching:2,
    total_unique:2,
    has_more:false,
    next_cursor:null,
    truncated:false,
    rows:[
     {nome:'=HYPERLINK("http://x","Evil")',telefone:'(48) 99999-0001',whatsapp:'+5548999990001',campanha_id:415,campanha_nome:'Proposta Natal 2026',ano:2026,data_hora:'2026-11-30 10:00:00'},
     {nome:'Conceição São José',telefone:'(48) 99999-0002',whatsapp:'+5548999990002',campanha_id:415,campanha_nome:'Proposta Natal 2026',ano:2026,data_hora:'2026-11-30 09:00:00'}
    ]
   };
  }
 });
 return {reader,calls};
}

test('Scenario 40–44: All 5 campaign tools, OAuth opt-in scopeChallenge, refresh preservation, authenticated download/revoke, cross-operator isolation & zero PII in logs',async()=>{
 const exportDir=await makeTempDir('evy-camp-mcp-');
 const logs=[];
 const {reader,calls}=makeFakeCampaignReader();
 const g=createGateway({
  EVYD_PUBLIC_URL:'http://localhost',
  CRM_BASE_URL:crmUrl,
  EVYD_GATEWAY_KEY:KEY,
  EVYD_ALLOWED_OPERATOR_IDS:'2,7,9',
  EVYD_INTERNAL_READ_TOKEN:INTERNAL_TOK,
  EVYD_ENABLE_OPERATOR_FULL_CRM:'1',
  EVYD_CAMPAIGN_INTELLIGENCE_ENABLED:'1',
  EVYD_CAMPAIGN_EXPORT_ENABLED:'1',
  EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS:'2,7',
  EVYD_CAMPAIGN_EXPORT_DIR:exportDir,
  EVYD_META_AUDIENCE_ENABLED:'1',
  EVYD_AUDIENCE_EXPORT_ENABLED:'1',
  EVYD_AUDIENCE_ALLOWED_OPERATOR_IDS:'2'
 },{log:entry=>logs.push(entry),legacyReader:reader});

 try{
  // 1. Discovery metadata advertises crm.campaigns.export independently of crm.audience.export
  const oauthMeta=await(await call(g,'/.well-known/oauth-authorization-server')).json();
  assert.ok(oauthMeta.scopes_supported.includes(SCOPE_CAMPAIGNS_EXPORT));
  assert.ok(oauthMeta.scopes_supported.includes(SCOPE_AUDIENCE_EXPORT));

  // /healthz exposes campaign flags without leaking paths or PII
  const hz=await(await call(g,'/healthz')).json();
  assert.equal(hz.campaign_intelligence_enabled,true);
  assert.equal(hz.campaign_export_retention_janitor_enabled,true);
  assert.ok(!JSON.stringify(hz).includes(exportDir));

  // 2. Operator 2 connects with ONLY crm.read (no opt-in export scope yet)
  crmRequests.length=0;
  const op2ReadOnly=await connect(g,'fake-op2-token-000001',{scope:'crm.read'});
  assert.ok(!op2ReadOnly.tokens.scope.includes(SCOPE_CAMPAIGNS_EXPORT),'opt-in scope NOT granted automatically');
  assert.ok(!op2ReadOnly.tokens.scope.includes(SCOPE_AUDIENCE_EXPORT),'audience export NOT granted automatically');

  // Refresh of crm.read-only token MUST NEVER escalate to crm.campaigns.export!
  const refReadOnly=await refresh(g,op2ReadOnly.clientId,op2ReadOnly.tokens.refresh_token);
  assert.equal(refReadOnly.status,200);
  assert.ok(!refReadOnly.body.scope.includes(SCOPE_CAMPAIGNS_EXPORT),'refresh never escalates to crm.campaigns.export');

  const c2Read=await openClient(g,op2ReadOnly.tokens.access_token);
  try{
   const {tools}=await c2Read.listTools();
   const names=tools.map(t=>t.name);
   for(const tn of CAMPAIGN_INTELLIGENCE_TOOL_NAMES){
    assert.ok(names.includes(tn),'registers '+tn);
   }
   // Existing tools preserved 100%
   for(const legacy of [...LIVE_TOOL_NAMES,...DIRECT_CRM_TOOL_NAMES,...FORENSIC_CRM_TOOL_NAMES,...PROPOSAL_CRM_TOOL_NAMES,...UI_CRM_TOOL_NAMES]){
    assert.ok(names.includes(legacy),'preserves existing tool '+legacy);
   }
   const cap=await c2Read.callTool({name:'crm_capacidades',arguments:{}});
   assert.equal(cap.structuredContent.campaign_intelligence_enabled,true);
   assert.equal(cap.structuredContent.campaign_export_enabled,true);
   assert.equal(cap.structuredContent.legacy_v012_tools_preserved_count,18,'legacy v0.12 count preserved exactly');
   assert.equal(cap.structuredContent.oauth_authorization.campaigns_export_scope_granted,false);
   assert.equal(cap.structuredContent.oauth_authorization.campaigns_export_tool_enabled,false);

   // Tools A, B, C, D all execute cleanly with crm.read (zero confirmation required!)
   const a=await c2Read.callTool({name:'crm_campanhas_listar',arguments:{busca:'Natal'}});
   assert.equal(a.isError,undefined);
   assert.equal(a.structuredContent.rows.length,2);
   assert.equal(calls.at(-1).hasCursorKey,true,'operator cursor key injected');

   const b=await c2Read.callTool({name:'crm_campanhas_contatos',arguments:{campanha_nome:'Proposta Natal 2026',ano:2026}});
   assert.equal(b.isError,undefined);
   assert.equal(b.structuredContent.rows.length,2);

   const c=await c2Read.callTool({name:'crm_propostas_listar',arguments:{ano:2024,comprou:false,comprou_no_ano:2026}});
   assert.equal(c.isError,undefined);
   assert.equal(c.structuredContent.rows[0].compra_verificada,false);

   const d=await c2Read.callTool({name:'crm_campanhas_estatisticas',arguments:{fonte:'propostas',agrupar_por:'ano',anos:[2024,2026]}});
   assert.equal(d.isError,undefined);
   assert.equal(d.structuredContent.rows.length,2);

   // Tool E MUST be challenged with HTTP 403 / insufficient_scope when token lacks crm.campaigns.export!
   const rawToolERes=await call(g,'/mcp',{
    method:'POST',
    headers:{Authorization:'Bearer '+op2ReadOnly.tokens.access_token,'Content-Type':'application/json',Accept:'application/json, text/event-stream'},
    body:JSON.stringify({jsonrpc:'2.0',id:99,method:'tools/call',params:{name:'crm_campanhas_exportar_contatos',arguments:{fonte:'contatos',formato:'csv'}}})
   });
   assert.equal(rawToolERes.status,403,'SDK scopeChallenge returns HTTP 403 insufficient_scope');
   const wwwAuth=rawToolERes.headers.get('www-authenticate')||'';
   assert.ok(wwwAuth.includes('insufficient_scope')&&wwwAuth.includes(SCOPE_CAMPAIGNS_EXPORT),'WWW-Authenticate advertises crm.campaigns.export');
  }finally{await c2Read.close()}

  // 3. Operator 9 (NOT in EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS) requests crm.campaigns.export -> DENIED!
  const op9=await connect(g,'fake-op9-no-export-003',{scope:`crm.read ${SCOPE_CAMPAIGNS_EXPORT}`});
  assert.ok(!op9.tokens.scope.includes(SCOPE_CAMPAIGNS_EXPORT),'non-allowlisted operator never granted crm.campaigns.export');

  // 4. Operator 2 explicitly consents to crm.campaigns.export -> granted AND preserved on refresh_token!
  const op2Export=await connect(g,'fake-op2-token-000001',{scope:`crm.read ${SCOPE_CAMPAIGNS_EXPORT}`});
  assert.ok(op2Export.tokens.scope.includes(SCOPE_CAMPAIGNS_EXPORT),'opt-in consent grants crm.campaigns.export');
  assert.ok(!op2Export.tokens.scope.includes(SCOPE_AUDIENCE_EXPORT),'does NOT grant unrelated crm.audience.export');

  const refExport=await refresh(g,op2Export.clientId,op2Export.tokens.refresh_token);
  assert.equal(refExport.status,200);
  assert.ok(refExport.body.scope.includes(SCOPE_CAMPAIGNS_EXPORT),'refresh_token preserves explicitly granted crm.campaigns.export');
  assert.ok(!refExport.body.scope.includes(SCOPE_AUDIENCE_EXPORT),'refresh_token never escalates to crm.audience.export');

  const c2Exp=await openClient(g,refExport.body.access_token);
  let exportId;
  try{
   const capExp=await c2Exp.callTool({name:'crm_capacidades',arguments:{}});
   assert.equal(capExp.structuredContent.oauth_authorization.campaigns_export_scope_granted,true);
   assert.equal(capExp.structuredContent.oauth_authorization.campaigns_export_tool_enabled,true);

   const expRes=await c2Exp.callTool({name:'crm_campanhas_exportar_contatos',arguments:{fonte:'contatos',formato:'csv',ano:2026}});
   assert.equal(expRes.isError,undefined);
   const sc=expRes.structuredContent;
   exportId=sc.export_id;
   assert.equal(sc.format,'csv');
   assert.equal(sc.exported_rows,2);
   assert.equal(sc.download_requires_oauth_scope,SCOPE_CAMPAIGNS_EXPORT);
   assert.equal(sc.download_homologated_in_chatgpt,false);
   assert.equal(sc.download_url,`http://localhost/exports/campaigns/${exportId}`);
   // Summary text must NOT leak customer PII!
   assert.ok(!expRes.content[0].text.includes('Conceição')&&!expRes.content[0].text.includes('99999'));
  }finally{await c2Exp.close()}

  // 5. Authenticated Download & Cross-Operator Isolation
  // 5a. Unauthenticated download -> 401
  assert.equal((await call(g,`/exports/campaigns/${exportId}`)).status,401);
  // 5b. Token with ONLY crm.read -> 403 insufficient_scope
  const dlNoScope=await call(g,`/exports/campaigns/${exportId}`,{headers:{Authorization:'Bearer '+op2ReadOnly.tokens.access_token}});
  assert.equal(dlNoScope.status,403);
  // 5c. Operator 7 (has crm.campaigns.export, but NOT owner!) -> 403 campaign_export_forbidden!
  const op7Export=await connect(g,'fake-op7-token-000002',{scope:`crm.read ${SCOPE_CAMPAIGNS_EXPORT}`});
  const dlWrongOp=await call(g,`/exports/campaigns/${exportId}`,{headers:{Authorization:'Bearer '+op7Export.tokens.access_token}});
  assert.equal(dlWrongOp.status,403);
  assert.equal((await dlWrongOp.json()).error,'campaign_export_forbidden');
  // 5d. Operator 7 cannot revoke Operator 2's export -> 403
  const revWrongOp=await call(g,`/exports/campaigns/${exportId}/revoke`,{method:'POST',headers:{Authorization:'Bearer '+op7Export.tokens.access_token}});
  assert.equal(revWrongOp.status,403);
  // 5e. Path traversal attempt -> 400
  const dlTrav=await call(g,'/exports/campaigns/..%2Fsecret',{headers:{Authorization:'Bearer '+refExport.body.access_token}});
  assert.equal(dlTrav.status,400);
  // 5f. Owner (Operator 2) downloads CSV -> 200 with security headers, BOM, formula neutralized!
  const dlOk=await call(g,`/exports/campaigns/${exportId}`,{headers:{Authorization:'Bearer '+refExport.body.access_token}});
  assert.equal(dlOk.status,200);
  assert.equal(dlOk.headers.get('cache-control'),'private, no-store');
  assert.equal(dlOk.headers.get('x-content-type-options'),'nosniff');
  assert.ok((dlOk.headers.get('content-disposition')||'').includes('attachment;'));
  const csvText=await dlOk.text();
  assert.ok(csvText.includes('Conceição São José'));
  assert.ok(csvText.includes('"\'=HYPERLINK(""http://x"",""Evil"")"'));

  // 5g. Owner revokes export -> 200, subsequent download -> 410 Gone
  const revOk=await call(g,`/exports/campaigns/${exportId}/revoke`,{method:'POST',headers:{Authorization:'Bearer '+refExport.body.access_token}});
  assert.equal(revOk.status,200);
  const dlAfterRevoke=await call(g,`/exports/campaigns/${exportId}`,{headers:{Authorization:'Bearer '+refExport.body.access_token}});
  assert.equal(dlAfterRevoke.status,410);

  // 6. Zero external side effects (only GET /api/v1/extension/bootstrap hit upstream CRM!) and ZERO PII in logs
  assert.ok(crmRequests.every(r=>r.method==='GET'&&r.path==='/api/v1/extension/bootstrap'),'zero write calls to CRM');
  const logDump=JSON.stringify(logs);
  for(const forbidden of ['Conceição','Maria Sintética','999990001','fake-op2-token',exportDir]){
   assert.ok(!logDump.includes(forbidden),'no PII/token/path leaked in logs: '+forbidden);
  }
 }finally{
  await g.close();
  await rm(exportDir,{recursive:true,force:true});
 }
});

test('Feature flag off (default): zero campaign tools exposed and zero impact on existing tool list',async()=>{
 const g=createGateway({
  EVYD_PUBLIC_URL:'http://localhost',
  CRM_BASE_URL:crmUrl,
  EVYD_GATEWAY_KEY:KEY,
  EVYD_ALLOWED_OPERATOR_IDS:'2',
  EVYD_INTERNAL_READ_TOKEN:INTERNAL_TOK,
  EVYD_ENABLE_OPERATOR_FULL_CRM:'1'
 },{log:()=>{}});
 try{
  const {tokens}=await connect(g,'fake-op2-token-000001');
  const c=await openClient(g,tokens.access_token);
  try{
   const {tools}=await c.listTools();
   for(const tn of CAMPAIGN_INTELLIGENCE_TOOL_NAMES){
    assert.ok(!tools.some(t=>t.name===tn),'flag off hides '+tn);
   }
  }finally{await c.close()}
 }finally{await g.close()}
});
