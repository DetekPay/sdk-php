<?php

namespace DetekPay;

class DetekPay
{
    private string $apiKey;
    private string $baseUrl;
    private int $timeoutSeconds;
    private ?\Closure $transport;

    public function __construct(string $apiKey, array $options = [])
    {
        if ($apiKey === '') {
            throw new DetekPayException('API key is required');
        }
        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim((string) ($options['baseUrl'] ?? 'https://detekpay.com'), '/');
        $this->timeoutSeconds = (int) ($options['timeoutSeconds'] ?? 30);
        $this->transport = $options['transport'] ?? null;
    }

    private function request(string $method, string $path, ?array $body = null, bool $withKey = true): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'User-Agent: detekpay-php/0.1.2 (+https://detekpay.com)'];
        if ($withKey) {
            $headers[] = 'X-API-Key: ' . $this->apiKey;
        }
        $payload = $body === null ? null : json_encode($body);
        if ($this->transport !== null) {
            [$status, $raw] = ($this->transport)($method, $this->baseUrl . $path, $headers, $payload);
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => $method,
                    'header' => implode("\r\n", $headers),
                    'content' => $payload ?? '',
                    'timeout' => $this->timeoutSeconds,
                    'ignore_errors' => true,
                ],
            ]);
            $raw = @file_get_contents($this->baseUrl . $path, false, $context);
            if ($raw === false) {
                throw new DetekPayException('Network error', 0);
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }
        $data = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300) {
            $message = is_array($data) && isset($data['error']) ? (string) $data['error'] : 'HTTP ' . $status;
            throw new DetekPayException($message, $status, $data);
        }
        return is_array($data) ? $data : [];
    }

    public function createInvoice(int $amount, ?string $webhookUrl = null): array
    {
        if ($amount < 100 || $amount > 9999901) {
            throw new DetekPayException('amount must be an integer between 100 and 9999901', 400);
        }
        $body = ['amount' => $amount];
        if ($webhookUrl !== null && $webhookUrl !== '') {
            $body['webhook_url'] = $webhookUrl;
        }
        $data = $this->request('POST', '/api/payments', $body);
        return [
            'invoiceId' => (string) ($data['invoice_id'] ?? ''),
            'amount' => (int) ($data['amount'] ?? 0),
            'baseAmount' => (int) ($data['base_amount'] ?? 0),
            'uniqueCode' => (int) ($data['unique_code'] ?? 0),
            'qris' => (string) ($data['qris'] ?? ''),
            'expiresAt' => (string) ($data['expires_at'] ?? ''),
            'webhookSecret' => (string) ($data['webhook_secret'] ?? ''),
            'raw' => $data,
        ];
    }

    public function getPayment(string $invoiceId): array
    {
        return $this->request('GET', '/api/payments/' . rawurlencode($invoiceId));
    }

    public function getStatus(string $invoiceId): array
    {
        return $this->request('GET', '/api/payments/' . rawurlencode($invoiceId) . '/status', null, false);
    }

    public function keyInfo(): array
    {
        return $this->request('GET', '/api/key/info');
    }

    public function keyInfoText(): string
    {
        $headers = ['Accept: text/plain', 'User-Agent: detekpay-php/0.1.2 (+https://detekpay.com)', 'X-API-Key: ' . $this->apiKey];
        if ($this->transport !== null) {
            [$status, $raw] = ($this->transport)('GET', $this->baseUrl . '/api/key/info?format=text', $headers, null);
        } else {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'header' => implode("\r\n", $headers),
                    'timeout' => $this->timeoutSeconds,
                    'ignore_errors' => true,
                ],
            ]);
            $raw = @file_get_contents($this->baseUrl . '/api/key/info?format=text', false, $context);
            if ($raw === false) {
                throw new DetekPayException('Network error', 0);
            }
            $status = 0;
            foreach ($http_response_header ?? [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d+)#', $line, $m)) {
                    $status = (int) $m[1];
                }
            }
        }
        if ($status < 200 || $status >= 300) {
            throw new DetekPayException(trim((string) $raw) !== '' ? trim((string) $raw) : 'HTTP ' . $status, $status, $raw);
        }
        return (string) $raw;
    }

    public function merchantStatus(): array
    {
        return $this->request('GET', '/api/merchant/status');
    }

    public function testWebhook(string $webhookUrl, string $scenario = 'valid'): array
    {
        return $this->request('POST', '/api/webhook/test', [
            'webhook_url' => $webhookUrl,
            'scenario' => $scenario,
        ]);
    }

    public function waitForPaid(string $invoiceId, int $intervalSeconds = 5, int $timeoutSeconds = 900): array
    {
        $deadline = time() + $timeoutSeconds;
        for (;;) {
            $payment = $this->getPayment($invoiceId);
            $status = strtolower((string) ($payment['status'] ?? ''));
            if ($status === 'paid') {
                return $payment;
            }
            if ($status === 'expired' || $status === 'cancelled') {
                throw new DetekPayException('Invoice ' . $status, 409, $payment);
            }
            if (time() >= $deadline) {
                throw new DetekPayException('Timed out waiting for payment', 408, $payment);
            }
            sleep($intervalSeconds);
        }
    }
}
