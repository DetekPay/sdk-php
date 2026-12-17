<?php

namespace DetekPay;

class Webhook
{
    public static function verifySignature(string $rawBody, ?string $signatureHeader, string $secret): bool
    {
        if ($secret === '') {
            return false;
        }
        $signature = trim((string) $signatureHeader);
        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }
        if ($signature === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $rawBody, $secret);
        return hash_equals($expected, strtolower($signature));
    }

    public static function parse(string $rawBody, ?string $signatureHeader, string $secret = ''): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new DetekPayException('Webhook payload is not valid JSON', 400);
        }
        if (!empty($payload['is_test'])) {
            return ['type' => 'test', 'payload' => $payload];
        }
        if (($payload['event'] ?? '') !== 'payment.confirmed') {
            return ['type' => 'ignored', 'payload' => $payload];
        }
        if ($secret !== '' && !self::verifySignature($rawBody, $signatureHeader, $secret)) {
            throw new DetekPayException('Invalid webhook signature', 401);
        }
        return [
            'type' => 'payment.confirmed',
            'invoiceId' => (string) ($payload['invoice_id'] ?? ''),
            'amount' => isset($payload['amount']) ? (int) $payload['amount'] : null,
            'paidAt' => (string) ($payload['paid_at'] ?? ''),
            'issuer' => (string) ($payload['issuer'] ?? ''),
            'shopeeTxId' => (string) ($payload['shopee_tx_id'] ?? ''),
            'isLate' => !empty($payload['is_late']),
            'payload' => $payload,
        ];
    }
}
