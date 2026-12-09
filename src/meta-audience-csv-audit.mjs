// Independent offline integrity check for the CSV already downloaded by the
// authenticated operator. No PII, file paths or raw customer records in output.
import {validateMetaCustomerListCsv} from './meta-audience-csv-validator.mjs';

export function auditLocalMetaCsv(csv,receipt,{minRows=100}={}){
 const effectiveMin=Number.isSafeInteger(minRows)&&minRows>=1?minRows:100;
 if(!receipt || typeof receipt!=='object'
    || !/^[a-f0-9]{64}$/i.test(String(receipt.sha256||''))
    || !Number.isSafeInteger(receipt.rows)||receipt.rows<effectiveMin
    || !Number.isSafeInteger(receipt.eligible_people)
    || receipt.eligible_people<effectiveMin||receipt.eligible_people>receipt.rows
    || !Number.isSafeInteger(receipt.rows_with_email)
    || receipt.rows_with_email<0||receipt.rows_with_email>receipt.rows){
   throw Error('META_CSV_AUDIT_INVALID_RECEIPT');
 }
 const check=validateMetaCustomerListCsv(csv,{minRows:effectiveMin});
 if(check.sha256!==receipt.sha256.toLowerCase()){
  throw Error('META_CSV_AUDIT_SHA256_MISMATCH');
 }
 if(check.rows!==receipt.rows||check.unique_phones!==receipt.rows
    ||check.rows_with_email!==receipt.rows_with_email){
  throw Error('META_CSV_AUDIT_COUNTS_MISMATCH');
 }
 return {
  status:'PASS',rows:check.rows,unique_phones:check.unique_phones,
  eligible_people_reported:receipt.eligible_people,
  rows_with_email:check.rows_with_email,sha256_verified:true,
  contains_personal_data:false
 };
}

/**
 * Correction 5.5: Offline reconciliation between downloaded inclusion CSV and
 * exclusion CSV before Meta upload. Proves zero phone intersection without ever
 * printing phones, emails, or names.
 */
export function reconcileInclusionAndExclusionCsvs(inclusionCsv, exclusionCsv, {minInclusionRows=100, minExclusionRows=1}={}){
 const inc=validateMetaCustomerListCsv(inclusionCsv,{minRows:minInclusionRows});
 const exc=validateMetaCustomerListCsv(exclusionCsv,{minRows:minExclusionRows});
 const extractPhones=(csv)=>new Set(
  csv.slice(0,-2).split('\r\n').slice(1).map(l=>l.split(',')[1])
 );
 const incPhones=extractPhones(inclusionCsv);
 const excPhones=extractPhones(exclusionCsv);
 let overlap=0;
 for(const ph of excPhones){
  if(incPhones.has(ph)) overlap++;
 }
 if(overlap>0){
  throw Error('META_CSV_AUDIT_INCLUSION_EXCLUSION_INTERSECTION');
 }
 return {
  status:'PASS',
  inclusion_rows:inc.rows,
  exclusion_rows:exc.rows,
  intersection_count:0,
  disjoint_verified:true,
  contains_personal_data:false,
 };
}
