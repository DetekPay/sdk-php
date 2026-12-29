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

    public static function verifySignatureV2(string $rawBody, ?string $timestampHeader, ?string $signatureV2Header, string $secret, int $toleranceSeconds = 300, ?int $now = null): bool
    {
        if ($secret === '') {
            return false;
        }
        $timestampText = trim((string) $timestampHeader);
        if ($timestampText === '' || !ctype_digit($timestampText)) {
            return false;
        }
        $timestamp = (int) $timestampText;
        $current = $now ?? time();
        if (abs($current - $timestamp) > $toleranceSeconds) {
            return false;
        }
        $signature = trim((string) $signatureV2Header);
        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }
        if ($signature === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $timestampText . '.' . $rawBody, $secret);
        return hash_equals($expected, strtolower($signature));
    }

    public static function parse(string $rawBody, ?string $signatureHeader, string $secret = '', ?string $timestampHeader = null, ?string $signatureV2Header = null, int $toleranceSeconds = 300, ?int $now = null): array
    {
        $payload = json_decode($rawBody, true);
        if (!is_array($payload)) {
            throw new DetekPayException('Webhook payload is not valid JSON', 400);
        }
        $meta = [
            'eventId' => (string) ($payload['event_id'] ?? ''),
            'timestamp' => isset($payload['timestamp']) && is_numeric($payload['timestamp']) ? (int) $payload['timestamp'] : null,
        ];
        if (!empty($payload['is_test'])) {
            return array_merge(['type' => 'test'], $meta, ['payload' => $payload]);
        }
        $event = (string) ($payload['event'] ?? '');
        if ($event !== 'payment.confirmed' && $event !== 'payment.expired') {
            return array_merge(['type' => 'ignored'], $meta, ['payload' => $payload]);
        }
        $hasV2 = trim((string) $timestampHeader) !== '' || trim((string) $signatureV2Header) !== '';
        if ($secret !== '' && $hasV2) {
            if (!self::verifySignatureV2($rawBody, $timestampHeader, $signatureV2Header, $secret, $toleranceSeconds, $now)) {
                throw new DetekPayException('Invalid webhook signature', 401);
            }
        } elseif ($secret !== '' && !self::verifySignature($rawBody, $signatureHeader, $secret)) {
            throw new DetekPayException('Invalid webhook signature', 401);
        }
        if ($event === 'payment.expired') {
            return array_merge([
                'type' => 'payment.expired',
            ], $meta, [
                'invoiceId' => (string) ($payload['invoice_id'] ?? ''),
                'amount' => isset($payload['amount']) ? (int) $payload['amount'] : null,
                'payload' => $payload,
            ]);
        }
        return array_merge([
            'type' => 'payment.confirmed',
        ], $meta, [
            'invoiceId' => (string) ($payload['invoice_id'] ?? ''),
            'amount' => isset($payload['amount']) ? (int) $payload['amount'] : null,
            'paidAt' => (string) ($payload['paid_at'] ?? ''),
            'issuer' => (string) ($payload['issuer'] ?? ''),
            'shopeeTxId' => (string) ($payload['shopee_tx_id'] ?? ''),
            'isLate' => !empty($payload['is_late']),
            'payload' => $payload,
        ]);
    }
}
