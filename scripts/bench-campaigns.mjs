// Cold vs Warm performance benchmark for Universal Campaign Intelligence V1.
// Uses isolated synthetic gateway + streaming >1,050-row export (zero real PII, zero prod impact).
import {createHash,randomBytes} from 'node:crypto';
import {createServer} from 'node:http';
import {mkdtemp,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {performance} from 'node:perf_hooks';
import {Client,StreamableHTTPClientTransport} from '@modelcontextprotocol/client';
import {createGateway} from '../src/live-gateway.mjs';
import {createBridgeSingleFlightCache} from '../src/legacy-api-read.mjs';
import {SCOPE_CAMPAIGNS_EXPORT} from '../src/oauth-gateway.mjs';

const KEY=randomBytes(32).toString('base64');
const INTERNAL_TOK='bench-internal-read-token-001';
const REDIRECT='https://chatgpt.com/connector_platform_oauth_redirect';

function pct(arr,q){
 if(!arr.length)return 0;
 const s=[...arr].sort((a,b)=>a-b);
 return +s[Math.min(s.length-1,Math.floor(q*s.length))].toFixed(2);
}

async function main(){
 const exportDir=await mkdtemp(join(tmpdir(),'evy-camp-bench-'));
 if(process.platform!=='win32'){
  const {chmod}=await import('node:fs/promises');
  await chmod(exportDir,0o700);
 }
 const crm=createServer((req,res)=>{
  res.writeHead(200,{'Content-Type':'application/json'});
  res.end(JSON.stringify({schema_version:'1.0',generated_at:new Date().toISOString(),data:{operator:{id:2,name:'Bench Op'},token:{abilities:['extension:bootstrap','extension:customer-read','extension:proposal-read'],expires_at:'2028-01-01T00:00:00Z'},server:{timezone:'America/Sao_Paulo'}}}));
 });
 await new Promise(r=>crm.listen(0,'127.0.0.1',r));
 const crmUrl='http://127.0.0.1:'+crm.address().port;

 const cache=createBridgeSingleFlightCache({ttlMs:15000,maxEntries:64});
 const rows200=Array.from({length:200},(_,i)=>({
  nome:`Contato Bench ${i+1}`,
  telefone:`(48) 98000-${String(i).padStart(4,'0')}`,
  whatsapp:`+554898000${String(i).padStart(4,'0')}`,
  campanha_id:415,
  campanha_nome:'Proposta Natal 2026',
  ano:2026,
  data_hora:'2026-11-30 10:00:00',
  status:'finished',
  cliente_uuid:null
 }));
 const reader=()=>({
  campaignsList:p=>cache.execute('list:'+JSON.stringify(p),async()=>({
   source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',as_of:'2026-11-30T15:00:00-03:00',timezone:'America/Sao_Paulo',
   coverage:'complete',total_matching:392,total_unique:392,returned_count:50,has_more:true,next_cursor:'c1.bench.sig',truncated:false,
   rows:Array.from({length:50},(_,i)=>({campaign_id:i+1,name:`Campanha ${i+1}`,category:'proposal',contact_count:500-i})),
   bridge_telemetry:{php_ms:12.4,sql_count:5,sql_ms:4.8}
  })),
  campaignsContacts:p=>cache.execute('contacts:'+JSON.stringify(p),async()=>({
   source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',as_of:'2026-11-30T15:00:00-03:00',timezone:'America/Sao_Paulo',
   profile:'compacto',coverage:'complete',total_matching:1062,total_unique:1050,returned_count:200,has_more:true,next_cursor:'c1.bench2.sig',truncated:false,
   rows:rows200,
   bridge_telemetry:{php_ms:18.2,sql_count:4,sql_ms:8.1}
  })),
  campaignsProposals:p=>cache.execute('proposals:'+JSON.stringify(p),async()=>({
   source:'CRM_UNIVERSAL_PROPOSALS_READ_ONLY',as_of:'2026-11-30T15:00:00-03:00',timezone:'America/Sao_Paulo',
   profile:'compacto',coverage:'partial',total_matching:1206,total_unique:1180,returned_count:50,has_more:true,next_cursor:'c1.bench3.sig',truncated:false,
   rows:rows200.slice(0,50).map(r=>({...r,origem:'legacy_campaign',envio_estado:'unknown',compra_verificada:false})),
   bridge_telemetry:{php_ms:24.1,sql_count:7,sql_ms:11.5}
  })),
  campaignsStatistics:p=>cache.execute('stats:'+JSON.stringify(p),async()=>({
   source:'CRM_UNIVERSAL_CAMPAIGN_STATS_READ_ONLY',as_of:'2026-11-30T15:00:00-03:00',timezone:'America/Sao_Paulo',
   coverage:'partial',group_by:'ano',scope_source:'propostas',
   summary:{raw_records:3510,unique_contacts:3100},total_matching:3510,total_unique:3100,returned_count:3,has_more:false,next_cursor:null,truncated:false,
   rows:[{group_key:'2024',raw_records:1206},{group_key:'2025',raw_records:1242},{group_key:'2026',raw_records:1062}],
   bridge_telemetry:{php_ms:21.0,sql_count:6,sql_ms:9.3}
  })),
  campaignsExportChunk:async({cursor})=>{
   const start=cursor?Number(cursor):0;
   const total=1500;
   const end=Math.min(total,start+500);
   const chunkRows=[];
   for(let i=start;i<end;i++){
    chunkRows.push({nome:`Export ${i+1}`,telefone:`(48) 98100-${String(i%10000).padStart(4,'0')}`,whatsapp:`+554898100${String(i%10000).padStart(4,'0')}`,campanha_id:415,campanha_nome:'Proposta Natal 2026',ano:2026,data_hora:'2026-11-30 10:00:00'});
   }
   return {source:'CRM_UNIVERSAL_CAMPAIGN_READ_ONLY',as_of:'2026-11-30T15:00:00-03:00',timezone:'America/Sao_Paulo',coverage:'complete',total_matching:total,total_unique:total,has_more:end<total,next_cursor:end<total?String(end):null,truncated:false,rows:chunkRows};
  }
 });

 const g=createGateway({
  EVYD_PUBLIC_URL:'http://localhost',
  CRM_BASE_URL:crmUrl,
  EVYD_GATEWAY_KEY:KEY,
  EVYD_ALLOWED_OPERATOR_IDS:'2',
  EVYD_INTERNAL_READ_TOKEN:INTERNAL_TOK,
  EVYD_ENABLE_OPERATOR_FULL_CRM:'1',
  EVYD_CAMPAIGN_INTELLIGENCE_ENABLED:'1',
  EVYD_CAMPAIGN_EXPORT_ENABLED:'1',
  EVYD_CAMPAIGN_EXPORT_ALLOWED_OPERATOR_IDS:'2',
  EVYD_CAMPAIGN_EXPORT_DIR:exportDir
 },{log:()=>{},legacyReader:reader});

 try{
  const call=(path,init)=>g.handle(new Request('http://localhost'+path,init),{host:'localhost'});
  const reg=await(await call('/register',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({redirect_uris:[REDIRECT],token_endpoint_auth_method:'none'})})).json();
  const ver='v'.repeat(43),ch=createHash('sha256').update(ver).digest('base64url');
  const qs=new URLSearchParams({client_id:reg.client_id,redirect_uri:REDIRECT,response_type:'code',code_challenge:ch,code_challenge_method:'S256',state:'b1',resource:'http://localhost/mcp',scope:`crm.read ${SCOPE_CAMPAIGNS_EXPORT}`});
  const html=await(await call('/authorize?'+qs)).text();
  const txn=html.match(/name="txn" value="([^"]+)"/)[1];
  const authRes=await call('/authorize',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({txn,crm_token:'bench-op2-token-0001',action:'approve'}).toString()});
  const code=new URL(authRes.headers.get('location')).searchParams.get('code');
  const tokens=await(await call('/token',{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:new URLSearchParams({grant_type:'authorization_code',code,redirect_uri:REDIRECT,client_id:reg.client_id,code_verifier:ver,resource:'http://localhost/mcp'}).toString()})).json();

  const client=new Client({name:'campaign-bench',version:'1.0.0'});
  const transport=new StreamableHTTPClientTransport(new URL('http://localhost/mcp'),{
   fetch:(u,init)=>g.handle(new Request(u,init),{host:'localhost'}),
   requestInit:{headers:{Authorization:'Bearer '+tokens.access_token}}
  });
  await client.connect(transport);

  const scenarios=[
   {name:'crm_campanhas_listar',args:{limite:50}},
   {name:'crm_campanhas_contatos',args:{campanha_id:415,ano:2026,limite:200}},
   {name:'crm_propostas_listar',args:{ano:2024,comprou:false,comprou_no_ano:2026,limite:50}},
   {name:'crm_campanhas_estatisticas',args:{fonte:'propostas',agrupar_por:'ano',anos:[2024,2025,2026]}}
  ];

  const report={scenarios:{},streaming_export_1500_rows:{},memory_mb:{}};
  for(const s of scenarios){
   const t0=performance.now();
   const coldRes=await client.callTool({name:s.name,arguments:s.args});
   const coldMs=+(performance.now()-t0).toFixed(2);
   const warmTimes=[];
   let lastWarm=null;
   for(let i=0;i<20;i++){
    const tw0=performance.now();
    lastWarm=await client.callTool({name:s.name,arguments:s.args});
    warmTimes.push(performance.now()-tw0);
   }
   report.scenarios[s.name]={
    cold_gateway_ms:coldMs,
    warm_p50_ms:pct(warmTimes,0.5),
    warm_p95_ms:pct(warmTimes,0.95),
    cold_cache_hit:Boolean(coldRes.structuredContent?.bridge_telemetry?.cache_hit),
    warm_cache_hit:Boolean(lastWarm?.structuredContent?.bridge_telemetry?.cache_hit),
    response_bytes:Buffer.byteLength(JSON.stringify(coldRes.structuredContent),'utf8')
   };
  }

  const te0=performance.now();
  const expRes=await client.callTool({name:'crm_campanhas_exportar_contatos',arguments:{fonte:'contatos',formato:'csv',ano:2026}});
  const expMs=+(performance.now()-te0).toFixed(2);
  report.streaming_export_1500_rows={
   gateway_ms:expMs,
   exported_rows:expRes.structuredContent.exported_rows,
   file_bytes:expRes.structuredContent.bytes,
   response_bytes:Buffer.byteLength(JSON.stringify(expRes.structuredContent),'utf8')
  };

  const mem=process.memoryUsage();
  report.memory_mb={
   rss:+(mem.rss/1048576).toFixed(2),
   heap_used:+(mem.heapUsed/1048576).toFixed(2)
  };
  report.perf_snapshot=g.perf.snapshot();

  console.log(JSON.stringify(report,null,2));
  await client.close();
 }finally{
  await g.close();
  await new Promise(r=>crm.close(r));
  await rm(exportDir,{recursive:true,force:true});
 }
}

main().catch(e=>{console.error(e);process.exit(1)});
