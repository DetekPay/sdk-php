<?php

require __DIR__ . '/../vendor/autoload.php';

use DetekPay\DetekPay;
use DetekPay\DetekPayException;
use DetekPay\Webhook;

$detekpay = new DetekPay(getenv('DETEKPAY_API_KEY'));

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_GET['action'] ?? '') === 'checkout') {
    $input = json_decode(file_get_contents('php://input'), true) ?: [];
    $invoice = $detekpay->createInvoice((int) ($input['amount'] ?? 0), 'https://website-kamu.example/webhook.php');
    $orders = json_decode(@file_get_contents(__DIR__ . '/orders.json') ?: '{}', true) ?: [];
    $orders[$invoice['invoiceId']] = [
        'orderId' => $input['orderId'] ?? null,
        'amount' => $invoice['amount'],
        'webhookSecret' => $invoice['webhookSecret'],
        'paid' => false,
    ];
    file_put_contents(__DIR__ . '/orders.json', json_encode($orders));
    header('Content-Type: application/json');
    echo json_encode([
        'invoiceId' => $invoice['invoiceId'],
        'amount' => $invoice['amount'],
        'qris' => $invoice['qris'],
        'expiresAt' => $invoice['expiresAt'],
    ]);
    exit;
}

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true) ?: [];
$orders = json_decode(@file_get_contents(__DIR__ . '/orders.json') ?: '{}', true) ?: [];
$order = $orders[$payload['invoice_id'] ?? ''] ?? null;
header('Content-Type: application/json');
if ($order === null) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'order not found']);
    exit;
}
try {
    $event = Webhook::parse(
        $rawBody,
        $_SERVER['HTTP_X_DETEKPAY_SIGNATURE'] ?? null,
        $order['webhookSecret'],
        $_SERVER['HTTP_X_DETEKPAY_TIMESTAMP'] ?? null,
        $_SERVER['HTTP_X_DETEKPAY_SIGNATURE_V2'] ?? null
    );
} catch (DetekPayException $error) {
    http_response_code($error->status ?: 400);
    echo json_encode(['ok' => false, 'error' => $error->getMessage()]);
    exit;
}
if ($event['type'] === 'payment.confirmed') {
    if ($event['amount'] !== $order['amount']) {
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'amount mismatch']);
        exit;
    }
    if (!$order['paid']) {
        $orders[$event['invoiceId']]['paid'] = true;
        file_put_contents(__DIR__ . '/orders.json', json_encode($orders));
        error_log('Pembayaran terkonfirmasi untuk order ' . $order['orderId'] . ' via ' . ($event['issuer'] ?: '-'));
    }
}
echo json_encode(['ok' => true]);
