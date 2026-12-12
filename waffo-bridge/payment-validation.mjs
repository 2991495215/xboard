import assert from "node:assert/strict";
import { pathToFileURL } from "node:url";

export function cents(value) {
  if (typeof value !== "string" || !/^\d+(?:\.\d{1,2})?$/.test(value)) throw new Error("Invalid payment amount");
  const [whole, fraction = ""] = value.split(".");
  const amount = Number(whole) * 100 + Number(fraction.padEnd(2, "0"));
  if (!Number.isSafeInteger(amount) || amount < 1) throw new Error("Invalid payment amount");
  return amount;
}

export function validatePayment(event, order, { storeId, productId, currency, environment }) {
  const data = event.data;
  const payment = order?.payments?.find(p => p.id === data.paymentId);
  if (!order || order.storeId !== storeId || order.testMode !== (environment === "test") ||
      order.onetimeProduct?.id !== productId || order.status !== "completed" ||
      order.orderMerchantExternalId !== data.orderMerchantExternalId ||
      order.currency !== currency || data.currency !== currency ||
      !payment || payment.status !== "succeeded" || payment.testMode !== order.testMode ||
      payment.amount?.currency !== currency) throw new Error("Webhook payment mismatch");
  const amount = cents(payment.amount.display);
  if (amount !== cents(data.chargedAmount ?? data.amount)) throw new Error("Webhook amount mismatch");
  const buyer = order.merchantProvidedBuyerIdentity;
  if (typeof buyer !== "string" || !/^xboard:\d+$/.test(buyer)) throw new Error("Webhook buyer mismatch");
  return { paid: true, trade_no: data.orderMerchantExternalId, callback_no: payment.id,
    amount_cents: amount, currency, user_id: buyer.slice(7) };
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  const scope = { storeId: "store", productId: "product", currency: "CNY", environment: "prod" };
  const event = { data: { paymentId: "payment", orderMerchantExternalId: "trade", currency: "CNY", chargedAmount: "12.34" } };
  const order = { storeId: "store", testMode: false, onetimeProduct: { id: "product" }, status: "completed",
    orderMerchantExternalId: "trade", currency: "CNY", merchantProvidedBuyerIdentity: "xboard:1",
    payments: [{ id: "payment", status: "succeeded", testMode: false, amount: { currency: "CNY", display: "12.34" } }] };
  assert.equal(validatePayment(event, order, scope).amount_cents, 1234);
  assert.deepEqual(validatePayment(event, order, scope), validatePayment(event, order, scope));
  for (const bad of ["-1", "0", "1.234", "1e2", "NaN", "9007199254740992", 12.34]) assert.throws(() => cents(bad));
  for (const change of [{ storeId: "other" }, { testMode: true }, { currency: "USD" },
    { onetimeProduct: { id: "other" } }, { status: "pending" }, { orderMerchantExternalId: "other" },
    { merchantProvidedBuyerIdentity: "other:1" }, { payments: [] }]) {
    assert.throws(() => validatePayment(event, { ...order, ...change }, scope));
  }
  assert.throws(() => validatePayment({ data: { ...event.data, chargedAmount: "1.00" } }, order, scope));
  for (const change of [{ id: "other" }, { status: "failed" }, { testMode: true },
    { amount: { currency: "USD", display: "12.34" } }, { amount: { currency: "CNY", display: "1.00" } }]) {
    assert.throws(() => validatePayment(event, { ...order, payments: [{ ...order.payments[0], ...change }] }, scope));
  }
  console.log("Payment validation checks passed");
}
