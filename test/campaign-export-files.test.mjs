// Private operational campaign export tests (UTF-8 BOM, CSV formula neutralization,
// chunked streaming >1,050 rows, expiry, revocation, cross-operator isolation, symlink/path guards, janitor).
import test from 'node:test';
import assert from 'node:assert/strict';
import {createHash} from 'node:crypto';
import {mkdtemp,mkdir,readFile,rm,symlink,writeFile,utimes} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join,resolve} from 'node:path';
import {
 assertPrivateCampaignExportDir,
 generatePrivateCampaignExport,
 neutralizeCsvCell,
 purgeExpiredCampaignExports,
 readCampaignExportForOperator,
 revokeCampaignExportForOperator,
 startCampaignExportJanitor
} from '../src/campaign-export-files.mjs';

async function makeTempDir(prefix){
 const base=await mkdtemp(join(tmpdir(),prefix));
 if(process.platform!=='win32'){
  const {chmod}=await import('node:fs/promises');
  await chmod(base,0o700);
 }
 return base;
}

test('OWASP CSV formula-injection neutralization prefixes =, +, -, @, tab, CR and leading whitespace',()=>{
 assert.equal(neutralizeCsvCell('=SUM(A1:A10)'),"'=SUM(A1:A10)");
 assert.equal(neutralizeCsvCell('+cmd|calc'),"'+cmd|calc");
 assert.equal(neutralizeCsvCell('-2+3'),"'-2+3");
 assert.equal(neutralizeCsvCell('@SUM(1+1)'),"'@SUM(1+1)");
 assert.equal(neutralizeCsvCell('\t=1+1'),"'\t=1+1");
 assert.equal(neutralizeCsvCell('   =HYPERLINK("http://evil")'),'"\'   =HYPERLINK(""http://evil"")"');
 assert.equal(neutralizeCsvCell('\r=1+1'),'"\'\r=1+1"');
 assert.equal(neutralizeCsvCell('Maria Conceição, São José'),'"Maria Conceição, São José"');
 assert.equal(neutralizeCsvCell('João Paulo'), 'João Paulo');
 assert.equal(neutralizeCsvCell(null),'');
});

test('streaming CSV export handles >1,050 rows across multiple chunks, UTF-8 BOM, Portuguese accents, formula neutralization and SHA-256',async()=>{
 const dir=await makeTempDir('evy-camp-exp-csv-');
 try{
  const totalRows=1250;
  let chunkCalls=0;
  const result=await generatePrivateCampaignExport({
   directory:dir,
   operatorId:'2',
   format:'csv',
   ttlMs:3600_000,
   fetchChunk:async({cursor,limit})=>{
    chunkCalls++;
    const start=cursor?Number(cursor):0;
    const end=Math.min(totalRows,start+Math.min(limit,500));
    const rows=[];
    for(let i=start;i<end;i++){
     rows.push({
      nome:i===0?'=HYPERLINK("http://x","Malicioso")':(i===1?'Conceição Ângela São José':`Contato Sintético ${i+1}`),
      telefone:`(48) 99999-${String(i%10000).padStart(4,'0')}`,
      whatsapp:`+554899999${String(i%10000).padStart(4,'0')}`,
      campanha_id:415,
      campanha_nome:'Proposta Natal 2026',
      ano:2026,
      data_hora:'2026-11-30 10:00:00'
     });
    }
    return {
     as_of:'2026-11-30T15:00:00-03:00',
     total_matching:totalRows,
     total_unique:totalRows,
     has_more:end<totalRows,
     next_cursor:end<totalRows?String(end):null,
     coverage:'complete',
     rows
    };
   }
  });

  assert.equal(chunkCalls,3,'streamed across 3 chunks');
  assert.equal(result.exported_rows,1250);
  assert.equal(result.format,'csv');
  assert.equal(result.operator_id,'2');
  assert.match(result.sha256,/^[a-f0-9]{64}$/);

  const file=await readCampaignExportForOperator(dir,result.export_id,'2');
  const chunks=[];
  for await(const c of file.createStream())chunks.push(c);
  const rawBuf=Buffer.concat(chunks);
  assert.equal(createHash('sha256').update(rawBuf).digest('hex'),result.sha256,'SHA-256 matches streamed file byte-for-byte');
  // UTF-8 BOM check
  assert.equal(rawBuf[0],0xef);
  assert.equal(rawBuf[1],0xbb);
  assert.equal(rawBuf[2],0xbf);
  const text=rawBuf.toString('utf8');
  assert.ok(text.includes('Conceição Ângela São José'),'Portuguese UTF-8 accents preserved');
  assert.ok(text.includes('"\'=HYPERLINK(""http://x"",""Malicioso"")",'),'CSV formula neutralized');
  const lines=text.trim().split('\r\n');
  assert.equal(lines.length,1251,'1 header + 1250 rows');

  // Manifest file MUST NOT contain customer PII
  const metaRaw=await readFile(join(dir,`campaign-export-${result.export_id}.meta.json`),'utf8');
  assert.ok(!metaRaw.includes('Conceição')&&!metaRaw.includes('99999'),'manifest stores zero PII');
 }finally{
  await rm(dir,{recursive:true,force:true});
 }
});

test('JSON export streams valid JSON with metadata and enforces cross-operator isolation, expiry and revocation',async()=>{
 const dir=await makeTempDir('evy-camp-exp-json-');
 try{
  let fakeNow=Date.parse('2026-11-30T18:00:00Z');
  const exp=await generatePrivateCampaignExport({
   directory:dir,
   operatorId:'2',
   format:'json',
   ttlMs:120_000,
   now:()=>fakeNow,
   fetchChunk:async()=>({
    as_of:'2026-11-30T15:00:00-03:00',
    total_matching:2,
    total_unique:2,
    has_more:false,
    next_cursor:null,
    coverage:'complete',
    rows:[{nome:'Cliente A',whatsapp:'+5548999990001'},{nome:'Cliente B',whatsapp:'+5548999990002'}]
   })
  });

  // Cross-operator read MUST fail closed
  await assert.rejects(
   ()=>readCampaignExportForOperator(dir,exp.export_id,'7',{nowMs:fakeNow+1000}),
   /campaign_export_forbidden/
  );
  // Cross-operator revoke MUST fail closed
  await assert.rejects(
   ()=>revokeCampaignExportForOperator(dir,exp.export_id,'7'),
   /campaign_export_forbidden/
  );

  // Valid owner read
  const okRead=await readCampaignExportForOperator(dir,exp.export_id,'2',{nowMs:fakeNow+1000});
  const bufs=[];
  for await(const c of okRead.createStream())bufs.push(c);
  const parsed=JSON.parse(Buffer.concat(bufs).toString('utf8'));
  assert.equal(parsed.format,'json');
  assert.equal(parsed.rows.length,2);
  assert.equal(parsed.meta.exported_rows,2);

  // Expired read MUST fail closed
  await assert.rejects(
   ()=>readCampaignExportForOperator(dir,exp.export_id,'2',{nowMs:fakeNow+180_000}),
   /campaign_export_expired/
  );

  // Revoke by owner removes payload and marks revoked
  const rev=await revokeCampaignExportForOperator(dir,exp.export_id,'2');
  assert.equal(rev.revoked,true);
  await assert.rejects(
   ()=>readCampaignExportForOperator(dir,exp.export_id,'2',{nowMs:fakeNow+1000}),
   /campaign_export_revoked/
  );
 }finally{
  await rm(dir,{recursive:true,force:true});
 }
});

test('path traversal, invalid export ID, checkout directory and janitor purge behave fail-closed',async()=>{
 const dir=await makeTempDir('evy-camp-exp-sec-');
 try{
  await assert.rejects(()=>readCampaignExportForOperator(dir,'../etc/passwd','2'),/campaign_export_invalid_id/);
  await assert.rejects(()=>readCampaignExportForOperator(dir,'not-a-uuid','2'),/campaign_export_invalid_id/);
  // Inside repo checkout MUST be rejected
  await assert.rejects(()=>assertPrivateCampaignExportDir(resolve(process.cwd(),'docs')),/campaign_export_private_directory_inside_checkout/);
  // Relative directory MUST be rejected
  await assert.rejects(()=>assertPrivateCampaignExportDir('relative/path'),/campaign_export_private_directory_unconfigured/);

  // Janitor purges expired owned files and ignores unrelated files
  const expiredUuid='11111111-2222-4333-8444-555555555555';
  const expiredFile=join(dir,`campaign-export-${expiredUuid}.csv`);
  const foreignFile=join(dir,'keep-me.txt');
  await writeFile(expiredFile,'old');
  await writeFile(foreignFile,'unrelated');
  const oldTime=new Date(Date.now()-7200_000);
  await utimes(expiredFile,oldTime,oldTime);

  const sweepRes=await purgeExpiredCampaignExports(dir,{ttlMs:3600_000,dryRun:false});
  assert.equal(sweepRes.inspected,1);
  assert.equal(sweepRes.deleted,1);
  assert.equal(sweepRes.contains_personal_data,false);
  assert.equal(await readFile(foreignFile,'utf8'),'unrelated','foreign file untouched');

  // Janitor timer starts and stops cleanly
  const janitor=startCampaignExportJanitor(dir,{intervalMs:60_000,ttlMs:3600_000,startOnBoot:false});
  const s=await janitor.sweep();
  assert.equal(s.status,'ok');
  janitor.stop();
  const sAfter=await janitor.sweep();
  assert.equal(sAfter.status,'stopped');

  // Symlink root rejection (best-effort on Windows if symlink privilege unavailable)
  const linkTarget=await makeTempDir('evy-camp-exp-target-');
  const linkPath=join(dir,'linked-dir');
  let linkCreated=false;
  try{
   await symlink(linkTarget,linkPath,'junction');
   linkCreated=true;
  }catch{
   // Windows without Developer Mode may disallow symlink creation
  }
  if(linkCreated){
   await assert.rejects(()=>assertPrivateCampaignExportDir(linkPath),/campaign_export_private_directory_insecure/);
  }
  await rm(linkTarget,{recursive:true,force:true});
 }finally{
  await rm(dir,{recursive:true,force:true});
 }
});
