# Changelog

Semua perubahan penting pada Billas dicatat di file ini.

Format mengikuti [Keep a Changelog](https://keepachangelog.com/id-ID/1.1.0/)
dan versi mengikuti [Semantic Versioning](https://semver.org/lang/id/).

## [4.4.1] — 2026-12-04

Patch ini menutup verifikasi end-to-end skenario **14.9 Fitur H** untuk invoice
PPPoE Rp150.000 dan Rp100.000, hotspot voucher, serta captive portal WiFi, tanpa
mengubah kontrak TLV maupun perilaku pembayaran.

### Added

- **Regression suite skenario 14.9** — `tests/Integration/QrisScenario149Test.php`:
  - Invoice Rp150.000: login pelanggan → `/portal/check` → `/portal/invoice/{id}` → `POST /portal/pay/{id}` → payable unik 150101–150999 → QR dinamis (Tag 01 `12`, Tag 54, CRC valid) → poster BRI/Danantara/R.NET WIFI → rekonsiliasi exact (base ditolak, payable diterima) → invoice paid, `paid_until` + `service_guaranteed_until` diperpanjang, pelanggan isolir aktif kembali, retry `pppoe_enable` masuk antrean.
  - Invoice Rp100.000: payable unik 100101–100999, nominal terkunci, poster base/unique, rekonsiliasi exact.
  - Hotspot `POST /api/pay/create`: QR dinamis + poster di `/voucher/{orderId}` → rekonsiliasi → voucher terbit.
  - Captive `POST /api/wifi/pay/create`: QR dinamis + poster di `/wifi/voucher/{orderId}` → rekonsiliasi → sesi `paid` + password WiFi terbit.

### Changed

- Versi patch diselaraskan ke **4.4.1** pada `package.json`, default `APP_VERSION`, `/health`, dan `.env.example`.
- Dokumentasi Fitur H menegaskan `QRIS_STATIC_PAYLOAD` diisi lewat environment/`.env`; halaman Admin → Pengaturan hanya menampilkan status payload dan NMID ter-mask.

### Verification

- PHPUnit: **126 test, 610 assertion** — 100% lulus (PHP 8.3.37).
- Seluruh skenario 14.9 diuji end-to-end melalui HTTP nyata dan service container aplikasi.

---

## [4.4.0] — 2026-11-23

Rilis ini mengimplementasikan integrasi terpadu v4.4 yang menambahkan **Fitur H: QRIS Dinamis Terkunci + Poster BRI R.NET WIFI**, melengkapi rangkaian fitur billing hotspot voucher, PPPoE subscription, captive portal WiFi publik RTRWNET, Webhook Simulator, dan Gateway API Tester.

### Added

- **Fitur H — QRIS Dinamis Terkunci + Poster BRI R.NET WIFI**:
  - Penegasan kontrak TLV normatif `QrisUtil::withAmount`: payload statis dikonversi secara real-time menjadi dinamis terkunci (Tag 01 `12`, Tag 54 nominal payable, CRC16 CCITT baru).
  - Nominal unik per-transaksi (101..999) via `UniqueCodeService::forPayment` untuk mencegah collision saat banyak pelanggan membayar bersamaan.
  - Wrapper poster HTML/CSS responsif (`views/partials/qris-poster.php`) dengan header logo BRI + Danantara + R.NET WIFI (`public/assets/`), nominal terkunci otomatis, rincian tagihan pokok dan kode unik, nama merchant, dan NMID.
  - Service `QrisPosterService` untuk menyajikan data display poster, decoding merchant (Tag 59) dan NMID (Tag 26 sub 01), serta masking payload untuk logging aman.
  - Integrasi tampilan poster pada:
    - Status pembayaran pelanggan PPPoE (`views/customer/payment_status.php`)
    - Halaman QR Captive WiFi publik (`views/wifi/qris.php`)
    - Halaman voucher hotspot & WiFi (`views/voucher.php`, `views/wifi/voucher.php`)
  - Kolom audit opsional `qris_base_amount` dan `qris_unique_code` serta index `idx_payment_transactions_qris_amount` pada tabel `payment_transactions` via migrasi `008_v4_4_qris_dynamic_poster.php`.
  - Papan rekonsiliasi admin (`views/admin/reconciliation.php`) diperkaya dengan kolom rincian: **Tagihan Pokok (Base)**, **Nominal Bayar (Payable)**, dan **Kode Unik**.
  - Validasi ketat pada `ReconciliationService::confirmTarget`: operator wajib memasukkan nominal mutasi yang sama persis dengan `payable` (menolak nominal pokok tanpa kode unik).
  - Subcommand CLI baru:
    - `bin/console qris:inspect --payload-file=<path>`
    - `bin/console qris:inspect --transaction-id=<id>`
  - Pengecekan kesiapan `qris_static` di endpoint `/ready` (`HealthController`), menampilkan status `configured`, `payload_present`, `demo`, dan `nmid_masked`.
  - Static asset cache configuration di `docker/app/nginx.conf` untuk `location ^~ /assets/`.
  - Unit test (`tests/Unit/QrisDynamicTest.php`, `tests/Unit/QrisPosterServiceTest.php`) dan Integration test (`tests/Integration/QrisDynamicFlowTest.php`).

### Security

- **QRIS Payload Isolation**: `QRIS_STATIC_PAYLOAD` dan `qr_string` mentah tidak pernah diekspos sebagai teks mentah ke HTML/frontend maupun log; frontend hanya menerima `qr_data_uri` (gambar QR).
- **Masking Sensitif**: logging dan admin console hanya menampilkan Tag 01/54/59 dan masked NMID (`ID10•••••9829`).
- **Fail-safe Production Guard**: jika `QRIS_STATIC_PAYLOAD` kosong di production saat `qris_static` aktif dan dirouting, `Env::validate()` mengizinkan boot dengan warning (fail-safe v4.4) agar worker dan app tidak crash loop; `/ready` menandai tidak sehat (`503`, `reason: QRIS_STATIC_PAYLOAD kosong`) dan transaksi via `qris_static` menolak pembuatan pembayaran secara aman hingga operator mengonfigurasi payload melalui environment/`.env`.

### Verification

- PHPUnit: **122 test, 482 assertion** — 100% seluruhnya lulus.
- Docker image v4.4 (`billas-app:v4.4`, `billas-worker:v4.4`) tervalidasi dengan guard tests (fail-fast API Tester & Webhook Simulator, fail-safe payload kosong, fallback logo).
- Migrasi `008_v4_4_qris_dynamic_poster.php` teruji idempotent pada database kosong maupun database berjalan.

---

## [4.3.0] — 2026-11-07

Rilis ini mengimplementasikan integrasi terpadu v4.3 yang menambahkan **Fitur G: Gateway API Tester** (The Injector), melengkapi Fitur F (Webhook Simulator) sehingga Billas memiliki konsol debug dua arah: inbound (simulasi webhook) dan outbound (injeksi request ke gateway resmi).

### Added

- **Fitur G — Gateway API Tester (Admin-only, default OFF)**:
  - Antarmuka web `GET /admin/api-tester` dengan form pengujian outbound, hint regex whitelist per provider, response viewer interaktif (HTTP status badge, duration ms, masked headers, formatted JSON body), dan tabel riwayat 20 pengujian terakhir.
  - Endpoint dispatch `POST /admin/api-tester/send` yang dilindungi lapis keamanan penuh: `AuthMiddleware`, `CsrfMiddleware`, `RateLimitMiddleware` (20 req/menit/IP), dan `ApiTesterFlagMiddleware`.
  - Endpoint JSON `GET /admin/api-tester/runs` untuk memuat riwayat pengujian.
  - **Keamanan SSRF-Safe by Construction**: base URL fixed per provider sesuai mode (sandbox vs production), path relatif wajib cocok dengan whitelist regex provider, penolakan URL absolut (`http://`, `https://`, `//`), larangan redirect (`allow_redirects=false`), timeout cap (10s), dan body size cap (64 KB).
  - **Secret Masking Otomatis**: header sensitif (`Authorization`, `Xendit-Api-Key`, `X-Callback-Signature`, dll.) dan string secret gateway dari `getApiTesterSecrets()` otomatis di-mask menjadi `***MASKED***` di UI dan tabel `api_tester_runs`.
  - **Audit Trail**: setiap pengiriman request outbound diaudit ke `audit_trail` dengan aksi `api_tester.dispatch`.
  - **CLI Support**: subcommand `bin/console api:tester <provider> <method> <endpoint> [--body=...]` untuk kemudahan pengujian dari terminal atau CI/CD.
  - **Provider Implementation**: implementasi 4 method API tester (`getApiTesterBaseUrl`, `getApiTesterAllowedPaths`, `getApiTesterHeaders`, `getApiTesterSecrets`) pada `BaseProvider`, `TripayService`, `MidtransService`, `XenditService`, `DuitkuService`, dan penanganan `LogicException` jelas pada `QrisStaticService`.
  - **Migrasi Idempotent**: file migrasi `007_v4_3_api_tester.php` untuk membuat tabel `api_tester_runs` beserta index provider & created_at, serta seeding default settings `features.api_tester`, `api_tester.mode`, `api_tester.timeout_seconds`, dan `api_tester.max_body_bytes`.
  - **UI Admin Integration**: menu navigasi "API Tester" di sidebar admin (hanya muncul saat flag aktif), dan kartu konfigurasi Gateway API Tester di halaman Admin → Pengaturan.
  - Test suite lengkap Unit (`tests/Unit/DebugApiServiceTest.php`) dan Integration (`tests/Integration/ApiTesterTest.php`).

### Security

- **Production Fail-Fast Guard**: `Env::validate()` langsung menolak booting aplikasi di environment production jika `FEATURE_API_TESTER=true` tanpa persetujuan eksplisit `API_TESTER_ALLOW_PRODUCTION_REQUESTS=true`.
- Whitelist method ketat (hanya `GET,POST,DELETE`).

---

## [4.2.0] — 2026-11-06

Rilis ini menutup celah *silent failure* antara form Admin, tabel `settings`,
dan environment, melengkapi CRUD router, serta menyelaraskan versi aplikasi.

### Added

- **Hapus router end-to-end**: `POST /admin/routers/delete/{id}`, tombol Hapus
  dengan konfirmasi di **Admin → Router**, audit `router.deleted`, dan guard
  yang menolak penghapusan selama router masih direferensikan pelanggan,
  voucher, atau sesi captive.
- **Kontrol Webhook Simulator di Admin → Pengaturan**: toggle
  `features.webhook_simulator`, pilihan mode `sign`/`bypass`, dan izin
  production dapat disimpan ke tabel `settings` tanpa rebuild container.
- Seed default `features.webhook_simulator` agar database baru langsung
  konsisten dengan environment.
- Migrasi additive `006_fix_settings` untuk mem-backfill key settings yang
  belum ada pada database lama tanpa menimpa nilai yang sudah disimpan.
- Test regresi untuk penyimpanan settings dengan nama field bertitik, hapus
  router (sukses, diblokir, CSRF), render halaman router/settings, dan timezone
  `Asia/Jakarta`.

### Fixed

- **Settings admin tidak tersimpan**: PHP mengubah titik pada nama field form
  menjadi garis bawah (`features.wifi_captive_portal` →
  `features_wifi_captive_portal`). Controller sekarang membaca kedua bentuk,
  sehingga semua toggle, nilai WiFi, payment, QRIS, dan cron benar-benar masuk
  ke database, bukan tersimpan sebagai `0`/kosong.
- Normalisasi nilai checkbox non-fitur (`pppoe_qris.auto_create`,
  `webhook_simulator.allow_in_production`) menjadi `0`/`1`.
- **Cron `--force` tidak memperbarui `job_state.last_run_at`**: forced run
  sekarang tetap mengklaim slot sehingga status terakhir terlihat di Admin →
  Pengaturan dan `job_state` tidak lagi tertinggal di `0`.
- Penghapusan router kini mengembalikan pesan jelas dan tidak pernah
  meninggalkan data yatim.
- Versi default aplikasi diselaraskan ke `4.2.0` pada `Env`, container,
  health check, `.env.example`, dan tag image Docker Compose.

### Changed

- README diperbarui: prioritas DB-first, cara kerja simpan settings, tombol
  hapus router, troubleshooting baru, dan ringkasan test.
