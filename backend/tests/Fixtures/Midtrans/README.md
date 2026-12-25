# Midtrans sanitized contract fixtures

Semua fixture di folder ini disusun ulang dari contoh respons resmi di `docs.midtrans.com`
dengan ID, nominal, signature, dan data sensitif diganti nilai fiktif (tidak ada
server key/client key, PAN, atau data pelanggan asli).

> **Status kejujuran fixture (audit pra-live):** seluruh file di folder ini adalah
> *contract fixture offline* yang disusun dari dokumentasi (`docs.midtrans.com` /
> contoh respons terdokumentasi), **bukan** hasil tangkapan mentah Sandbox live.
> Bentuk field yang masih perlu dikonfirmasi terhadap respons Sandbox asli antara
> lain `actions[]` pada charge, `refund_chargeback_id` / `refunds[]` pada refund,
> `expire_time` vs `custom_expiry`, serta perilaku retry `refund_key`. Karena itu
> `MidtransCoreApiClient::supportsIdempotentRefundRetry()` dan
> `supportsPartialRefundApi()` sengaja dipertahankan **`false`** sampai live
> smoke test §15 lolos, sehingga partial refund berjalan `manual_refund_required`
> dan refund tidak pernah di-retry otomatis oleh `payment:refunds:sync`.

Rujukan checklist PRD-SR-PAY-003 §15:

1. **Core API QRIS charge** — `POST /v2/charge`, `payment_type: qris`, Basic auth
   (`username = server_key`, password kosong). `transaction_details.order_id`
   maksimal 50 karakter dengan simbol `- _ ~ .`; `gross_amount` bilangan bulat IDR
   tanpa desimal. `custom_expiry` menerima unit `second`, `minute`, `hour`, `day`.
   `qris.acquirer` opsional: `gopay` (default) atau `airpay shopee`. Respons sukses
   berisi `transaction_id`, `qr_string`, `actions[]` dan opsional `expire_time`.
2. **Notifikasi HTTP(S)** — `POST` JSON. `signature_key = SHA512(order_id + status_code +
   gross_amount + SignatureSecretKey)`; bandingkan constant-time. Status sukses QRIS:
   `settlement` (dana masuk) / `capture` dengan `fraud_status: accept`; status gagal:
   `deny`, `cancel`, `expire`, `failure`; refund memakai `transaction_status:
   refund|partial_refund` dan array `refunds[]` (dengan/tanpa `bank_confirmed_at`).
   Retry Midtrans maks. 5x; endpoint harus idempoten dan membalas `200` cepat.
3. **Get Status / Cancel / Expire** — `GET /v2/{order_id|transaction_id}/status`,
   `POST /v2/{order_id|transaction_id}/cancel` (tanpa body). Cancel sukses
   `transaction_status: cancel`; `412` berarti status tidak dapat diubah (cek ulang via
   Get Status, mis. sudah settlement/capture).
4. **Refund API** — `POST /v2/{order_id|transaction_id}/refund` dengan `refund_key`,
   `amount`, `reason`. `refund_key` dapat diulang untuk retry maksimal 7 hari setelah
   percobaan pertama; `406` = duplicate refund key; `412` = invalid refund;
   `414` = invalid amount. Refund QRIS didukung; partial refund tidak didukung untuk
   ShopeePay/OVO. Batas waktu refund QRIS GoPay: 45 hari (on-us) / 7 hari (off-us);
   ShopeePay QRIS: 365 hari (on-us) / 7 hari (off-us).
5. **Sandbox & live smoke** — endpoint simulator/production memakai base URL
   `https://api.sandbox.midtrans.com` (default) atau `PAYMENT_MIDTRANS_BASE_URL`.
   Live smoke test via HTTPS tunnel memerlukan server/client key asli yang diisi
   manual pengguna di `.env`; belum dijalankan dalam repo ini.
6. **Settlement / MDR** — belum ada API CSV payout publik untuk merchant reguler
   (payout report diambil manual dari MAP, terenkripsi password); API yang tersedia
   adalah BI-SNAP `transaction-history-list` dengan kredensial BI-SNAP terpisah.
   MDR QRIS merchant reguler menurut FAQ resmi Midtrans adalah **0.7% per transaksi
   sukses**; tidak ditemukan ketentuan resmi 0% untuk ≤ Rp100.000 di halaman tersebut,
   sehingga tarif global disimpan di `payment_mdr_rates` dan dapat diubah admin.
