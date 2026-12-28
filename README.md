# CoolPay PHP

Library PHP resmi untuk menerima pembayaran lewat CoolPay (PT Hobicode Teknologi Indonesia). Dengan library ini Anda bisa:

- membuat sesi checkout untuk popup CoolPay,
- membuat tagihan virtual account dan QRIS langsung dari server,
- membuat link pembayaran,
- melihat daftar metode pembayaran beserta biayanya,
- memeriksa keaslian callback pembayaran.

Plugin CoolPay untuk WooCommerce, WHMCS, PrestaShop, OpenCart, dan Laravel dibangun di atas library ini. Karena itu API-nya sengaja dibuat kecil dan stabil.

## Kebutuhan

- PHP 7.4 atau lebih baru (diuji di 7.4 sampai 8.4).
- Ekstensi `json`.
- Ekstensi `curl` (disarankan). Tanpa `curl`, library memakai stream PHP, yang untuk HTTPS butuh ekstensi `openssl` dan `allow_url_fopen` aktif.
- Tidak butuh paket Composer lain.

## Instalasi

### Dengan Composer

```bash
composer require cool-payment/coolpay-php
```

```php
require __DIR__ . '/vendor/autoload.php';
```

### Tanpa Composer

Untuk platform tanpa Composer (WHMCS, OpenCart, atau plugin WordPress berbentuk zip), salin folder library ini ke proyek Anda, lalu muat `init.php`:

```php
require_once __DIR__ . '/coolpay-php/init.php';
```

## Mulai cepat

Ambil kunci rahasia di Dashboard CoolPay, menu **Integrasi**. Simpan kunci ini di server saja, misalnya di variabel lingkungan. Jangan taruh di kode browser atau di repositori.

```php
$coolpay = new \CoolPay\Client(getenv('COOLPAY_SECRET_KEY'));

echo $coolpay->mode(); // "sandbox" untuk cp_test_sk_..., "live" untuk cp_live_sk_...
```

- Sandbox dan live memakai alamat API yang sama (`https://api.coolpay.id`). Modenya ditentukan oleh kunci.
- Format kunci diperiksa saat `Client` dibuat. Kalau formatnya salah, muncul `\InvalidArgumentException` tanpa menampilkan isi kunci.
- Kunci tidak pernah muncul di pesan error, `var_dump()`, `print_r()`, `var_export()`, atau `dd()`/`dump()` Symfony VarDumper (dipakai Laravel Telescope, Debugbar, dan Ray), karena kunci tidak disimpan sebagai properti objek.
- Parameter yang berisi kunci dan secret ditandai `#[\SensitiveParameter]`, jadi nilainya disembunyikan dari stack trace. Tanda ini baru berlaku di PHP 8.2. Di PHP 7.4 sampai 8.1, biarkan `zend.exception_ignore_args=On` di server produksi (nilai bawaan `php.ini-production`) supaya kunci tidak ikut tercatat di stack trace.

## Checkout dengan popup

Alurnya tiga langkah:

1. Server Anda membuat sesi checkout.
2. Browser membuka popup CoolPay dengan `token` sesi itu.
3. Setelah pelanggan membayar, CoolPay mengirim callback ke server Anda.

### 1. Server: buat sesi checkout

```php
use CoolPay\Util\CheckoutItems;
use CoolPay\Util\Money;
use CoolPay\Util\Phone;

$amount = Money::toRupiah($order->total);          // 254500
$shippingFee = Money::toRupiah($order->shipping);  // 4500

// Pakai lagi sesi yang tersimpan di pesanan jika nominal dan modenya sama dan sisa waktunya
// masih minimal 20 menit (QRIS butuh 15 menit). Jika tidak, buat sesi baru dengan nomor percobaan berikutnya.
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
        // Sertakan nomor percobaan. Kunci yang hanya berisi pesanan + nominal akan terus mengembalikan
        // sesi lama (yang mungkin sudah kedaluwarsa) selama 24 jam.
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

`expires_in` minimal 600 detik. Namun saat pelanggan memilih metode, sisa waktu sesi harus minimal 10 menit untuk virtual account dan 15 menit untuk QRIS. Jadi pakai nilai yang longgar, misalnya 3600.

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

`onSuccess` di browser **bukan** bukti pembayaran. Tandai pesanan lunas hanya dari callback yang tanda tangannya valid, atau dari hasil `checkoutSessions->retrieve()`.

### 3. Cek status (jika callback belum datang)

```php
$status = $coolpay->checkoutSessions->retrieve($order->coolpaySession['id']);

if ($status['status'] === 'completed' && $status['payment']['status'] === 'PAID') {
    // lunas
}
```

`status` sesi bisa `open`, `completed`, atau `expired`. Callback tetap jalur utama. Jika perlu mengecek, jangan lebih sering dari sekali per 10 detik untuk satu sesi.

## Menerima callback

CoolPay mengirim `POST` berisi JSON ke URL callback akun Anda, dengan dua header:

- `X-CoolPay-Signature: sha256=<hex>`: HMAC-SHA256 dari body mentah, dibuat dengan callback secret (`cp_test_whsec_...` atau `cp_live_whsec_...`).
- `X-CoolPay-Event`: jenis kejadiannya.

Sebelum menulis kode, pahami tiga hal ini:

- Periksa tanda tangan dari body **mentah**, persis seperti yang diterima. Jangan dari hasil `json_encode()` ulang, karena beda satu spasi saja membuat tanda tangan tidak cocok.
- Satu URL callback menerima **semua** pembayaran di akun Anda: dari sesi checkout, dari link pembayaran (ada `payment_link_id` dan `payment_link_code`), dari kode bayar terbuka (`payment_type` bernilai `open`, ada `parent_reference`), dan dari transaksi langsung lewat API. Jika aplikasi Anda hanya memakai sesi checkout, abaikan pembayaran dari link pembayaran dan kode bayar terbuka (balas 200). Cocokkan pembayaran lainnya dengan `merchant_ref`, `amount`, dan sesi yang Anda simpan untuk pesanan itu.
- Sandbox dan live memakai **satu** URL callback dan **satu** antrean per merchant. Callback yang Anda tolak akan dikirim ulang sampai sekitar satu jam, dan selama itu menahan callback berikutnya, termasuk callback live. Karena itu, periksa tanda tangan dengan secret kedua mode, lalu abaikan (balas 200) callback dari mode yang sedang tidak Anda pakai.

```php
use CoolPay\Exception\SignatureVerificationException;
use CoolPay\Exception\UnexpectedValueException;
use CoolPay\Webhook;

$rawBody = file_get_contents('php://input');
$signature = $_SERVER['HTTP_X_COOLPAY_SIGNATURE'] ?? null;
// Callback secret kedua mode. Secret yang masih kosong dilewati, jadi boleh belum diisi.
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

// Mode callback mengikuti secret yang cocok ("sandbox" atau "live"). Callback dari mode lain, atau yang
// field sandbox-nya tidak sesuai dengan secret itu, dicatat lalu dibalas 200 tanpa mengubah pesanan.
$mode = Webhook::verify($rawBody, $signature, $secrets);
if ($mode !== $coolpay->mode() || Webhook::eventMode($event) !== $mode) {
    error_log('CoolPay: callback ' . $event['reference'] . ' dari mode lain diabaikan.');
    http_response_code(200);
    exit;
}

// Pembayaran dari link pembayaran dan kode bayar terbuka juga masuk ke URL ini.
// Aplikasi yang hanya memakai sesi checkout mengabaikannya.
if (isset($event['payment_link_id']) || ($event['payment_type'] ?? null) === 'open') {
    http_response_code(200);
    exit;
}

$order = findOrderByReference($event['merchant_ref']);
if ($order === null) {
    http_response_code(200); // pesanan tidak dikenal: catat, lalu balas 200
    exit;
}

switch ($event['event']) {
    case Webhook::EVENT_PAYMENT_SUCCEEDED: // status PAID
        markPaid($order, $event['reference'], $event['amount']);
        break;
    case Webhook::EVENT_PAYMENT_FAILED:    // status FAILED, untuk satu tagihan
    case Webhook::EVENT_PAYMENT_EXPIRED:   // status EXPIRED, untuk satu tagihan
        // Jangan batalkan pesanan atau kembalikan stok di sini: pelanggan masih bisa bayar dengan metode lain.
        addOrderNote($order, 'Tagihan ' . $event['reference'] . ' ' . $event['status']);
        break;
}

http_response_code(200);
```

### Aturan penting

- Baca header dari `$_SERVER['HTTP_X_COOLPAY_SIGNATURE']`. CoolPay mengirim nama header dalam huruf kecil, jadi `getallheaders()['X-CoolPay-Signature']` tidak akan ketemu.
- Callback bisa datang lebih dari sekali dan tidak selalu berurutan. Proses setiap pasangan (`reference`, `status`) cukup sekali.
- `payment.failed` dan `payment.expired` hanya berlaku untuk satu **tagihan** (`reference`), bukan untuk seluruh pesanan. Pelanggan masih bisa memilih metode lain di sesi yang sama. Jadi jangan batalkan pesanan atau kembalikan stok hanya karena satu tagihan gagal atau kedaluwarsa. Batalkan pesanan setelah semua sesinya lewat `expires_at` (cek dengan `retrieve()` bila perlu).
- Jika Anda membuat sesi baru untuk pesanan yang sama (misalnya karena sisa waktu sesi lama tinggal sedikit), simpan id semua sesinya. Tagihan dari sesi lama masih bisa dibayar sampai `expires_at` sesi itu, dan pembayarannya (`PAID`) tetap harus dicatat.
- Setelah pesanan lunas (`payment.succeeded`), abaikan `payment.failed` dan `payment.expired` yang datang sesudahnya. Pesanan yang sudah lunas tetap lunas.
- Satu sesi bisa punya beberapa tagihan (pelanggan ganti metode), masing-masing dengan `reference` sendiri. Jika datang `PAID` kedua untuk pesanan yang sudah lunas, itu pembayaran ganda: tandai untuk dikembalikan secara manual.
- Cocokkan `amount` dengan total pesanan, bukan dengan `total_paid`.
- Balas secepatnya, usahakan di bawah 3 detik. CoolPay menunggu paling lama 10 detik. Lewat dari itu, pengiriman dianggap gagal, dikirim ulang, dan menahan callback lain di antrean akun Anda sampai sekitar satu jam. Jadi, di dalam callback:
  - jangan memanggil API CoolPay (putuskan dari isi callback dan data yang sudah Anda simpan),
  - jangan menunggu kunci database lebih dari sekitar 3 detik,
  - pindahkan pekerjaan lambat, seperti mengirim email, ke antrean.
- Jangan abaikan callback hanya karena `merchant_code`-nya berbeda dengan yang Anda simpan. Tanda tangan yang cocok sudah membuktikan callback itu milik akun Anda, dan salah ketik di pengaturan tidak boleh membuat pembayaran hilang. Catat sebagai peringatan, lalu tetap proses.
- Jika tidak ada secret yang cocok, balas 401. Pasang secret kedua mode supaya callback sandbox tidak ditolak saat toko sudah live (dan sebaliknya).
- Callback yang sah tetapi tidak bisa diproses (pesanan tidak dikenal atau sudah dihapus, mode lain, pesanan tidak sedang menunggu pembayaran): catat, lalu balas 200. Balas 5xx hanya untuk gangguan sementara di server Anda yang memang perlu dikirim ulang, misalnya pesanan sedang dikunci proses lain atau database tidak bisa dihubungi.

### Fungsi `Webhook` lainnya

- `Webhook::constructEvent()` menerima satu secret (string) atau daftar secret.
- `Webhook::verify()` mengembalikan mode secret yang cocok, atau `null`. Setiap secret harus diawali `cp_test_whsec_` atau `cp_live_whsec_`. Jika tidak, muncul `\InvalidArgumentException`.
- `Webhook::secretMode($secret)` dan `Webhook::eventMode($event)` memberi tahu mode sebuah secret dan sebuah callback.
- Semua secret dibandingkan dengan perbandingan waktu konstan.
- Spasi dan baris baru di awal atau akhir secret (misalnya terbawa dari file `.env`) diabaikan lewat `Webhook::normalizeSecret()`. Jika masih ada spasi, tab, atau baris baru di tengah secret, secret dianggap salah salin dan muncul `\InvalidArgumentException` (isi secret tidak ditampilkan). Ini kesalahan pengaturan, jadi balas 500 supaya CoolPay mengirim ulang setelah pengaturannya diperbaiki.
- Untuk pengujian, `Webhook::computeSignature($body, $secret)` menghasilkan nilai header yang sama dengan yang dikirim CoolPay. `Webhook::verifySignature($body, $header, $secret)` mengembalikan `true` atau `false` untuk satu secret, tanpa exception.

## Menangani error

Semua error saat program berjalan adalah turunan `CoolPay\Exception\CoolPayException` (turunan `\RuntimeException`). Kesalahan pemakaian di kode (format kunci, nama opsi, id kosong) berupa `\InvalidArgumentException`.

| Exception | Kapan muncul |
|---|---|
| `AuthenticationException` | HTTP 401: kunci tidak ada, tidak dikenal, sudah diganti, atau bukan kunci rahasia. |
| `PermissionException` | HTTP 403: misalnya `live_mode_unavailable` (kunci live belum bisa dipakai) atau IP server tidak ada di daftar IP yang diizinkan. |
| `NotFoundException` | HTTP 404. |
| `ConflictException` | HTTP 409: misalnya permintaan lain dengan `Idempotency-Key` yang sama masih diproses, atau akun belum disetujui untuk link pembayaran. |
| `GoneException` | HTTP 410. |
| `ValidationException` | HTTP 422. Untuk kode `validation`, `getIssues()` berisi daftar field yang salah. Untuk `amount_mismatch`, `getDetails()` berisi `amount`, `items_total`, dan `shipping_fee`. |
| `RateLimitException` | HTTP 429. `getRetryAfter()` berisi lama tunggu dalam detik. |
| `ServerException` | HTTP 5xx. |
| `ApiErrorException` | Status error lain (400, 413, 415, ...). Ini induk semua exception di atas. |
| `NetworkException` | Tidak ada balasan HTTP: masalah DNS, koneksi, TLS, atau timeout. |
| `UnexpectedValueException` | Balasan sukses yang bukan objek JSON, atau body callback yang bukan callback. |
| `SignatureVerificationException` | Tanda tangan callback tidak ada, salah format, atau tidak cocok. |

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

- ID dan referensi ditolak dengan `\InvalidArgumentException` sebelum dikirim jika kosong, berisi `/`, `\`, atau karakter kontrol, lebih dari 200 karakter, atau hanya berisi `.` atau `..`. Ini mencegah permintaan nyasar ke rute lain.
- Pakai `getErrorCode()` untuk logika program, bukan teks pesan. Pesan error berbahasa Inggris, ditujukan untuk developer, dan bisa berubah.
- Sertakan `getRequestId()` saat menghubungi tim dukungan CoolPay.

## Idempotency dan percobaan ulang

Setiap `POST` membawa header `Idempotency-Key`. CoolPay menyimpan hasil setiap kunci selama **24 jam**, dan permintaan berikutnya dengan kunci yang sama akan menerima hasil yang sama.

Cara memakainya:

- Simpan `id`, `token`, `mode`, dan `expires_at` sesi di pesanan. Pakai lagi sesi itu selama nominal dan modenya sama dan sisa waktunya masih minimal 20 menit (lihat contoh di [Checkout dengan popup](#1-server-buat-sesi-checkout)).
- Jika sesi lama tidak bisa dipakai lagi, buat sesi baru dengan kunci baru yang memuat nomor percobaan: `<awalan>-<ID pesanan>-<nominal>-<percobaan>`, misalnya `order-123-254500-2`. Simpan nomor percobaannya.
- Jangan membuat kunci hanya dari pesanan dan nominal (`order-123-254500`). Setelah sesi pertama kedaluwarsa, kunci itu tetap mengembalikan sesi lama yang sudah kedaluwarsa selama 24 jam.

```php
$coolpay->checkoutSessions->create($params, ['idempotency_key' => 'order-123-254500-' . $attempt]);
```

Yang perlu diketahui:

- Tanpa `idempotency_key`, library membuat UUID v4 acak untuk satu panggilan itu. Kunci ini hanya melindungi percobaan ulang otomatis di dalam panggilan tersebut, bukan klik ganda.
- Kunci sama dan body sama: hasil pertama dikembalikan lagi (sesi dan token yang sama) selama 24 jam, walaupun sesinya sudah kedaluwarsa.
- Kunci sama tetapi body berbeda: ditolak 422 (`ValidationException` dengan kode `validation`, dan `$e->isIdempotencyKeyReused()` bernilai `true`). Jika nominal pesanan berubah, pakai kunci baru. Penolakan ini juga terjadi jika sesi sebelumnya sudah dibuat tetapi hasilnya tidak sempat tersimpan, lalu isi pesanan berubah dengan nominal yang sama. Kunci itu tidak akan berhasil selama 24 jam, jadi naikkan nomor percobaan dan kirim ulang (batasi beberapa kali, lalu tampilkan error).
- `ConflictException` (409) pada `POST` dengan pesan bahwa permintaan dengan kunci yang sama masih diproses artinya permintaan pertama belum selesai. Library tidak mengulangnya sendiri. Coba lagi beberapa detik kemudian dengan `idempotency_key` yang **sama**, dan Anda akan menerima hasil permintaan pertama, bukan sesi kedua.
- Panjang kunci 1 sampai 255 karakter ASCII yang bisa dicetak.

Percobaan ulang otomatis:

- Library mengulang sendiri (bawaan 2 kali, atur dengan opsi `max_retries`) hanya untuk error jaringan, HTTP 429, dan HTTP 5xx, dan hanya untuk `GET` atau `POST` yang membawa `Idempotency-Key`.
- Header `Retry-After` dipatuhi. Jika lebih dari 10 detik, library tidak menunggu dan langsung melempar exception.
- Jeda antarpercobaan singkat: sekitar 0,5 detik, lalu 1 detik, dan seterusnya, paling lama 4 detik.

## Aturan item

API menolak sesi (422 `amount_mismatch`) jika jumlah `qty × price` semua item ditambah `shipping_fee` tidak sama persis dengan `amount`. Tidak ada baris khusus untuk diskon, pajak, atau biaya tambahan. `CheckoutItems::build()` mengurus ini:

```php
$items = CheckoutItems::build($lines, $amount, $shippingFee, 'Pesanan #123');
```

- Jika baris pesanan pas (harga dan jumlah berupa bilangan bulat, 1 sampai 100 baris), baris itu dikirim apa adanya. Nama dirapikan dan dipotong menjadi 120 karakter. `image_url` hanya dikirim jika berupa URL https biasa.
- Jika tidak pas (ada kupon, pajak, biaya, atau harga pecahan) atau melebihi batas, hasilnya satu baris saja: `['name' => 'Pesanan #123', 'qty' => 1, 'price' => $amount - $shippingFee]`.

## Fungsi bantu

- `Money::toRupiah($nilai)`: mengubah angka (int, float, atau string angka seperti `"15000"`, `"15000.50"`, `"15000.0000"`) menjadi rupiah bulat, dibulatkan setengah ke atas. Kirim angka mentah dari platform, bukan harga yang sudah diformat. String yang sudah diformat ditolak dengan `\InvalidArgumentException`, tidak ditebak: yang mengandung koma (`"15,000"`, `"15000,50"`), titik pemisah ribuan (`"15.000"`, `"1.500.000"`), atau teks seperti `"Rp 15000"`. Angka negatif juga ditolak.
- `Phone::normalize($nomor)`: mengubah nomor HP Indonesia (`08...`, `628...`, `+628...`, boleh dengan spasi dan tanda hubung) menjadi format `08...`. Hasilnya `null` jika bukan nomor HP Indonesia. Dalam hal itu, jangan kirim `customer.phone`.
- `Client::MIN_AMOUNT` (10.000) dan `Client::MAX_AMOUNT` (100.000.000) adalah batas bawaan saat ini. Batas yang berlaku untuk akun Anda ditentukan oleh API: lihat `min_amount` dan `max_amount` di daftar metode. Library tidak memblokir nominal di luar batas itu.

## Fitur lain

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
$coolpay->transactions->close('TEST-OP-0001');                           // menutup kode bayar terbuka

$coolpay->paymentLinks->create(['title' => 'Kue lapis legit 2 loyang', 'amount' => 350000], ['idempotency_key' => 'link-17']);
$coolpay->paymentLinks->retrieve($linkId);

$coolpay->paymentMethods->all(['include_unavailable' => true]);          // sandbox, items
$coolpay->paymentMethods->fees(['amount' => 150000, 'method' => 'qris']);
```

- Untuk rute yang belum ada di library, pakai `$coolpay->request('GET', '/v1/...')`. Parameter path harus Anda encode sendiri dengan `rawurlencode()`.
- Semua method mengembalikan array asosiatif hasil decode JSON. Nama field memakai snake_case, sama seperti di dokumentasi API.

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

- `base_url`: ubah hanya jika CoolPay meminta Anda memakai alamat lain, misalnya untuk lingkungan pengembangan. Wajib `https` karena kunci rahasia ikut di setiap permintaan. `http` hanya boleh untuk `localhost`, `127.0.0.1`, dan `::1`.
- `app_info` masuk ke header `User-Agent`, contohnya `CoolPay-WooCommerce/1.0.0 (WordPress 6.9; WooCommerce 10.3; PHP 8.3.32) coolpay-php/1.0.0`.
- `transport`: bawaannya `CurlTransport` jika `ext-curl` ada, dan `StreamTransport` jika tidak. Anda bisa memasang transport sendiri, misalnya supaya permintaan lewat `wp_remote_request()` di WordPress:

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

Transport buatan sendiri wajib:

- mengembalikan `Response` untuk semua balasan HTTP, termasuk 4xx dan 5xx,
- melempar `NetworkException` jika tidak ada balasan,
- tidak mengikuti redirect,
- tidak pernah mencatat header `Authorization`.

## Mencoba di sandbox

- Pakai kunci `cp_test_sk_...` dan callback secret `cp_test_whsec_...` dari Dashboard, menu **Integrasi** > **Sandbox**. Transaksi sandbox tidak memindahkan uang sungguhan.
- Tagihan sandbox tidak bisa dibayar dari aplikasi bank. Bayar lewat Dashboard, menu **Integrasi** > **Sandbox** > **Simulator pembayaran**: masukkan nomor virtual account atau kode QRIS, lalu tekan **Bayar**. Callback dikirim seperti pembayaran sungguhan.
- Sandbox dibatasi 20 aksi per menit per usaha (membuat sesi, transaksi, dan link, memilih metode di popup, dan simulasi bayar).
- Kunci live (`cp_live_sk_...`) saat ini ditolak dengan 403 `live_mode_unavailable`. Library sudah mendukung mode live, jadi nanti cukup ganti kuncinya saat mode live dibuka.

## Pakai AI?

Coding dengan asisten AI seperti Claude Code, Codex, Cursor, Gemini CLI, atau GitHub Copilot? Pasang skill CoolPay di folder proyek Anda. Skill ini menuntun AI memasang library ini dengan benar: API key tetap di server, callback diperiksa, dan hasilnya diuji di sandbox.

```bash
npx skills add cool-payment/skills
```

Panduan lengkap: [coolpay.id/docs/ai-coding](https://coolpay.id/docs/ai-coding).

## Pengembangan

```bash
composer install
composer test        # PHPUnit: unit dan integrasi transport
composer analyse     # PHPStan level 6
composer compat      # PHP_CodeSniffer: PSR-12 dan kompatibilitas PHP 7.4+
```

Uji ujung ke ujung terhadap API pengembangan lokal (grup `live`, dilewati jika variabel ini tidak diisi):

```bash
COOLPAY_LIVE_ENV=/path/ke/merchant.env vendor/bin/phpunit --group live
```

Uji transport stream di PHP tanpa `ext-curl`:

```bash
php tests/smoke/stream-transport.php /path/ke/merchant.env
```

## Lisensi

MIT. Hak cipta PT Hobicode Teknologi Indonesia. Lihat [LICENSE](LICENSE).
