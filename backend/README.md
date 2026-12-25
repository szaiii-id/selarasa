# SelaRasa Backend

API Laravel 13 untuk SelaRasa POS + Back Office. Lihat [`README.md`](../README.md) di root untuk gambaran arsitektur, role, modul, glossary, dan baseline CI; lihat [`docs/deployment.md`](../docs/deployment.md) untuk deploy, scheduler, backup, observability, dan rollback.

## Development Cepat

Cara termudah menjalankan seluruh stack dari root repository:

```bash
docker compose up -d
```

Backend berjalan di `http://selarasa:8000` (health check `/up`); backend test CI berada di `http://127.0.0.1:8001`.

Menjalankan langsung tanpa Docker:

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
php artisan test
```

## Perintah Penting

```bash
composer test                         # config:clear + full Pest
./vendor/bin/pest tests/Feature/...   # satu file
php artisan test --filter=<name>      # satu test
vendor/bin/pint --test                # cek format
vendor/bin/pint                       # perbaiki format
vendor/bin/phpstan analyse --no-progress
php artisan scramble:export --path=openapi.ci.json && diff -u openapi.json openapi.ci.json
```

- Test PostgreSQL membutuhkan database uji; `phpunit.xml` menunjuk host Docker `selarasa_db`, jadi jalankan di container `backend_test` atau override `DB_HOST`.
- `routes/api_testing.php` adalah mirror endpoint tanpa throttle untuk k6 di `/api-test/v1` (non-production); setiap penambahan endpoint publik perlu memperbarui kedua file route.
- Scheduler payment gateway membutuhkan `CACHE_STORE=redis` (untuk `onOneServer`) dan `php artisan schedule:run` tiap menit; lihat `docs/deployment.md`.
