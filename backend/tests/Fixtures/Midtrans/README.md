# Midtrans sanitized contract fixtures

Semua fixture di folder ini adalah *contract fixture ter-sanitasi* yang sudah
dicocokkan dengan respons & webhook **Midtrans Sandbox live** (live smoke test
§15 PRD-SR-PAY-003, 2026-12-25). ID, nominal, signature, dan data sensitif
diganti nilai fiktif; tidak ada Server Key, Client Key, Signature Secret Key,
signature asli, PAN, atau `qr_string` asli.

Temuan live penting yang sudah masuk ke fixture/klien:

- Charge QRIS mengembalikan `expiry_time` (waktu Asia/Jakarta; klien menormalkan
  ke UTC sebelum disimpan), bukan `expire_time` (masih didukung sebagai fallback),
  `transaction_type`, `issuer`, `customer_details`, serta `actions[]` berisi
  `generate-qr-code` (v1) dan `generate-qr-code-v2` (v2).
- Sejak perubahan Access Keys Midtrans 28 Oktober 2026, verifikasi
  `signature_key` memakai **Signature Secret Key** yang terpisah dari Server Key
  API. Fallback ke Server Key hanya diizinkan bila `signature_secret_key` kosong
  (legacy) atau flag `allow_server_key_signature_fallback=true` (rotasi, disertai
  `Log::warning`).
- Notifikasi Midtrans tidak membawa ID event unik; `provider_event_id`
  deterministik (`transaction_id:status:fraud` untuk payment; UUID/id refund,
  status, dan waktu konfirmasi bank untuk refund) terbukti stabil dan unik.
- Webhook pending memakai `status_code: 201`; settlement `200`; cancel/expire
  memakai `status_code: 200` dengan `transaction_status: cancel|expire`.
- Refund live memakai `refunds[]` berisi `refund_chargeback_id` (numerik) **dan**
  `refund_chargeback_uuid` (UUID; dipakai sebagai `provider_refund_id`),
  `refund_key`, `refund_amount`, `reason`, `refund_method`, `created_at`,
  dan `bank_confirmed_at` (opsional; Midtrans dapat mengirim notifikasi awal
  tanpa `bank_confirmed_at` lalu notifikasi berisi konfirmasi bank). Partial
  refund menghasilkan `transaction_status: partial_refund`; pelunasan sisa
  menghasilkan `transaction_status: refund` dengan `refund_amount` total
  kumulatif. Mengirim ulang `refund_key` yang sama mengembalikan `status_code:
  406` "Duplicate refund ID." tanpa refund kedua.
- Batas `order_id` Midtrans 50 karakter: 51 karakter ditolak `400`
  (`One or more parameters in the payload is invalid.`), 50 karakter diterima.
- Cancel live mengembalikan `status_code: 200`, `transaction_status: cancel`,
  `status_message: Success, transaction is canceled`, dan memicu webhook
  `transaction_status: cancel`.
- `custom_expiry` detik diterima live (60 detik dipakai pada uji expire) dan
  memicu webhook `transaction_status: expire` saat TTL habis.
- Flag `supportsIdempotentRefundRetry()` dan `supportsPartialRefundApi()` tetap
  `false` sampai keputusan final setelah review bukti live: replay `refund_key`
  mengembalikan `406` (bukan sukses idempoten), dan dukungan partial refund QRIS
  bergantung acquirer.

Rujukan checklist PRD-SR-PAY-003 §15:

1. **Core API QRIS charge** — `POST /v2/charge`, `payment_type: qris`, Basic auth
   (`username = server_key`, password kosong). `transaction_details.order_id`
   maksimal 50 karakter dengan simbol `- _ ~ .`; `gross_amount` bilangan bulat IDR
   tanpa desimal. `custom_expiry` menerima unit `second`, `minute`, `hour`, `day`.
   `qris.acquirer` opsional: `gopay` (default) atau `airpay shopee`. Respons sukses
   berisi `transaction_id`, `qr_string`, `actions[]`, dan `expiry_time`.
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
   Live smoke test §15 sudah dijalankan 2026-12-25 via HTTPS tunnel: penuh
   `payment_intents → webhook settlement → orders/order_payments/SALE_OUT`, cancel,
   expire, batas panjang `order_id`, serta refund partial + sisa/full dan replay
   `refund_key`.
6. **Settlement / MDR** — belum ada API CSV payout publik untuk merchant reguler
   (payout report diambil manual dari MAP, terenkripsi password); API yang tersedia
   adalah BI-SNAP `transaction-history-list` dengan kredensial BI-SNAP terpisah.
   MDR QRIS merchant reguler menurut FAQ resmi Midtrans adalah **0.7% per transaksi
   sukses**; tidak ditemukan ketentuan resmi 0% untuk ≤ Rp100.000 di halaman tersebut,
   sehingga tarif global disimpan di `payment_mdr_rates` dan dapat diubah admin.
