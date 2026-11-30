// Private operational campaign export storage (CSV/JSON) — separate from Meta Ads CSV.
// Security invariants:
//  - Directory MUST be absolute, non-symlink, outside Git checkout (realpath), mode 0700 on POSIX.
//  - Exclusive temp file creation ('wx', 0o600) + atomic rename.
//  - CSV UTF-8 BOM for Excel + strict formula-injection neutralization (=, +, -, @, \t, \r).
//  - Manifest stores aggregate metadata only (NEVER customer PII).
//  - Download/revoke strictly enforce operator ownership, expiry, revocation, and path-traversal guards.
import {createHash,randomUUID} from 'node:crypto';
import {createReadStream} from 'node:fs';
import {lstat,open,readdir,readFile,realpath,rename,unlink} from 'node:fs/promises';
import {dirname,isAbsolute,join,relative,resolve} from 'node:path';
import {fileURLToPath} from 'node:url';

export const CAMPAIGN_EXPORT_DEFAULT_TTL_MS=60*60*1000; // 1 hour
export const CAMPAIGN_EXPORT_JANITOR_INTERVAL_MS=15*60*1000;
const MIN_TTL_MS=60_000;
const MAX_TTL_MS=24*60*60*1000;
const MAX_EXPORT_BYTES=25*1024*1024; // 25 MiB safety ceiling
const MAX_EXPORT_ROWS=100_000;

const UUID_RE=/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const OWNED_FILE_RE=/^campaign-export-[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.(csv|json|meta\.json|tmp)$/i;
const REPO_ROOT=resolve(dirname(fileURLToPath(import.meta.url)),'..');

export function neutralizeCsvCell(raw){
 if(raw===null||raw===undefined)return '';
 let s=typeof raw==='object'?JSON.stringify(raw):String(raw);
 s=s.replace(/\u0000/g,'');
 // Neutralize spreadsheet formula injection even when preceded by spaces or control chars.
 if(/^[\s]*[=+\-@\t\r]/.test(s)){
  s="'"+s;
 }
 if(/[",\r\n]/.test(s)){
  return '"'+s.replaceAll('"','""')+'"';
 }
 return s;
}

export function formatCsvRow(columns,row){
 return columns.map(col=>neutralizeCsvCell(row?.[col])).join(',')+'\r\n';
}

export async function assertPrivateCampaignExportDir(directory){
 if(typeof directory!=='string'||!isAbsolute(directory)){
  throw Error('campaign_export_private_directory_unconfigured');
 }
 let root;
 try{root=await lstat(directory)}
 catch{throw Error('campaign_export_private_directory_unconfigured')}
 if(!root.isDirectory()||root.isSymbolicLink()||(process.platform!=='win32'&&(root.mode&0o077)!==0)){
  throw Error('campaign_export_private_directory_insecure');
 }
 const [privateReal,repoReal]=await Promise.all([realpath(directory),realpath(REPO_ROOT)]);
 const rel=relative(repoReal,privateReal);
 if(rel===''||(!rel.startsWith('..')&&!isAbsolute(rel))){
  throw Error('campaign_export_private_directory_inside_checkout');
 }
 return privateReal;
}

async function assertOwnedRegularFileInside(privateReal,filePath){
 const st=await lstat(filePath).catch(()=>null);
 if(!st||!st.isFile()||st.isSymbolicLink()){
  throw Error('campaign_export_not_found');
 }
 const realFile=await realpath(filePath);
 const rel=relative(privateReal,realFile);
 if(!rel||rel.startsWith('..')||isAbsolute(rel)){
  throw Error('campaign_export_path_traversal_blocked');
 }
 return {realFile,stat:st};
}

async function safeUnlink(filePath){
 try{await unlink(filePath)}
 catch(err){
  if(err?.code==='ENOENT')return;
  if(process.platform==='win32'&&(err?.code==='EPERM'||err?.code==='EBUSY')){
   for(let i=0;i<5;i++){
    const st=await lstat(filePath).catch(()=>null);
    if(!st)return;
    await new Promise(r=>setTimeout(r,10));
   }
  }
  throw err;
 }
}

/**
 * Stream campaign contacts/proposals across paginated cursor chunks into a private CSV or JSON file.
 * Never buffers the full dataset in memory and never raises MAX_BRIDGE_STDOUT_BYTES.
 */
export async function generatePrivateCampaignExport({
 directory,
 operatorId,
 format='csv',
 ttlMs=CAMPAIGN_EXPORT_DEFAULT_TTL_MS,
 maxRows=MAX_EXPORT_ROWS,
 maxBytes=MAX_EXPORT_BYTES,
 fetchChunk,
 now=()=>Date.now()
}){
 if(typeof operatorId!=='string'||!operatorId.trim())throw Error('campaign_export_missing_operator');
 const fmt=format==='json'?'json':'csv';
 if(!Number.isSafeInteger(ttlMs)||ttlMs<MIN_TTL_MS||ttlMs>MAX_TTL_MS){
  throw Error('campaign_export_invalid_ttl');
 }
 const privateReal=await assertPrivateCampaignExportDir(directory);
 // Best-effort purge of expired files before creating a new export
 await purgeExpiredCampaignExports(directory,{nowMs:now(),ttlMs,dryRun:false}).catch(()=>{});

 const exportId=randomUUID();
 const tmpPath=join(privateReal,`campaign-export-${exportId}.tmp`);
 const finalPath=join(privateReal,`campaign-export-${exportId}.${fmt}`);
 const metaTmpPath=join(privateReal,`campaign-export-${exportId}.meta.tmp`);
 const metaPath=join(privateReal,`campaign-export-${exportId}.meta.json`);

 const hash=createHash('sha256');
 let bytesWritten=0;
 let exportedRows=0;
 let totalMatching=0;
 let totalUnique=0;
 let asOf=new Date(now()).toISOString();
 let coverage='complete';
 let coverageBySource={};
 let truncated=false;
 let warnings=[];
 let columns=null;

 const fd=await open(tmpPath,'wx',0o600);
 const writeChunk=async str=>{
  const buf=Buffer.from(str,'utf8');
  bytesWritten+=buf.byteLength;
  if(bytesWritten>maxBytes){
   throw Error('campaign_export_size_limit_exceeded');
  }
  hash.update(buf);
  await fd.writeFile(buf);
 };

 try{
  let cursor=null;
  let pageCount=0;
  const maxPages=Math.ceil(maxRows/500)+5;

  if(fmt==='csv'){
   // UTF-8 BOM for proper Portuguese accent rendering in Microsoft Excel
   await writeChunk('\uFEFF');
  }else{
   await writeChunk('{"format":"json","rows":[');
  }

  for(;;){
   pageCount++;
   if(pageCount>maxPages){
    truncated=true;
    warnings.push('export_page_limit_reached');
    break;
   }
   const chunk=await fetchChunk({cursor,limit:1000});
   if(!chunk||typeof chunk!=='object'||!Array.isArray(chunk.rows)){
    throw Error('campaign_export_invalid_chunk');
   }
   if(pageCount===1){
    totalMatching=Number.isSafeInteger(chunk.total_matching)?chunk.total_matching:chunk.rows.length;
    totalUnique=Number.isSafeInteger(chunk.total_unique)?chunk.total_unique:chunk.rows.length;
    if(typeof chunk.as_of==='string'&&chunk.as_of)asOf=chunk.as_of;
    if(typeof chunk.coverage==='string')coverage=chunk.coverage;
    if(chunk.coverage_by_source&&typeof chunk.coverage_by_source==='object')coverageBySource=chunk.coverage_by_source;
    if(Array.isArray(chunk.warnings))warnings.push(...chunk.warnings);
   }else{
    if(chunk.coverage==='partial')coverage='partial';
   }
   if(chunk.truncated)truncated=true;

   for(const row of chunk.rows){
    if(exportedRows>=maxRows){
     truncated=true;
     warnings.push('export_row_limit_reached');
     break;
    }
    if(fmt==='csv'){
     if(columns===null){
      columns=Object.keys(row||{});
      if(columns.length>0){
       await writeChunk(columns.map(c=>neutralizeCsvCell(c)).join(',')+'\r\n');
      }
     }
     if(columns.length>0){
      await writeChunk(formatCsvRow(columns,row));
     }
    }else{
     const prefix=exportedRows===0?'':',';
     await writeChunk(prefix+JSON.stringify(row));
    }
    exportedRows++;
   }

   if(exportedRows>=maxRows||!chunk.has_more||!chunk.next_cursor){
    break;
   }
   cursor=chunk.next_cursor;
  }

  if(fmt==='csv'&&columns===null){
   // Empty result set still produces a valid header-only CSV
   await writeChunk('nome,telefone,whatsapp,campanha_id,campanha_nome,ano,data_hora,status,cliente_uuid\r\n');
  }
  if(fmt==='json'){
   await writeChunk('],"meta":'+JSON.stringify({as_of:asOf,total_matching:totalMatching,total_unique:totalUnique,exported_rows:exportedRows,coverage})+'}');
  }
 }catch(err){
  await fd.close().catch(()=>{});
  await safeUnlink(tmpPath).catch(()=>{});
  throw err;
 }
 await fd.close();

 const sha256=hash.digest('hex');
 const createdAtMs=now();
 const expiresAtMs=createdAtMs+ttlMs;
 const manifest={
  export_id:exportId,
  operator_id:String(operatorId),
  format:fmt,
  content_type:fmt==='csv'?'text/csv; charset=utf-8':'application/json; charset=utf-8',
  ext:fmt,
  sha256,
  bytes:bytesWritten,
  total_matching:totalMatching,
  total_unique:totalUnique,
  exported_rows:exportedRows,
  as_of:asOf,
  created_at:new Date(createdAtMs).toISOString(),
  expires_at:new Date(expiresAtMs).toISOString(),
  revoked:false,
  coverage,
  coverage_by_source:coverageBySource,
  truncated
 };

 try{
  await rename(tmpPath,finalPath);
  const mfd=await open(metaTmpPath,'wx',0o600);
  try{await mfd.writeFile(JSON.stringify(manifest),{encoding:'utf8'})}
  finally{await mfd.close()}
  await rename(metaTmpPath,metaPath);
 }catch(err){
  await safeUnlink(tmpPath).catch(()=>{});
  await safeUnlink(finalPath).catch(()=>{});
  await safeUnlink(metaTmpPath).catch(()=>{});
  throw err;
 }

 return {
  ...manifest,
  warnings:[...new Set(warnings)]
 };
}

export async function readCampaignExportForOperator(directory,exportId,operatorId,{nowMs=Date.now()}={}){
 if(typeof exportId!=='string'||!UUID_RE.test(exportId)){
  throw Error('campaign_export_invalid_id');
 }
 if(typeof operatorId!=='string'||!operatorId.trim()){
  throw Error('campaign_export_forbidden');
 }
 const privateReal=await assertPrivateCampaignExportDir(directory);
 const metaPath=join(privateReal,`campaign-export-${exportId}.meta.json`);
 const {realFile:realMeta}=await assertOwnedRegularFileInside(privateReal,metaPath);
 let meta;
 try{meta=JSON.parse(await readFile(realMeta,'utf8'))}
 catch{throw Error('campaign_export_not_found')}

 if(String(meta.operator_id)!==String(operatorId)){
  throw Error('campaign_export_forbidden');
 }
 if(meta.revoked===true){
  throw Error('campaign_export_revoked');
 }
 const expMs=Date.parse(meta.expires_at);
 if(!Number.isFinite(expMs)||nowMs>=expMs){
  throw Error('campaign_export_expired');
 }
 const ext=meta.format==='json'?'json':'csv';
 const dataPath=join(privateReal,`campaign-export-${exportId}.${ext}`);
 const {realFile:realData,stat}=await assertOwnedRegularFileInside(privateReal,dataPath);
 return {
  manifest:meta,
  size:stat.size,
  createStream:()=>createReadStream(realData)
 };
}

export async function revokeCampaignExportForOperator(directory,exportId,operatorId){
 if(typeof exportId!=='string'||!UUID_RE.test(exportId)){
  throw Error('campaign_export_invalid_id');
 }
 const privateReal=await assertPrivateCampaignExportDir(directory);
 const metaPath=join(privateReal,`campaign-export-${exportId}.meta.json`);
 const {realFile:realMeta}=await assertOwnedRegularFileInside(privateReal,metaPath);
 let meta;
 try{meta=JSON.parse(await readFile(realMeta,'utf8'))}
 catch{throw Error('campaign_export_not_found')}

 if(String(meta.operator_id)!==String(operatorId)){
  throw Error('campaign_export_forbidden');
 }
 const ext=meta.format==='json'?'json':'csv';
 const dataPath=join(privateReal,`campaign-export-${exportId}.${ext}`);
 await safeUnlink(dataPath).catch(()=>{});
 meta.revoked=true;
 meta.revoked_at=new Date().toISOString();
 const tmpMeta=join(privateReal,`campaign-export-${exportId}.revoke.tmp`);
 const mfd=await open(tmpMeta,'wx',0o600);
 try{await mfd.writeFile(JSON.stringify(meta),{encoding:'utf8'})}
 finally{await mfd.close()}
 await rename(tmpMeta,metaPath);
 return {export_id:exportId,revoked:true};
}

export async function purgeExpiredCampaignExports(directory,{nowMs=Date.now(),ttlMs=CAMPAIGN_EXPORT_DEFAULT_TTL_MS,dryRun=false}={}){
 if(!Number.isFinite(nowMs)||!Number.isSafeInteger(ttlMs)||ttlMs<MIN_TTL_MS||ttlMs>MAX_TTL_MS||typeof dryRun!=='boolean'){
  throw Error('campaign_export_invalid_retention_policy');
 }
 const privateReal=await assertPrivateCampaignExportDir(directory);
 const entries=await readdir(privateReal,{withFileTypes:true});
 let inspected=0,expired=0,deleted=0;
 for(const entry of entries){
  if(!OWNED_FILE_RE.test(entry.name))continue;
  inspected++;
  const child=join(privateReal,entry.name);
  const st=await lstat(child).catch(()=>null);
  if(!st||!st.isFile()||st.isSymbolicLink())continue;
  let isExpired=nowMs-st.mtimeMs>=ttlMs;
  if(!isExpired&&entry.name.endsWith('.meta.json')){
   try{
    const m=JSON.parse(await readFile(child,'utf8'));
    const expMs=Date.parse(m.expires_at);
    if(m.revoked===true||(Number.isFinite(expMs)&&nowMs>=expMs))isExpired=true;
   }catch{}
  }
  if(!isExpired)continue;
  expired++;
  if(!dryRun){
   await safeUnlink(child);
   deleted++;
  }
 }
 return {inspected,expired,deleted,dry_run:dryRun,contains_personal_data:false};
}

export function startCampaignExportJanitor(directory,{
 intervalMs=CAMPAIGN_EXPORT_JANITOR_INTERVAL_MS,
 ttlMs=CAMPAIGN_EXPORT_DEFAULT_TTL_MS,
 purge=purgeExpiredCampaignExports,
 onError=()=>{},
 onResult=()=>{},
 setIntervalFn=setInterval,
 clearIntervalFn=clearInterval,
 startOnBoot=true
}={}){
 if(typeof directory!=='string'||!isAbsolute(directory)
    ||!Number.isSafeInteger(intervalMs)||intervalMs<1000||intervalMs>MAX_TTL_MS
    ||!Number.isSafeInteger(ttlMs)||ttlMs<MIN_TTL_MS||ttlMs>MAX_TTL_MS){
  throw Error('campaign_export_invalid_retention_policy');
 }
 let stopped=false,running=false;
 const sweep=async()=>{
  if(stopped||running)return {status:stopped?'stopped':'busy'};
  running=true;
  try{
   const result=await purge(directory,{ttlMs,dryRun:false});
   onResult({inspected:result.inspected,expired:result.expired,deleted:result.deleted});
   return {status:'ok',deleted:result.deleted};
  }catch{
   onError('campaign_export_retention_sweep_failed');
   return {status:'error'};
  }finally{
   running=false;
  }
 };
 const timer=setIntervalFn(()=>{void sweep()},intervalMs);
 timer?.unref?.();
 if(startOnBoot)void sweep();
 return {
  sweep,
  stop(){
   if(stopped)return;
   stopped=true;
   clearIntervalFn(timer);
  }
 };
}
