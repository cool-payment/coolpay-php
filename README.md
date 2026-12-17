# CoolPay PHP

Library PHP resmi untuk CoolPay Merchant API dari PT Hobicode Teknologi Indonesia. Dengan library ini Anda bisa membuat sesi checkout untuk popup CoolPay, membuat tagihan virtual account dan QRIS langsung dari server, membuat link pembayaran, membaca metode pembayaran beserta biayanya, dan memverifikasi callback pembayaran.

Library ini menjadi dasar plugin CoolPay untuk WooCommerce, WHMCS, PrestaShop, OpenCart, dan Laravel, jadi API-nya sengaja kecil dan stabil.

## Kebutuhan

- PHP 7.4 atau lebih baru (7.4, 8.0, 8.1, 8.2, 8.3, 8.4).
- Ekstensi `json`.
- Ekstensi `curl` (disarankan). Tanpa `curl`, library memakai stream PHP; untuk HTTPS butuh ekstensi `openssl` dan `allow_url_fopen` aktif.
- Tidak ada dependensi Composer lain.

## Instalasi

### Dengan Composer

```bash
composer require coolpay-id/coolpay-php
```

```php
require __DIR__ . '/vendor/autoload.php';
```

### Tanpa Composer

Untuk platform yang tidak memakai Composer (WHMCS, OpenCart, plugin WordPress dalam bentuk zip), salin folder library ini ke proyek Anda lalu muat `init.php`:

```php
require_once __DIR__ . '/coolpay-php/init.php';
```

## Mulai cepat

Ambil kunci rahasia di Dashboard CoolPay, menu Integrasi. Simpan hanya di server (misalnya di variabel lingkungan), jangan pernah di kode browser atau di repositori.

```php
$coolpay = new \CoolPay\Client(getenv('COOLPAY_SECRET_KEY'));

echo $coolpay->mode(); // "sandbox" untuk cp_test_sk_..., "live" untuk cp_live_sk_...
```

Sandbox dan live memakai base URL yang sama (`https://api.coolpay.id`): kunci yang menentukan mode. Format kunci diperiksa saat `Client` dibuat; kunci yang salah format menghasilkan `\InvalidArgumentException` tanpa menampilkan isi kunci. Kunci juga tidak pernah muncul di pesan error, di `var_dump()`, `print_r()`, `var_export()`, maupun di `dd()`/`dump()` Symfony VarDumper (yang dipakai Laravel Telescope, Debugbar, dan Ray): kunci tidak disimpan sebagai properti objek.

Parameter yang membawa kunci dan secret ditandai `#[\SensitiveParameter]`, sehingga nilainya disembunyikan dari argumen di stack trace exception. Atribut ini baru berlaku di PHP 8.2. Di PHP 7.4 sampai 8.1, biarkan `zend.exception_ignore_args=On` di server produksi (nilai bawaan `php.ini-production`) supaya argumen fungsi, termasuk kunci, tidak ikut tercatat di trace exception.

## Checkout dengan popup

Alurnya: server Anda membuat sesi checkout, browser membuka popup dengan `token` sesi itu, lalu CoolPay mengirim callback ke server Anda setelah pelanggan membayar.

### 1. Server: buat sesi checkout

```php
use CoolPay\Util\CheckoutItems;
use CoolPay\Util\Money;
use CoolPay\Util\Phone;

$amount = Money::toRupiah($order->total);          // 254500
$shippingFee = Money::toRupiah($order->shipping);  // 4500

// Pakai lagi sesi yang tersimpan di pesanan selama nominal dan mode sama dan sisa waktunya minimal
// 20 menit (QRIS butuh 15 menit). Selain itu buat sesi baru dengan percobaan berikutnya.
$stored = $order->coolpaySession; // array yang disimpan di bawah, atau null
if (
    $stored !== null
    && $stored['amount'] === $amount
    && $stored['mode'] === $coolpay->mode()
    && strtotime($stored['expires_at']) - time() >= 1200
) {
    $token = $stored['token'];
} else {
    $attempt = ($stored['attempt'] ?? 0) + 1;
    $session = $coolpay->checkoutSessions->create([
        'merchant_ref' => 'WC-' . $order->id,
        'amount' => $amount,
        'shipping_fee' => $shippingFee,
        'items' => CheckoutItems::build(
            [
                ['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 180000],
                ['name' => 'Bolu pandan', 'qty' => 2, 'price' => 35000],
            ],
            $amount,
            $shippingFee,
            'Pesanan #' . $order->id
        ),
        'customer' => array_filter([
            'name' => $order->customerName,
            'email' => $order->customerEmail,
            'phone' => Phone::normalize($order->customerPhone), // null jika bukan nomor HP Indonesia
        ]),
        'expires_in' => 3600,
    ], [
        // Jangan hanya pesanan + nominal: kunci yang sama memutar ulang jawaban lama (sesi yang mungkin
        // sudah kedaluwarsa) selama 24 jam.
        'idempotency_key' => 'order-' . $order->id . '-' . $amount . '-' . $attempt,
    ]);
    $order->coolpaySession = [
        'id' => $session['id'],          // untuk cek status nanti
        'token' => $session['token'],
        'amount' => $amount,
        'mode' => $session['mode'],
        'expires_at' => $session['expires_at'],
        'attempt' => $attempt,
    ];
    $order->save();
    $token = $session['token'];
}

// Kirim $token ke browser.
```

`expires_in` minimal 600 detik, tetapi virtual account butuh sisa waktu sesi minimal 10 menit dan QRIS 15 menit saat pelanggan memilih metode. Pakai nilai yang longgar, misalnya 3600.

### 2. Browser: buka popup

```html
<script src="https://coolpay.id/v1/coolpay.js"></script>
<script>
  CoolPay.pay('<?= htmlspecialchars($token, ENT_QUOTES) ?>', {
    onSuccess: function (result) { window.location = '/pesanan/terima-kasih'; },
    onError: function (error) { console.log(error); },
    onClose: function () { /* pelanggan menutup popup */ }
  });
</script>
```

`onSuccess` di browser bukan bukti pembayaran. Tandai pesanan lunas hanya dari callback yang tanda tangannya valid, atau dari `checkoutSessions->retrieve()`.

### 3. Cek status (cadangan bila callback belum datang)

```php
$status = $coolpay->checkoutSessions->retrieve($order->coolpaySession['id']);

if ($status['status'] === 'completed' && $status['payment']['status'] === 'PAID') {
    // lunas
}
```

`status` sesi bernilai `open`, `completed`, atau `expired`. Callback tetap jalan utama: cek satu sesi paling sering sekali tiap 10 detik.

## Menerima callback

CoolPay mengirim `POST` JSON ke URL callback akun Anda dengan header `X-CoolPay-Signature: sha256=<hex>` (HMAC-SHA256 dari body mentah dengan callback secret `cp_test_whsec_...` atau `cp_live_whsec_...`) dan `X-CoolPay-Event`.

Verifikasi body **mentah** persis seperti diterima. Jangan memverifikasi hasil `json_encode()` ulang, karena satu spasi saja mengubah tanda tangan.

Satu URL callback menerima **semua** pembayaran akun Anda: pembayaran sesi checkout, pembayaran lewat link pembayaran (ada `payment_link_id` dan `payment_link_code`), pembayaran ke kode bayar terbuka (`payment_type` bernilai `open`, dengan `parent_reference`), dan transaksi langsung lewat API. Aplikasi yang hanya membuat sesi checkout harus mengabaikan dua jenis pertama (jawab 200) dan mencocokkan pembayaran dengan `merchant_ref`, `amount`, dan sesi yang Anda simpan untuk pesanan itu.

Sandbox dan live memakai **satu** URL callback dan **satu** antrean berurutan per merchant. Callback yang Anda tolak diulang sampai sekitar satu jam dan menahan semua callback sesudahnya, termasuk callback live. Karena itu periksa tanda tangan dengan callback secret kedua mode, lalu abaikan (jawab 200) callback dari mode yang tidak sedang Anda pakai.

```php
use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;

$rawBody = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] ?? null;
// Callback secret kedua mode. String kosong dilewati, jadi yang belum diisi boleh kosong.
$secrets = [(string) getenv('COOLPAY_CALLBACK_SECRET_SANDBOX'), (string) getenv('COOLPAY_CALLBACK_SECRET_LIVE')];

try {
    $event = Webhook::constructEvent($rawBody, $signature, $secrets);
} catch (SignatureVerificationException $e) {
    http_response_code(401); // tidak ada secret yang cocok
    exit;
} catch (UnexpectedValueException $e) {
    http_response_code(400);
    exit;
}

// Mode callback = mode secret yang cocok ("sandbox" atau "live"). Callback mode lain, atau yang field
// sandbox-nya tidak sesuai dengan secret itu, dicatat lalu dijawab 200 tanpa menyentuh pesanan.
$mode = Webhook::verify($rawBody, $signature, $secrets);
if ($mode !== $coolpay->mode() || Webhook::eventMode($event) !== $mode) {
    error_log('CoolPay: callback ' . $event['reference'] . ' dari mode lain diabaikan.');
    http_response_code(200);
    exit;
}

// Link pembayaran dan kode bayar terbuka akun yang sama memakai URL callback ini juga.
// Aplikasi yang hanya membuat sesi checkout mengabaikannya.
if (isset($event['payment_link_id']) || ($event['payment_type'] ?? null) === 'open') {
    http_response_code(200);
    exit;
}

$order = findOrderByReference($event['merchant_ref']);
if ($order === null) {
    http_response_code(200); // pesanan tidak dikenal: catat, lalu jawab 200
    exit;
}

switch ($event['event']) {
    case Webhook::EVENT_PAYMENT_SUCCEEDED: // status PAID
        markPaid($order, $event['reference'], $event['amount']);
        break;
    case Webhook::EVENT_PAYMENT_FAILED:    // status FAILED, untuk satu tagihan
    case Webhook::EVENT_PAYMENT_EXPIRED:   // status EXPIRED, untuk satu tagihan
        // Jangan batalkan pesanan atau kembalikan stok di sini: pelanggan masih bisa membayar dengan metode lain.
        addOrderNote($order, 'Tagihan ' . $event['reference'] . ' ' . $event['status']);
        break;
}

http_response_code(200);
```

Aturan penting:

- Header dibaca dari `$_SERVER['HTTP_X_COOLPAY_SIGNATURE']`. CoolPay mengirim nama header dengan huruf kecil, jadi `getallheaders()['X-CoolPay-Signature']` tidak akan ketemu.
- Proses sekali per pasangan (`reference`, `status`). Callback bisa datang lebih dari sekali dan tidak selalu berurutan.
- `payment.failed` dan `payment.expired` berlaku untuk satu **tagihan** (`reference`), bukan untuk pesanan. Dalam sesi yang sama pelanggan bisa memilih metode lain dan membayar tagihan baru. Anggap pesanan belum dibayar sampai semua sesinya berakhir: jangan membatalkan pesanan atau mengembalikan stok karena satu tagihan gagal atau kedaluwarsa. Batalkan hanya bila semua sesi pesanan sudah lewat `expires_at`-nya (cek dengan `retrieve()` bila perlu).
- Bila Anda membuat sesi baru untuk pesanan yang sama (misalnya sesi lama tinggal sebentar), simpan id semua sesinya. Tagihan sesi lama tetap bisa dibayar sampai `expires_at` sesi itu, dan `PAID`-nya tetap harus diterapkan.
- Setelah `payment.succeeded` untuk satu pesanan, abaikan `payment.failed` dan `payment.expired` yang datang kemudian: pembayaran terlambat tetap menang.
- Satu sesi checkout bisa punya beberapa tagihan (pelanggan ganti metode), masing-masing dengan `reference` sendiri. `PAID` kedua untuk pesanan yang sudah lunas adalah pembayaran ganda: tandai untuk dikembalikan manual.
- Cocokkan `amount` dengan total pesanan (bukan `total_paid`).
- Jawab secepatnya, usahakan dalam 3 detik. CoolPay menunggu paling lama 10 detik; lewat dari itu pengiriman dianggap gagal, diulang, dan menahan callback lain di antrean akun Anda (callback satu akun dikirim berurutan, endpoint yang gagal menahan callback lain sampai sekitar satu jam). Jadi di dalam callback jangan memanggil API CoolPay (putuskan dari isi callback dan data yang sudah Anda simpan), tunggu kunci database paling lama sekitar 3 detik, dan pindahkan pekerjaan lambat seperti email ke antrean.
- Jangan pernah mengabaikan callback karena `merchant_code`-nya berbeda dengan yang Anda simpan. Tanda tangan yang cocok sudah membuktikan callback itu untuk akun Anda; salah ketik di pengaturan tidak boleh membuat pembayaran hilang. Catat sebagai peringatan, lalu tetap proses.
- Tidak ada callback secret yang cocok: jawab 401. Pasang callback secret kedua mode supaya callback sandbox tidak ditolak 401 saat toko berjalan live (dan sebaliknya).
- Callback yang sah tetapi tidak bisa diterapkan (pesanan tidak dikenal atau sudah dihapus, mode lain, pesanan tidak menunggu pembayaran): catat, lalu jawab 200. Jawab 5xx hanya untuk gangguan sementara di server Anda yang memang ingin diulang CoolPay, misalnya kunci pesanan tidak didapat atau database tidak bisa dihubungi.

`Webhook::constructEvent()` menerima satu secret (string) atau daftar secret. `Webhook::verify()` mengembalikan mode secret yang cocok, atau `null`; setiap secret harus diawali `cp_test_whsec_` atau `cp_live_whsec_`, selain itu `\InvalidArgumentException`. `Webhook::secretMode($secret)` dan `Webhook::eventMode($event)` memberi mode sebuah secret dan sebuah callback. Semua secret selalu diperiksa dengan perbandingan waktu konstan.

Spasi dan baris baru di awal atau akhir secret (misalnya terbawa dari file `.env`) diabaikan oleh semua method `Webhook`, lewat `Webhook::normalizeSecret()`. Secret yang masih berisi spasi, tab, atau baris baru di tengahnya dianggap salah salin: `\InvalidArgumentException` (isi secret tidak ditampilkan). Itu kesalahan pengaturan, jadi jawab 500 supaya CoolPay mengirim ulang setelah diperbaiki.

Untuk pengujian, `Webhook::computeSignature($body, $secret)` menghasilkan nilai header yang sama dengan yang dikirim CoolPay. `Webhook::verifySignature($body, $header, $secret)` mengembalikan `true` atau `false` untuk satu secret bila Anda tidak ingin memakai exception.

## Penanganan error

Semua error runtime adalah turunan `CoolPay\Exception\CoolPayException` (turunan `\RuntimeException`). Kesalahan pemakaian di kode (format kunci, nama opsi, id kosong) berupa `\InvalidArgumentException`.

| Exception | Kapan |
|---|---|
| `AuthenticationException` | HTTP 401: kunci tidak ada, tidak dikenal, sudah dirotasi, atau bukan kunci rahasia. |
| `PermissionException` | HTTP 403: misalnya `live_mode_unavailable` (kunci live belum diterima) atau IP server di luar daftar IP yang diizinkan. |
| `NotFoundException` | HTTP 404. |
| `ConflictException` | HTTP 409: misalnya permintaan lain dengan `Idempotency-Key` yang sama masih diproses, atau akun belum disetujui untuk link pembayaran. |
| `GoneException` | HTTP 410. |
| `ValidationException` | HTTP 422: `getIssues()` berisi daftar field untuk `validation`; `amount_mismatch` membawa `getDetails()` berisi `amount`, `items_total`, `shipping_fee`. |
| `RateLimitException` | HTTP 429: `getRetryAfter()` berisi detik tunggu. |
| `ServerException` | HTTP 5xx. |
| `ApiErrorException` | Status error lain (400, 413, 415, ...). Induk semua exception di atas. |
| `NetworkException` | Tidak ada jawaban HTTP: DNS, koneksi, TLS, atau timeout. |
| `UnexpectedValueException` | Jawaban sukses yang bukan objek JSON, atau body callback yang bukan callback. |
| `SignatureVerificationException` | Tanda tangan callback hilang, salah bentuk, atau tidak cocok. |

```php
use CoolPay\Exception\ApiErrorException;
use CoolPay\Exception\NetworkException;
use CoolPay\Exception\ValidationException;

try {
    $session = $coolpay->checkoutSessions->create($params, ['idempotency_key' => $key]);
} catch (ValidationException $e) {
    foreach ($e->getIssues() as $issue) {
        error_log($issue['path'] . ': ' . $issue['message']);
    }
} catch (ApiErrorException $e) {
    error_log(sprintf(
        'CoolPay %d %s (request ID %s)',
        $e->getHttpStatus(),
        $e->getErrorCode(),
        $e->getRequestId()
    ));
} catch (NetworkException $e) {
    // Coba lagi nanti dengan Idempotency-Key yang sama.
}
```

ID dan referensi yang kosong, berisi `/`, `\`, atau karakter kontrol, lebih dari 200 karakter, atau hanya `.` atau `..` ditolak dengan `\InvalidArgumentException` sebelum dikirim, supaya tidak memanggil rute lain.

Gunakan `getErrorCode()` untuk logika, bukan teks pesan: pesan berbahasa Inggris untuk developer dan bisa berubah. Sertakan `getRequestId()` saat menghubungi dukungan CoolPay.

## Idempotency dan percobaan ulang

Setiap `POST` membawa header `Idempotency-Key`. CoolPay menyimpan jawaban untuk sebuah kunci selama **24 jam** dan memutarnya ulang untuk permintaan berikutnya dengan kunci yang sama. Karena itu:

- Simpan `id`, `token`, `mode`, dan `expires_at` sesi di pesanan. Pakai lagi sesi itu selama nominal dan mode sama dan sisa waktunya minimal 20 menit (lihat contoh di [Checkout dengan popup](#1-server-buat-sesi-checkout)).
- Bila tidak bisa dipakai lagi, buat sesi baru dengan kunci baru berisi nomor percobaan: `<awalan>-<ID pesanan>-<nominal>-<percobaan>`, misalnya `order-123-254500-2`, lalu simpan nomor percobaannya.
- Jangan membentuk kunci hanya dari pesanan dan nominal (`order-123-254500`): setelah sesi pertama kedaluwarsa, kunci itu tetap mengembalikan sesi lama yang sudah kedaluwarsa sampai 24 jam.

```php
$coolpay->checkoutSessions->create($params, ['idempotency_key' => 'order-123-254500-' . $attempt]);
```

- Tanpa `idempotency_key`, library membuat UUID v4 acak untuk satu panggilan itu. Kunci ini hanya melindungi percobaan ulang otomatis di dalam panggilan yang sama, tidak melindungi klik ganda.
- Kunci yang sama dengan body yang sama mengembalikan jawaban pertama (sesi yang sama, token yang sama) selama 24 jam, walaupun sesi itu sudah kedaluwarsa.
- Kunci yang sama dengan body berbeda ditolak 422 (`ValidationException`, kode `validation`; `$e->isIdempotencyKeyReused()` bernilai `true`). Bila nominal pesanan berubah, pakai kunci baru. Penolakan ini juga terjadi bila sesi sebelumnya berhasil dibuat tetapi jawabannya tidak sempat tersimpan, lalu isi pesanan berubah dengan nominal yang sama. Kunci itu tidak akan berhasil lagi selama 24 jam, jadi naikkan nomor percobaan dan kirim ulang (batasi beberapa kali, lalu tampilkan error).
- `ConflictException` (409) pada `POST` dengan pesan bahwa permintaan dengan kunci yang sama masih diproses berarti permintaan pertama belum selesai. Library tidak mengulangnya otomatis. Coba lagi beberapa detik kemudian dengan `idempotency_key` yang **sama**: Anda akan menerima hasil permintaan pertama, bukan sesi kedua.
- Kunci: 1 sampai 255 karakter ASCII yang bisa dicetak.

Library mengulang otomatis (bawaan 2 kali, opsi `max_retries`) hanya untuk error jaringan, HTTP 429, dan HTTP 5xx, dan hanya untuk `GET` atau `POST` yang membawa `Idempotency-Key`. Header `Retry-After` dihormati; bila lebih dari 10 detik, library tidak menunggu dan langsung melempar exception. Jeda antar percobaan kecil (sekitar 0,5 detik, lalu 1 detik, dan seterusnya, paling lama 4 detik).

## Aturan item

API menolak sesi (422 `amount_mismatch`) kecuali jumlah `qty × price` semua item ditambah `shipping_fee` sama persis dengan `amount`. Tidak ada baris untuk diskon, pajak, atau biaya tambahan. `CheckoutItems::build()` menangani ini:

```php
$items = CheckoutItems::build($lines, $amount, $shippingFee, 'Pesanan #123');
```

- Bila baris pesanan pas (harga dan jumlah bilangan bulat, 1 sampai 100 baris), baris itu dikirim apa adanya. Nama dibersihkan dan dipotong menjadi 120 karakter; `image_url` hanya disertakan bila berupa URL https biasa.
- Bila tidak pas (kupon, pajak, biaya, harga pecahan) atau melewati batas, hasilnya tepat satu baris: `['name' => 'Pesanan #123', 'qty' => 1, 'price' => $amount - $shippingFee]`.

Utilitas lain:

- `Money::toRupiah($nilai)`: angka mesin (int, float, string angka seperti `"15000"`, `"15000.50"`, atau `"15000.0000"`) menjadi rupiah bulat, dibulatkan setengah ke atas. Kirim angka mentah dari platform, bukan harga yang sudah diformat. String yang tampak diformat ditolak dengan `\InvalidArgumentException`, bukan ditebak: semua yang mengandung koma (`"15,000"`, `"15000,50"`), kelompok ribuan bertitik (`"15.000"`, `"1.500.000"`), dan teks seperti `"Rp 15000"`. Angka negatif juga ditolak.
- `Phone::normalize($nomor)`: nomor HP Indonesia (`08...`, `628...`, `+628...`, boleh dengan spasi dan tanda hubung) menjadi bentuk `08...`, atau `null` bila bukan nomor HP Indonesia. Bila `null`, jangan kirim `customer.phone`.
- `Client::MIN_AMOUNT` (10.000) dan `Client::MAX_AMOUNT` (100.000.000) adalah batas bawaan saat ini. API yang menentukan: batas yang berlaku untuk akun Anda ada di `min_amount` dan `max_amount` daftar metode. Library tidak memblokir nominal di luar batas itu.

## Rute lain

```php
// Tagihan VA atau QRIS langsung dari server, tanpa popup.
$transaction = $coolpay->transactions->create([
    'method' => 'va_bca',
    'merchant_ref' => 'INV-0415',
    'amount' => 150000,
], ['idempotency_key' => 'inv-0415-150000-1']); // naikkan angka terakhir untuk tagihan baru
echo $transaction['instructions']['pay_code'];

$coolpay->transactions->retrieve('TEST-0042');
$coolpay->transactions->all(['status' => 'PAID', 'limit' => 50]);        // data, has_more, next_cursor
$coolpay->transactions->close('TEST-OP-0001');                           // kode pembayaran terbuka

$coolpay->paymentLinks->create(['title' => 'Kue lapis legit 2 loyang', 'amount' => 350000], ['idempotency_key' => 'link-17']);
$coolpay->paymentLinks->retrieve($linkId);

$coolpay->paymentMethods->all(['include_unavailable' => true]);          // sandbox, items
$coolpay->paymentMethods->fees(['amount' => 150000, 'method' => 'qris']);
```

Untuk rute yang belum dibungkus library ini, pakai `$coolpay->request('GET', '/v1/...')`. Parameter path harus Anda encode dengan `rawurlencode()`.

Semua method mengembalikan array asosiatif hasil decode JSON, dengan nama field snake_case seperti di dokumentasi API.

## Opsi klien

```php
$coolpay = new \CoolPay\Client($secretKey, [
    'base_url' => 'https://api.coolpay.id', // bawaan
    'timeout' => 30,                        // detik, total per permintaan
    'connect_timeout' => 10,                // detik
    'max_retries' => 2,                     // 0 sampai 10
    'app_info' => [
        'name' => 'CoolPay-WooCommerce',
        'version' => '1.0.0',
        'platform' => 'WordPress 6.9; WooCommerce 10.3',
    ],
    'transport' => null,                    // implementasi CoolPay\Http\TransportInterface
]);
```

- `base_url`: ubah hanya bila CoolPay meminta Anda memakai alamat lain, misalnya lingkungan pengembangan. Wajib `https`, karena kunci rahasia ikut di setiap permintaan; `http` hanya diterima untuk `localhost`, `127.0.0.1`, dan `::1`.
- `app_info` masuk ke header `User-Agent`, contoh: `CoolPay-WooCommerce/1.0.0 (WordPress 6.9; WooCommerce 10.3; PHP 8.3.32) coolpay-php/1.0.0`.
- `transport`: secara bawaan library memakai `CurlTransport` bila `ext-curl` ada, selain itu `StreamTransport`. Anda bisa memasang transport sendiri, misalnya agar permintaan lewat `wp_remote_request()` di WordPress:

```php
final class WordPressTransport implements \CoolPay\Http\TransportInterface
{
    public function send(\CoolPay\Http\Request $request): \CoolPay\Http\Response
    {
        $result = wp_remote_request($request->getUrl(), [
            'method' => $request->getMethod(),
            'headers' => $request->getHeaders(),
            'body' => $request->getBody(),
            'timeout' => $request->getTimeout(),
            'redirection' => 0,
        ]);
        if (is_wp_error($result)) {
            throw new \CoolPay\Exception\NetworkException('Could not reach CoolPay: ' . $result->get_error_message());
        }

        return new \CoolPay\Http\Response(
            (int) wp_remote_retrieve_response_code($result),
            wp_remote_retrieve_headers($result)->getAll(),
            (string) wp_remote_retrieve_body($result)
        );
    }
}
```

Transport wajib mengembalikan `Response` untuk semua jawaban HTTP (termasuk 4xx dan 5xx), melempar `NetworkException` bila tidak ada jawaban, tidak mengikuti redirect, dan tidak pernah mencatat header `Authorization`.

## Pengujian dengan kunci sandbox

- Pakai kunci `cp_test_sk_...` dan callback secret `cp_test_whsec_...` dari Dashboard, menu Integrasi, Sandbox. Transaksi sandbox tidak memindahkan uang.
- Tagihan uji tidak bisa dibayar dari aplikasi bank. Bayar lewat Dashboard, Integrasi, Sandbox, **Simulator pembayaran**: masukkan nomor virtual account atau isi kode QRIS, lalu tekan Bayar. Callback dikirim seperti pembayaran sungguhan.
- Mode uji punya batas 20 aksi per menit per usaha (membuat sesi, transaksi, dan link, memilih metode di popup, simulasi bayar).
- Kunci live (`cp_live_sk_...`) saat ini dijawab 403 `live_mode_unavailable`. Library sudah mendukungnya, jadi Anda cukup mengganti kunci saat mode live dibuka.

## Pengembangan

```bash
composer install
composer test        # PHPUnit: unit dan integrasi transport
composer analyse     # PHPStan level 6
composer compat      # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 7.4+
```

Uji ujung ke ujung terhadap API pengembangan lokal (grup `live`, dilewati tanpa variabel ini):

```bash
COOLPAY_LIVE_ENV=/path/ke/merchant.env vendor/bin/phpunit --group live
```

Uji transport stream di PHP tanpa `ext-curl`:

```bash
php tests/smoke/stream-transport.php /path/ke/merchant.env
```

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
