import { readFileSync } from 'node:fs';
import { WaffoPancake } from '@waffo/pancake-ts';
import { cents } from './payment-validation.mjs';

const env = process.env;
if (env.WAFFO_ENVIRONMENT !== 'prod') throw Error('Expected production bridge');
const client = new WaffoPancake({
  merchantId: env.WAFFO_MERCHANT_ID,
  privateKey: readFileSync(env.WAFFO_PRIVATE_KEY_FILE, 'utf8'),
  environment: 'prod',
});
const storeId = env.WAFFO_STORE_ID;
const since = new Date(Date.now() - 72 * 3600000).toISOString();
const payments = [];
for (let offset = 0; ; offset += 100) {
  const result = await client.graphql.query({
    query: `query($s:String!, $since:String!, $offset:Int!) {
      onetimeOrders(storeId:$s, limit:100, offset:$offset, filter:{updatedAt:{gte:$since}}) {
        storeId testMode status currency orderMerchantExternalId merchantProvidedBuyerIdentity
        onetimeProduct {id} payments {id status testMode amount {currency display}
          refundStatus refundedAmount {display} refunds {status} chargebacks {id}}
      }
    }`,
    variables: {s:storeId, since, offset},
  });
  const rows = result.data?.onetimeOrders;
  if (result.errors?.length || !Array.isArray(rows)) throw Error('Order query failed');
  for (const o of rows) {
    if (o.testMode || o.storeId !== storeId) continue;
    const paid = o.payments.filter(p => p.status === 'succeeded');
    if (!paid.length && o.status !== 'completed') continue;
    const p = paid[0];
    payments.push({trade:o.orderMerchantExternalId, callback:p?.id, currency:o.currency,
      product:o.onetimeProduct?.id, buyer:o.merchantProvidedBuyerIdentity,
      amount:p ? cents(p.amount.display) : 0,
      valid:o.status === 'completed' && paid.length === 1 && p.testMode === false &&
        p.amount.currency === o.currency && p.refundStatus === 'none' &&
        Number(p.refundedAmount?.display) === 0 && !p.refunds.length && !p.chargebacks.length});
  }
  if (rows.length < 100) break;
}
const seen = new Set();
const duplicates = new Set();
for (const p of payments) {
  if (seen.has(p.trade)) duplicates.add(p.trade);
  seen.add(p.trade);
}
for (const p of payments) if (duplicates.has(p.trade)) p.valid = false;
console.log(JSON.stringify(payments));
