<?php

require __DIR__ . '/../src/DetekPayException.php';
require __DIR__ . '/../src/Webhook.php';
require __DIR__ . '/../src/DetekPay.php';

use DetekPay\DetekPay;
use DetekPay\DetekPayException;
use DetekPay\Webhook;

$passed = 0;
$failed = 0;
function check(string $name, bool $condition): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo "PASS $name\n";
    } else {
        $failed++;
        echo "FAIL $name\n";
    }
}

$seen = null;
$transport = function (string $method, string $url, array $headers, ?string $payload) use (&$seen) {
    $seen = ['method' => $method, 'url' => $url, 'headers' => $headers, 'payload' => $payload];
    return [200, json_encode([
        'invoice_id' => 'inv_123',
        'amount' => 15022,
        'base_amount' => 15000,
        'unique_code' => 22,
        'qris' => '000201010212',
        'expires_at' => '2026-12-17T17:00:00+07:00',
        'webhook_secret' => 'secret-abc',
    ])];
};
$client = new DetekPay('dp_test', ['transport' => $transport]);
$invoice = $client->createInvoice(15000, 'https://example.com/hook');
check('createInvoice url', $seen['url'] === 'https://detekpay.com/api/payments');
check('createInvoice header', in_array('X-API-Key: dp_test', $seen['headers'], true));
check('createInvoice body', json_decode($seen['payload'], true) === ['amount' => 15000, 'webhook_url' => 'https://example.com/hook']);
check('createInvoice mapping', $invoice['invoiceId'] === 'inv_123' && $invoice['amount'] === 15022 && $invoice['webhookSecret'] === 'secret-abc');

try {
    $client->createInvoice(99);
    check('amount range', false);
} catch (DetekPayException $error) {
    check('amount range', $error->status === 400);
}

$badClient = new DetekPay('dp_bad', [
    'transport' => fn () => [401, json_encode(['error' => 'invalid api key'])],
]);
try {
    $badClient->keyInfo();
    check('api error', false);
} catch (DetekPayException $error) {
    check('api error', $error->status === 401 && $error->getMessage() === 'invalid api key');
}

$body = json_encode(['event' => 'payment.confirmed', 'invoice_id' => 'inv_1', 'amount' => 15022, 'issuer' => 'DANA']);
$signature = hash_hmac('sha256', $body, 'secret-abc');
check('signature valid', Webhook::verifySignature($body, $signature, 'secret-abc') === true);
check('signature prefixed', Webhook::verifySignature($body, 'sha256=' . $signature, 'secret-abc') === true);
check('signature tampered', Webhook::verifySignature(str_replace('15022', '100', $body), $signature, 'secret-abc') === false);

$event = Webhook::parse($body, $signature, 'secret-abc');
check('parse event', $event['type'] === 'payment.confirmed' && $event['invoiceId'] === 'inv_1' && $event['issuer'] === 'DANA');
try {
    Webhook::parse($body, 'deadbeef', 'secret-abc');
    check('parse bad signature', false);
} catch (DetekPayException $error) {
    check('parse bad signature', $error->status === 401);
}
check('parse test event', Webhook::parse(json_encode(['is_test' => true]), null, 'secret-abc')['type'] === 'test');

$now = 1767000000;
$bodyV2 = json_encode(['event' => 'payment.confirmed', 'event_id' => 'evt_1', 'timestamp' => $now, 'invoice_id' => 'inv_1', 'amount' => 15022, 'issuer' => 'DANA']);
$sigV1 = hash_hmac('sha256', $bodyV2, 'secret-abc');
$sigV2 = hash_hmac('sha256', $now . '.' . $bodyV2, 'secret-abc');
check('v2 valid', Webhook::verifySignatureV2($bodyV2, (string) $now, $sigV2, 'secret-abc', 300, $now) === true);
check('v2 prefixed', Webhook::verifySignatureV2($bodyV2, (string) $now, 'sha256=' . $sigV2, 'secret-abc', 300, $now) === true);
check('v2 stale rejected', Webhook::verifySignatureV2($bodyV2, (string) ($now - 301), $sigV2, 'secret-abc', 300, $now) === false);
check('v2 bad signature', Webhook::verifySignatureV2($bodyV2, (string) $now, 'deadbeef', 'secret-abc', 300, $now) === false);
$eventV2 = Webhook::parse($bodyV2, $sigV1, 'secret-abc', (string) $now, $sigV2, 300, $now);
check('v2 parse meta', $eventV2['eventId'] === 'evt_1' && $eventV2['timestamp'] === $now);
try {
    Webhook::parse($bodyV2, $sigV1, 'secret-abc', (string) $now, 'deadbeef', 300, $now);
    check('v2 anti-downgrade', false);
} catch (DetekPayException $error) {
    check('v2 anti-downgrade', $error->status === 401);
}
check('v1 path still works', Webhook::parse($bodyV2, $sigV1, 'secret-abc')['type'] === 'payment.confirmed');
$expiredBody = json_encode(['event' => 'payment.expired', 'event_id' => 'evt_2', 'timestamp' => $now, 'invoice_id' => 'inv_2', 'amount' => 10000]);
$expiredSig = hash_hmac('sha256', $now . '.' . $expiredBody, 'secret-abc');
$expired = Webhook::parse($expiredBody, null, 'secret-abc', (string) $now, $expiredSig, 300, $now);
check('expired parsed', $expired['type'] === 'payment.expired' && $expired['eventId'] === 'evt_2');

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
