// Manual Meta Customer List CSV — pure/offline v3, PHONE REQUIRED.
// NO database, HTTP, filesystem, console logging, Meta upload or CRM mutation.
// Source adapter must prove complete purchase/suppression/permission coverage.
// This module MUST NOT be called with unresolved contacts or partial snapshots.
import {createHash} from 'node:crypto';

const DDD = new Set(('11 12 13 14 15 16 17 18 19 21 22 24 27 28 31 32 33 34 35 37 38 41 42 43 44 45 46 47 48 49 51 53 54 55 61 62 63 64 65 66 67 68 69 71 73 74 75 77 79 81 82 83 84 85 86 87 88 89 91 92 93 94 95 96 97 98 99').split(' '));
const MAX_RECORDS = 100_000;
const MAX_CSV_BYTES = 20 * 1024 * 1024;
const REQUIRED_COVERAGE = ['customers_complete','proposals_complete','purchases_2026_complete',
  'suppression_complete','marketing_permission_complete','identity_crosscheck_complete'];
const HEADER = 'email,phone,fn,ln,country';
const CONTROL = /[\u0000-\u001f\u007f]/g;
export const PURCHASE_RULE_ANY_2026 = 'ANY_VALID_PURCHASE_2026';
export const PURCHASE_RULE_NATAL_2026 = 'ANY_VALID_NATAL_PURCHASE_2026';
export const SUPPORTED_PURCHASE_RULES = Object.freeze([PURCHASE_RULE_ANY_2026, PURCHASE_RULE_NATAL_2026]);
export const AUDIENCE_MODE_NON_BUYERS = 'non_buyers';
export const AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION = 'natal_buyers_exclusion';
export const SUPPORTED_AUDIENCE_MODES = Object.freeze([AUDIENCE_MODE_NON_BUYERS, AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION]);
export const META_AUDIENCE_RELEASE_TAG = 'meta-natal-only-isolated-20261209-v2';

export function normalizePhone(raw) {
  if (typeof raw !== 'string' || raw.length > 40) return null;
  const value = raw.trim();
  if (!value || /[^0-9+()\s.\-]/.test(value) || (value.includes('+') && (!value.startsWith('+') || (value.match(/\+/g)||[]).length !== 1))) return null;
  let digits = value.replace(/[\s()+.\-]/g, '');
  if (value.startsWith('+') && !digits.startsWith('55')) return null;
  if (digits.startsWith('00')) {
    if (!digits.startsWith('0055')) return null;
    digits = digits.slice(2);
  }
  const national = [12,13].includes(digits.length) && digits.startsWith('55')
    ? digits.slice(2) : digits;
  if (![10,11].includes(national.length) || !DDD.has(national.slice(0,2))) return null;
  const subscriber = national.slice(2);
  // Brazilian mobile: nine digits beginning 9. Fixed line: eight digits 2–5.
  // An old mobile lacking the ninth digit is ambiguous: do NOT guess it.
  if (subscriber.length === 9 && !/^9\d{8}$/.test(subscriber)) return null;
  if (subscriber.length === 8 && !/^[2-5]\d{7}$/.test(subscriber)) return null;
  return '+55' + national;  // E.164 for exact internal joins.
}

export function formatMetaPhone(raw) {
  const e164 = normalizePhone(raw);
  return e164 === null ? null : e164.slice(1); // Meta CSV: DIGITS ONLY, e.g. 5548999999999.
}

export function normalizeEmail(raw) {
  if (typeof raw !== 'string' || raw.length > 254) return null;
  const email = raw.trim().normalize('NFC').toLowerCase();
  if (/^[=+\-@]/.test(email) || /[\r\n",;\u0000-\u001f]/.test(email)
      || !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return null;
  return email;
}

function normalizeName(raw) {
  if (typeof raw !== 'string' || /^[\s]*[=+\-@]/.test(raw)) return '';
  // Meta FN/LN: lowercase roman letters, without accents/punctuation, for matching.
  const v = raw.normalize('NFKD').replace(/[\u0300-\u036f]/g, '')
    .replace(/[ß]/gi,'ss').replace(/[æ]/gi,'ae').replace(/[œ]/gi,'oe')
    .toLowerCase().replace(CONTROL,' ').replace(/[^a-z ]/g,' ')
    .replace(/\s+/g,' ').trim().slice(0,100);
  return v;
}
function nameParts(name) {
  const parts = name.split(' ').filter(Boolean);
  return {fn:parts[0]||'',ln:parts.slice(1).join(' ')};
}
function csvEscape(raw) {
  const s = String(raw??'');
  return /[",\r\n]/.test(s) ? '"' + s.replaceAll('"','""') + '"' : s;
}
function validateCoverage(c, purchaseRule = PURCHASE_RULE_ANY_2026, audienceMode = AUDIENCE_MODE_NON_BUYERS) {
  if (!SUPPORTED_PURCHASE_RULES.includes(purchaseRule)) {
    throw Error('EXPORT_BLOCKED_UNSUPPORTED_PURCHASE_RULE');
  }
  if (!SUPPORTED_AUDIENCE_MODES.includes(audienceMode)) {
    throw Error('EXPORT_BLOCKED_UNSUPPORTED_AUDIENCE_MODE');
  }
  if (audienceMode === AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION && purchaseRule !== PURCHASE_RULE_NATAL_2026) {
    throw Error('EXPORT_BLOCKED_EXCLUSION_REQUIRES_NATAL_RULE');
  }
  const supported = Array.isArray(c?.supported_purchase_rules)
    ? c.supported_purchase_rules
    : (typeof c?.purchase_rule === 'string' ? [c.purchase_rule] : []);
  const ruleSupported = supported.includes(purchaseRule) || c?.purchase_rule === purchaseRule;
  // Correction 5.2: Natal-only ALWAYS requires explicit purchases_natal_2026_complete === true.
  const natalCompleteOk = purchaseRule !== PURCHASE_RULE_NATAL_2026
    || c?.purchases_natal_2026_complete === true;
  if (!c || typeof c !== 'object' || c.target_year !== 2026
      || !ruleSupported || !natalCompleteOk
      || !/^[A-Za-z0-9_-]{8,96}$/.test(String(c.snapshot_id||''))
      || typeof c.as_of !== 'string' || !Number.isFinite(Date.parse(c.as_of))
      || !REQUIRED_COVERAGE.every(k=>c[k]===true)
      || !c.source_counts || !Number.isSafeInteger(c.source_counts.customers)
      || !Number.isSafeInteger(c.source_counts.proposals)
      || c.source_counts.customers < 0 || c.source_counts.proposals < 0) {
    throw Error('EXPORT_BLOCKED_INCOMPLETE_OR_UNVERIFIED_COVERAGE');
  }
}

/** Snapshot must contain ALL customer/proposal rows and buyer/opt-out evidence.
 *  Each record is either a customer or verified Natal 2026 proposal recipient.
 *  Phone-less records still participate in email-linked buyer/opt-out exclusion;
 *  they NEVER appear in the exported CSV.
 *
 *  Supports explicit versioned purchaseRule ('ANY_VALID_PURCHASE_2026' default,
 *  or 'ANY_VALID_NATAL_PURCHASE_2026') and audienceMode ('non_buyers' default,
 *  or 'natal_buyers_exclusion' derived from the exact same consistent snapshot).
 */
export function buildMetaAudienceCsv({records, coverage, purchaseRule, audienceMode = AUDIENCE_MODE_NON_BUYERS} = {}) {
  const effectiveRule = purchaseRule ?? coverage?.purchase_rule ?? PURCHASE_RULE_ANY_2026;
  validateCoverage(coverage, effectiveRule, audienceMode);
  if (!Array.isArray(records) || records.length > MAX_RECORDS) {
    throw Error('EXPORT_BLOCKED_INVALID_RECORDS');
  }
  const counts={
    input:records.length, customer_records:0, proposal_records:0,
    input_missing_phone:0, input_invalid_phone:0,
    total_identity_groups:0,
    customer_only_groups:0,
    proposal_only_groups:0,
    customer_and_proposal_overlap_groups:0,
    duplicate_identity_rows:0, duplicate_phone_rows_collapsed:0,
    excluded_2026_buyer:0, excluded_natal_2026_buyer:0,
    excluded_non_natal_buyer:0,
    other_2026_product_buyers_reeligible:0,
    excluded_suppressed:0,
    excluded_suppressed_by_reason:{
      purchase_completed_auto:0,
      opt_out:0,
      manual:0,
      other:0,
    },
    // Overlap counters are diagnostic: the exclusion precedence below means
    // excluded_suppressed may be zero even when suppressed buyers exist.
    identity_groups_with_buyer:0,
    identity_groups_with_suppression:0,
    identity_groups_buyer_and_suppressed:0,
    excluded_no_marketing_permission:0, excluded_ambiguous_or_unknown:0,
    excluded_conflicting_customer_ids:0, excluded_no_valid_phone:0,
    dropped_phone_less_rows_in_eligible_groups:0,
    eligible_people:0, export_rows:0,
  };
  const isNatalRule = effectiveRule === PURCHASE_RULE_NATAL_2026;
  const normalized=[];
  for (const r of records) {
    if (!r || typeof r!=='object' || !['customer','proposal_2026'].includes(r.source)
        || !/^[A-Za-z0-9:_-]{1,100}$/.test(String(r.source_id||''))
        || !['verified','ambiguous','unknown'].includes(r.identity_status)
        || !['verified','unavailable'].includes(r.purchase_check_status)
        || !['verified','unavailable'].includes(r.suppression_check_status)
        || !['verified','unavailable'].includes(r.marketing_permission_status)
        || typeof r.bought_2026!=='boolean' || typeof r.suppressed!=='boolean'
        || typeof r.marketing_allowed!=='boolean'
        || (r.name!=null&&typeof r.name!=='string')
        || (r.phone!=null&&typeof r.phone!=='string')
        || (r.email!=null&&typeof r.email!=='string')) {
      throw Error('EXPORT_BLOCKED_INVALID_RECORD_CONTRACT');
    }
    if (isNatalRule) {
      const natalCheckStatus = r.natal_purchase_check_status ?? r.purchase_check_status;
      const natalIdStatus = r.natal_identity_status ?? r.identity_status;
      if (typeof r.bought_natal_2026 !== 'boolean'
          || !['verified','unavailable'].includes(natalCheckStatus)
          || !['verified','ambiguous','unknown'].includes(natalIdStatus)) {
        throw Error('EXPORT_BLOCKED_INVALID_NATAL_RECORD_CONTRACT');
      }
    }
    const effectivePurchaseStatus = isNatalRule
      ? (r.natal_purchase_check_status ?? r.purchase_check_status)
      : r.purchase_check_status;
    const effectiveIdentityStatus = isNatalRule
      ? (r.natal_identity_status ?? r.identity_status)
      : r.identity_status;
    // Unknown purchase for one person is quarantined, NOT silently deemed
    // a non-buyer and not allowed to stop exports of all unrelated customers.
    // Suppression or lawful-basis verification is still GLOBAL fail-closed.
    if (r.suppression_check_status!=='verified'
        || r.marketing_permission_status!=='verified'
        || (effectivePurchaseStatus!=='verified'
            && effectiveIdentityStatus==='verified')) {
      throw Error('EXPORT_BLOCKED_RECORD_HAS_UNVERIFIED_ELIGIBILITY');
    }
    counts[r.source==='customer'?'customer_records':'proposal_records']++;
    const phone = normalizePhone(r.phone);
    if (!r.phone || !String(r.phone).trim()) counts.input_missing_phone++;
    else if (phone === null) counts.input_invalid_phone++;
    const optOutSuppressed = typeof r.opt_out_suppressed === 'boolean' ? r.opt_out_suppressed : r.suppressed;
    const exclusionAllowed = typeof r.exclusion_allowed === 'boolean' ? r.exclusion_allowed : r.marketing_allowed;
    const suppressionReasons = Array.isArray(r.suppression_reasons)
      ? r.suppression_reasons.filter(x => typeof x === 'string')
      : [];
    normalized.push({
      source:r.source,source_id:r.source_id,
      phone,email:normalizeEmail(r.email),name:normalizeName(r.name),
      bought_2026:r.bought_2026,
      bought_natal_2026:typeof r.bought_natal_2026==='boolean'?r.bought_natal_2026:false,
      suppressed:r.suppressed,
      opt_out_suppressed:optOutSuppressed,
      suppression_reasons:suppressionReasons,
      marketing_allowed:r.marketing_allowed,
      exclusion_allowed:exclusionAllowed,
      identity_status:effectiveIdentityStatus,
    });
  }
  if (counts.customer_records!==coverage.source_counts.customers
      || counts.proposal_records!==coverage.source_counts.proposals) {
    throw Error('EXPORT_BLOCKED_SOURCE_COUNT_MISMATCH');
  }

  // Union-find: O(N alpha(N)). Exact phone/email and verified source ID joins.
  // NEVER deduplicates by last 8 digits of phone.
  // Excluding a buyer/opt-out excludes the entire associated component.
  const parent=normalized.map((_,i)=>i);
  const size=normalized.map(()=>1);
  function root(i) {while(parent[i]!==i) {parent[i]=parent[parent[i]];i=parent[i];}return i;}
  function union(i,j) {
    let a=root(i),b=root(j);
    if(a===b)return;
    if(size[a]<size[b]) [a,b]=[b,a];
    parent[b]=a;size[a]+=size[b];
  }
  const seen=new Map();
  for(let i=0;i<normalized.length;i++) {
    const r=normalized[i];
    for(const key of [r.phone&&'p:'+r.phone,r.email&&'e:'+r.email,
                       's:'+r.source+':'+r.source_id].filter(Boolean)) {
      const prev=seen.get(key);
      if(prev!==undefined)union(prev,i);
      else seen.set(key,i);
    }
  }
  const groups=new Map();
  for(let i=0;i<normalized.length;i++) {
    const id=root(i);
    if(!groups.has(id))groups.set(id,[]);
    groups.get(id).push(normalized[i]);
  }
  const exportRows=[];
  for(const entries of groups.values()) {
    counts.total_identity_groups++;
    const hasCustomer = entries.some(r=>r.source==='customer');
    const hasProposal = entries.some(r=>r.source==='proposal_2026');
    if (hasCustomer && hasProposal) counts.customer_and_proposal_overlap_groups++;
    else if (hasCustomer) counts.customer_only_groups++;
    else if (hasProposal) counts.proposal_only_groups++;

    counts.duplicate_identity_rows+=entries.length-1;
    const anyBroadBuyer=entries.some(r=>r.bought_2026);
    const anyNatalBuyer=entries.some(r=>r.bought_natal_2026);
    const anyBuyer = isNatalRule ? anyNatalBuyer : anyBroadBuyer;
    const anySuppression=entries.some(r=>r.suppressed);
    const anyHumanOptOut=entries.some(r=>r.opt_out_suppressed);
    if(anyBuyer)counts.identity_groups_with_buyer++;
    if(anySuppression)counts.identity_groups_with_suppression++;
    if(anyBuyer&&anySuppression)counts.identity_groups_buyer_and_suppressed++;

    if (audienceMode === AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION) {
      // Complementary exclusion audience: ONLY valid Natal 2026 buyers eligible
      // for exclusion-list processing (human opt-outs ALWAYS excluded).
      if(!anyNatalBuyer){counts.excluded_non_natal_buyer++;continue;}
      if(anyHumanOptOut){counts.excluded_suppressed++;continue;}
      if(entries.some(r=>!r.exclusion_allowed)){counts.excluded_no_marketing_permission++;continue;}
      if(entries.some(r=>r.identity_status!=='verified')){counts.excluded_ambiguous_or_unknown++;continue;}
      const ids=new Set(entries.filter(r=>r.source==='customer').map(r=>r.source_id));
      if(ids.size>1){counts.excluded_conflicting_customer_ids++;continue;}
    } else {
      // Primary non-buyers remarketing inclusion audience.
      if(anyBuyer){
        counts.excluded_2026_buyer++;
        if(anyNatalBuyer)counts.excluded_natal_2026_buyer++;
        continue;
      }
      if(anySuppression){
        counts.excluded_suppressed++;
        const reasonSet = new Set();
        for (const e of entries) {
          for (const reason of (e.suppression_reasons || [])) {
            if (reason === 'purchase_completed_auto' || reason === 'opt_out' || reason === 'manual') {
              reasonSet.add(reason);
            } else {
              reasonSet.add('other');
            }
          }
        }
        if (reasonSet.size === 0) reasonSet.add('other');
        for (const reason of reasonSet) {
          counts.excluded_suppressed_by_reason[reason]++;
        }
        continue;
      }
      if(entries.some(r=>!r.marketing_allowed)){counts.excluded_no_marketing_permission++;continue;}
      if(entries.some(r=>r.identity_status!=='verified')){counts.excluded_ambiguous_or_unknown++;continue;}
      const ids=new Set(entries.filter(r=>r.source==='customer').map(r=>r.source_id));
      if(ids.size>1){counts.excluded_conflicting_customer_ids++;continue;}
    }

    const valid = entries.filter(r=>r.phone!==null);
    if(!valid.length){counts.excluded_no_valid_phone++;continue;}
    counts.dropped_phone_less_rows_in_eligible_groups+=entries.length-valid.length;

    const phones=new Map();
    for(const r of valid) {
      const previous=phones.get(r.phone);
      const score=x=>(x.email?4:0)+(x.source==='customer'?2:0)+(x.name?1:0);
      const tieKey=x=>[x.email||'',x.name||'',x.source,x.source_id].join('\u0000');
      if(!previous) phones.set(r.phone,r);
      else {
        counts.duplicate_phone_rows_collapsed++;
        if(score(r)>score(previous)
            || (score(r)===score(previous)&&tieKey(r)<tieKey(previous))){
          phones.set(r.phone,r);
        }
      }
    }
    counts.eligible_people++;
    if (audienceMode === AUDIENCE_MODE_NON_BUYERS && isNatalRule && anyBroadBuyer && !anyNatalBuyer) {
      counts.other_2026_product_buyers_reeligible++;
    }
    for(const r of phones.values())exportRows.push(r);
  }
  exportRows.sort((a,b)=>a.phone<b.phone?-1:a.phone>b.phone?1:0);
  const lines=[HEADER];
  for(const r of exportRows) {
    const n=nameParts(r.name);
    lines.push([r.email||'',r.phone.slice(1),n.fn,n.ln,'br'].map(csvEscape).join(','));
  }
  const csv=lines.join('\r\n')+'\r\n';
  if(Buffer.byteLength(csv,'utf8')>MAX_CSV_BYTES)throw Error('EXPORT_BLOCKED_OVERSIZED_CSV');
  counts.export_rows=exportRows.length;
  return {
    schema:'evyd-meta-audience-export-v3',
    as_of:coverage.as_of,snapshot_id:coverage.snapshot_id,
    purchase_rule:effectiveRule,
    audience_mode:audienceMode,
    counts,
    sha256:createHash('sha256').update(csv).digest('hex'),
    csv,contains_personal_data:true,
    source:'CRM_SNAPSHOT_VERIFIED_BY_UPSTREAM_NOT_BY_FORMATTER',
  };
}

/**
 * Correction 5.5: Prove zero phone intersection between an inclusion CSV result
 * and a complementary exclusion CSV result. Fails closed on overlap.
 */
export function verifyInclusionExclusionDisjoint(inclusionResult, exclusionResult) {
  const extractPhones = (csv) => {
    const lines = String(csv || '').split('\r\n').slice(1).filter(Boolean);
    const set = new Set();
    for (const line of lines) {
      const cols = line.split(',');
      if (cols[1]) set.add(cols[1]);
    }
    return set;
  };
  const incPhones = extractPhones(inclusionResult?.csv);
  const excPhones = extractPhones(exclusionResult?.csv);
  let overlap = 0;
  for (const ph of excPhones) {
    if (incPhones.has(ph)) overlap++;
  }
  const sameSnapshot = Boolean(
    inclusionResult?.snapshot_id
    && exclusionResult?.snapshot_id
    && inclusionResult.snapshot_id === exclusionResult.snapshot_id
  );
  if (overlap > 0) {
    throw Error('EXPORT_BLOCKED_INCLUSION_EXCLUSION_INTERSECTION');
  }
  return {
    disjoint_verified: true,
    intersection_count: 0,
    same_snapshot_id: sameSnapshot,
    inclusion_phones: incPhones.size,
    exclusion_phones: excPhones.size,
  };
}

/**
 * Generates side-by-side previews of ANY_VALID_PURCHASE_2026 vs
 * ANY_VALID_NATAL_PURCHASE_2026 (plus complementary Natal buyers exclusion)
 * over the EXACT SAME consistent snapshot, verifying zero phone intersection.
 */
export function buildDualMetaAudiencePreview({records, coverage} = {}) {
  const broad = buildMetaAudienceCsv({
    records, coverage,
    purchaseRule: PURCHASE_RULE_ANY_2026,
    audienceMode: AUDIENCE_MODE_NON_BUYERS,
  });
  const natalOnly = buildMetaAudienceCsv({
    records, coverage,
    purchaseRule: PURCHASE_RULE_NATAL_2026,
    audienceMode: AUDIENCE_MODE_NON_BUYERS,
  });
  const natalBuyersExclusion = buildMetaAudienceCsv({
    records, coverage,
    purchaseRule: PURCHASE_RULE_NATAL_2026,
    audienceMode: AUDIENCE_MODE_NATAL_BUYERS_EXCLUSION,
  });
  const disjoint = verifyInclusionExclusionDisjoint(natalOnly, natalBuyersExclusion);
  const bc = broad.counts;
  const nc = natalOnly.counts;
  const ec = natalBuyersExclusion.counts;
  return {
    snapshot_id: coverage.snapshot_id,
    as_of: coverage.as_of,
    broad_2026: broad,
    natal_only_2026: natalOnly,
    natal_buyers_exclusion: natalBuyersExclusion,
    disjoint,
    comparison: {
      total_crm_customer_records: nc.customer_records,
      total_natal_2026_lead_records: nc.proposal_records,
      total_identity_groups: nc.total_identity_groups,
      customer_only_groups: nc.customer_only_groups,
      exclusive_leads_without_customer: nc.proposal_only_groups,
      customer_lead_overlap: nc.customer_and_proposal_overlap_groups,
      broad_2026_buyers_excluded: bc.excluded_2026_buyer,
      valid_natal_2026_buyers_excluded: nc.excluded_natal_2026_buyer,
      other_2026_product_buyers_reeligible: nc.other_2026_product_buyers_reeligible,
      suppressions_excluded_natal_only: nc.excluded_suppressed,
      suppressions_excluded_by_reason_natal_only: nc.excluded_suppressed_by_reason,
      suppressions_total_groups: nc.identity_groups_with_suppression,
      ambiguous_excluded_natal_only: nc.excluded_ambiguous_or_unknown,
      conflicting_identities_excluded_natal_only: nc.excluded_conflicting_customer_ids,
      no_valid_phone_excluded_natal_only: nc.excluded_no_valid_phone,
      duplicate_identity_rows: nc.duplicate_identity_rows,
      duplicate_phone_rows_collapsed_broad: bc.duplicate_phone_rows_collapsed,
      duplicate_phone_rows_collapsed_natal_only: nc.duplicate_phone_rows_collapsed,
      eligible_people_broad_2026: bc.eligible_people,
      export_rows_broad_2026: bc.export_rows,
      eligible_people_natal_only_2026: nc.eligible_people,
      export_rows_natal_only_2026: nc.export_rows,
      delta_eligible_people_natal_vs_broad: nc.eligible_people - bc.eligible_people,
      delta_export_rows_natal_vs_broad: nc.export_rows - bc.export_rows,
      natal_buyers_exclusion_eligible_people: ec.eligible_people,
      natal_buyers_exclusion_export_rows: ec.export_rows,
      inclusion_exclusion_phone_intersection: disjoint.intersection_count,
      same_snapshot_inclusion_and_exclusion: disjoint.same_snapshot_id,
      coverage_complete: true,
    },
  };
}

export function assertMetaAudienceUploadReady(result,{minRows=100}={}) {
  if(!result || result.schema!=='evyd-meta-audience-export-v3'
      || typeof result.csv!=='string' || result.contains_personal_data!==true
      || !Number.isSafeInteger(result.counts?.export_rows)
      || result.counts.export_rows<minRows
      // 100 numbers can belong to only 50 people; require unique
      // identified groups as well as distinct telephone rows.
      || !Number.isSafeInteger(result.counts?.eligible_people)
      || result.counts.eligible_people<minRows
      || result.csv.split('\r\n')[0]!==HEADER
      || createHash('sha256').update(result.csv).digest('hex')!==result.sha256) {
    throw Error('META_CSV_NOT_READY_FOR_UPLOAD');
  }
  return {ready:true,rows:result.counts.export_rows,sha256:result.sha256};
}
