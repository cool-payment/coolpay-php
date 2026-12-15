// Regenerates node-signature.json: a callback body signed exactly as coolpay-be does it
// (src/modules/integration/api-key.ts signCallback, merchant-callback.ts paymentCallbackBody).
// Run: node tests/fixtures/node-signature.mjs > tests/fixtures/node-signature.json
import { createHmac } from 'node:crypto';

function signCallback(body, secret) {
  return `sha256=${createHmac('sha256', secret).update(body, 'utf8').digest('hex')}`;
}

// A made-up callback secret in the real format; it is not a key of any account.
const secret = 'cp_test_whsec_' + Buffer.from('coolpay-php test vector, not a real secret').toString('base64url');

const body = JSON.stringify({
  event: 'payment.succeeded',
  reference: 'TEST-0007',
  merchant_code: 'MRC-7606899',
  merchant_ref: 'Pesanan #123 – Bu Dewi ☕',
  amount: 50000,
  fee: 4000,
  total_paid: 50000,
  method: 'VA_BCA',
  status: 'PAID',
  paid_at: '2026-12-16T01:02:03.000Z',
  sandbox: true,
});

process.stdout.write(JSON.stringify({ secret, body, signature: signCallback(body, secret), node: process.version }, null, 2) + '\n');
