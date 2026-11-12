// One explicit command owns one durable reference. No response becomes a POST retry.
const UUID=/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i;
const SCOPES=new Set(['full_cadence','initial_whatsapp_only']);
const STATES=new Set(['accepted','queued','processing','scheduled','blocked','failed','expired']);
const SCOPE_ERRORS=new Set(['PROPOSAL_INITIAL_ONLY_CONFIRMATION_REQUIRED','PROPOSAL_DELIVERY_SCOPE_CHANGED']);
const CONTRACT={'X-Evydencia-Proposal-Contract':'2'};
const data=response=>response?.json&&typeof response.json.data==='object'&&!Array.isArray(response.json.data)?response.json.data:null;
const iso=value=>typeof value==='string'&&Number.isFinite(Date.parse(value))?new Date(value).toISOString():null;
const result=(resolution,requestId,extra={})=>({scheduled:resolution==='confirmed',
 status:resolution==='confirmed'?'scheduled':resolution,resolution,request_id:requestId??null,delivery_scope:'unknown',...extra});
const pending=(id,extra={})=>result('inconclusive',id,{
 message:'Verificando o protocolo. O CRM fará o processamento; não repita o envio.',...extra});
const rejected=(id,code,message,extra={})=>result('rejected',id,{error_code:code,message,...extra});
const unavailable=(code,message,extra={})=>result('inconclusive',null,{status:'unavailable',error_code:code,message,...extra});
const confirmed=(id,d)=>result('confirmed',id,{status:'scheduled',delivery_scope:d.delivery_scope,
 dispatch_uuid:d.dispatch_uuid,scheduled_at:iso(d.scheduled_at),replay:d.replay===true,
 ...(typeof d.activity_url==='string'?{activity_url:d.activity_url}:{}),
 message:d.delivery_scope==='full_cadence'
  ?'Proposta completa agendada. O protocolo confirma o agendamento, não a entrega.'
  :'Somente o WhatsApp inicial foi agendado, sem acompanhamentos. O protocolo não confirma entrega.'});
const accepted=(id,d)=>pending(id,{accepted:true,status:d.status,accepted_at:iso(d.accepted_at),
 expires_at:iso(d.expires_at),requested_delivery_scope:d.requested_delivery_scope,poll_after_ms:2000,
 ...(new Set(['pending','accepted','delivered','read','unknown']).has(d.provider_status)?{provider_status:d.provider_status}:{}),
 message:'Solicitação recebida. O CRM processará e recuperará esta referência automaticamente. Aceite não comprova envio ou entrega.'});
const changed=(id,intent,fingerprint)=>{
 if(intent?.command_fingerprint===fingerprint)return null;
 return pending(id,{http_status:409,error_code:intent?.command_fingerprint
  ?'IDEMPOTENCY_PAYLOAD_MISMATCH':'PROPOSAL_REQUEST_PAYLOAD_UNVERIFIED',
  message:'Esta referência pertence a um comando diferente ou histórico sem prova de equivalência. Consulte o protocolo original; nenhum novo POST foi feito.'});
};

export function createProposalDispatcher({journal,actor,preview,schedule,outcome}){
 async function consult(requestId){
  if(typeof requestId!=='string'||!UUID.test(requestId))return unavailable('PROPOSAL_REQUEST_INVALID','Referência inválida.');
  requestId=requestId.toLowerCase();
  let intent=null;
  try{
   if(journal.available)intent=await journal.byRequest({actor,requestId});
   if(intent?.outcome?.resolution==='rejected')return rejected(requestId,intent.outcome.error_code,'A solicitação foi recusada antes do agendamento.');
   const response=await outcome(requestId),d=data(response);
   if(!response.ok||!d||d.proposal_request_id!==requestId)return pending(requestId);
   if(d.resolution==='rejected'){
    const code=typeof d.reason==='string'&&/^[A-Za-z][A-Za-z0-9_]{0,99}$/.test(d.reason)
     ?d.reason.toUpperCase():'PROPOSAL_REQUEST_REJECTED';
    if(intent)await journal.settle(intent,{resolution:'rejected',error_code:code});
    return rejected(requestId,code,'A solicitação foi recusada antes do agendamento.');
   }
   if(d.accepted_at&&STATES.has(d.status)&&iso(d.accepted_at)&&SCOPES.has(d.requested_delivery_scope)
     &&(!intent||intent.delivery_scope===d.requested_delivery_scope)){
    if(d.resolution!=='confirmed'||d.status!=='scheduled')return accepted(requestId,d);
   }
   if(d.resolution!=='confirmed'||d.status!=='scheduled'||!UUID.test(d.dispatch_uuid)
     ||!SCOPES.has(d.delivery_scope)||(intent&&intent.delivery_scope!==d.delivery_scope))return pending(requestId);
   if(intent)await journal.settle(intent,{resolution:'confirmed',dispatch_uuid:d.dispatch_uuid,
    delivery_scope:d.delivery_scope,scheduled_at:iso(d.scheduled_at)});
   return confirmed(requestId,d);
  }catch{return pending(requestId)}
 }

 async function send({phone,name=null,confirmedByOperator=false,allowInitialOnly=false,resendMode='normal',requestId}={}){
  if(confirmedByOperator!==true)return rejected(null,'OPERATOR_CONFIRMATION_REQUIRED','É necessário um pedido explícito do operador para este destinatário.');
  if(resendMode!=='normal')return rejected(null,'PROPOSAL_RESEND_REQUIRES_SEPARATE_FLOW','Reenvios e reativações exigem o fluxo específico.');
  if(typeof allowInitialOnly!=='boolean')return rejected(null,'PROPOSAL_SCOPE_INVALID','Informe a modalidade pretendida.');
  if(requestId!==undefined&&(typeof requestId!=='string'||!UUID.test(requestId)))return unavailable('PROPOSAL_REQUEST_INVALID','Referência inválida.');
  if(!journal.available)return unavailable('PROPOSAL_JOURNAL_UNAVAILABLE','O envio está indisponível até concluir a configuração operacional.');
  const requestedScope=allowInitialOnly?'initial_whatsapp_only':'full_cadence';
  let intent=null,phase='journal';
  try{
   const commandFingerprint=journal.fingerprint(actor,{version:2,phone,name,delivery_scope:requestedScope,
    allow_initial_only:allowInitialOnly,resend_mode:resendMode});
   if(requestId){
    const existing=await journal.byRequest({actor,requestId});
    if(existing)return changed(requestId,existing,commandFingerprint)??consult(requestId);
   }
   const previous=await journal.latest({actor,phone});
   if(previous&&previous.outcome?.resolution!=='rejected'){
    return changed(previous.request_id,previous,commandFingerprint)??consult(previous.request_id);
   }
   phase='preview';
   const response=await preview({phone,name}),p=data(response);
   if(!response.ok){
    const upstream=response.json?.error;
    const code=typeof upstream?.code==='string'&&/^[A-Z][A-Z0-9_]{0,99}$/.test(upstream.code)
     ?upstream.code:'PROPOSAL_PREVIEW_UNAVAILABLE';
    return unavailable(code,'A prévia oficial recusou a solicitação; nenhum agendamento foi iniciado.',
     {http_status:response.status,upstream_phase:'preview',retryable:upstream?.retryable===true});
   }
   if(!p||!SCOPES.has(p.delivery_scope))return unavailable('PROPOSAL_DELIVERY_SCOPE_UNAVAILABLE','Não foi possível confirmar a modalidade da proposta.');
   if(p.ready!==true)return unavailable('PROPOSAL_FLOW_UNAVAILABLE','A proposta está indisponível para este destinatário.');
   const durable=p.contract_version===2;
   if(durable&&(typeof p.preview_token!=='string'||p.preview_token.length<1||p.preview_token.length>2048
     ||!Array.isArray(p.authorized_delivery_scopes)||!p.authorized_delivery_scopes.includes(requestedScope))){
    return unavailable('PROPOSAL_PREVIEW_INVALID','A autorização oficial da prévia não pôde ser comprovada.');
   }
   if(!durable&&p.delivery_scope!==requestedScope){
    const code=requestedScope==='full_cadence'?'PROPOSAL_INITIAL_ONLY_CONFIRMATION_REQUIRED':'PROPOSAL_DELIVERY_SCOPE_CHANGED';
    return rejected(null,code,requestedScope==='full_cadence'
     ?'A régua está limitada. Autorize explicitamente somente o WhatsApp inicial para continuar.'
     :'A régua completa voltou a ficar disponível. Faça um novo pedido para enviar a proposta completa.',
     {http_status:409,delivery_scope:p.delivery_scope});
   }
   const fingerprint=journal.fingerprint(actor,{command_fingerprint:commandFingerprint,
    variant:p.selection?.variant??null,campaign_id:p.selection?.campaign_id??p.campaign_id??null,message_preview:p.message_preview??null});
   phase='journal';
   const started=await journal.begin({actor,phone,fingerprint,commandFingerprint,deliveryScope:requestedScope,requestId});
   intent=started.intent;
   if(!started.created)return intent?(changed(intent.request_id,intent,commandFingerprint)??consult(intent.request_id)):pending(requestId);
   const sent=await schedule({request_id:intent.request_id,phone,name,resend_mode:'normal',allow_initial_only:allowInitialOnly,
    ...(durable?{preview_token:p.preview_token}:{})},
    {'X-Idempotency-Key':intent.request_id,'X-Request-ID':intent.request_id,...(durable?CONTRACT:{})});
   const d=data(sent);
   if(!sent.ok){
    const code=sent.json?.error?.code;
    if(sent.status===409&&SCOPE_ERRORS.has(code)){
     await journal.settle(intent,{resolution:'rejected',error_code:code});
     return rejected(intent.request_id,code,'A modalidade mudou. Faça um novo pedido explícito.',{http_status:409});
    }
    return pending(intent.request_id,{http_status:sent.status});
   }
   if(durable){
    if(sent.status!==202||!d||d.status!=='accepted'||d.request_id!==intent.request_id
      ||d.requested_delivery_scope!==requestedScope||!iso(d.accepted_at)||!iso(d.expires_at)
      ||Date.parse(d.accepted_at)>=Date.parse(d.expires_at))return pending(intent.request_id);
    return accepted(intent.request_id,d);
   }
   if(!d||d.status!=='scheduled'||!UUID.test(d.dispatch_uuid)||d.delivery_scope!==requestedScope)return pending(intent.request_id);
   await journal.settle(intent,{resolution:'confirmed',dispatch_uuid:d.dispatch_uuid,
    delivery_scope:d.delivery_scope,scheduled_at:iso(d.scheduled_at)});
   return confirmed(intent.request_id,d);
  }catch(error){
   if(intent)return pending(intent.request_id);
   if(phase==='preview')return unavailable('PROPOSAL_PREVIEW_UNAVAILABLE',
    'A prévia oficial não respondeu de forma verificável. Nenhum POST de agendamento foi feito.',
    {upstream_phase:'preview',cause:['AbortError','TimeoutError'].includes(error?.name)?'timeout':'transport_or_contract'});
   return unavailable('PROPOSAL_JOURNAL_UNAVAILABLE','Não foi possível preparar uma referência segura. Consulte o resultado antes de qualquer nova tentativa.');
  }
 }
 return {send,consult};
}