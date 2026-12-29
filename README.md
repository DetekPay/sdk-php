# detekpay/detekpay

SDK PHP resmi [DetekPay](https://detekpay.com) — terima pembayaran QRIS otomatis di website dan bot custom kamu, tanpa cek mutasi manual.

DetekPay adalah tool pembayaran QRIS non-custodial: pembeli membayar ke QRIS merchant kamu sendiri (GoPay Merchant atau Shopee Partner), pembayaran terkonfirmasi lewat webhook terverifikasi HMAC-SHA256, dan dana langsung masuk ke merchant kamu.

## Instalasi

```bash
composer require detekpay/detekpay
```

Butuh PHP >= 8.0. API key (`dp_...`) dibuat di dashboard DetekPay; API key live memerlukan lisensi aktif dan merchant terhubung.

## Buat invoice

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use DetekPay\DetekPay;

$detekpay = new DetekPay(getenv('DETEKPAY_API_KEY'));

$invoice = $detekpay->createInvoice(15000, 'https://website-kamu.example/webhook.php');

echo $invoice['invoiceId']; // id invoice DetekPay
echo $invoice['amount'];    // total yang dibayar pembeli (termasuk kode unik)
echo $invoice['qris'];      // string QRIS dinamis, render jadi QR code
echo $invoice['expiresAt']; // waktu kedaluwarsa invoice
```

Nominal dasar yang didukung: Rp100 – Rp9.999.901. Total yang dibayar pembeli tidak pernah melebihi Rp10.000.000. Simpan `webhookSecret` bersama order kamu — secret itu dipakai memverifikasi webhook invoice tersebut.

## Terima webhook

DetekPay mengirim `POST` JSON ke webhook URL kamu saat pembayaran terkonfirmasi atau invoice kedaluwarsa (`payment.expired`, bila diaktifkan), dengan header `X-DetekPay-Signature` (HMAC-SHA256 dari body mentah) dan header anti-replay `X-DetekPay-Event-Id`, `X-DetekPay-Timestamp`, `X-DetekPay-Signature-V2` (HMAC-SHA256 dari `timestamp + "." + body`), memakai `webhook_secret` invoice. Payload membawa `event_id` dan `timestamp`; simpan `event_id` yang sudah diproses untuk dedup pengiriman ulang.

```php
<?php
use DetekPay\Webhook;

$rawBody = file_get_contents('php://input');
$event = Webhook::parse(
    $rawBody,
    $_SERVER['HTTP_X_DETEKPAY_SIGNATURE'] ?? null,
    $order['webhookSecret'],
    $_SERVER['HTTP_X_DETEKPAY_TIMESTAMP'] ?? null,
    $_SERVER['HTTP_X_DETEKPAY_SIGNATURE_V2'] ?? null
);

if ($event['type'] === 'payment.confirmed') {
    // cocokkan $event['amount'] dengan total invoice yang kamu simpan,
    // lalu tandai order terbayar (idempoten: webhook bisa terkirim ulang)
}
```

Contoh endpoint lengkap ada di `examples/webhook.php`. Endpoint webhook wajib HTTPS publik. Di Laravel, daftarkan route webhook di luar middleware CSRF dan baca body mentah dengan `$request->getContent()`.

## Cek status & polling

```php
$payment = $detekpay->getPayment($invoice['invoiceId']); // status: Pending/Paid/Expired/Cancelled
$paid = $detekpay->waitForPaid($invoice['invoiceId']);   // polling sampai Paid (untuk bot tanpa webhook)
```

## Lainnya

```php
$detekpay->keyInfo();         // info API key & tier
$detekpay->keyInfoText();     // info API key format teks berbingkai (siap tampil di terminal)
$detekpay->merchantStatus();  // status koneksi merchant
$detekpay->testWebhook($url); // kirim webhook uji ke endpoint kamu
```

## Lisensi

MIT

## Info API key & sisa lisensi

`keyInfo()` mengembalikan `provider`, `tier`, `client_id`, plus `tier_expires_at`, `days_left`, dan `tier_expires_text` (mis. `"Expires in 90 days"`). Endpoint ini tetap bisa dibaca walau lisensi sudah berakhir — tier menjadi `basic` dan `days_left` negatif dengan teks `"Expired N days ago"`.

Untuk tampilan terminal yang rapi, pakai format teks berbingkai:

```bash
curl -s "https://detekpay.com/api/key/info?format=text" -H "X-API-Key: dp_xxxx"
```

```
┌─ DetekPay API Key ────────────────┐
│ Client   : toko_123               │
│ Provider : Shopee                 │
│ Tier     : PRO                    │
│ Expires  : 01 Dec 2027, 15:03 WIB │
│          : Expires in 345 days    │
└───────────────────────────────────┘
```
