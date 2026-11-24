# 🧪 BILLAS v4.4 — BAGIAN 1 dari 4 — **REVISI 4.0**
## **Persiapan MikroTik x86, Container Mode, Storage, Jaringan Container, dan Tailscale Funnel**

> **📌 Tentang Revisi 4.0 (v4.4):** Dokumen ini adalah **rewrite lengkap** dari Revisi 3.1 (tutorial v4.3) dengan basis aplikasi **Billas v4.4-final-unified** (Pure PHP 8.3-FPM + Nginx + OpenRC, Slim 4, PDO SQLite). Seluruh fitur v1/v2/v3/v4/v4.2/v4.3 dipertahankan dan diuji ulang, ditambah **Fitur H — QRIS Dinamis Terkunci + Poster BRI R.NET WIFI**. Dokumen ini tetap merujuk `MASTER TROUBLESHOOTING & OPERATIONS GUIDE` dan `README.md` Billas v4.4. **Gunakan revisi 4.0 ini sebagai sumber kebenaran** saat ada konflik dengan tutorial v4.3. Dikarenakan aplikasi sudah di-update ke v4.3, tutorial tersebut sudah outdated dan telah diganti dengan revisi ini.
>
> **📌 Warisan Revisi 3.1 — Build VM-native:** Source repo Billas tetap ditempatkan **langsung di filesystem Linux build VM** (`~/billas-src`, via `git clone` atau transfer zip), **tanpa `/mnt/hgfs`/shared folder VMware**. Panduannya di B1.1 (Opsi A/B/C).
>
> **📌 WARISAN: perubahan paling kritis vs tutorial v4.3:** Billas v4.4 mengubah perilaku `QRIS_STATIC_PAYLOAD` kosong dari **fail-fast (crash loop)** menjadi **fail-safe (boot jalan, `/ready` tidak sehat untuk `qris_static`, gateway lain tetap hidup)**. Guard fail-fast **tetap berlaku** untuk Fitur F (Simulator) dan Fitur G (API Tester). Bagian B5.1, W19, dan B5.9 tutorial v4.3 sudah ditulis ulang karena perubahan ini — **jangan ikuti langkah lama**.

---

## 🆕 APA YANG BARU DI v4.4 (vs v4.3)

### A. Fitur Baru: **Fitur H — QRIS Dinamis Terkunci + Poster BRI R.NET WIFI**

Billas v4.4 menambahkan **Fitur H**: payload QRIS statis merchant diubah menjadi **QRIS dinamis terkunci** per transaksi (Tag 01 12 + Tag 54 payable + CRC baru), lalu dibungkus **poster HTML BRI / Danantara / R.NET WIFI** (bukan gambar QR statis) sehingga e-wallet pelanggan menampilkan merchant + NMID + **nominal terkunci**, dan admin merekonsiliasi dengan **nominal tepat** (bukan nominal dekat).

| Konsep | Definisi |
|---|---|
| **Payload asli** | QRIS statis merchant, Tag 01 awal 11, tanpa Tag 54, CRC lama di Tag 63 |
| **Base amount** | Nominal tagihan/paket (mis. 150000) |
| **Unique code** | `UniqueCodeService::forPayment` → angka acak 101..999 (mis. 55) |
| **Payable amount** | `base + unique code` (mis. 150055) — masuk Tag 54, tersimpan di `payment_transactions.amount` dan `orders.amount` |
| **QRIS Dinamis Terkunci** | QR hasil `QrisUtil::withAmount(payload_asli, payable)` — Tag 01 12, Tag 54 payable, CRC16 CCITT baru |
| **Poster** | Bungkus HTML/CSS di sekitar QR: header logo, merchant, NMID, QR, nominal terkunci, tagihan base, kode unik, catatan |

**Prinsip keamanan Fitur H (wajib dipahami sebelum deploy):**

| Prinsip | Implementasi |
|---|---|
| **Poster adalah bungkus, bukan QR** | Poster **tidak pernah** mengubah/edit/menimpa `qr_string`. QR di atas latar putih, quiet zone, min 260px, tanpa logo menimpa QR |
| **Payload QRIS tidak pernah ke frontend** | Frontend hanya menerima `qr_data_uri` (gambar QR). `qr_string` dan `QRIS_STATIC_PAYLOAD` **tidak pernah** di-echo ke HTML/JSON/log |
| **Payload QRIS tidak disimpan di DB** | `QRIS_STATIC_PAYLOAD` hanya di env. DB hanya menyimpan `qr_string` per transaksi |
| **Nominal payable = kebenaran rekonsiliasi** | `payment_transactions.amount` = Tag 54. `invoices.amount` = base. Rekonsiliasi **menolak** amount yang tidak sama persis |
| **NMID bukan secret** | NMID/merchant boleh tampil di poster & admin, di-decode dari `qr_string` per transaksi (`QrisPosterService`), bukan hardcode di template |
| **QR invoice wajib login** | QR invoice hanya tampil setelah login customer + cek kepemilikan transaksi. QR hotspot/captive publik expire 15 menit |
| **Audit trail** | `audit_trail` mencatat `qris_dynamic.created` (tanpa `qr_string` penuh) setiap transaksi `qris_static` dibuat |
| **Fail-safe payload kosong** | Payload kosong di production + `QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION=true` → boot **tetap lulus**, `/ready` menandai `qris_static.configured=false`, pembuatan via `qris_static` throw. **Gateway lain tetap jalan** |
| **Demo terkendali** | Payload kosong + `isLocal()` → demo payload dengan `payload.demo=true` → template wajib tampilkan badge **DEMO — Jangan Bayar** |

**Akses Fitur H (akan diuji di Bagian 3):**

| Akses | Keterangan |
|---|---|
| `POST /portal/pay/{id}` | Jalur utama invoice PPPoE → base → unique → payable → QR terkunci |
| `GET /portal/payment-status/{id}` | Halaman status + **poster** + polling (JS lama) |
| `POST /api/pay/create`, `POST /api/wifi/pay/create` | Order hotspot / captive → poster di `GET /voucher/{orderId}` & `GET /wifi/voucher/{orderId}` |
| `GET /admin/reconciliation` | Tambah **kolom Base / Payable / Unique** + filter gateway `qris_static` |
| `GET/POST /admin/settings` | Toggle `features.qris_dynamic_poster` + status payload (ada/kosong, bukan isinya) |
| `php bin/console qris:inspect --payload-file=...` / `--transaction-id=123` | CLI inspeksi TLV: Tag 01/54/59/NMID, CRC valid, tanpa menampilkan payload penuh |

**Tidak ada route baru wajib, tidak ada middleware baru, tidak ada cron task baru, tidak ada tabel baru wajib** untuk Fitur H. Expire tetap via cron `order_expire` / `invoice_expire` (TTL `PAYMENT_ORDER_TTL` default 900 detik).

### B. Perubahan Konfigurasi (v4.4)

| Variabel Baru | Default | Keterangan |
|---|---|---|
| `FEATURE_QRIS_DYNAMIC_POSTER` | `true` | Toggle poster. OFF = QR polos lama (kompatibel view lama) |
| `QRIS_DYNAMIC_POSTER_BRAND` | `R.NET WIFI` | Nama brand di poster; fallback ke Tag 59 jika kosong |
| `QRIS_DYNAMIC_POSTER_SHOW_NMID` | `true` | Tampilkan NMID dari Tag 26 sub 01 |
| `QRIS_DYNAMIC_POSTER_SHOW_BASE` | `true` | Tampilkan baris "Tagihan" base |
| `QRIS_DYNAMIC_POSTER_SHOW_UNIQUE` | `true` | Tampilkan baris kode unik |
| `QRIS_DYNAMIC_POSTER_LOGO_BRI/DANANTARA/RNET` | `/assets/...png` | File logo di `public/assets/`; jika file tidak ada → **fallback teks, jangan 500** |
| `QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION` | `true` | Payload kosong di production → `/ready` tidak sehat + `qris_static` throw (fail-safe) |
| `QRIS_STATIC_ENABLED` | `true` | Toggle gateway QRIS statis |
| `QRIS_STATIC_UNIQUE_CODE` | `true` | Payable = base + kode unik 101..999. **Wajib ON untuk rekonsiliasi Fitur H** |
| `QRIS_STATIC_MERCHANT_ID/NAME/CITY/POSTAL` | kosong | Pendukung gateway (opsional) |
| `API_TESTER_MODE/TIMEOUT_SECONDS/MAX_BODY_BYTES/RATE_LIMIT_PER_MIN/ALLOWED_METHODS` | `sandbox`, `10`, `65536`, `20`, `GET,POST,DELETE` | Fitur G kini lengkap di env |
| `HOTSPOT_ENABLED`, `PPPOE_ENABLED` | `true` | Mode produk |
| `WIFI_BRAND_NAME`, `WIFI_PASSWORD_LENGTH`, `WIFI_CALENDAR_DAYS_DEFAULT` | `RTRWNET`, `8`, `1` | Fitur E kini lengkap di env |
| `RETRY_MAX_ATTEMPTS`, `RETRY_BACKOFF_BASE` | `10`, `60` | Retry daemon |
| `CRON_INTERVAL_*` (per task) | 300–86400 | Interval per task cron |
| `TZ` | `Asia/Jakarta` | Timezone env (selain `mount-tz`) |
| `LOG_LEVEL` | `info` | Level log |

### C. Perubahan Skema Database (v4.4)

- **Tidak ada tabel baru wajib.** Migrasi `007_v4_4_qris_dynamic_poster.php` hanya **seed settings** (8 key `features.qris_dynamic_poster` + `qris_dynamic.*`) + kolom audit **opsional nullable** (`qris_base_amount`, `qris_unique_code` di `payment_transactions`) + index opsional (`idx_payment_transactions_qris_amount`).
- Jika kolom opsional tidak ada, kode fallback ke `payload.base_amount` / `payload.unique_code` di JSON.
- Migrasi tetap **additive & idempotent** — **image v4.3 tetap bisa membaca DB v4.4** (rollback aman).
- `audit_trail` mendapat action baru `qris_dynamic.created`; `reconciliation.confirm` sudah ada.

### D. Perubahan Arsitektur & Runtime (v4.4)

- **3 container tetap:** `billas-app`, `billas-worker`, `billas-cloudflared` (opsional, profile `tunnel`). **Di deployment ini Tailscale Funnel tetap menggantikan `cloudflared`** — kita tidak menggunakan container `billas-cloudflared`.
- **Base image app:** `felted67/mikrotik-alp_rc_nginx_php83:latest` (Nginx + PHP-FPM 8.3 + **OpenRC**, tanpa Supervisor). **Base worker:** `php:8.3-cli-alpine`. Catatan B1.3 kini ekspektasi binary **`php-fpm83`**.
- **`Env::validate()` v4.4:** guard fail-fast tetap untuk Simulator (F) & API Tester (G); **fail-safe** untuk payload QRIS statis (H): warning keras + `/ready` tidak sehat + hanya `qris_static` yang throw, **bukan boot throw** untuk semua gateway.
- **Prioritas konfigurasi runtime tetap:** tabel `settings` > process environment > `.env`. Jika `features.qris_dynamic_poster` di DB `false`, poster OFF walau env `true`.
- **`/ready` kini granular** untuk `qris_static`: `{configured, payload_ada, demo, nmid_masked}` — dan **WALLET scan test adalah bagian resmi UAT** (GoPay/OVO/M-Banking).
- **Label UI wajib dibedakan:** Fitur D = **"QRIS Unik (Bayar Manual)"**, Fitur H = **"QRIS Dinamis Terkunci (Nominal Otomatis)"**.

### E. Ringkasan Perubahan Revisi 4.0 (vs Revisi 3.1)

| # | Perubahan | Alasan |
|---|---|---|
| 1 | **Fitur H diperkenalkan** (TLV terkunci + poster) | Fitur baru v4.4 |
| 2 | **Envlist diperluas penuh** (QRIS_DYNAMIC_*, QRIS_STATIC_*, API_TESTER_*, WIFI_* env, CRON_INTERVAL_*, RETRY_*, HOTSPOT/PPPOE_ENABLED, TZ, LOG_LEVEL) | v4.4dok §10 |
| 3 | **8 key settings dot-notation baru** (`features.qris_dynamic_poster`, `qris_dynamic.*`) ditambahkan ke daftar key sejak Bagian 1 | Silent failure guard |
| 4 | **B5.1 rewritten** — worker TIDAK lagi crash loop saat payload kosong; fix step lama jadi fallback legacy | Perubahan fail-safe |
| 5 | **B1.6 rewritten** — guard test kini 4 test: fail-fast F/G + fail-safe H + fallback logo + `/ready` granular | Perubahan `Env::validate()` |
| 6 | ** ekspektasi `/ready` baru** (status `qris_static` granular + tidak leak payload) — memengaruhi B5.9, V4, W19 | Observability v4.4 |
| 7 | **C10b (T11) & C12d (W39–W43) baru** — testing & guards Fitur H | Coverage v4.4 |
| 8 | **W19 ditulis ulang** — fail-safe; W19b workaround flags jadi opsional | Perubahan perilaku |
| 9 | **Rekonsiliasi C9 & C15.6/7 diperluas** — kolom Base/Payable/Unique, tolak amount ≠ persis, jangan konfirmasi expired | Kontrak Fitur H |
| 10 | **B9.2c/C13.4** — verifikasi backup kini cek seed `qris_dynamic.*` (+8 settings) | Integritas backup |
| 11 | **Tag worker wajib = v4.4** (samakan app+worker, tidak lagi legacy) — DoD baru | §17 v4.4 |
| 12 | **C16 rollback diperjelas** — migrasi 007 nullable → image v4.3 tetap baca DB v4.4 | §23 v4.4 |
| 13 | **Keseluruhan verifikasi naik** dari ~280 menjadi ~330 | T11 + W39–W43 |

---

> **✅ Prasyarat:** Akses fisik/console ke MikroTik (untuk konfirmasi device-mode), akun Tailscale aktif, akses SSH/Winbox ke RouterOS, pemahaman dasar CLI RouterOS, mesin Linux/Docker untuk build image, dan **payload QRIS statis merchant yang valid** (WAJIB untuk Fitur H di production).
>
> **⚠️ Perbedaan mendasar dari tutorial Cloudflare:** Bagian ini menggunakan **Tailscale Funnel** sebagai ingress publik. Konsekuensinya: URL publik berbentuk `https://<host>.<tailnet>.ts.net` (bukan domain kustom), hanya **satu hostname publik per node**, dan Funnel hanya menerima koneksi pada **port 443, 8443, atau 10000**.

> **📚 Struktur 4 Bagian (v4.4 Revisi 4.0):**
> - **Bagian 1 (ini)** — Persiapan infrastruktur + Tailscale Funnel aktif
> - **Bagian 2** — Deploy `app` + `worker` v4.4, envlist lengkap v4.4, cron, verifikasi V1–V8, hardening B9
> - **Bagian 3** — Feature testing T2–T11 (**+ C10b T11 Fitur H**), guards W9–W43 (**+ C12d W39–W43**), C17–C19
> - **Bagian 4** — DoD, runbook, backup/restore, rollback, go-live checklist final v4.4

---

## 📌 1.1 — Ringkasan Konfigurasi MikroTik Anda

Dari export config, hal-hal yang **relevan untuk deployment container**:

| Komponen | Status di config Anda | Implikasi |
|---|---|---|
| **Arsitektur** | `x86` (Lenovo ThinkCentre M73) | Container **x86/amd64** didukung |
| **RouterOS** | `7.20.2` | Container package tersedia; gunakan `/system/package/apply-changes` setelah upload package (7.18+) |
| **Disk** | `disk1` sudah ada; `container config` layer-dir & tmpdir di `disk1/container-tmp` | **Cukup**; tinggal pastikan filesystem **ext4/btrfs** dan buat direktori container |
| **RAM** | 8 GB | Bisa alokasikan ~2–3 GB untuk container, sisakan ≥1 GB untuk RouterOS |
| **CPU** | 4 core | `cpu-list` **opsional** — bisa ditolak RouterOS patched (lihat §1.4.1) |
| **WAN** | Dual WAN PCC (ether1 Indibiz, ether3 Starlink) | Container outbound **tidak otomatis ikut PCC**; cukup NAT masquerade ke WAN |
| **LAN** | `bridge1` 192.168.2.0/24; VLAN 100 PPPoE & VLAN 200 HS di ether5 | Container bridge **terpisah** (172.17.0.0/24); DST-NAT lokal dari `192.168.2.1:8080` ke app |
| **PPPoE** | Server aktif di `BR--PPPOE` & `VLAN 100 PPPOE`; profile paket 5–100 Mbps | Billas akan push secret ke PPPoE; **tidak perlu ubah server** |
| **Hotspot** | Belum aktif di export | Bagian 3 akan menyiapkan hotspot untuk voucher |
| **Container mode** | Belum terlihat aktif | **Wajib diaktifkan dengan konfirmasi fisik** (cold reboot x86) |

> **⚠️ Catatan penting tentang PCC:** Export config Anda menunjukkan **PCC (Per Connection Classifier)** dengan banyak mangle. Container di RouterOS **tidak otomatis mengikuti PCC**; container keluar lewat `srcnat masquerade` biasa. Untuk produksi, **cukup pastikan container bisa keluar internet** (NAT `172.17.0.0/24` → WAN) dan **jangan bergantung pada PCC** untuk container.

> **🆕 v4.4 — Catatan naming:** Naming resmi v4.4 memakai container `billas-app`, `billas-worker`, `billas-cloudflared` (profile `tunnel` opsional). Di deployment ini kita **tidak membuat `billas-cloudflared`** — ingress publik tetap via **Tailscale Funnel** yang sudah kita deploy di Bagian 1. Poster Fitur H dilayani oleh `billas-app` yang sama (`/portal/payment-status`, `/voucher`, `/wifi/voucher`) dan aset statis lewat `public/assets/` (Nginx cache static). **Tidak ada perubahan jaringan** dibanding tutorial v4.3.

> **📚 Referensi silang:** Master Guide §7 (Container Lifecycle) dan §12.1 (Known Limitations) relevan dibaca bersamaan dengan Bagian 1 ini.

---

## 🔧 1.2 — Verifikasi Container Package & Aktivasi Device-Mode

### 1.2.1 Cek paket container

```routeros
/system/package/print where name=container
```

Jika **tidak ada** `container`:

1. Unduh `container-7.20.2-x86.npk` dari [mikrotik.com/download](https://mikrotik.com/download) (pilih **Extra packages** → **x86**).
2. Upload ke RouterOS (Winbox → Files → drag & drop, atau SCP).
3. Jalankan:

```routeros
/system/package/apply-changes
```

> **⚠️ Di RouterOS 7.18+**, `/system/package/apply-changes` adalah cara yang benar — **bukan** `/system/reboot` biasa. Reboot biasa akan **membuang** package yang belum di-apply.

### 1.2.2 Aktivasi device-mode container

```routeros
/system/device-mode/update mode=advanced container=yes
```

Setelah perintah ini, Anda **harus melakukan konfirmasi fisik dalam 5 menit**:

- **Tekan tombol reset** di perangkat, **atau**
- **Cold reboot** (matikan daya, nyalakan kembali) — untuk **x86**, cold reboot adalah metode yang disarankan.

Setelah reboot:

```routeros
/system/device-mode/print
```

Pastikan muncul:

```
container=yes
```

> **⚠️ Jika `container=yes` belum muncul**, ulangi `update` dan pastikan Anda benar-benar melakukan **cold reboot** (cabut daya), bukan hanya `/system/reboot`. Ini adalah **kegagalan #1** pada deployment x86.

> **📚 Referensi silang:** Master Guide §3.5 (`AUTO_MIGRATE=0` — DB tidak terbentuk) relevan jika nanti worker tidak menghasilkan DB.

---

## 💾 1.3 — Persiapan Storage (`disk1`) & Dot-Notation Awal

### 1.3.1 Verifikasi filesystem

Dari config Anda, `disk1` sudah terpasang dan `container config` sudah menunjuk ke `disk1/container-tmp`. Verifikasi filesystem:

```routeros
/disk print detail
```

Pastikan filesystem **ext4** atau **btrfs**. Jika belum:

```routeros
/disk format-drive disk1 file-system=ext4
```

> **⚠️ Format akan menghapus data di disk1.** Jika sudah ada data, backup dulu. Dari config Anda, `disk1` tampaknya sudah digunakan untuk container tmp; **jangan format jika sudah ext4**.

### 1.3.2 Buat direktori konsisten

```routeros
/file make disk1/billas
/file make disk1/billas/app-root
/file make disk1/billas/worker-root
/file make disk1/billas/tailscale
/file make disk1/billas/data
/file make disk1/billas/logs
/file make disk1/billas/backups
```

Verifikasi:

```routeros
/file print where name~"disk1/billas"
```

Ekspektasi: 7 folder (`billas`, `app-root`, `worker-root`, `tailscale`, `data`, `logs`, `backups`).

### 1.3.3 Catatan dot-notation (WAJIB dibaca sebelum Bagian 2)

> **⚠️ Ini pelajaran dari Master Guide §3.3 yang terbukti di lapangan:** Aplikasi Billas menyimpan settings dengan **dot-notation** di tabel `settings` (mis. `features.pppoe_qris_unique`, bukan `feature_pppoe_qris_unique`). Jika Anda mengubah settings via SQL dengan format **snake_case**, `UPDATE` akan **berhasil 0 rows tanpa error** — *silent failure*.

**Yang perlu Anda catat SEKARANG (sebelum DB ada):**

- Semua SQL di Bagian 2, 3, 4 yang menyentuh `settings` **wajib pakai dot-notation** (format `features.*`, `payment.*`, `wifi.*`, `qris_static.*`, `pppoe_qris.*`, `webhook_simulator.*`, `api_tester.*`, **`qris_dynamic.*` 🆕**).
- Jika Anda melihat output `rows=0` saat `UPDATE`, berarti **key salah** — cek baseline aktual di Bagian 2 §B5.7.
- **Jangan asumsi** nama key — selalu introspeksi dulu.

**Key v4.4 yang akan muncul** (baseline dari README v4.4 + dokumen rencana §11 + §23.5):

```
features.hotspot_calendar_expiry
features.persistent_account
features.subscription_paid_until
features.pppoe_qris_unique
features.wifi_captive_portal
features.webhook_simulator
features.api_tester
features.qris_dynamic_poster                  ← BARU v4.4 (seed 007, default 1)
payment.default_gateway
payment.fallback_chain
wifi.ssid
wifi.allowed_ssids
wifi.brand_name
wifi.rate_limit_create_per_ip
wifi.rate_limit_create_per_mac
wifi.max_pending_orders_per_mac
qris_static.payload
qris_static.enabled                           ← BARU v4.4
qris_static.unique_code                       ← BARU v4.4
pppoe_qris.providers
pppoe_qris.guarantee_days
pppoe_qris.auto_create
webhook_simulator.mode
webhook_simulator.allow_in_production
api_tester.allow_production_requests
qris_dynamic.poster_brand                     ← BARU v4.4 (seed 007, R.NET WIFI)
qris_dynamic.poster_show_nmid                 ← BARU v4.4 (seed 007, 1)
qris_dynamic.poster_show_base                 ← BARU v4.4 (seed 007, 1)
qris_dynamic.poster_show_unique               ← BARU v4.4 (seed 007, 1)
qris_dynamic.poster_logo_bri                  ← BARU v4.4 (seed 007, /assets/bri.png)
qris_dynamic.poster_logo_danantara            ← BARU v4.4 (seed 007, /assets/danantara.png)
qris_dynamic.poster_logo_rnet                 ← BARU v4.4 (seed 007, /assets/rnet.png)
cron.grace_isolir_days
```

> **⚠️ Jangan simpan `QRIS_STATIC_PAYLOAD` di DB.** Payload hanya di env (secret). DB hanya menyimpan `qr_string` **per transaksi** (hasil `withAmount`), bukan payload asli.

> **📚 Referensi silang:** Master Guide §3.3 (dot-notation) dan README v4.4 (prioritas konfigurasi: `settings` > env > `.env`).

---

## 🌐 1.4 — Perencanaan Jaringan Container

Kita akan menggunakan **bridge `containers`** dengan subnet **`172.17.0.0/24`** — **terpisah** dari LAN `192.168.2.0/24` dan PPPoE `172.16.1.0/24`. Ini menghindari konflik dan memudahkan NAT.

| Komponen | IP | Keterangan |
|---|---|---|
| **Bridge `containers`** | `172.17.0.1/24` | Gateway container; juga untuk MikroTik API dari container |
| **veth `veth-billas-app`** | `172.17.0.2/24` | App Billas (termasuk poster Fitur H + `/assets/*`) |
| **veth `veth-billas-worker`** | `172.17.0.3/24` | Worker Billas |
| **veth `veth-tailscale`** | `172.17.0.4/24` | Tailscale Funnel |
| **LAN lokal** | `192.168.2.1:8080` | DST-NAT ke app (`172.17.0.2:8080`) untuk akses lokal |

### 1.4.1 Buat bridge & veth

```routeros
# Bridge container
/interface/bridge/add name=containers
/ip address/add address=172.17.0.1/24 interface=containers

# Veth app
/interface/veth/add name=veth-billas-app address=172.17.0.2/24 gateway=172.17.0.1
/interface/bridge/port/add bridge=containers interface=veth-billas-app

# Veth worker
/interface/veth/add name=veth-billas-worker address=172.17.0.3/24 gateway=172.17.0.1
/interface/bridge/port/add bridge=containers interface=veth-billas-worker

# Veth tailscale
/interface/veth/add name=veth-tailscale address=172.17.0.4/24 gateway=172.17.0.1
/interface/bridge/port/add bridge=containers interface=veth-tailscale
```

Verifikasi:

```routeros
/interface veth print
/interface bridge port print where bridge=containers
# Harus ada 3 port: veth-billas-app, veth-billas-worker, veth-tailscale
```

> **🆕 Catatan `cpu-list`:** Beberapa RouterOS **patched** menolak `cpu-list` dengan error `expected end of command`. Di Bagian 2, `cpu-list` bersifat **opsional** — jika error, hapus parameter dan lanjutkan. `memory-high` tetap dipakai.

### 1.4.2 NAT outbound container

Container harus bisa keluar internet untuk registrasi Tailscale dan menjaga koneksi Funnel.

```routeros
/ip firewall nat add chain=srcnat src-address=172.17.0.0/24 \
  out-interface-list=WAN action=masquerade \
  comment="NAT container Billas"
```

> **⚠️ Karena Anda punya dual WAN PCC**, `out-interface-list=WAN` akan match kedua WAN. Container akan keluar lewat rute default yang aktif. **Tidak masalah** untuk Funnel — Tailscale hanya butuh koneksi keluar stabil. Jika ingin memaksa lewat WAN1, ganti `out-interface-list=WAN` menjadi `out-interface=ether1`.

### 1.4.3 Firewall dasar container

Izinkan container mengakses MikroTik API (untuk push voucher/PPPoE):

```routeros
/ip firewall filter add chain=input protocol=tcp dst-port=8728 \
  src-address=172.17.0.0/24 action=accept \
  comment="Billas container to API" place-before=0
```

> **⚠️ Jangan buka API ke publik.** Cukup dari subnet container. User API `billing-api` akan dibuat di Bagian 2.

> **📚 Referensi silang:** Master Guide §10.4 (MikroTik API) untuk checklist firewall API sebelum Bagian 2.

---

## 🔑 1.5 — Tailscale Funnel: Prasyarat Akun dan Batasan

Tailscale Funnel memungkinkan Anda mengekspos Billas ke internet **tanpa IP publik** dan **tanpa port forwarding**, dengan HTTPS otomatis. Namun, ada batasan yang **wajib dipahami sebelum memulai**:

| Aspek | Batasan Funnel |
|---|---|
| **Domain** | Hanya `https://<host>.<tailnet>.ts.net` — **tidak bisa memakai domain kustom** seperti `billing.domain-anda` |
| **Hostname publik** | **Satu hostname per node**; routing hanya berbasis **path**, bukan hostname |
| **Port** | Hanya **443, 8443, atau 10000** (TCP/HTTPS) |
| **Status** | Fitur **beta** (per dokumentasi Tailscale) |
| **Proteksi edge** | **Tidak ada DDoS/WAF bawaan** — trafik publik langsung menuju aplikasi Anda |
| **Visibilitas** | End-to-end encrypted; Tailscale **tidak bisa membaca** isi trafik |
| **Persistensi config** | **Tidak persisten secara default** — wajib ditangani di Bagian 2 (§B5.6) |

> **⚠️ Konsekuensi keamanan yang harus diterima:** Tanpa WAF/DDoS edge, **semua guard aplikasi (W9, W17, W26, W30, W32, W35–W38, dan guard baru W39–W43 untuk Fitur H v4.4) menjadi satu-satunya garis pertahanan**. Rate limit aplikasi **wajib** ada dan **wajib** diuji di Bagian 3 & 4.

### 1.5.1 Prasyarat akun Tailscale

1. **Akun Tailscale** — daftar di [login.tailscale.com](https://login.tailscale.com).
2. **MagicDNS aktif** di tailnet Anda.
3. **HTTPS certificates aktif** untuk tailnet (diperlukan agar Funnel bisa menerbitkan sertifikat TLS).
4. **Auth key** — buat di **Settings → Keys → Generate auth key**. Simpan key ini; akan dipakai sebagai `TS_AUTHKEY` di container. Untuk container, disarankan menggunakan **ephemeral auth key** agar node otomatis dibersihkan jika container dihapus.

> **⚠️ Jangan bagikan auth key.** Siapa pun yang punya key bisa mendaftarkan node ke tailnet Anda. Simpan di password manager, **bukan Git**. Rencanakan rotasi 90 hari (dibahas di Bagian 4 §C15.12).

### 1.5.2 Catatan penting tentang image Tailscale untuk RouterOS

Banyak image Tailscale yang dioptimalkan khusus untuk RouterOS **menghapus fitur `funnel`** untuk menghemat ukuran (contoh: image `roddotcodes` yang di-trim dengan featuretags — `drops ssh, taildrop, serve, funnel, exit-node, magicdns`).

**Anda wajib menggunakan image yang masih menyertakan binary `tailscaled` lengkap dengan dukungan Funnel.** Opsi yang aman:

- **Opsi A** — Gunakan image resmi `tailscale/tailscale:latest` (lebih besar, tetapi fitur lengkap).
- **Opsi B** — Build image sendiri dari source `tailscale/tailscale` **tanpa** flag `--trim` yang menghapus funnel.
- **Opsi C** — Gunakan image komunitas yang **secara eksplisit** menyatakan Funnel didukung (periksa README sebelum memakai).

> **⚠️ Jika Anda menggunakan image yang di-trim, perintah `tailscale funnel` akan gagal atau tidak dikenali.** Verifikasi dengan `tailscale funnel --help` setelah container berjalan (lihat §1.7 V8).

---

## 🐳 1.6 — Deploy Tailscale sebagai Container di RouterOS

Karena ini **x86**, Anda bisa menjalankan image `tailscale/tailscale` langsung. Ada dua cara: **pull dari registry** (jika RouterOS bisa akses internet dan registry diizinkan) atau **import tar** dari mesin Docker.

### Opsi A — Pull dari Docker Hub

Pastikan `/container/config` sudah mengarah ke registry yang benar:

```routeros
/container/config/print
# registry-url=https://registry-1.docker.io
```

Jika belum:

```routeros
/container/config/set registry-url=https://registry-1.docker.io
```

Buat container:

```routeros
/container/add remote-image=tailscale/tailscale:latest \
  interface=veth-tailscale \
  root-dir=disk1/billas/tailscale \
  name=tailscale \
  hostname=billas-funnel \
  start-on-boot=yes \
  logging=yes \
  comment="Tailscale Funnel Billas"
```

> **⚠️ Image `tailscale/tailscale:latest` cukup besar untuk RouterOS.** Jika pull gagal karena keterbatasan storage atau registry, gunakan **Opsi B**.

### Opsi B — Import tar dari mesin Docker (lebih andal)

Di mesin Linux/Docker Anda:

```bash
docker pull --platform linux/amd64 tailscale/tailscale:latest
docker save tailscale/tailscale:latest -o tailscale.tar
```

> **⚠️ Pastikan arsitektur image `amd64`/`x86_64`.** Jika menggunakan Docker Desktop di Apple Silicon, `--platform linux/amd64` wajib. Konversi ke **legacy tar** dengan `skopeo` jika RouterOS menolak format OCI (lihat Master Guide §3.2):

```bash
skopeo copy oci-archive:tailscale.tar docker-archive:tailscale-legacy.tar
```

Transfer ke RouterOS:

```bash
scp tailscale-legacy.tar admin@192.168.2.1:disk1/billas/
```

Di RouterOS:

```routeros
/container/add file=disk1/billas/tailscale-legacy.tar \
  interface=veth-tailscale \
  root-dir=disk1/billas/tailscale \
  name=tailscale \
  hostname=billas-funnel \
  start-on-boot=yes \
  logging=yes \
  comment="Tailscale Funnel Billas"
```

### 1.6.1 Set auth key dan environment variable

Tailscale **wajib** diautentikasi ke tailnet. Gunakan `TS_AUTHKEY` melalui envlist:

```routeros
/container/envs/add list=tailscale-env key=TS_AUTHKEY value=<AUTH_KEY_DARI_TAILSCALE>
/container/envs/add list=tailscale-env key=TS_AUTH_ONCE value=true
/container/envs/add list=tailscale-env key=TS_STATE_DIR value=/var/lib/tailscale
/container/set [find where name=tailscale] envlist=tailscale-env
```

> **⚠️ `TS_AUTH_ONCE=true`** berguna agar container tidak melakukan login ulang setiap restart jika state sudah tersimpan. Pastikan `root-dir` persisten (di `disk1/billas/tailscale`) agar state tidak hilang.

### 1.6.2 Start container

```routeros
/container/start [find where name=tailscale]
:delay 20s
/container/print detail where name=tailscale
```

Ekspektasi: `status=running`.

Cek log:

```routeros
/log/print where topics~"container"
```

Atau masuk ke shell container:

```routeros
/container/shell [find where name=tailscale]
tailscale status
exit
```

Ekspektasi: node `billas-funnel` muncul dengan status `offline` atau `idle`, tetapi **sudah terdaftar** di tailnet.

### 1.6.3 Aktifkan Funnel ke port aplikasi

Setelah node terdaftar, konfigurasikan Funnel agar meneruskan trafik publik ke **app Billas** (`172.17.0.2:8080`). Ada dua pendekatan:

**Pendekatan 1 — CLI di dalam container (disarankan):**

```routeros
/container/shell [find where name=tailscale]
tailscale funnel --bg --https=443 http://172.17.0.2:8080
tailscale funnel status
exit
```

> **⚠️ Funnel hanya mengizinkan port 443, 8443, atau 10000.** Jika Anda memilih `--https=443`, URL publik akan menjadi `https://billas-funnel.<tailnet>.ts.net` (tanpa port eksplisit).

**Pendekatan 2 — Environment variable (jika image mendukung):**

```routeros
/container/envs/add list=tailscale-env key=FUNNEL value=true
/container/envs/add list=tailscale-env key=HTTPS_PORT value=443
/container/set [find where name=tailscale] envlist=tailscale-env
/container/stop [find where name=tailscale]
:delay 3s
/container/start [find where name=tailscale]
```

> **⚠️ Pendekatan env hanya berfungsi pada image yang membaca `FUNNEL`/`HTTPS_PORT`** (mis. `tsnet` atau image komunitas tertentu). Untuk image `tailscale/tailscale` resmi, gunakan CLI seperti pada Pendekatan 1.

### 1.6.4 Verifikasi Funnel aktif

Di shell container:

```routeros
/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

Ekspektasi output menampilkan:

```
https://billas-funnel.<tailnet>.ts.net
|-- / proxy http://172.17.0.2:8080
```

### 1.6.5 Catat URL publik

URL publik Funnel Anda adalah:

```
https://billas-funnel.<tailnet>.ts.net
```

**Simpan URL ini.** Semua environment variable `APP_URL`, `BASE_URL`, konfigurasi cron, **dan URL callback/e-wallet (konteks Fitur H)** di Bagian 2 **harus menggunakan URL ini**, bukan `billing.domain-anda`.

> **⚠️ Jika Anda ingin memakai domain kustom**, itu **tidak didukung langsung oleh Funnel**. Anda perlu menambahkan proxy eksternal (mis. reverse proxy berbasis Cloudflare) — yang berarti kembali ke arsitektur Cloudflare Tunnel. Untuk tutorial ini, kita **menerima URL `*.ts.net`** sebagai alamat publik resmi.

> **📚 Referensi silang — Persistensi Funnel:** Konfigurasi `tailscale funnel` yang diberikan via CLI **hilang saat container restart** kecuali disimpan. **Jangan khawatir sekarang** — persistensi akan ditangani di **Bagian 2 §B5.6** (Cara 1: startup cmd override; Cara 2: manual re-run setelah restart). Untuk Bagian 1, cukup pastikan Funnel aktif.

---

## ✅ 1.7 — Verifikasi Bagian 1

Jalankan semua. **Jangan lanjut Bagian 2 jika ada ❌.**

| # | Verifikasi | Perintah | Ekspektasi |
|---|---|---|---|
| V1 | Container package aktif | `/system/package/print where name=container` | Ada, enabled |
| V2 | Device-mode container=yes | `/system/device-mode/print` | `container=yes` |
| V3 | Disk ext4 & direktori | `/file print where name~"disk1/billas"` | 7 folder: billas, app-root, worker-root, tailscale, data, logs, backups |
| V4 | Bridge & veth | `/interface veth print` | 3 veth; bridge port `containers` punya 3 anggota |
| V5 | NAT container | `/ip firewall nat print where comment~"NAT container"` | Rule masquerade `172.17.0.0/24` → WAN |
| V6 | Tailscale container running | `/container/print detail where name=tailscale` | `status=running`, uptime > 1 menit |
| V7 | Node terdaftar di tailnet | `tailscale status` (di shell container) | `billas-funnel` muncul, tidak `offline` permanen |
| V8 | Funnel aktif & URL publik | `tailscale funnel status` | Menampilkan `https://billas-funnel.<tailnet>.ts.net` → `172.17.0.2:8080` |

> **⚠️ V7 & V8 adalah bukti Funnel bekerja.** Jika Funnel belum aktif, **jangan lanjut** — app Billas belum bisa diakses dari publik.

### 1.7.1 Troubleshooting cepat Bagian 1

| Gejala | Penyebab | Solusi |
|---|---|---|
| `bad command name container` | Package belum terpasang/aktif | Install `container-7.20.2-x86.npk`, `apply-changes`, cold reboot |
| `container=no` setelah reboot | Belum konfirmasi fisik | Ulangi `update container=yes`, **cold reboot** (cabut daya) |
| `could not add container: root-dir...` | Direktori belum ada | `/file make disk1/billas/...` |
| Tailscale container exit loop | `TS_AUTHKEY` salah/kosong | Cek envlist; buat auth key baru; pastikan tidak ada spasi |
| Node tidak muncul di tailnet | Auth key invalid/expired | Generate ulang auth key; restart container |
| `tailscale funnel` tidak dikenali | Image di-trim (funnel dihapus) | Gunakan image `tailscale/tailscale` resmi atau build tanpa trim |
| Funnel gagal aktif | MagicDNS/HTTPS cert belum aktif di tailnet | Aktifkan di admin console Tailscale |
| URL Funnel 502 | Funnel belum mengarah ke app | Jalankan `tailscale funnel --bg --https=443 http://172.17.0.2:8080` |
| Container tidak bisa keluar internet | NAT `172.17.0.0/24` belum ada | Cek `/ip firewall nat print`; pastikan masquerade aktif |
| `expected end of command` (saat add container) | RouterOS patched tidak support parameter tertentu | Hapus `cpu-list`; lihat Master Guide §5.1 |
| Image tailscale OCI ditolak | RouterOS butuh legacy tar | Konversi dengan `skopeo copy oci-archive:... docker-archive:...` (Master Guide §3.2) |

> **📚 Referensi silang lengkap:** Master Guide §3.2 (Tar format), §5.1 (`cpu-list`), §5.2 (`root-dir already used`), §6 (Non-fatal warnings).

---

## 🎯 Snapshot Setelah Bagian 1

| Komponen | Status |
|---|---|
| Container mode | ✅ Aktif (`container=yes`) |
| Storage | ✅ `disk1/billas/` siap (7 folder) |
| Jaringan container | ✅ Bridge `containers` 172.17.0.1/24 + 3 veth |
| NAT container | ✅ `172.17.0.0/24` → WAN |
| Tailscale container | ✅ Running, node terdaftar di tailnet |
| Funnel | ✅ Aktif, URL `https://billas-funnel.<tailnet>.ts.net` → `172.17.0.2:8080` |
| Billas app/worker | ❌ **Belum** — Bagian 2 |
| Fitur G API Tester | ❌ **Belum di-deploy** — Bagian 2 (envlist) & Bagian 3 (testing) |
| **🆕 Fitur H QRIS Dinamis + Poster** | ❌ **Belum di-deploy** — Bagian 2 (envlist + aset) & Bagian 3 (T11 + W39–W43) |

### 💾 Backup & State File (WAJIB)

```routeros
/system/backup/save name=before-billas-containers
```

Download file backup ke komputer Anda (Winbox → Files → `before-billas-containers.backup` → drag ke desktop).

Buat file `BILLAS-DEPLOY-STATE.md` (simpan di repo private atau password manager):

```markdown
# Billas v4.4 — State Bagian 1 (Tailscale Funnel)

Tanggal: <YYYY-MM-DD>
Perangkat: Lenovo ThinkCentre M73 x86, RouterOS 7.20.2
RAM: 8 GB, CPU: 4 core, SSD: 500 GB
Versi Billas: 4.4 (Fitur G API Tester + Fitur H QRIS Dinamis Terkunci & Poster)

## Tailscale
- Tailnet    : <tailnet-anda>
- Node       : billas-funnel
- Public URL : https://billas-funnel.<tailnet-anda>.ts.net
- Funnel     : 443 -> http://172.17.0.2:8080
- TS_AUTHKEY : <simpan di password manager, JANGAN di sini>
- Persistensi: BELUM ditangani (akan di Bagian 2 §B5.6)

## Jaringan
- Bridge containers: 172.17.0.1/24
- veth-app    : 172.17.0.2/24
- veth-worker : 172.17.0.3/24
- veth-ts     : 172.17.0.4/24
- NAT         : 172.17.0.0/24 -> WAN (masquerade)

## Storage
- disk1/billas/{app-root,worker-root,tailscale,data,logs,backups}

## Catatan v4.4
- cpu-list TIDAK dipakai (kompatibilitas RouterOS patched)
- APP_ENV akan = production (HTTPS Funnel) di Bagian 2
- QRIS_STATIC_PAYLOAD akan diset via envlist/Admin setelah app up (Bagian 2)
  — WAJIB untuk Fitur H (fail-safe: boot jalan tetapi qris_static tidak configured)
- FEATURE_API_TESTER = false (default, aktif hanya untuk audit terkontrol)
- FEATURE_QRIS_DYNAMIC_POSTER = true (default v4.4, poster ON)
- QRIS_STATIC_UNIQUE_CODE = true (WAJIB untuk rekonsiliasi nominal tepat)
- Dot-notation WAJIB untuk SQL settings (lihat §1.3.3)
- 5 feature flags lama + simulator + api_tester + qris_dynamic_poster akan di-set di Bagian 2
```

---

## ✅ KONFIRMASI — Lanjut ke Bagian 2?

**Syarat GO (semua wajib ✅):**

| # | Syarat | Bukti |
|---|---|---|
| 1 | **V1–V8 Bagian 1 semua ✅** | Checklist 1.7 |
| 2 | **Tailscale container running & node terdaftar** | `tailscale status` |
| 3 | **Funnel aktif & URL publik `https://billas-funnel.<tailnet>.ts.net` mengarah ke `172.17.0.2:8080`** | `tailscale funnel status` |
| 4 | **Device-mode `container=yes`** | `/system/device-mode/print` |
| 5 | **`disk1/billas/` lengkap (7 folder)** | `/file print` |
| 6 | **NAT container aktif** | `/ip firewall nat print` |
| 7 | **Backup RouterOS `before-billas-containers`** | `/system/backup/save` |
| 8 | **`BILLAS-DEPLOY-STATE.md` Bagian 1 terisi (dengan versi v4.4)** | File lokal |

**Jika ada yang ❌:** sebutkan nomor V yang gagal dan gejala yang muncul — saya bantu troubleshoot sebelum lanjut.

**Jika semua ✅, ketik:**
> **"Lanjut Bagian 2"**

---

### 📋 Preview Bagian 2 (yang akan Anda terima)

Bagian 2 akan mencakup **dengan semua perbaikan Revisi 4.0 + v4.4**:

1. **Pre-flight image v4.4** — verifikasi source (termasuk `QrisPosterService`, migrasi `007`, aset poster, `qris:inspect`), WAL, smoke test, **guard test 4-kombinasi** (B1.1–B1.7)
2. **Build & export image v4.4** — konversi ke legacy tar via skopeo, **tag worker = tag app = v4.4** (B2.1–B2.5)
3. **Transfer ke RouterOS** (B3.1–B3.2)
4. **Envlist produksi v4.4 lengkap** — termasuk seluruh `QRIS_DYNAMIC_*`, `QRIS_STATIC_*`, `API_TESTER_*`, env F/E lengkap, `CRON_INTERVAL_*`, `RETRY_MAX_ATTEMPTS/BACKOFF_BASE`, `TZ`, `HOTSPOT_ENABLED`/`PPPOE_ENABLED` (B4.3)
5. **Setup mount, secret, user API, firewall, aset poster** (B4.1–B4.7)
6. **Import & start** — worker dulu, app belakangan (B5.1–B5.9)
   - **Perilaku baru fail-safe** saat payload kosong (TIDAK lagi crash loop)
   - **Funnel persistensi** dengan Cara 1 & Cara 2 + fallback (B5.6)
   - **Introspeksi skema settings** — dot vs snake, termasuk `features.qris_dynamic_poster` & `qris_dynamic.*` (B5.7)
7. **Set QRIS payload & enable semua feature flags** via Admin/SQL (B5.9 — termasuk simulator & api_tester tetap **OFF**, poster ON)
8. **DST-NAT lokal & verifikasi Funnel end-to-end** (B6.1–B6.5)
9. **Cron scheduler** dengan `CRON_HMAC_ENABLED=false` (B7.1–B7.6)
10. **Verifikasi V1–V8 diperketat** + verifikasi `/ready` granular & aset poster (B8.1–B8.4)
11. **Snapshot, state file, backup DB offsite** (B9.1–B9.5)
12. **Hardening pasca-deploy** — `AUTO_SEED=0`, boot order, timezone (B9.3)

Ketik **"Lanjut Bagian 2"** jika semua syarat GO terpenuhi. 🚀

---

# 🧪 BILLAS v4.4 — BAGIAN 2 dari 4 — **REVISI 4.0**
## **Deploy `app` + `worker`, Environment Produksi v4.4, Tailscale Funnel Integration, DST-NAT Lokal, Cron, dan Verifikasi V1–V8**

> **📌 Tentang Revisi 4.0 (Bagian 2):** Bagian ini mengintegrasikan **semua perubahan v4.4** dari cross-reference dengan dokumen rencana v4.4-final-unified, `MASTER TROUBLESHOOTING & OPERATIONS GUIDE`, dan `README.md` Billas v4.4. Perubahan utama vs tutorial v4.3 Revisi 3.1:
> 1. **Verifikasi source v4.4** — `QrisPosterService.php`, migrasi `007_v4_4_qris_dynamic_poster.php`, `views/partials/qris-poster.php`, `public/assets/{bri,danantara,rnet}.png`, CLI `qris:inspect`
> 2. **Guard test diperluas** — fail-fast F/G TETAP + **fail-safe Fitur H** (boot lulus, `/ready` tidak sehat) + fallback logo
> 3. **Envlist v4.4 lengkap** — semua variabel baru (QRIS_DYNAMIC_*, QRIS_STATIC_*, API_TESTER_*, HOTSPOT/PPPOE_ENABLED, CRON_INTERVAL_*, dst.)
> 4. **`QRIS_STATIC_UNIQUE_CODE=true` WAJIB** — fondasi rekonsiliasi nominal tepat Fitur H
> 5. **B5.1 ditulis ulang** — worker TIDAK crash loop saat payload kosong (fail-safe), fix step lama jadi fallback legacy
> 6. **B5.9 diperluas** — verifikasi seed `qris_dynamic.*`, toggle poster, status payload, audit `qris_dynamic.created` = 0
> 7. **Ekspektasi `/ready` baru** — status `qris_static` granular (configured / payload / demo / NMID ter-mask), tanpa leak payload
> 8. **Tag worker = tag app = v4.4** — tidak lagi legacy
> 9. **B7 cron dengan `CRON_HMAC_ENABLED=false` eksplisit** (tetap)

> **✅ Prasyarat Bagian 2:**
> - **Bagian 1 selesai** — `container=yes`, bridge `containers`, 3 veth, `tailscale` container running, node terdaftar, Funnel aktif ke `172.17.0.2:8080`, URL publik `https://billas-funnel.<tailnet>.ts.net` sudah dicatat di `BILLAS-DEPLOY-STATE.md`.
> - Akses SSH/SCP ke RouterOS (`admin@192.168.2.1`).
> - Mesin Linux/Docker untuk build image.
> - Source repo Billas **v4.4** (`docker/app/Dockerfile`, `docker/worker/Dockerfile`, `composer.json`, `public/index.php`, `bin/worker.php`, `bin/console`, `src/Controller/Admin/ApiTesterController.php`, `db/migrations/*api_tester*`, **`db/migrations/007_v4_4_qris_dynamic_poster.php`**, **`src/Domain/QrisPosterService.php`**, **`views/partials/qris-poster.php`**, **`public/assets/` berisi logo sah**).
> - `skopeo` terpasang di mesin build.
> - `openssl` untuk generate secret.
> - **`QRIS_STATIC_PAYLOAD` valid dari merchant QRIS Anda** (atau siap untuk set via Admin setelah app up — lihat B5.9). **Untuk Fitur H, payload ini praktis wajib ada sebelum go-live.**

> **📌 Konvensi URL di Bagian 2 ini:**
> Sepanjang dokumen, `<tailnet>` adalah nama tailnet Anda. Untuk copy-paste, kita asumsikan URL publik:
> ```
> https://billas-funnel.tailnet-anda.ts.net
> ```
> **Ganti nilai ini** dengan URL Funnel nyata Anda (dari output `tailscale funnel status` di Bagian 1).

> **📚 Referensi silang README v4.4:**
> - **Prioritas konfigurasi runtime:** tabel `settings` > process environment > `.env` — **jangan** mengubah settings via envlist jika DB sudah ter-seed (lihat Master Guide §3.3 & README v4.4).
> - **Fitur D/E aktif default** dan **mewajibkan minimal satu gateway terkonfigurasi** — di v4.4, payload kosong **tidak** boot-throw: boot lulus, `/ready` tidak sehat untuk `qris_static`, hanya `qris_static` yang throw saat dipakai.
> - **Fitur G default OFF** (`FEATURE_API_TESTER=false`) — **fail-fast boot tetap** jika diaktifkan di production tanpa `API_TESTER_ALLOW_PRODUCTION_REQUESTS=true`.
> - **Fitur H default ON untuk UI** (`FEATURE_QRIS_DYNAMIC_POSTER=true`) — fail-safe, bukan fail-boot.

---

## 📌 2.1 — Ringkasan Alokasi Resource (x86, 8 GB RAM, 4 Core)

| Container | veth | Memory-high | Root-dir | Catatan |
|---|---|---|---|---|
| **worker** | `veth-billas-worker` (172.17.0.3) | **512M** | `disk1/billas/worker-root` | `cpu-list` opsional |
| **app** | `veth-billas-app` (172.17.0.2) | **1G** | `disk1/billas/app-root` | `cpu-list` opsional; melayani `/assets/*` poster (static cache Nginx) |
| **tailscale** | `veth-tailscale` (172.17.0.4) | 256M (sudah berjalan) | `disk1/billas/tailscale` | Dari Bagian 1 |

> **⚠️ `cpu-list` bisa ditolak** pada RouterOS patched dengan error `expected end of command`. Jika itu terjadi, **hapus `cpu-list`** dari `/container/add` dan lanjutkan. `memory-high` tetap dipakai. Lihat Master Guide §5.1.

> **🆕 v4.4:** Tidak ada container baru. **Fitur G API Tester & Fitur H QRIS Poster berjalan di dalam container `app`** — tidak butuh container terpisah. Container `billas-cloudflared` yang disebut naming v4.4 **tidak kita pakai** karena ingress publik sudah ditangani Tailscale Funnel.

---

## 🔧 FASE B1 — Pre-flight: Verifikasi Image v4.4, WAL, Smoke Test, dan Guard

### B1.1 — Siapkan & Cek source v4.4 di mesin build (reff: build VM-native, tanpa hgfs)

> **📌 Workflow build VM-native (warisan Revisi 3.1):** Source repo Billas **tidak lagi** ditaruh di `/mnt/hgfs` atau shared folder VMware (folder asal Windows yang di-mount ke VM). Folder repo **wajib berada langsung di dalam filesystem Linux VM** (home VM), karena bind mount VMware dari Windows rawan permission error saat `docker build`. Pilih salah satu opsi berikut:
>
> **OPSI A — git clone (disarankan):**
>
> ```bash
> # di VM — pastikan git terpasang dan punya akses ke remote repo
> git clone --branch v4.4 <url-repo-billas> ~/billas-src
> ```
>
> **OPSI B — transfer zip dari Windows:**
>
> ```bash
> # di Windows: zip folder repo -> billas-php.zip
> scp billas-php.zip <user>@<ip-linux-vm>:~/
> # di VM:
> unzip -q ~/billas-php.zip -d ~ && mv ~/billas-php ~/billas-src
> ```
>
> **OPSI C — pindahkan folder ke VM dengan drag & drop VMware:** Salin folder repo ke home direktori VM, lalu rename menjadi `~/billas-src`. Jangan biarkan bekerja dari path `/mnt/hgfs/...`.
>
> Selanjutnya, kerjakan **sepenuhnya di dalam VM** — build, `docker save`, `skopeo`, dan `scp` tidak bergantung pada shared folder sama sekali.

Lakukan verifikasi source **v4.4**:

```bash
cd ~/billas-src

test -f docker/app/Dockerfile    && echo "✅ app Dockerfile"
test -f docker/worker/Dockerfile && echo "✅ worker Dockerfile"
test -f composer.json            && echo "✅ composer.json"
test -f composer.lock            && echo "✅ composer.lock"
test -f public/index.php         && echo "✅ front controller"
test -f bin/worker.php           && echo "✅ worker script"
test -f bin/console              && echo "✅ console script"

# v4.3 — verifikasi Fitur G ada di source
test -f src/Controller/Admin/ApiTesterController.php && echo "✅ ApiTesterController (Fitur G)"
test -d db/migrations && ls db/migrations/ | grep -i "api_tester" && echo "✅ migration api_tester_runs"
test -f views/admin/api-tester.php && echo "✅ view api-tester"

# 🆕 v4.4 — verifikasi Fitur H ada di source
test -f db/migrations/008_v4_4_qris_dynamic_poster.php && echo "✅ migrasi 008 (Fitur H)"
test -f src/Domain/QrisPosterService.php && echo "✅ QrisPosterService (Fitur H)"
test -f views/partials/qris-poster.php && echo "✅ partial qris-poster"
test -f public/assets/bri.png && test -f public/assets/danantara.png && test -f public/assets/rnet.png \
  && echo "✅ aset poster (bri/danantara/rnet)" || echo "⚠ aset poster belum ada — fallback teks yang dipakai"
grep -q "qris:inspect" bin/console && echo "✅ CLI qris:inspect"
grep -q "qris_dynamic" src/Support/Settings.php && echo "✅ settings qris_dynamic"
grep -q "QrisPosterService" src/Controller/CustomerPortalController.php && echo "✅ controller payment-status + posterData"

# 🆕 v4.4 — verifikasi Changelog.md menyebut v4.4
grep -q "v4\.4\|4\.4" Changelog.md && echo "✅ Changelog v4.4"

# 🆕 v4.4 — verifikasi logo sah (wajib file yang BOLEH dipakai operator)
ls -la public/assets/
```

> **⚠️ Jika `QrisPosterService.php` atau migrasi `008` tidak ada**, Anda **bukan** di source v4.4. Clone ulang dari tag/release `v4.4` sebelum build.
>
> **⚠️ Logo BRI & Danantara wajib file yang sah dan boleh Anda pakai.** Billas tidak menyediakan download otomatis — operator yang menyediakan file di `public/assets/`. Jika file tidak ada, template fallback ke teks (tidak 500), tapi siapkan sebelum go-live.

### B1.2 — Cek apakah image v4.4 sudah ada

```bash
docker images | grep -E 'billas.*(app|worker).*v4\.4'
```

- **Jika sudah ada** → lanjut **B1.4** (verifikasi, jangan build ulang).
- **Jika kosong** → jalankan **B1.3** (build from scratch) sebelum B1.4.

### B1.3 — Build image v4.4 (hanya jika belum ada) — REBUILD WAJIB

> **⚠️ v4.4 adalah REBUILD, bukan hotpatch.** Template + aset poster + seed settings harus masuk image. Edit langsung di container akan hilang saat container di-recreate.

```bash
docker build --platform linux/amd64 \
  -t billas-app:v4.4 \
  -f docker/app/Dockerfile .

docker build --platform linux/amd64 \
  -t billas-worker:v4.4 \
  -f docker/worker/Dockerfile .

docker images | grep -E 'billas.*(app|worker).*v4\.4'
# Ekspektasi: DUA baris, KEDUANYA tag v4.4
```

> **⚠️ Wajib `--platform linux/amd64`** — MikroTik Anda x86, bukan ARM. Karena source sudah berada **langsung di filesystem VM** (`~/billas-src`, bukan bind mount `/mnt/hgfs`), build tidak lagi mengalami error permission khas shared folder VMware. Jika tetap ada permission issue, cek kepemilikan folder: `sudo chown -R $USER:$USER ~/billas-src`.

### B1.4 — Inspect metadata image

```bash
echo "=== APP v4.4 ==="
docker inspect billas-app:v4.4 | jq '.[0].Config | {Entrypoint, Cmd, WorkingDir, User, ExposedPorts}'

echo "=== WORKER v4.4 ==="
docker inspect billas-worker:v4.4 | jq '.[0].Config | {Entrypoint, Cmd, WorkingDir, User}'
```

Catat **Entrypoint** dan **binary PHP**. **🆕 v4.4 ekspektasi:** base image app `felted67/mikrotik-alp_rc_nginx_php83` (Nginx + **`php-fpm83`** + **OpenRC**), worker `php:8.3-cli-alpine`. Catat juga **user container** untuk permission `/app/logs`.

Verifikasi aset poster masuk image:

```bash
docker run --rm billas-app:v4.4 ls -l /app/public/assets/ 2>/dev/null || \
docker run --rm --entrypoint ls billas-app:v4.4 -l /app/public/assets/
# Ekspektasi: bri.png, danantara.png, rnet.png
```

Verifikasi config Nginx melayani `/assets/` dengan cache static:

```bash
docker run --rm --entrypoint grep billas-app:v4.4 "location /assets/" /etc/nginx/nginx.conf
```

### B1.5 — Cek SQLite WAL & migration idempotent (termasuk 007)

```bash
grep -rn "journal_mode\|busy_timeout\|PRAGMA" src/ config/ bin/ 2>/dev/null | head -20
```

Ekspektasi minimal ada:

```php
$pdo->exec('PRAGMA journal_mode=WAL;');
$pdo->exec('PRAGMA busy_timeout=5000;');
$pdo->exec('PRAGMA synchronous=NORMAL;');
$pdo->exec('PRAGMA foreign_keys=ON;');
```

**Verifikasi migrasi additive & idempotent:**

```bash
# Cari migrasi api_tester_runs (v4.3) dan qris_dynamic (v4.4)
grep -rn "api_tester_runs" db/migrations/ | head -5
grep -rn "qris_dynamic" db/migrations/007_* | head -10

# Cari ALTER TABLE (harus additive, bukan DROP)
grep -rn "CREATE TABLE\|ALTER TABLE\|DROP TABLE" db/migrations/ | grep -iE "api_tester|qris_dynamic"
```

Ekspektasi: `CREATE TABLE IF NOT EXISTS api_tester_runs`, seed `INSERT OR IGNORE` untuk 8 key `qris_dynamic.*`, kolom opsional `qris_base_amount`/`qris_unique_code` **nullable** (cek `PRAGMA table_info` dulu), index `IF NOT EXISTS`. **Tidak ada** `DROP TABLE`. Jika ada `DROP TABLE`, **jangan deploy** — itu bukan migrasi additive dan bisa hilangkan data produksi.

> **📚 Referensi silang:** README v4.4 menyebut "migrasi additive dan idempotent; image v4.3 tetap bisa membaca DB v4.4". Master Guide §8.5 (`-wal` dan `-shm` WAJIB ada) dan §12.1 limitation #7.

### B1.6 — Smoke test cepat v4.4

```bash
timeout 15 docker run --rm \
  -e APP_ENV=production \
  -e APP_URL=https://billas-funnel.tailnet-anda.ts.net \
  -e APP_DEBUG=false \
  -e DB_PATH=/tmp/test.db \
  -e LOG_DIR=/tmp/logs \
  -e SESSION_SECRET=smoketest-session-secret-min-32-chars \
  -e ENCRYPTION_KEY=smoketest-encryption-key-min-32-chars \
  -e CRON_TOKEN=smoketest-cron-token-min-32-chars \
  -e FEATURE_API_TESTER=false \
  -e API_TESTER_ALLOW_PRODUCTION_REQUESTS=false \
  -e FEATURE_WEBHOOK_SIMULATOR=false \
  -e WEBHOOK_SIMULATOR_ALLOW_IN_PRODUCTION=false \
  -e FEATURE_QRIS_DYNAMIC_POSTER=true \
  -e QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION=true \
  billas-app:v4.4 2>&1 | tee /tmp/app-smoke.log

grep -iE "starting|listen|error|exception|api_tester|qris" /tmp/app-smoke.log | head -10
```

Lulus jika tidak ada `exec format error` atau exit non-zero dalam 15 detik.

### B1.7 — 🆕 v4.4 — Verifikasi guard `Env::validate()` (4 test)

> **⚠️ Ini bukti penting v4.4.** Perilaku guard sekarang dua arah: **fail-fast** untuk Fitur F/G, **fail-safe** untuk Fitur H payload.

**Test A — Simulasi/API-Tester kombinasi berbahaya harus GAGAL boot (fail-fast, sama v4.3):**

```bash
timeout 10 docker run --rm \
  -e APP_ENV=production \
  -e APP_URL=https://billas-funnel.tailnet-anda.ts.net \
  -e APP_DEBUG=false \
  -e DB_PATH=/tmp/test.db \
  -e LOG_DIR=/tmp/logs \
  -e SESSION_SECRET=smoketest-session-secret-min-32-chars \
  -e ENCRYPTION_KEY=smoketest-encryption-key-min-32-chars \
  -e CRON_TOKEN=smoketest-cron-token-min-32-chars \
  -e FEATURE_API_TESTER=true \
  -e API_TESTER_ALLOW_PRODUCTION_REQUESTS=false \
  billas-app:v4.4 2>&1 | grep -iE "api tester|fail|error|production" | head -5
```

**Ekspektasi:** exit non-zero dengan pesan error eksplisit, mis.:

```
Fitur API Tester aktif di production tetapi API_TESTER_ALLOW_PRODUCTION_REQUESTS belum diset. Boot dibatalkan (fail-fast).
```

**Test B — Kombinasi aman harus BOOT:**

```bash
timeout 10 docker run --rm \
  -e APP_ENV=production \
  -e APP_URL=https://billas-funnel.tailnet-anda.ts.net \
  -e APP_DEBUG=false \
  -e DB_PATH=/tmp/test.db \
  -e LOG_DIR=/tmp/logs \
  -e SESSION_SECRET=smoketest-session-secret-min-32-chars \
  -e ENCRYPTION_KEY=smoketest-encryption-key-min-32-chars \
  -e CRON_TOKEN=smoketest-cron-token-min-32-chars \
  -e FEATURE_API_TESTER=false \
  -e API_TESTER_ALLOW_PRODUCTION_REQUESTS=false \
  billas-app:v4.4 2>&1 | grep -iE "starting|listen" | head -3
```

**Ekspektasi:** app mulai normal (tidak ada error fail-fast).

**Test C — 🆕 Fitur H payload kosong di production: boot harus LULUS (fail-safe, bukan fail-boot):**

```bash
timeout 10 docker run --rm \
  -e APP_ENV=production \
  -e APP_URL=https://billas-funnel.tailnet-anda.ts.net \
  -e APP_DEBUG=false \
  -e DB_PATH=/tmp/test.db \
  -e LOG_DIR=/tmp/logs \
  -e SESSION_SECRET=smoketest-session-secret-min-32-chars \
  -e ENCRYPTION_KEY=smoketest-encryption-key-min-32-chars \
  -e CRON_TOKEN=smoketest-cron-token-min-32-chars \
  -e QRIS_STATIC_ENABLED=true \
  -e QRIS_STATIC_PAYLOAD= \
  -e QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION=true \
  billas-app:v4.4 2>&1 | grep -iE "starting|listen|warn" | head -5
```

**Ekspektasi:** **boot lulus** (ada `starting`/`listen`), mungkin ada **warning keras** payload kosong. `qris_static` tidak configured:
- `/ready` → `qris_static: {configured:false, reason:"QRIS_STATIC_PAYLOAD kosong"}` (uji penuh di B5.9)
- Pembuatan pembayaran via `qris_static` → throw "QRIS statis belum dikonfigurasi"
- **Gateway lain dalam `PAYMENT_FALLBACK_CHAIN` tetap jalan**

> **⚠️ Jika Test C justru CRASH LOOP** → build Anda masih memakai perilaku fail-fast lama v4.3. Putuskan: itu bukan bug fatal untuk stabilitas (worker v4.3 punya fix step), tapi **bukan perilaku kontrak v4.4** — verifikasi source Anda.

**Test D — 🆕 Logo tidak ada → fallback teks, jangan 500:**

```bash
# Simulasi: jalankan dengan flag poster ON (kontrol file logo dicek di template, bukan boot)
timeout 10 docker run --rm \
  -e APP_ENV=production \
  -e FEATURE_QRIS_DYNAMIC_POSTER=true \
  -e QRIS_DYNAMIC_POSTER_LOGO_BRI=/assets/tidak-ada.png \
  -e QRIS_DYNAMIC_POSTER_LOGO_DANANTARA=/assets/tidak-ada.png \
  -e QRIS_DYNAMIC_POSTER_LOGO_RNET=/assets/tidak-ada.png \
  -e DB_PATH=/tmp/test.db -e LOG_DIR=/tmp/logs \
  -e SESSION_SECRET=smoketest-session-secret-min-32-chars \
  -e ENCRYPTION_KEY=smoketest-encryption-key-min-32-chars \
  -e CRON_TOKEN=smoketest-cron-token-min-32-chars \
  billas-app:v4.4 2>&1 | grep -iE "starting|listen" | head -3
```

**Ekspektasi:** boot normal. Logo fallback ke teks diuji penuh di Bagian 3 (C10b).

> **⚠️ Jika Test A **tidak** gagal → **JANGAN LANJUT**. Source Anda bukan v4.4 asli (guard F/G rusak). Perbaiki source dulu.
>
> **📚 Referensi silang:** README v4.4 §Gateway API Tester (fail-fast) + dokumen v4.4 §10 (fail-safe Fitur H).

---

## 📦 FASE B2 — Export Image v4.4 + Konversi ke Legacy Tar (untuk RouterOS)

> **⚠️ RouterOS hanya menerima format legacy docker-archive** (`manifest.json` di root tar). Docker modern menghasilkan OCI (`blobs/sha256/...`). **Wajib konversi dengan `skopeo`** sebelum transfer. Lihat Master Guide §3.2.

### B2.1 — Export image v4.4

```bash
mkdir -p ~/billas-artifacts-v44
cd ~/billas-artifacts-v44

docker save billas-app:v4.4    -o billas-app.tar
docker save billas-worker:v4.4 -o billas-worker.tar

ls -lh billas-*.tar
```

### B2.2 — Deteksi format tar

```bash
for f in billas-app.tar billas-worker.tar; do
  echo "=== $f ==="
  if tar -tf "$f" | grep -q '^manifest.json$'; then
    echo "✅ LEGACY (langsung bisa dipakai)"
  else
    echo "⚠️ OCI — wajib konversi skopeo"
  fi
done
```

### B2.3 — Konversi ke legacy (jika OCI)

```bash
skopeo copy oci-archive:billas-app.tar    docker-archive:billas-app-legacy.tar
skopeo copy oci-archive:billas-worker.tar docker-archive:billas-worker-legacy.tar
```

Verifikasi **wajib** muncul `manifest.json`:

```bash
for f in billas-app-legacy.tar billas-worker-legacy.tar; do
  tar -tf "$f" | grep -q '^manifest.json$' \
    && echo "✅ $f LEGACY" \
    || { echo "❌ $f masih OCI"; exit 1; }
done
```

> **Referensi:** RouterOS membutuhkan `manifest.json` di root archive. Konversi `skopeo copy oci-archive:... docker-archive:...` adalah solusi terbukti (Master Guide §3.2).

### B2.4 — Checksum v4.4

```bash
sha256sum billas-app-legacy.tar    | tee billas-app-legacy-v44.tar.sha256
sha256sum billas-worker-legacy.tar | tee billas-worker-legacy-v44.tar.sha256
```

### B2.5 — 🆕 v4.4 — Samakan tag worker

> **⚠️ Kontrak v4.4 (§17 & DoD):** tag worker **wajib sama** dengan tag app (**v4.4**), supaya tidak lagi legacy v4.2/v4.3. Jika worker dulu di-tag lama, rebuild/re-tag sekarang: `docker tag billas-worker:v4.3 billas-worker:v4.4` **hanya jika** source worker identik; jika ragu, build ulang dari source v4.4 (B1.3).

---

## 📤 FASE B3 — Transfer Legacy Tar v4.4 ke RouterOS

### B3.1 — SCP ke `disk1/billas/`

```bash
scp billas-app-legacy.tar    admin@192.168.2.1:disk1/billas/
scp billas-worker-legacy.tar admin@192.168.2.1:disk1/billas/
```

### B3.2 — Verifikasi di RouterOS

```routeros
/file print where name~"billas-"
```

Ekspektasi dua file `.tar` dengan ukuran **sama** seperti di mesin build. Jika 0 bytes, ulangi SCP.

---

## 🗄️ FASE B4 — Setup Mount, Envlist Produksi v4.4, dan Skema Settings

> Semua perintah di bawah via **Winbox → New Terminal** atau SSH ke RouterOS.

### B4.1 — Mounts shared

```routeros
/container/mounts/add name=mount-data src=disk1/billas/data dst=/data
/container/mounts/add name=mount-logs src=disk1/billas/logs dst=/app/logs

/container/mounts/print
```

Buat file `php-timezone.ini` di Winbox (Files) dan letakkan di `disk1/billas/php-timezone.ini` (defensif — meskipun v4.4 punya env `TZ`):

```ini
date.timezone = Asia/Jakarta
```

```routeros
/container/mounts/add name=mount-tz src=disk1/billas/php-timezone.ini dst=/usr/local/etc/php/conf.d/zz-timezone.ini
/container/mounts/print
```

Ekspektasi 3 mount: `mount-data`, `mount-logs`, `mount-tz`.

### B4.2 — Generate secret (di mesin build/Linux)

```bash
echo "SESSION_SECRET=$(openssl rand -hex 32)"
echo "ENCRYPTION_KEY=$(openssl rand -hex 32)"
echo "CRON_TOKEN=$(openssl rand -hex 32)"
```

Catat ketiga nilai. **Jangan gunakan nilai contoh.** v4.4 juga mendukung `WEBHOOK_SECRET` — generate juga jika webhooks gateway nyata dipakai:

```bash
echo "WEBHOOK_SECRET=$(openssl rand -hex 32)"
```

### B4.3 — Envlist produksi `billas-env` v4.4 LENGKAP

> **⚠️ Perbedaan penting dari envlist v4.3:**
> - Ditambah semua variabel **Fitur H** (`FEATURE_QRIS_DYNAMIC_POSTER`, `QRIS_DYNAMIC_POSTER_*`, `QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION`, `QRIS_STATIC_*`).
> - **`QRIS_STATIC_UNIQUE_CODE=true` WAJIB** — tanpa ini payable = base dan rekonsiliasi Fitur H berisiko tabrakan nominal.
> - Ditambah env fitur yang sebelumnya belum lengkap: `HOTSPOT_ENABLED`, `PPPOE_ENABLED`, `TZ`, `LOG_LEVEL`, `WIFI_BRAND_NAME/LOGO_URL/TERMS_URL/PASSWORD_LENGTH/CALENDAR_DAYS_DEFAULT`, `RETRY_MAX_ATTEMPTS`, `RETRY_BACKOFF_BASE`, `CRON_INTERVAL_*`, `API_TESTER_MODE/TIMEOUT_SECONDS/MAX_BODY_BYTES/RATE_LIMIT_PER_MIN/ALLOWED_METHODS`.
> - **Simulator OFF, API Tester OFF** (default aman), **Poster ON** (default UI).
> - **`CRON_HMAC_ENABLED=false`** eksplisit (Model C scheduler RouterOS).

Salin ke terminal RouterOS, **ganti 3 placeholder secret**, **URL Funnel**, dan **QRIS payload** (jika punya):

```routeros
# ── CORE ─────────────────────────────────────────
/container/envs/add list=billas-env key=APP_ENV value=production
/container/envs/add list=billas-env key=APP_DEBUG value=false
/container/envs/add list=billas-env key=APP_URL value=https://billas-funnel.tailnet-anda.ts.net
/container/envs/add list=billas-env key=BASE_URL value=https://billas-funnel.tailnet-anda.ts.net
/container/envs/add list=billas-env key=ALLOW_HTTP_IN_PRODUCTION value=false
/container/envs/add list=billas-env key=DB_PATH value=/data/billas.db
/container/envs/add list=billas-env key=LOG_DIR value=/app/logs
/container/envs/add list=billas-env key=LOG_LEVEL value=info
/container/envs/add list=billas-env key=TZ value=Asia/Jakarta
/container/envs/add list=billas-env key=APP_LISTEN_PORT value=8080

# ── SECRETS (GANTI!) ─────────────────────────────
/container/envs/add list=billas-env key=SESSION_SECRET value=GANTI
/container/envs/add list=billas-env key=ENCRYPTION_KEY value=GANTI
/container/envs/add list=billas-env key=CRON_TOKEN value=GANTI
/container/envs/add list=billas-env key=WEBHOOK_SECRET value=GANTI

# ── ADMIN BOOTSTRAP ──────────────────────────────
/container/envs/add list=billas-env key=ADMIN_USERNAME value=admin
/container/envs/add list=billas-env key=ADMIN_PASSWORD value=GANTI_PASSWORD_KUAT

# ── BOOT MODE ────────────────────────────────────
/container/envs/add list=billas-env key=AUTO_MIGRATE value=1
/container/envs/add list=billas-env key=AUTO_SEED value=1

# ── MODE PRODUK ──────────────────────────────────
/container/envs/add list=billas-env key=HOTSPOT_ENABLED value=true
/container/envs/add list=billas-env key=PPPOE_ENABLED value=true

# ── FEATURE FLAGS v4.2/v4.3 (SEMUA) ──────────────
/container/envs/add list=billas-env key=FEATURE_PPOE_QRIS_UNIQUE value=true
/container/envs/add list=billas-env key=FEATURE_WIFI_CAPTIVE_PORTAL value=true
/container/envs/add list=billas-env key=FEATURE_PERSISTENT_ACCOUNT value=true
/container/envs/add list=billas-env key=FEATURE_HOTSPOT_CALENDAR_EXPIRY value=true
/container/envs/add list=billas-env key=FEATURE_SUBSCRIPTION_PAID_UNTIL value=true

# ── FITUR F — Webhook Simulator (default OFF) ────
/container/envs/add list=billas-env key=FEATURE_WEBHOOK_SIMULATOR value=false
/container/envs/add list=billas-env key=WEBHOOK_SIMULATOR_MODE value=sign
/container/envs/add list=billas-env key=WEBHOOK_SIMULATOR_ALLOW_IN_PRODUCTION value=false

# ── FITUR G v4.3 — Gateway API Tester (default OFF) ──
/container/envs/add list=billas-env key=FEATURE_API_TESTER value=false
/container/envs/add list=billas-env key=API_TESTER_ALLOW_PRODUCTION_REQUESTS value=false
/container/envs/add list=billas-env key=API_TESTER_MODE value=sandbox
/container/envs/add list=billas-env key=API_TESTER_TIMEOUT_SECONDS value=10
/container/envs/add list=billas-env key=API_TESTER_MAX_BODY_BYTES value=65536
/container/envs/add list=billas-env key=API_TESTER_RATE_LIMIT_PER_MIN value=20
/container/envs/add list=billas-env key=API_TESTER_ALLOWED_METHODS value=GET,POST,DELETE

# ── 🆕 FITUR H v4.4 — QRIS Dinamis Terkunci + Poster ──
/container/envs/add list=billas-env key=FEATURE_QRIS_DYNAMIC_POSTER value=true
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_BRAND value="R.NET WIFI"
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_SHOW_NMID value=true
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_SHOW_BASE value=true
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_SHOW_UNIQUE value=true
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_LOGO_BRI value=/assets/bri.png
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_LOGO_DANANTARA value=/assets/danantara.png
/container/envs/add list=billas-env key=QRIS_DYNAMIC_POSTER_LOGO_RNET value=/assets/rnet.png
/container/envs/add list=billas-env key=QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION value=true

# ── 🆕 QRIS STATIS v4.4 — fondasi Fitur H ─────────
# QRIS_STATIC_PAYLOAD adalah SECRET. Set nilainya via envs/set terpisah (lihat di bawah), JANGAN pernah paste payload di chat/log.
/container/envs/add list=billas-env key=QRIS_STATIC_ENABLED value=true
/container/envs/add list=billas-env key=QRIS_STATIC_UNIQUE_CODE value=true
/container/envs/add list=billas-env key=QRIS_STATIC_PAYLOAD value=
/container/envs/add list=billas-env key=PAYMENT_ORDER_TTL value=900

# ── FITUR D ──────────────────────────────────────
/container/envs/add list=billas-env key=PPPOE_QRIS_UNIQUE_PROVIDERS value=midtrans,xendit,duitku
/container/envs/add list=billas-env key=PPPOE_SERVICE_GUARANTEE_DAYS value=0
/container/envs/add list=billas-env key=PPPOE_QRIS_UNIQUE_AUTO_CREATE value=true

# ── FITUR E ──────────────────────────────────────
/container/envs/add list=billas-env key=WIFI_SSID value=RTRWNET
/container/envs/add list=billas-env key=WIFI_ALLOWED_SSIDS value=RTRWNET
/container/envs/add list=billas-env key=WIFI_BRAND_NAME value=RTRWNET
/container/envs/add list=billas-env key=WIFI_SESSION_TOKEN_TTL value=1800
/container/envs/add list=billas-env key=WIFI_PASSWORD_LENGTH value=8
/container/envs/add list=billas-env key=WIFI_CALENDAR_DAYS_DEFAULT value=1
/container/envs/add list=billas-env key=WIFI_MAX_PENDING_ORDERS_PER_MAC value=2
/container/envs/add list=billas-env key=WIFI_RATE_LIMIT_CREATE_PER_IP value=5
/container/envs/add list=billas-env key=WIFI_RATE_LIMIT_CREATE_PER_MAC value=3

# ── PAYMENT ──────────────────────────────────────
# Catatan v4.4: default sistem contoh dokumen memakai tripay + chain penuh.
# Untuk deployment tanpa kredensial gateway VA, qris_static sebagai default+chain tetap valid
# dan Fitur H berjalan penuh. Jika punya kredensial gateway, ganti sesuai kebutuhan.
/container/envs/add list=billas-env key=PAYMENT_DEFAULT_GATEWAY value=qris_static
/container/envs/add list=billas-env key=PAYMENT_FALLBACK_CHAIN value=qris_static

# ── MIKROTIK API ─────────────────────────────────
/container/envs/add list=billas-env key=MIKROTIK_FAKE value=false
/container/envs/add list=billas-env key=MIKROTIK_HOST value=172.17.0.1
/container/envs/add list=billas-env key=MIKROTIK_PORT value=8728
/container/envs/add list=billas-env key=MIKROTIK_USER value=billing-api
/container/envs/add list=billas-env key=MIKROTIK_PASS value=GANTI_PASSWORD_API
/container/envs/add list=billas-env key=MIKROTIK_TLS value=false

# ── RETRY ────────────────────────────────────────
/container/envs/add list=billas-env key=RETRY_INTERVAL value=60
/container/envs/add list=billas-env key=RETRY_MAX_ATTEMPTS value=10
/container/envs/add list=billas-env key=RETRY_BACKOFF_BASE value=60

# ── CRON ─────────────────────────────────────────
/container/envs/add list=billas-env key=CRON_HMAC_ENABLED value=false
/container/envs/add list=billas-env key=CRON_INTERVAL_VOUCHERS value=300
/container/envs/add list=billas-env key=CRON_INTERVAL_ORDER_EXPIRE value=900
/container/envs/add list=billas-env key=CRON_INTERVAL_INVOICE_EXPIRE value=900
/container/envs/add list=billas-env key=CRON_INTERVAL_CAPTIVE_SESSIONS value=900
/container/envs/add list=billas-env key=CRON_INTERVAL_INVOICES value=86400
/container/envs/add list=billas-env key=CRON_INTERVAL_ISOLIR value=86400
/container/envs/add list=billas-env key=CRON_INTERVAL_BACKUP value=86400
/container/envs/add list=billas-env key=CRON_INTERVAL_LOGS value=86400
/container/envs/add list=billas-env key=CRON_GRACE_ISOLIR_DAYS value=3
```

Ganti **secret** dan **password admin/API**:

```routeros
/container/envs/set [find where name=billas-env and key=SESSION_SECRET] value=<hex-32-dari-B4.2>
/container/envs/set [find where name=billas-env and key=ENCRYPTION_KEY] value=<hex-32-dari-B4.2>
/container/envs/set [find where name=billas-env and key=CRON_TOKEN] value=<hex-32-dari-B4.2>
```

**🆕 v4.4 — Set QRIS payload (SECRET) secara terpisah, tanpa menampilkannya di history perintah yang panjang:**

```routeros
/container/envs/set [find where name=billas-env and key=QRIS_STATIC_PAYLOAD] value="00020101021126...<payload-lengkap-dari-merchant>"
```

> **⚠️ Jika `QRIS_STATIC_PAYLOAD` KOSONG saat app start** (akan di-set via Admin di B5.9): di v4.4 **worker/app TIDAK crash loop**. App boot normal; `/ready` menandai `qris_static` tidak configured; pembuatan pembayaran via `qris_static` throw; **gateway lain dalam fallback chain tetap jalan**. B5.9 akan menangani pengisian payload. Jika build Anda masih crash loop (perilaku v4.3 lama), gunakan **fix step legacy di B5.1** sebagai fallback.

**Verifikasi tidak ada placeholder & guard v4.4 aman:**

```routeros
/container/envs/print detail where name=billas-env
# Pastikan TIDAK ADA "GANTI" di value
# Pastikan APP_URL/BASE_URL sesuai Funnel Anda
# Pastikan CRON_HMAC_ENABLED=false

# 🆕 v4.4 — cek guard API Tester
/container/envs/print detail where name=billas-env and key~"api_tester"
# Ekspektasi: FEATURE_API_TESTER=false, API_TESTER_ALLOW_PRODUCTION_REQUESTS=false

# 🆕 v4.4 — cek Fitur H
/container/envs/print detail where name=billas-env and key~"qris_dynamic"
# Ekspektasi: FEATURE_QRIS_DYNAMIC_POSTER=true, REQUIRE_PAYLOAD=true, poster SHOW_* = true

# Pastikan QRIS_STATIC_UNIQUE_CODE=true (WAJIB)
/container/envs/print detail where name=billas-env and key=QRIS_STATIC_UNIQUE_CODE

# Hitung jumlah env key — ekspektasi ~65+ (v4.4 >> v4.3)
/container/envs/print where name=billas-env count-only
```

> **🆕 v4.4 — Peringatan:** `FEATURE_API_TESTER=true` tanpa `API_TESTER_ALLOW_PRODUCTION_REQUESTS=true` → **crash loop** (fail-fast, by design). `QRIS_STATIC_PAYLOAD` kosong → **boot jalan tapi `qris_static` tidak usable** (fail-safe, by design). Keduanya adalah fitur keamanan, bukan bug.

### B4.4 — User API MikroTik khusus

```routeros
/user group add name=billing-group policy=read,write,policy,test,api,romon
/user add name=billing-api group=billing-group password=GANTI_PASSWORD_API comment="Billas API"
```

> **⚠️ Jangan pakai user `admin` untuk aplikasi.** Buat user least-privilege.

### B4.5 — Firewall API hanya dari container

```routeros
/ip firewall filter add chain=input protocol=tcp dst-port=8728 \
  src-address=172.17.0.0/24 action=accept \
  comment="Billas containers to API" place-before=0

/ip firewall filter add chain=input protocol=tcp dst-port=8728 \
  action=drop comment="Block API from outside"
```

> **📚 Referensi silang:** Master Guide §10.4 (checklist API).

### B4.6 — Catatan format key settings (**setelah worker start pertama**)

Langkah ini **belum bisa dijalankan sekarang** karena DB belum ada. Akan dijalankan di **B5.7** setelah worker start.

> **⚠️ CATATAN KRISISS (Master Guide §3.3 + README v4.4 §"Konfigurasi"):** Aplikasi Billas v4.4 menggunakan **dot-notation** di database (`features.pppoe_qris_unique`, `features.qris_dynamic_poster`, `qris_dynamic.poster_brand`). Jika Anda mengubah settings via SQL dengan snake_case, **UPDATE akan berhasil 0 rows tanpa error** — silent failure.

**Key v4.4 yang akan muncul (baseline):** lihat daftar lengkap di **Bagian 1 §1.3.3** — kini termasuk `features.qris_dynamic_poster` dan seluruh `qris_dynamic.poster_*` (seed migrasi 007).

---

## 🚢 FASE B5 — Import & Start Container (Worker Dulu, App Belakangan)

### B5.1 — Import worker v4.4

```routeros
/container/add file=disk1/billas/billas-worker-legacy.tar \
  interface=veth-billas-worker \
  root-dir=disk1/billas/worker-root \
  mounts=mount-data,mount-logs,mount-tz \
  envlist=billas-env \
  hostname=billas-worker.local \
  memory-high=512M \
  logging=yes \
  start-on-boot=yes \
  comment="Billas worker v4.4"
```

> **⚠️ Jika `cpu-list` error `expected end of command`**, hapus `cpu-list` dan ulangi. Lihat Master Guide §5.1.
>
> **🆕 v4.4:** `mounts=mount-data,mount-logs,mount-tz` (tiga mount — sama seperti v4.3 Revisi 3.0).

> **🆕 v4.4 — PERILAKU BARU (fail-safe):** Worker dengan `QRIS_STATIC_PAYLOAD` kosong **akan boot normal**. Anda MUNGKIN melihat warning `QRIS_STATIC_PAYLOAD kosong` — itu **normal v4.4**. Selesaikan pengisian payload di B5.9. **JANGAN** lakukan fix step lama (disable Fitur D/E + re-add) kecuali build Anda terbukti masih perilaku v4.3.

**🛠️ FIX STEP LEGACY — HANYA jika worker masih crash loop `Fitur QRIS aktif tetapi tidak ada gateway` (build v4.3 lama):**

```routeros
# 1. Stop worker (jika sudah berjalan sebagian)
/container/stop [find where comment="Billas worker v4.4"]
:delay 3s

# 2. Remove worker yang crash
/container/remove [find where comment="Billas worker v4.4"]

# 3. Disable kedua fitur QRIS yang butuh payload (sementara)
/container/envs/set [find where list=billas-env and key=FEATURE_PPOE_QRIS_UNIQUE] value=false
/container/envs/set [find where list=billas-env and key=FEATURE_WIFI_CAPTIVE_PORTAL] value=false

# 4. RE-ADD worker — WAJIB
/container/add file=disk1/billas/billas-worker-legacy.tar \
  interface=veth-billas-worker \
  root-dir=disk1/billas/worker-root \
  mounts=mount-data,mount-logs,mount-tz \
  envlist=billas-env \
  hostname=billas-worker.local \
  memory-high=512M \
  logging=yes \
  start-on-boot=yes \
  comment="Billas worker v4.4"

# 5. Tunggu ekstraksi, start
:delay 60s
/container/start [find where comment="Billas worker v4.4"]
```

> Fitur akan di-enable kembali di B5.9 setelah payload di-set.

### B5.2 — Import app v4.4

```routeros
/container/add file=disk1/billas/billas-app-legacy.tar \
  interface=veth-billas-app \
  root-dir=disk1/billas/app-root \
  mounts=mount-data,mount-logs,mount-tz \
  envlist=billas-env \
  name=billas-app \
  hostname=billas-app.local \
  memory-high=1G \
  logging=yes \
  start-on-boot=yes \
  user=root \
  comment="Billas app v4.4"
```

> **⚠️ `user=root`** dipakai untuk menghindari permission issue di `/app/logs` dan `/data`. Security concern minor untuk deployment internal — jika peduli, buat non-root user di Dockerfile nanti.

### B5.3 — Tunggu ekstraksi

```routeros
:delay 60s
/container/print detail
```

Ekspektasi keduanya `status=extracted`. Jika masih `extracting`, tunggu lagi hingga 3 menit.

> **📚 Referensi silang:** Jika `root-dir already used by other container` (Master Guide §5.2), **jangan re-add** — cukup start container yang sudah ada.

### B5.4 — Start **WORKER dulu**

> **⚠️ Golden Rule #1 (Master Guide §1): START = Worker dulu, baru App.**

```routeros
/container/start [find where comment="Billas worker v4.4"]
:delay 20s
/container/print detail where comment="Billas worker v4.4"
```

Status harus `running`.

### B5.5 — Verifikasi worker & DB terbentuk

```routeros
/container/shell [find where comment="Billas worker v4.4"]
php /app/bin/worker.php --health
exit
```

Ekspektasi: `{"status":"ok","queue_size":0,"last_tick":"..."}`.

Cek DB:

```routeros
/file print where name~"billas.db"
# Harus ada billas.db, billas.db-wal, billas.db-shm
```

**🆕 v4.4 — Verifikasi seed `qris_dynamic.*` dibuat oleh migrasi 007:**

```routeros
/container/shell [find where comment="Billas worker v4.4"]
php -r '
$db = new PDO("sqlite:/data/billas.db");
foreach ($db->query("SELECT key, value FROM settings WHERE key = \"features.qris_dynamic_poster\" OR key LIKE \"qris_dynamic.%\" ORDER BY key") as $r) {
    echo $r["key"]." = ".$r["value"]."\n";
}
'
exit
```

Ekspektasi (8 baris):

```
features.qris_dynamic_poster = 1
qris_dynamic.poster_brand = R.NET WIFI
qris_dynamic.poster_logo_bri = /assets/bri.png
qris_dynamic.poster_logo_danantara = /assets/danantara.png
qris_dynamic.poster_logo_rnet = /assets/rnet.png
qris_dynamic.poster_show_base = 1
qris_dynamic.poster_show_nmid = 1
qris_dynamic.poster_show_unique = 1
```

**🆕 v4.3/v4.4 — Verifikasi tabel `api_tester_runs` dibuat dan `qris_dynamic` settings lengkap:** jika `features.qris_dynamic_poster` tidak ada → migrasi 007 tidak berjalan. Jalankan `php /app/bin/console migrate` dan cek log. **Jangan lanjut sampai seed ada.**

> **⚠️ Jika `-wal` dan `-shm` tidak ada**, WAL belum aktif — kembali ke B1.5, patch kode, rebuild, ulangi B2–B5. Lihat Master Guide §8.5.

### B5.6 — **Persistensi konfigurasi Funnel** (khusus Tailscale) — dengan Fallback

> **⚠️ Ini bagian yang tidak ada di tutorial Cloudflare.** Konfigurasi `tailscale funnel` yang diberikan via CLI **hilang saat container restart** kecuali disimpan.

**Cara 1 — Simpan ke startup container (disarankan, tapi BERISIKO):**

```routeros
/container/set [find where name=tailscale] \
  cmd="/bin/sh -c 'tailscaled --state=/var/lib/tailscale/tailscaled.state --socket=/tmp/tailscaled.sock & sleep 5; tailscale --socket=/tmp/tailscaled.sock funnel --bg --https=443 http://172.17.0.2:8080; wait'"
```

> **⚠️ PERINGATAN:** Image resmi `tailscale/tailscale` punya entrypoint `/usr/local/bin/containerboot` yang menangani `TS_AUTHKEY`, state, dll. Override `cmd` **bisa konflik** dengan entrypoint. **Wajib test:**

**Test persistensi Cara 1:**

```routeros
/container/stop [find where name=tailscale]
:delay 3s
/container/start [find where name=tailscale]
:delay 25s

/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

**Jika output menampilkan mapping `443 -> 172.17.0.2:8080`:** ✅ Cara 1 berhasil.

**Jika output kosong, error, atau `tailscaled` tidak jalan:** ❌ Cara 1 gagal (konflik entrypoint). **Revert `cmd`** dan gunakan **Cara 2**:

```routeros
# Revert cmd ke default
/container/set [find where name=tailscale] cmd=""

# Restart
/container/stop [find where name=tailscale]
:delay 3s
/container/start [find where name=tailscale]
:delay 25s

# Verifikasi node kembali
/container/shell [find where name=tailscale]
tailscale status
exit
```

**Cara 2 — Manual re-run setelah setiap restart (fallback, AMAN tapi manual):**

Setiap kali container tailscale di-restart (mis. saat boot RouterOS), **wajib** jalankan ulang:

```routeros
/container/shell [find where name=tailscale]
tailscale funnel --bg --https=443 http://172.17.0.2:8080
tailscale funnel status
exit
```

**Dokumentasikan di `BILLAS-DEPLOY-STATE.md`:** Tambahkan reminder "Cek Funnel setiap restart tailscale" di bagian "Aturan Operasional".

**Verifikasi persistensi final (untuk Cara 1 atau Cara 2):**

```routeros
# Stop app → worker → tailscale
/container/stop [find where comment="Billas app v4.4"]
:delay 3s
/container/stop [find where comment="Billas worker v4.4"]
:delay 3s
/container/stop [find where name=tailscale]
:delay 5s

# Start tailscale → worker → app
/container/start [find where name=tailscale]
:delay 20s
/container/start [find where comment="Billas worker v4.4"]
:delay 15s
/container/start [find where comment="Billas app v4.4"]
:delay 20s

# Cek Funnel
/container/shell [find where name=tailscale]
tailscale funnel status
exit
# HARUS menampilkan 443 -> 172.17.0.2:8080
```

Jika hilang → **Cara 1 gagal** dan **Cara 2 wajib diterapkan manual** setelah restart. Catat sebagai **known limitation** di state file.

> **📚 Referensi silang:** Master Guide §12.1 limitation (Funnel tidak persisten) dan §7.1 (urutan start).

### B5.7 — Introspeksi skema settings (**WAJIB — jangan asumsi**)

```routeros
/container/shell [find where comment="Billas worker v4.4"]
```

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
echo "=== SETTINGS KEYS ===\n";
foreach ($db->query("SELECT key, value FROM settings ORDER BY key") as $r) {
    $v = $r["key"] === "qris_static.payload" ? "(tersimpan? lihat catatan)" : substr($r["value"],0,60);
    echo $r["key"]." = ".$v."\n";
}
'
exit
```

> **⚠️ Jangan tampilkan isi `qris_static.payload` penuh** di layar/log — panjang saja cukup.

**Catat format aktual.** Contoh jika dot-notation (v4.4, subset):

```
api_tester.allow_production_requests = 0
features.api_tester = 0
features.hotspot_calendar_expiry = 1
features.persistent_account = 1
features.pppoe_qris_unique = 1
features.qris_dynamic_poster = 1
features.subscription_paid_until = 1
features.webhook_simulator = 0
features.wifi_captive_portal = 1
payment.default_gateway = qris_static
payment.fallback_chain = qris_static
qris_dynamic.poster_brand = R.NET WIFI
qris_static.payload = (panjang=<N> karakter)
wifi.ssid = RTRWNET
```

> **⚠️ ATURAN KRITIS ( rebellion-proof):** Jika output menunjukkan **snake_case** (mis. `feature_qris_dynamic_poster`), **semua SQL di B5.9 dan Bagian 3 harus pakai snake_case**. Tapi aplikasi Billas v4.4 umumnya dot-notation. **Verifikasi dulu, jangan asumsi.**

**Simpan output di `BILLAS-DEPLOY-STATE.md`** bagian "Settings Baseline".

### B5.8 — Baru start **APP**

> **⚠️ Golden Rule #1: Worker harus up SEBELUM app.**

```routeros
/container/start [find where comment="Billas app v4.4"]
:delay 25s
/container/print detail
```

Ekspektasi:

```
0 name="billas-app"     status=running uptime=...
1 name="billas-worker"  status=running uptime=...
2 name="tailscale"      status=running uptime=...
```

**🆕 v4.3/v4.4 — Cek log app untuk guard API Tester (harus senyap):**

```routeros
/container/shell [find where comment="Billas app v4.4"]
grep -iE "api tester|api_tester|fail-fast" /app/logs/app-$(date +%Y-%m-%d).log | tail -5 || echo "NO API TESTER ERROR (good)"
exit
```

### B5.9 — **Set QRIS payload & enable semua feature flags** (PASCA-BOOT)

> **Ini bagian kritis** untuk Fitur H: tanpa payload valid, `qris_static` tidak configured dan QRIS Dinamis Terkunci tidak bisa dibuat.

**Langkah 0 — 🆕 v4.4 — Verifikasi `/ready` menandai `qris_static` (state payload kosong):**

```routeros
/tool fetch url="http://172.17.0.2:8080/ready" mode=http dst-path=ready.json

:put [/file get [find where name="ready.json"] contents]
```

Ekspektasi JSON memuat `qris_static` granular, contoh:

```
{"status":...,"db":"ok","migrations":"ok","gateways":{"qris_static":{"configured":false,"reason":"QRIS_STATIC_PAYLOAD kosong"}}}
```

> **⚠️ ATURAN BARU v4.4 — `/ready` TIDAK BOLEH menampilkan isi payload.** Hanya status configured/demo/NMID ter-mask. Jika payload muncul di `/ready` → **bug keamanan** — jangan lanjut (guard W39 tests di Bagian 3).

**Langkah 1 — Set QRIS payload via Admin (atau konfirmasi sudah di envlist)**

Buka `https://billas-funnel.tailnet-anda.ts.net/admin` → login dengan `ADMIN_PASSWORD` dari B4.3 → **Pengaturan → Payment → QRIS Static Payload** → paste payload valid dari merchant Anda → **Save**.

> **⚠️ ATURAN v4.4:** Pengisian payload via Admin UI disimpan di env-side management (administrasi) — **payload tidak boleh tersimpan di tabel `settings` DB**. Jika Anda menemukan `qris_static.payload` menampung payload asli di DB, itu **menyimpang dari kontrak v4.4** — catat sebagai deviation di state file. (Base tutorial v4.2/v4.3 memakai DB; ikuti perilaku build Anda, tapi** jangan pernah log/menampilkan payload**.)

**Langkah 2 — Enable semua feature flags via Admin**

Masih di **Admin → Pengaturan**:

| Flag | Value |
|---|---|
| PPPoE QRIS Unique | ✅ ON |
| WiFi Captive Portal | ✅ ON |
| Persistent Account | ✅ ON |
| Hotspot Calendar Expiry | ✅ ON |
| Subscription Paid Until | ✅ ON |
| Webhook Simulator | ❌ **OFF** |
| Gateway API Tester | ❌ **OFF** (default v4.3/v4.4) |
| **🆕 QRIS Dynamic Poster** | ✅ **ON** (default v4.4) |

**Klik Save.**

**Langkah 3 — Verifikasi via SQL (prepared statement, dot-notation)**

```routeros
/container/shell [find where comment="Billas app v4.4"]
```

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->prepare("SELECT key, value FROM settings WHERE key LIKE ? OR key LIKE ? OR key LIKE ? OR key LIKE ? OR key LIKE ? ORDER BY key");
$st->execute(["features.%", "payment.%", "wifi.%", "api_tester.%", "qris_dynamic.%"]);
echo "=== STATUS FITUR v4.4 ===\n";
foreach ($st as $r) {
    $v = $r["value"];
    if (strlen($v) > 50) $v = substr($v, 0, 47) . "...";
    echo sprintf("%-45s | %s\n", $r["key"], $v);
}
'
exit
```

**Ekspektasi:**

```
api_tester.allow_production_requests          | 0
features.api_tester                           | 0
features.hotspot_calendar_expiry              | 1
features.persistent_account                   | 1
features.pppoe_qris_unique                    | 1
features.qris_dynamic_poster                  | 1
features.subscription_paid_until              | 1
features.webhook_simulator                    | 0
features.wifi_captive_portal                  | 1
payment.default_gateway                       | qris_static
payment.fallback_chain                        | qris_static
qris_dynamic.poster_brand                     | R.NET WIFI
qris_dynamic.poster_logo_bri                  | /assets/bri.png
qris_dynamic.poster_logo_danantara            | /assets/danantara.png
qris_dynamic.poster_logo_rnet                 | /assets/rnet.png
qris_dynamic.poster_show_base                 | 1
qris_dynamic.poster_show_nmid                 | 1
qris_dynamic.poster_show_unique               | 1
wifi.ssid                                     | RTRWNET
wifi.allowed_ssids                            | RTRWNET
```

**⚠️ Verifikasi penting v4.4:** `features.api_tester=0`, `api_tester.allow_production_requests=0` — **harus 0**; `features.qris_dynamic_poster=1` — **harus 1**; `qris_static` payload valid (cek panjangnya, bukan isinya).

**Langkah 4 — Jika ada flag masih `0` padahal sudah di-enable via Admin:**

Kemungkinan **format key salah**. Gunakan SQL **prepared statement** (Master Guide §9.4):

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$updates = [
    "features.hotspot_calendar_expiry" => "1",
    "features.persistent_account"      => "1",
    "features.subscription_paid_until" => "1",
    "features.pppoe_qris_unique"       => "1",
    "features.wifi_captive_portal"     => "1",
    "features.webhook_simulator"       => "0",
    "features.api_tester"              => "0",
    "features.qris_dynamic_poster"     => "1",
];
$st = $db->prepare("UPDATE settings SET value = ? WHERE key = ?");
foreach ($updates as $k => $v) {
    $st->execute([$v, $k]);
    echo ($st->rowCount() === 1 ? "✅ " : "⚠ rows=0 ") . $k . "\n";
}
'
exit
```

Jika `rows=0` → **key salah**. Cek B5.7 output untuk format aktual.

**Langkah 5 — Restart app agar settings di-reload**

```routeros
/container/stop [find where comment="Billas app v4.4"]
:delay 3s
/container/start [find where comment="Billas app v4.4"]
:delay 25s
```

**Langkah 6 — Verifikasi `/ready` sehat dengan status `qris_static` granular**

```routeros
/tool fetch url="http://172.17.0.2:8080/ready" mode=http dst-path=ready2.json

:put [/file get [find where name="ready2.json"] contents]
```

Ekspektasi JSON: `"qris_static":{"configured":true,"payload_ada":true,"demo":false,...,"nmid":"ID***********"}` (**NMID ter-mask, TANPA payload penuh**).

Atau via curl dari luar:

```bash
curl -s https://billas-funnel.tailnet-anda.ts.net/ready
# {"status":"ok","db":"ok","migrations":"ok","gateways":{"qris_static":{"configured":true,"demo":false,...}}}
```

**Langkah 7 — 🆕 v4.4 — Smoke CLI `qris:inspect` (validasi TLV sebelum Bagian 3):**

```routeros
/container/shell [find where comment="Billas app v4.4"]

# Inspeksi payload statis dari file sementara (payload tidak di-print penuh)
php -r 'file_put_contents("/tmp/p.txt", getenv("QRIS_STATIC_PAYLOAD"));'
php /app/bin/console qris:inspect --payload-file=/tmp/p.txt
rm -f /tmp/p.txt
exit
```

Ekspektasi: Tag 01 = **11** (payload statis asli), Tag 59 = nama merchant Anda, Tag 26 sub 01 = NMID Anda, **CRC valid** — tanpa menampilkan payload penuh. Jika ada opsi `--transaction-id`, uji juga di Bagian 3 (C10b).

**Langkah 8 — 🆕 v4.3/v4.4 — Verifikasi `api_tester_runs` masih kosong & audit tersedia:**

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$count = $db->query("SELECT COUNT(*) FROM api_tester_runs")->fetchColumn();
echo "api_tester_runs count: " . $count . " (harus 0, karena API Tester OFF)\n";
$audit = $db->query("SELECT COUNT(*) FROM audit_trail WHERE action = \"api_tester.dispatch\"")->fetchColumn();
echo "api_tester.dispatch audits: " . $audit . " (harus 0)\n";
# 🆕 v4.4
$adr = $db->query("SELECT COUNT(*) FROM audit_trail WHERE action = \"qris_dynamic.created\"")->fetchColumn();
echo "qris_dynamic.created audits: " . $adr . " (harus 0 — belum ada transaksi)\n";
'
exit
```

> **📚 Referensi silang:** Master Guide §4.1/§4.4, §5.4 (QRIS payload malformed), §5.5 (gateway chain); README v4.4 §"QRIS Dinamis Terkunci + Poster" (fail-safe guard).

---

## 🌐 FASE B6 — Akses Publik via Tailscale Funnel & DST-NAT Lokal

### B6.1 — Verifikasi Funnel mengarah ke app

Dari shell container Tailscale:

```routeros
/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

Ekspektasi:

```
https://billas-funnel.tailnet-anda.ts.net (Funnel on)
|-- / proxy http://172.17.0.2:8080
```

Jika belum ada mapping, jalankan ulang:

```routeros
/container/shell [find where name=tailscale]
tailscale funnel --bg --https=443 http://172.17.0.2:8080
exit
```

> **⚠️ Service target harus `http://172.17.0.2:8080`** (veth app), **bukan `localhost`**. Tailscale berjalan di container terpisah dan mencapai app lewat bridge `containers`.

### B6.2 — DST-NAT lokal (opsional, untuk akses dari LAN)

```routeros
/ip firewall nat add chain=dstnat \
  protocol=tcp dst-address=192.168.2.1 dst-port=8080 \
  action=dst-nat to-addresses=172.17.0.2 to-ports=8080 \
  comment="Billas app via MikroTik LAN"
```

### B6.3 — Test dari RouterOS (internal)

```routeros
/tool fetch url="http://172.17.0.2:8080/health" mode=http
# status: finished

/tool fetch url="http://172.17.0.2:8080/ready" mode=http
# status: finished (200)
```

### B6.4 — 🆕 v4.4 — Test aset poster & halaman publik

```bash
# Aset poster dilayani Nginx (cache static) — lewat Funnel & internal
curl -s -o /dev/null -w "bri.png=%{http_code} type=%{content_type}\n" \
  https://billas-funnel.tailnet-anda.ts.net/assets/bri.png
curl -s -o /dev/null -w "danantara.png=%{http_code}\n" \
  https://billas-funnel.tailnet-anda.ts.net/assets/danantara.png
curl -s -o /dev/null -w "rnet.png=%{http_code}\n" \
  https://billas-funnel.tailnet-anda.ts.net/assets/rnet.png
# Ekspektasi: 200, image/png
```

```routeros
/tool fetch url="http://172.17.0.2:8080/assets/bri.png" mode=http
# status: finished
```

### B6.5 — Test dari publik (Tailscale Funnel) & LAN

```bash
curl -s https://billas-funnel.tailnet-anda.ts.net/health
curl -s https://billas-funnel.tailnet-anda.ts.net/ready
```

Ekspektasi `/ready`: `status=ok`, DB ok, migrations ok, **`qris_static` granular** (configured per payload).

LAN (jika DST-NAT dibuat): `http://192.168.2.1:8080/health`.

> **⚠️ Jika `curl` mengembalikan 502 atau timeout:**
> 1. Pastikan mapping Funnel ada (`tailscale funnel status`).
> 2. Pastikan app container `running` dan bisa diakses dari container tailscale (`wget -qO- http://172.17.0.2:8080/health`).
> 3. Pastikan DNS `billas-funnel.tailnet-anda.ts.net` resolve (cek via `nslookup`).
> 4. Jika Funnel baru diaktifkan, tunggu 1–2 menit propagation sertifikat TLS.

---

## ⏰ FASE B7 — Timezone, Cron Scheduler, dan Verifikasi Database

> **⚠️ Golden Rule #6 (tetap):** `CRON_HMAC_ENABLED` WAJIB `false` untuk Model C (scheduler RouterOS). Jika `true`, semua cron akan silent 401. Sistem tampak hidup tapi bisnis logic mati total. RouterOS **wajib** menggunakan `policy=read,write,policy,test` agar `/tool fetch` diizinkan.

> **📚 v4.4 — Catatan:** Fitur H **tidak menambah cron task**. TTL 15 menit transaksi QRIS ditangani task `order_expire` / `invoice_expire` yang sudah ada (`CRON_INTERVAL_ORDER_EXPIRE=900`). Tidak ada task `qris_dynamic`.

### B7.1 — Verifikasi Timezone Container

```routeros
/container/shell [find where comment="Billas app v4.4"]
php -r 'echo date_default_timezone_get() . " | " . date("Y-m-d H:i:s") . "\n";'
exit
```

**Ekspektasi:** `Asia/Jakarta | 2026-11-XX 19:XX:XX` (sesuai jam WIB). v4.4 punya dua lapis: env `TZ=Asia/Jakarta` + mount `php-timezone.ini` — keduanya harus konsisten.

### B7.2 — Buat Script & Scheduler (Metode Anti-Error)

**1. Buat Script (`billas-cron-script`):** *Ganti `<TOKEN_ANDA>` dengan `CRON_TOKEN` dari B4.2.*

```routeros
/system script add name=billas-cron-script policy=read,write,policy,test source="/tool fetch url=\"https://billas-funnel.tailnet-anda.ts.net/internal/cron/run\" http-method=post http-header-field=\"X-Cron-Token: <TOKEN_ANDA>,Content-Type: application/json\" http-data=\"{\\\"tasks\\\":[\\\"vouchers\\\",\\\"order_expire\\\",\\\"invoice_expire\\\",\\\"captive_sessions\\\",\\\"invoices\\\",\\\"isolir\\\",\\\"backup\\\",\\\"logs\\\"]}\" keep-result=no"
```

**2. Buat Scheduler (`billas-cron`):**

```routeros
/system scheduler add name=billas-cron interval=2m policy=read,write,policy,test comment="Billas v4.4 cron via Funnel" on-event="/system script run billas-cron-script"
```

> **⚠️ `policy=read,write,policy,test` wajib** — jika tidak, RouterOS akan memblokir script dengan error `not enough permissions (9)`.

### B7.3 — Test Cron & Intip Response (Wajib)

```routeros
/system script run billas-cron-script
:delay 3s
```

```routeros
/tool fetch url="https://billas-funnel.tailnet-anda.ts.net/internal/cron/run" http-method=post http-header-field="X-Cron-Token: <TOKEN_ANDA>,Content-Type: application/json" http-data="{\"tasks\":[\"vouchers\"]}" mode=https dst-path=cron-debug.json

:put [/file get [find where name="cron-debug.json"] contents]
```

**Ekspektasi Output:**
- `{"ok":true,"ran_at":"2026-11-XX...","tasks":{"vouchers":{"status":"ok",...}}}` = ✅ SUKSES
- `{"ok":true,...,"tasks":{"vouchers":{"status":"skipped","reason":"interval","interval":300}}}` = ✅ NORMAL (rate limit 5 menit)
- `{"error":"Unauthorized"}` = ❌ Token salah atau HMAC masih `true`
- `HTML 502 Bad Gateway` = ❌ Tailscale Funnel mati atau URL salah

### B7.4 — Verifikasi Database (Skema Aktual: `job_state`)

```routeros
/container/shell [find where comment="Billas app v4.4"]
```

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->query("SELECT task, last_run_at FROM job_state ORDER BY task LIMIT 1");
$r = $st->fetch(PDO::FETCH_ASSOC);
echo "Waktu App : " . date("Y-m-d H:i:s") . "\n";
echo "Waktu DB  : " . date("Y-m-d H:i:s", $r["last_run_at"]) . "\n";
'
exit
```

*Ekspektasidelis: `Waktu App` dan `Waktu DB` selisihnya hanya beberapa menit (scheduler jalan tiap 2 menit), dan **keduanya dalam zona WIB**.*

### B7.5 — Troubleshooting B7

| Gejala | Penyebab | Solusi |
|---|---|---|
| Scheduler `run-count` jalan, tapi DB *freeze* | Scheduler tidak punya izin `/tool fetch` | Ubah policy: `read,write,policy,test` |
| Error `not enough permissions (9)` | Policy Scheduler kurang | Sama seperti di atas |
| DB tetap *freeze* walau cron sukses | Waktu DB masih UTC | Lakukan B7.1 (Timezone) dengan benar |
| Error `no such column: last_run` | Skema DB berbeda | Gunakan `last_run_at` |
| Status selalu `"skipped"` | Rate limit 5 menit | Normal. Reset: `UPDATE job_state SET last_run_at = 0` |

### 🧹 B7.6 — Bersihkan File Debug

```routeros
/file remove [find where name~"cron-"]
/file remove [find where name~"ready"]
```

---

## ✅ FASE B8 — Verifikasi V1–V8 (Diperketat v4.4)

| # | Verifikasi | Perintah | Ekspektasi |
|---|---|---|---|
| **V1** | Tiga container running | `/container/print detail` | app + worker + tailscale `status=running`, uptime > 5 menit |
| **V2** | App reachable dari MikroTik | `/tool fetch url="http://172.17.0.2:8080/health"` | `finished` |
| **V3** | App reachable dari publik (Funnel) | `https://billas-funnel.tailnet-anda.ts.net/health` | `{"status":"ok"}` |
| **V4** | `/ready` 200 dengan `qris_static` granular | `https://billas-funnel.tailnet-anda.ts.net/ready` | `status=ok`, **`qris_static.configured=true`** (payload terisi), demo=false, **tanpa payload penuh** |
| **V5** | Login admin | `.../admin` → `admin` / password dari B4.3 | Dashboard tampil |
| **V6** | Cron berjalan & diproses app | `/system scheduler print detail where name=billas-cron` + `job_state` | `last-run < 3 menit` + task last_run terisi |
| **V7** | MikroTik API dari **worker** | `/container/shell` worker → `nc -zv 172.17.0.1 8728` | `connected` |
| **V8** | Worker heartbeat + flags + API Tester OFF + **Poster ON + seed qris_dynamic ada** | `php /app/bin/worker.php --health` + SQL settings | `{"status":"ok",...}` + flag lama benar + `features.api_tester=0` + `features.qris_dynamic_poster=1` + 8 seed ada |

> **⚠️ V4 & V8 adalah fondasi Bagian 3 & 4.** Jika `/ready` `qris_static.configured=false` → B5.9 (payload) belum selesai — Fitur H tidak akan berfungsi.

### B8.1 — Cek log bersih

```routeros
/file print where name~"app-"
```

```routeros
/container/shell [find where comment="Billas app v4.4"]
tail -100 /app/logs/app-$(date +%Y-%m-%d).log | grep -iE "\[ERROR\]|\[CRITICAL\]|SQLITE_BUSY|api.tester" || echo "CLEAN"
exit
```

Jika ada `SQLITE_BUSY` → WAL belum aktif; kembali ke B1.5.

### B8.2 — Cek Funnel tetap aktif setelah app up

```routeros
/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

Ekspektasi: mapping 443 → `172.17.0.2:8080` tetap ada.

### B8.3 — Verifikasi Fitur G terdaftar tapi OFF

```bash
curl -s -o /dev/null -w "admin/api-tester=%{http_code}\n" \
  https://billas-funnel.tailnet-anda.ts.net/admin/api-tester
# Ekspektasi: 302 (redirect login) atau 403
# TIDAK BOLEH 200 dengan form API Tester terbuka
```

### B8.4 — 🆕 v4.4 — Verifikasi aset poster & payload leak

```bash
# Aset poster accessible
for a in bri danantara rnet; do
  curl -s -o /dev/null -w "assets/$a.png=%{http_code}\n" \
    https://billas-funnel.tailnet-anda.ts.net/assets/$a.png   # ekspektasi 200
done

# Payload TIDAK boleh leak di /ready, /health, atau halaman publik
curl -s https://billas-funnel.tailnet-anda.ts.net/ready | grep -iE "000201|6304" && echo "❌ PAYMENT LEAK" || echo "✅ /ready CLEAN"
```

---

# 💾 FASE B9 — Snapshot, State File, Backup DB Offsite, Hardening (REVISI 4.0 v4.4)

> Prasyarat & langkah B9.0 (SSH key auth) **identik dengan Revisi 3.1** — B9.0.1 generate `ed25519`(fallback RSA 4096 untuk RouterOS < 7.15), B9.0.2–B9.0.3 upload + import key, B9.0.4 test tanpa password, B9.0.5 bersihkan file key di RouterOS. Ikuti Bagian 2 Revisi 3.1 jika belum.

## 📦 B9.1 — Backup RouterOS Config

```routeros
/system/backup/save name=after-billas-deployed-v44
/file print where name~"after-billas-deployed-v44"
```

```bash
mkdir -p ~/billas-offsite-backups/routeros-config
scp admin@192.168.2.1:after-billas-deployed-v44.backup \
    ~/billas-offsite-backups/routeros-config/

# Verifikasi > 0 bytes
ls -lh ~/billas-offsite-backups/routeros-config/
```

## 🗄️ B9.2 — Backup DB Billas (Offsite)

### B9.2a — Generate backup dari dalam container

```routeros
/container/shell [find where comment="Billas worker v4.4"]
php /app/bin/console backup
ls -la /data/backups/
exit
```

**Catat nama file persis** (RouterOS SCP **tidak** ekspansi wildcard → pakai nama persis, pelajaran v4.2).

### B9.2b — Download via SCP (nama file persis)

```bash
mkdir -p ~/billas-offsite-backups/db

ssh -i ~/.ssh/id_ed25519 admin@192.168.2.1 '/file print where name~"backups/billas"'

# loop eksplisit (SCOP wildcard TIDAK didukung RouterOS scp)
for f in billas-<TIMESTAMP>.db; do
    echo "→ $f"
    scp admin@192.168.2.1:disk1/billas/data/backups/"$f" ~/billas-offsite-backups/db/
done
```

### B9.2c — ⚠️ Verifikasi integritas **DI LINUX VM** (BUKAN di container)

> **🚨 Pelajaran v4.2:** PDO SQLite di container **auto-create** DB kosong jika path salah → `PRAGMA integrity_check` = `ok` (false positive). Verifikasi selalu di VM.

**Cara 1 — Python3 (paling mudah):**

```bash
cd ~/billas-offsite-backups/db/
python3 - <<'PY'
import sqlite3, os, glob
for p in sorted(glob.glob("*.db")):
    print(f"\n=== {p} ({os.path.getsize(p)} bytes) ===")
    try:
        db = sqlite3.connect(p)
        integrity = db.execute("PRAGMA integrity_check").fetchone()[0]
        tables    = db.execute("SELECT name FROM sqlite_master WHERE type='table'").fetchall()
        settings  = db.execute("SELECT COUNT(*) FROM settings").fetchone()[0]
        api_tester_tables = [t[0] for t in tables if 'api_tester' in t[0].lower()]
        # 🆕 v4.4 — verifikasi seed qris_dynamic ada
        qris_dyn = db.execute("SELECT COUNT(*) FROM settings WHERE key='features.qris_dynamic_poster' OR key LIKE 'qris_dynamic.%'").fetchone()[0]
        print(f"integrity  = {integrity}")
        print(f"tables     = {len(tables)}")
        print(f"settings   = {settings}")
        print(f"api_tester = {api_tester_tables or 'MISSING (v4.2 backup?)'}")
        print(f"qris_dynamic seeds = {qris_dyn} (harus 8 di v4.4)")
        if integrity != "ok" or len(tables) == 0 or settings == 0:
            print(f"❌ BACKUP INVALID")
        else:
            print(f"✅ VALID")
        db.close()
    except Exception as e:
        print(f"❌ ERROR: {e}")
PY
```

**Ekspektasi untuk backup v4.4 valid:**

```
integrity  = ok
tables     = 15–30
settings   = 40–55   (baseline v4.3 + 8 seed qris_dynamic)
api_tester = ['api_tester_runs']
qris_dynamic seeds = 8
✅ VALID
```

| Hasil | Artinya |
|---|---|
| `integrity=ok` + `tables>0` + `settings>0` + `api_tester_runs` ada + `qris_dynamic seeds=8` | ✅ Backup v4.4 **valid** |
| `qris_dynamic seeds < 8` | ⚠️ Backup dari pre-v4.4 atau migrasi 007 belum jalan — jalankan migrate, backup ulang |
| `api_tester=['MISSING']` | ⚠️ Backup v4.2 — **jangan restore ke produksi v4.4** |

### B9.2d — Offsite storage + checksum

```bash
cd ~/billas-offsite-backups/
sha256sum db/*.db routeros-config/*.backup | tee SHA256SUMS.txt
tar czf billas-backup-$(date +%Y%m%d)-v44.tar.gz db/ routeros-config/ SHA256SUMS.txt
# Checksum nanti: sha256sum -c SHA256SUMS.txt
```

## 🛡️ B9.3 — Hardening Pasca-Deploy (WAJIB Sebelum Bagian 3)

### B9.3.1 — Set `AUTO_SEED=0` (idempotency guard)

Test dulu via UI (ganti password, restart, login), lalu:

```routeros
/container/envs/set [find where name=billas-env and key=AUTO_SEED] value=0
/container/stop [find where comment="Billas app v4.4"]
:delay 3s
/container/start [find where comment="Billas app v4.4"]
:delay 25s

/container/envs/print detail where name=billas-env and key=AUTO_SEED
# Ekspektasi: value=0
```

> **⚠️ `AUTO_MIGRATE` tetap `1`** — migration harus idempotent dan dibutuhkan saat update image nanti.

### B9.3.2 — Verifikasi & mitigasi boot order

```routeros
/system/backup/save name=pre-reboot-test-v44
/system reboot
```

Setelah RouterOS up (~2 menit):

```routeros
/container/print detail
/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

**Jika app/worker crash atau Funnel hilang** setelah reboot → boot order **gagal** / persistensi belum benar → mitigasi (identik v4.3 Revisi 3.1):

```routeros
# Opsi A — Hapus start-on-boot dari app, pakai scheduler
/container/set [find where comment="Billas app v4.4"] start-on-boot=no

/system scheduler add name=billas-start-app \
  start-time=startup \
  interval=0s \
  policy=read,write \
  comment="Start app setelah worker up" \
  on-event="/container/start [find where comment=\"Billas worker v4.4\"]; :delay 30s; /container/start [find where comment=\"Billas app v4.4\"]"
```

### B9.3.3 — Konfirmasi timezone

```routeros
/container/shell [find where comment="Billas app v4.4"]
php -r 'echo date_default_timezone_get() . " | " . date("Y-m-d H:i:s") . "\n";'
exit
# Ekspektasi: Asia/Jakarta
```

## 📝 B9.4 — Update `BILLAS-DEPLOY-STATE.md` (Template v4.4)

```markdown
# Billas v4.4 — State Deployment (Tailscale Funnel)

Tanggal      : <YYYY-MM-DD>
Perangkat    : Lenovo ThinkCentre M73 x86, RouterOS 7.20.2
Resource     : RAM 8 GB, CPU 4 core, SSD 500 GB
Versi Billas : 4.4 (Fitur G API Tester + Fitur H QRIS Dinamis Terkunci & Poster)
Tag image    : billas-app v4.4 & billas-worker v4.4 (SAMAKAN)

## ============ TAILSCALE ============
- Tailnet    : <tailnet-anda>.ts.net
- Node       : billas-funnel
- Public URL : https://billas-funnel.<tailnet-anda>.ts.net
- Funnel     : 443 -> http://172.17.0.2:8080
- TS_AUTHKEY : <di password manager>
- Persistensi: <Cara 1 BERHASIL / Cara 2 MANUAL setelah restart>
- Rotasi key : setiap 90 hari (next: <YYYY-MM-DD>)

## ============ JARINGAN ============
- Bridge containers : 172.17.0.1/24
- veth-app          : 172.17.0.2/24
- veth-worker       : 172.17.0.3/24
- veth-ts           : 172.17.0.4/24
- NAT container     : 172.17.0.0/24 -> WAN (masquerade)
- DST-NAT LAN       : 192.168.2.1:8080 -> 172.17.0.2:8080

## ============ CONTAINER ============
- app       : billas-app v4.4    @ 172.17.0.2, mem 1G, user=root (FPM83 + Nginx + OpenRC)
- worker    : billas-worker v4.4 @ 172.17.0.3, mem 512M (php:8.3-cli-alpine)
- tailscale : tailscale          @ 172.17.0.4, mem 256M
- (billas-cloudflared TIDAK dipakai — ingress via Tailscale Funnel)

## ============ STORAGE ============
- disk1/billas/{app-root, worker-root, tailscale, data, logs, backups}
- DB   : disk1/billas/data/billas.db (+ .db-wal + .db-shm)
- Log  : disk1/billas/logs/app-YYYY-MM-DD.log
- TZ   : disk1/billas/php-timezone.ini -> /usr/local/etc/php/conf.d/zz-timezone.ini
- Aset poster di dalam image: /app/public/assets/{bri,danantara,rnet}.png

## ============ ENDPOINT ============
- Public        : https://billas-funnel.<tailnet-anda>.ts.net
- Health/Ready  : .../health, .../ready   (ready memuat status qris_static granular)
- Admin         : .../admin
- Simulator     : .../admin/simulator        [OFF di production]
- API Tester    : .../admin/api-tester       [OFF di production]
- 🆕 Poster     : /portal/payment-status/{tx}, /voucher/{orderId}, /wifi/voucher/{orderId} (route lama, + poster)
- 🆕 Aset       : /assets/{bri,danantara,rnet}.png
- Cron          : .../internal/cron/run

## ============ SECRETS (di password manager) ============
- SESSION_SECRET, ENCRYPTION_KEY, CRON_TOKEN, WEBHOOK_SECRET
- ADMIN_PASSWORD, MIKROTIK_PASS (user billing-api), SSH_KEY
- 🆕 QRIS_STATIC_PAYLOAD (payload merchant — SECRET, JANGAN di catat di sini)

## ============ SETTINGS BASELINE v4.4 ============
features.api_tester              = 0   ← WAJIB 0
features.qris_dynamic_poster     = 1   ← v4.4 default ON
features.hotspot_calendar_expiry = 1
features.persistent_account      = 1
features.subscription_paid_until = 1
features.pppoe_qris_unique       = 1
features.wifi_captive_portal     = 1
features.webhook_simulator       = 0
api_tester.allow_production_requests = 0  ← WAJIB 0
payment.default_gateway = qris_static
payment.fallback_chain  = qris_static
qris_dynamic.poster_brand     = R.NET WIFI
qris_dynamic.poster_show_nmid = 1
qris_dynamic.poster_show_base = 1
qris_dynamic.poster_show_unique = 1
qris_static.payload = <ada/panjang N — JANGAN catat isinya>
wifi.ssid / wifi.allowed_ssids = RTRWNET

## ============ ENVLIST KRITIS ============
- APP_ENV=production, APP_DEBUG=false, ALLOW_HTTP_IN_PRODUCTION=false
- CRON_HMAC_ENABLED = false   ← JANGAN diubah (Model C)
- AUTO_MIGRATE = 1
- AUTO_SEED = 0               ← WAJIB 0
- MIKROTIK_USER = billing-api
- FEATURE_API_TESTER = false
- API_TESTER_ALLOW_PRODUCTION_REQUESTS = false
- 🆕 FEATURE_QRIS_DYNAMIC_POSTER = true
- 🆕 QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION = true
- 🆕 QRIS_STATIC_UNIQUE_CODE = true   ← WAJIB true (rekonsiliasi nominal tepat)

## ============ ATURAN OPERASIONAL ============
- Start: worker dulu → app; Stop: app dulu → worker
- Settings via Admin UI, bukan envlist (DB menang untuk feature flags)
- SQL ubah settings = dot-notation (B5.7); rows=0 = key salah
- CRON_HMAC_ENABLED = false
- Setiap restart tailscale: CEK tailscale funnel status
- Nominal yang dibayar = payable (Tag 54), bukan base. Rekonsiliasi tolak amount ≠ persis
- Jangan konfirmasi transaksi expired (beri kode unik baru: pelanggan klik Bayar lagi)
- Jangan aktifkan Simulator / API Tester di production
- Jangan log/echo qr_string atau QRIS_STATIC_PAYLOAD

## ============ KNOWN LIMITATIONS ============
- Funnel tidak persisten default → Cara 2 manual setelah restart
- Boot order container TIDAK dijamin RouterOS
- URL Funnel = *.ts.net (tidak bisa domain kustom); 1 hostname per node; port 443/8443/10000; beta
- Payload kosong → qris_static tidak configured (fail-safe), /ready tidak sehat
```

## ✅ B9.5 — Checklist Keberhasilan FASE B9

- [ ] **B9.0** SSH key auth berfungsi, file key di RouterOS dibersihkan
- [ ] **B9.1** `after-billas-deployed-v44.backup` downloaded
- [ ] **B9.2a** `console backup` sukses, nama file persis dicatat
- [ ] **B9.2c** ⭐ Integrity check di VM: `ok`, `tables>0`, `settings>0`, **`api_tester_runs` ada**, **seed `qris_dynamic` = 8**
- [ ] **B9.2d** SHA256 checksum tercatat
- [ ] **B9.3.1** `AUTO_SEED=0`, login admin password baru berhasil
- [ ] **B9.3.2** Boot order + Funnel diverifikasi pasca-reboot
- [ ] **B9.3.3** Timezone PHP `Asia/Jakarta`
- [ ] **B9.4** `BILLAS-DEPLOY-STATE.md` v4.4 lengkap

## 🛠️ Troubleshooting Cepat FASE B9

| Gejala | Penyebab | Solusi |
|---|---|---|
| `scp error: billas-*.db: no such file` | RouterOS tidak expand wildcard | Pakai nama file persis (B9.2b) |
| `could not find driver` di VM | `php-sqlite3` tidak ter-install | Pakai Python3 (B9.2c) |
| Integrity check ok tapi tables=0 | Verifikasi DB kosong (path salah) | Ulangi B9.2c **di VM** |
| `qris_dynamic` seeds < 8 | Migrasi 007 belum jalan | `php bin/console migrate`, cek log, backup ulang |
| Login admin gagal setelah restart | `AUTO_SEED=1` overwrite password | Set `AUTO_SEED=0` (B9.3.1) |
| App crash loop setelah reboot | Boot order | Terapkan B9.3.2 Opsi A |
| Funnel hilang setelah reboot | Funnel tidak persisten | Re-run `tailscale funnel ...` |
| **App crash loop: "Fitur API Tester aktif..."** | flag G tanpa allow | `FEATURE_API_TESTER=false`, restart |
| **🆕 `/ready` qris_static configured=false** | Payload kosong | Isi `QRIS_STATIC_PAYLOAD` (B5.9) — TIDAK crash; gateway lain jalan |
| **🆕 Aset poster 404** | Aset tidak di-COPY ke image | Rebuild (B1.3) — jangan hotpatch container |

---

## ✅ Syarat GO — Lanjut ke Bagian 3

**Semua wajib ✅:**

| # | Syarat | Bukti |
|---|---|---|
| 1 | **V1–V8 Bagian 2** ✅ (V8: flags lama + `features.api_tester=0` + `features.qris_dynamic_poster=1` + 8 seed) | Checklist B8 |
| 2 | Funnel aktif → `172.17.0.2:8080` + persistensi (Cara 1/2) | `tailscale funnel status` |
| 3 | `/health` & `/ready` 200 dari publik; `/ready` `qris_static.configured=true`, tanpa payload leak | curl |
| 4 | Login admin berhasil dengan password produksi | Browser |
| 5 | Worker `--health` OK | Shell worker |
| 6 | 5 feature flags v4.2 ON + simulator/API Tester OFF + poster ON | SQL B5.9 |
| 7 | Tabel `api_tester_runs` ada, count=0; audit `api_tester.dispatch`=0 & `qris_dynamic.created`=0 | SQL B5.9 |
| 8 | Tag image worker = app = **v4.4** | `docker images` |
| 9 | Aset `/assets/{bri,danantara,rnet}.png` = 200 (atau fallback teks tercatat) | curl B8.4 |
| 10 | `qris:inspect --payload-file` menampilkan Tag 01=11, Tag 59, NMID, CRC valid | B5.9 Langkah 7 |
| 11 | Format key settings dicatat (dot/snake) | B5.7 |
| 12 | `CRON_HMAC_ENABLED=false`; cron `< 3 menit`; timezone `Asia/Jakarta` | B7/B9.3 |
| 13 | Integrity backup di VM ok + seed qris_dynamic = 8 | B9.2c |
| 14 | `AUTO_SEED=0` + boot order aman | B9.3 |
| 15 | `BILLAS-DEPLOY-STATE.md` v4.4 lengkap | File lokal |

**Jika ada yang ❌:** sebutkan nomor B9.x + gejala → saya bantu troubleshoot spesifik.

**Jika semua ✅, ketik:**
> **"Lanjut Bagian 3"**

---

> **Versi 4.0 — Bagian 2 v4.4** — terakhir diperbarui: 2026-11-23
> **Berdasarkan:** README v4.4 + dokumen v4.4-final-unified + Master Guide v1.3 + Tutorial Revisi 3.1
> **Fokus:** Fitur H QRIS Dinamis Terkunci + Poster (fail-safe), envlist lengkap v4.4, guard 4-test, `/ready` granular, aset poster, `qris:inspect`

# 🧪 BILLAS v4.4 — BAGIAN 3 dari 4 — **REVISI 4.0**
## **Feature Testing T2–T11, Guards W9–W43, Backup/Restore, Admin Dashboard (C17), Customer Portal E2E (C18), Polling & UX (C19)**

> **📌 Tentang Revisi 4.0 (Bagian 3):** Menggabungkan seluruh fase testing v4.3 (T2–T10 + W9–W38 + C17–C19) dengan tambahan v4.4:
> 1. **🆕 C10b — T11: Fitur H QRIS Dinamis Terkunci + Poster** (CLI `qris:inspect`, invoice E2E, hotspot/captive, scan e-wallet, rekonsiliasi nominal tepat)
> 2. **🆕 C12d — W39–W43: Guards Fitur H** (payload anti-leak, QR invoice wajib login, poster tidak mengubah QR, logo fallback, demo guard)
> 3. **C9 diperluas** — kolom Base / Payable / Unique di rekonsiliasi; tolak amount ≠ persis
> 4. **W19 ditulis ulang** — fail-safe (bukan fail-boot)
> 5. **Label Fitur D vs Fitur H** wajib dibedakan di UI

> **✅ Prasyarat Bagian 3:** Semua syarat GO Bagian 2 terpenuhi (V1–V8, B9.0–B9.5), Funnel persistensi terverifikasi, `/ready` `qris_static.configured=true`, **`QRIS_STATIC_UNIQUE_CODE=true`**, backup DB pre-testing tersedia, `CRON_HMAC_ENABLED=false`, `AUTO_SEED=0`, timezone `Asia/Jakarta`, format key settings dicatat (B5.7).

> **📖 Konvensi:** `<tailnet>` = nama tailnet Anda. URL publik: `https://billas-funnel.<tailnet>.ts.net`. Lab LAN: `http://192.168.2.1:8080`. Cookie admin di `cookies.txt` untuk test curl admin.

> **⚠️ Aturan Emas Bagian 3 (produksi):**
> 1. Settings via **Admin → Pengaturan**, bukan envlist. Format key mengikuti baseline **B5.7**.
> 2. Semua SQL pakai **prepared statement**, dot-notation (sesuai B5.7).
> 3. Worker dicek via `worker.php --health`, bukan log.
> 4. Simulator & API Tester: **CLI di container** atau aktifkan sebentar lalu matikan.
> 5. **Nominal test kecil** (Rp 1.000–5.000) — sekali lagi: **nominal yang dibayar = payable (base + kode unik)**, bukan base.
> 6. Setiap test yang mengubah data produksi **wajib punya rollback**.
> 7. **Backup DB sebelum C3.**
> 8. `tailscale funnel status` sebelum & sesudah setiap restart tailscale.
> 9. `CRON_HMAC_ENABLED=false`.
> 10. `FEATURE_API_TESTER=false` & `FEATURE_WEBHOOK_SIMULATOR=false` default; **Fitur H boleh test di production karena hanya GET/POST route lama + nominal kecil — tapi ikuti rollback tiap skenario.**

---

## 📌 3.1 — Baseline Produksi v4.4 (Wajib Diketahui)

| Item | Nilai |
|---|---|
| Versi Billas | **v4.4** (Fitur + H) |
| Public URL | `https://billas-funnel.tailnet-anda.ts.net` |
| Container app / worker / ts | `172.17.0.2:8080` / `172.17.0.3` / `172.17.0.4` |
| Funnel mapping | `443 -> http://172.17.0.2:8080` |
| MikroTik API | `172.17.0.1:8728`, user `billing-api` |
| DB path | `disk1/billas/data/billas.db` (+ `-wal`, `-shm`) |
| PPPoE server | `BR--PPPOE` & `VLAN 100 PPPOE`, profile `PAKET 5–100MBPS` |
| Cron | `billas-cron` interval 2m via Funnel, HMAC OFF |
| Edge protection | **TIDAK ADA WAF/DDoS** — guard di level aplikasi |
| Feature flags | 5 v4.2 ON, simulator OFF, API Tester OFF, **poster ON** |
| **🆕 Fitur H** | **ON** (`features.qris_dynamic_poster=1`), `QRIS_STATIC_UNIQUE_CODE=true`, payload terisi |
| Tabel | `api_tester_runs` (count=0), seed `qris_dynamic.*` (8 key) |

**Sebelum testing, backup DB + download:**

```routeros
/container/shell [find where comment="Billas worker v4.4"]
php /app/bin/console backup
ls -la /data/backups/
exit
```

```bash
scp admin@192.168.2.1:disk1/billas/data/backups/billas-<TIMESTAMP>.db ./billas-backup-pre-C3-v44.db
```

---

# 🎯 FASE C1 — T1: Setup Hotspot MikroTik (Fondasi T3, T6, T7)

**Identik dengan Revisi 3.1** — ringkasan langkah:

### C1.1 — Buat hotspot server di VLAN 200 HS

```routeros
/ip address print where interface~"HS|hotspot"
/ip address add address=192.168.200.1/24 interface=<VLAN200_HS_interface>
/ip pool add name=hs-pool ranges=192.168.200.10-192.168.200.254
/ip dhcp-server add interface=<VLAN200_HS_interface> address-pool=hs-pool name=dhcp-hs disabled=no
/ip dhcp-server network add address=192.168.200.0/24 gateway=192.168.200.1 dns-server=192.168.200.1
/ip hotspot profile add name=hsprof1 hotspot-address=192.168.200.1 dns-name=hotspot.local login-by=http-chap,http-pap html-directory=hotspot
/ip hotspot add name=hs-vlan200 interface=<VLAN200_HS_interface> address-pool=hs-pool profile=hsprof1 disabled=no
```

> **⚠️ FIX v4.2 (tetap):** **Jangan** set `dns-name` ke FQDN publik (`*.ts.net`) — loop redirect.

### C1.2 — Walled garden ke Billas

```routeros
/ip hotspot walled-garden add dst-host=billas-funnel.<tailnet>.ts.net comment="Billas Funnel"
/ip hotspot walled-garden ip add dst-address=172.17.0.2 action=accept comment="Billas app direct"
```

### C1.3 — Custom login.html redirect ke Billas

Upload `login.html` ke `hotspot/login.html`:

```html
<html>
<head>
<meta http-equiv="refresh" content="0; url=https://billas-funnel.<tailnet>.ts.net/wifi?router_id=1&amp;ssid=RTRWNET&amp;client_ip=$(ip)&amp;client_mac=$(mac)">
</head>
<body>Mengalihkan ke portal WiFi...</body>
</html>
```

### C1.4 — Verifikasi

```routeros
/ip hotspot print
/ip hotspot profile print
```

**Pass criteria C1:**
- [ ] Hotspot `hs-vlan200` running
- [ ] DHCP pool berfungsi (192.168.200.x)
- [ ] Walled garden Funnel URL ada
- [ ] `login.html` redirect ke `/wifi` dengan parameter benar

---

# 🎯 FASE C2 — T2: Buat & Kelola Paket Produksi

**Identik dengan Revisi 3.1:**

### C2.1 — Aturan Emas Durasi

| Mode Durasi | `Nilai durasi` & `Satuan durasi` | `Hari kalender` |
|---|---|---|
| **`Uptime`** | ✅ **WAJIB DIISI** (mis. `1` `hours`) | ❌ **WAJIB `0`** |
| **`Calendar`** | ❌ **WAJIB `0`** (atau kosong) | ✅ **WAJIB DIISI** (mis. `30`) |

### C2.2 — Verifikasi profil MikroTik (Winbox)

Hotspot: **IP → Hotspot → User Profiles**; PPPoE: **PPP → Profiles** (mis. `PAKET 10MBPS`).

### C2.3 — Buat 4 paket via Admin

| Paket | Tipe | Harga | Mode | Nilai | Satuan | Hari kal. | Profile | Aktif | Captive |
|---|---|---|---|---|---|---|---|---|---|
| `HS-1Jam` | Hotspot | 1000 | Uptime | 1 | hours | 0 | `default` | ✅ | ✅ |
| `HS-1Hari` | Hotspot | 5000 | Calendar | 0 | days | 1 | `default` | ✅ | ✅ |
| `PPPoE-10M-1Bulan` | PPPoE | 150000 | Calendar | 0 | days | 30 | `PAKET 10MBPS` | ✅ | ❌ |
| `PPPoE-20M-1Bulan` | PPPoE | 200000 | Calendar | 0 | days | 30 | `PAKET 20MBPS` | ✅ | ❌ |

### C2.4 — Verifikasi DB

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->query("SELECT id,name,type,price,duration_mode,available_on_captive,active FROM packages ORDER BY id");
foreach ($st as $r) echo json_encode($r)."\n";
'
exit
```

Ekspektasi: 4 baris; `HS-*` captive=1; `PPPoE-*` captive=0.

### C2.5 — Verifikasi portal publik

1. `https://billas-funnel.<tailnet>.ts.net/` → hanya `HS-*`
2. `/wifi?...` → hanya `HS-*`
3. `PPPoE-*` **tidak tampil** di kedua portal

### C2.6 — Edit & toggle active — harga 1000→1500→1000; nonaktifkan HS-1Hari → hilang dari portal; aktifkan → muncul.

### C2.7 — Validasi `mikrotik_profile` (gap known)

Buat paket dengan profile tidak ada → order → `pushed_to_router=0`, retry_queue menampung. **Verifikasi manual profile sebelum go-live.**

**Pass criteria T2:**
- [ ] 4 paket tersimpan benar
- [ ] Cesium HS tampil, PPPoE tidak
- [ ] Edit harga tersimpan
- [ ] `mikrotik_profile` salah → retry queue, bukan crash
- [ ] Toggle active berfungsi

---

# 🎫 FASE C3 — T3: Hotspot Voucher Flow + Polling

**Identik dengan Revisi 3.1** — langkah inti:

### C3.1 — Order dari portal publik
`/` → paket `HS-1Jam` → Beli → catat **nominal unik** (payable), order ID, halaman QRIS.

### C3.2 — Verifikasi polling aktif — `data-status-url` ~3–5 detik; countdown berkurang.

### C3.3 — Konfirmasi manual — **Admin → Rekonsiliasi** → cari **payable** → Konfirmasi.

> **🆕 v4.4 — Catatan penting:** Nominal yang muncul di rekonsiliasi adalah **payable** (base + kode unik, mis. 1055), bukan base (1000). Kolom **Base / Payable / Unique** kini tersedia (lihat C9).

### C3.4 — Verifikasi auto-redirect ≤ 10 detik ke `/voucher/<orderId>`.

### C3.5 — Verifikasi push worker — voucher di DB (`pushed_to_router=1`) + `/ip hotspot user` (`limit-uptime=1h`) + `worker.php --health`.

### C3.6 — Login hotspot nyata — `http://192.168.200.1/login`, kode = username = password.

### C3.7 — Copy button — klik Salin → paste → sama.

### C3.8 — Filter & manual revoke di `/admin/vouchers`

Cabut voucher → DB `revoked=1, revoke_reason=manual` → MikroTik `disabled=yes` → login gagal.

**Pass criteria T3:** (12 checkbox, idem Revisi 3.1): order nominal unik, polling, countdown, redirect ≤10s, voucher 8-char, push ≤60s, login OK, copy OK, filter OK, revoke OK, worker OK.

**Rollback:** hapus voucher & order test, remove hotspot user.

---

# 👤 FASE C4 — T4: PPPoE Customer + Customer Portal E2E

**Identik dengan Revisi 3.1** — langkah inti:

### C4.1 — Buat customer (`PPPOE-TEST-01`, portal password, paket PPPoE-10M).

### C4.2 — Verifikasi customer + push (`/ppp secret` profile `PAKET 10MBPS`, disabled=no).

### C4.3 — Generate invoice bulanan via Admin.

### C4.4–C4.5 — Portal login (`PPPOE-TEST-01` or phone) → `/portal/check`: header, stat card, callout invoice, riwayat, QRIS teaser.

> **🆕 v4.4 — Teaser label:** teaser QRIS memakai label **"QRIS Unik (Bayar Manual)"** — jangan tertukar dengan Fitur H. Invoice pay flow memakai **"QRIS Dinamis Terkunci (Nominal Otomatis)"**.

### C4.6–C4.8 — Invoice detail → Bayar (gateway Otomatis) → `/portal/payment-status/<trx>` → QR + polling → konfirmasi admin (payable) → state "Pembayaran diterima" ≤ 10 detik.

> **🆕 v4.4:** Halaman payment-status kini menampilkan **poster** (header BRI/Danantara/R.NET WIFI, QR, merchant, NMID, nominal terkunci, tagihan base, kode unik). Detail lengkap di **C10b**.

### C4.9 — `paid_until` diperpanjang, `service_guaranteed_until ≥ paid_until`.

### C4.10–C4.12 — Mark-paid, status quick change (Isolir/Aktif/Nonaktif → push), edit customer.

**Pass criteria T4:** (11 checkbox, idem Revisi 3.1 + label Fitur D/H benar).

**Rollback:** hapus invoice + customer + `/ppp secret remove`.

---

# 💳 FASE C5 — T5: QRIS Unik + Garansi + Rekonsiliasi Manual

**Identik dengan Revisi 3.1**, dengan tambahan label:

### C5.1–C5.5 — `auto_create` ON; admin create/regenerasi QRIS unik; QR tampil di portal; simulasi PAID via CLI → `paid_until` + garansi.

> **🆕 v4.4 — Kontras penting dengan Fitur H:** QRIS unik (Fitur D) memakai `QrisUtil::withoutAmount` — **Tanpa Tag 54** (nominal diisi manual di e-wallet) dan direkonsiliasi **manual** berdasarkan jumlah pelanggan isi. QRIS Dinamis Terkunci (Fitur H) memakai `QrisUtil::withAmount` — dengan **Tag 54 payable terkunci**. Perilaku scan beda: QRIS D **tidak mengunci** nominal; QRIS H **mengunci** nominal.

### C5.6–C5.11 — Manual reconciliation (`Nominal` + `Ref. mutasi`), garansi aktif/lampau → isolir behavior, reaktivasi, deactivate, audit trail.

**Pass criteria T5:** (11 checkbox, idem Revisi 3.1 + label UI "QRIS Unik (Bayar Manual)" vs "QRIS Dinamis Terkunci (Nominal Otomatis)").

**Rollback:** idem Revisi 3.1 — restore status/paid_until, enable secret.

---

# 📶 FASE C6 — T6: Captive Portal via VLAN 200 HS + WiFi Polling

**Identik dengan Revisi 3.1**, dengan tambahan poster:

### C6.1 — Portal dari klien hotspot: `/wifi?router_id=1&ssid=RTRWNET&client_ip=...&client_mac=...` → branding RTRWNET, paket `HS-*`.

### C6.2–C6.4 — Pilih paket → QRIS (`/wifi/qris/<orderId>` → **🆕 poster Fitur H**) → nominal unik (payable) → konfirmasi admin → **auto-redirect** ke `/wifi/voucher/<orderId>` ≤ 10 detik.

### C6.5–C6.10 — Password 8-char tanpa ambigu, copy button, DB `source=captive_portal`, push, login nyata, Session page (5 stat cards, filter).

**Pass criteria T6:** (9 checkbox, idem Revisi 3.1 + poster tampil di halaman QRIS captive).

**Rollback:** idem Revisi 3.1.

---

# ⏰ FASE C7 — T7: Expire & Revoke (Worker Disable) + Manual Revoke

**Identik dengan Revisi 3.1:**

### C7.1–C7.4 — Expire 2 voucher via SQL (`expires_at` -10s) → `cron:run --tasks=vouchers --force` → `revoke_reason` beda (uptime vs calendar) → MikroTik disabled=yes.

### C7.5 — Admin manual revoke → DB + MikroTik + badge `dicabut` + login gagal.

### C7.6 — WiFi sessions merefleksikan status.

**Pass criteria T7:** (5 checkbox, idem Revisi 3.1).

---

# ⚡ FASE C8 — T8: Webhook Simulator (UI Form + CLI)

**Identik dengan Revisi 3.1** — jangan diekspos publik; aktifkan sebentar.

### C8.1 — Aktifkan simulator (sementara via SQL settings + restart app):

```sh
php -r '$db=new PDO("sqlite:/data/billas.db"); $db->prepare("UPDATE settings SET value=? WHERE key=?")->execute(["1","features.webhook_simulator"]);'
```

### C8.2–C8.15 — PAID bypass; context links; sign mode; amount mismatch (reorder tetap pending, tidak ada voucher); sign tanpa kredensial; rate limit 20/menit → 429; signature masking; idempotency (1 voucher); `/admin/simulator/runs` JSON; target invoice; EXPIRED/FAILED; idempotensi via webhook publik (1 voucher, 1 webhook_event); header `X-Billas-Simulated` ditolak; run history table.

### C8.16 — Matikan simulator + cleanup + restart + verifikasi `/admin/simulator` 403/redirect.

**Pass criteria T8:** (15 checkbox, idem Revisi 3.1).

---

# 💰 FASE C9 — T9: Rekonsiliasi Batch & Preview

Langkah dasar identik Revisi 3.1 — dengan **diperluas untuk Fitur H**:

### C9.1 — Preview mode — 3 order pending → centang → **Pratinjau terpilih** → tabel hasil; DB masih pending.

**🆕 v4.4 — Verifikasi kolom baru di setiap baris pratinjau/rekonsiliasi:**

- [ ] Kolom **Base** (mis. 1000)
- [ ] Kolom **Payable** (mis. 1055) — inilah yang dibayar
- [ ] Kolom **Unique** (mis. 55)
- [ ] Kolom **Merchant Ref** / Gateway / Status / Expires

### C9.2 — Batch apply → 3 order paid → worker push 3 voucher ≤ 60 detik.

> **🆕 v4.4 — Konfirmasi menolak amount tidak sama persis:** Coba konfirmasi baris dengan nominal **base** (mis. 1000) padahal `payment_transactions.amount`=1055 → **harus ditolak** dengan pesan eksplisit. Byte persis: `processInvoice` / `confirmManual` bandingkan `===`. Detail penuh di C10b.

### C9.3 — Batch textarea — 2 referensi → Pratinjau → Terapkan → paid.

### C9.4 — Days filter — 30 hari ↔ 7 hari → stat card berubah.

### C9.5 — Unmatched webhooks — POST webhook referensi tidak ada → admin "Webhook tidak cocok" muncul catatan `order_not_found`.

### C9.6 — Single confirm — hanya 1 baris paid.

### C9.7 — CLI helpers — `status`, `cron:list`, `qris:create --all qris_static`.

**Pass criteria T9:** (8 checkbox idem + 1 mark kolom Base/Payable/Unique + 1 mark tolak amount salah = **10 checkbox**).

---

# 🆕 FASE C10 — T10: Fitur G Gateway API Tester

**Identik dengan Revisi 3.1** — default OFF, test dengan aktivasi sementara:

### C10.1 — `/admin/api-tester` → 302/403 (bukan 200).

### C10.2–C10.4 — Enable via SQL + restart → CLI `api:tester xendit GET v2/balance` (masking Authorization **\*\*\*MASKED\*\*\***, audit `api_tester.dispatch`), POST `qr_codes`, endpoint tanpa kredensial error eksplisit.

### C10.5 — SSRF guard — semua URL absolut (`http://`, `https://`, `//`, `169.254.169.254`, `localhost`) ditolak 400.

### C10.6–C10.10 — Masking response viewer + DB + `/admin/api-tester/runs`; UI form (provider dropdown, whitelist hints, response viewer, riwayat 20 run); audit trail.

### C10.11 — Fail-fast guard — flag ON tanpa allow → crash loop log `api tester|fail-fast`; reset → normal.

### C10.12 — Matikan Fitur G + cleanup (runs ≥ 1 jam dihapus opsional).

**Pass criteria T10:** (11 checkbox, idem Revisi 3.1).

---

# 🆕 FASE C10b — T11: Fitur H — QRIS Dinamis Terkunci + Poster (BARU v4.4)

> **⚠️ Fitur H dijalankan dengan scan nyata e-wallet (GoPay / OVO / M-Banking) menggunakan nominal KECIL.** Backup DB (C baseline) sebelum mulai. Setiap test yang mengubah data wajib punya rollback.

### C10b.1 — T11.A — Verifikasi Fitur H ON & payload configured

```bash
curl -s https://billas-funnel.<tailnet>.ts.net/ready | grep -o "qris_static[^}]*}"
# Ekspektasi: "configured":true,"demo":false
```

```routeros
/container/shell [find where comment="Billas app v4.4"]
php -r '
$db = new PDO("sqlite:/data/billas.db");
foreach ($db->query("SELECT key,value FROM settings WHERE key LIKE \"qris_dynamic.%\" OR key=\"features.qris_dynamic_poster\" ORDER BY key") as $r)
    echo $r["key"]."=".$r["value"]."\n";
'
exit
```

Ekspektasi: 8 seed sesuai B5.5; `features.qris_dynamic_poster=1`.

### C10b.2 — T11.B — CLI `qris:inspect` (payload file)

```routeros
/container/shell [find where comment="Billas app v4.4"]
php -r 'file_put_contents("/tmp/p.txt", trim(shell_exec("php -r \"echo getenv(\\\"QRIS_STATIC_PAYLOAD\\\");\"")));'
php /app/bin/console qris:inspect --payload-file=/tmp/p.txt
rm -f /tmp/p.txt
exit
```

**Verifikasi:**
- [ ] Tag 01 = **11** (asli statis)
- [ ] Tag 59 = nama merchant Anda
- [ ] Tag 26 sub 01 = NMID Anda (boleh tampil)
- [ ] **CRC valid**
- [ ] **Payload penuh tidak tampil di output** (hanya field di atas)

### C10b.3 — T11.C — Invoice E2E 150000 → payable (UAT utama)

1. Customer login (`PPPOE-TEST-01`) → invoice / buat invoice test kecil (mis. **150000** atau lebih aman: buat paket test 1000).
2. `GET /portal/invoice/{id}` → klik **Bayar**.
3. `POST /portal/pay/{id}` → redirect `GET /portal/payment-status/{tx}`.
4. **Verifikasi poster:**
   - [ ] Header: logo BRI + Danantara + R.NET WIFI (atau fallback teks — tanpa 500)
   - [ ] **QR tampil sebagai gambar** (`qr_data_uri`), bukan teks `qr_string`
   - [ ] **Merchant** = dari Tag 59 `qr_string` (bukan hardcode), NMID = dari Tag 26
   - [ ] **Nominal: Rp <payable> (Terkunci Otomatis)** — mis. 150055
   - [ ] **Tagihan: Rp <base>** — mis. 150000
   - [ ] **Kode unik: <payable − base>** — mis. 55
   - [ ] Countdown tampil (TTL 15 menit default)
   - [ ] **Tidak ada teks `000201...` / `6304...` di HTML** (`view-source:`)
5. **Scan dengan e-wallet nyata (GoPay / OVO / M-Banking):**
   - [ ] **Nominal terkunci** — tidak bisa diubah di e-wallet (Tag 01 12)
   - [ ] **Merchant + NMID** tampil sesuai poster
   - [ ] **Nominal e-wallet = payable** (mis. 150055)
   - [ ] Bayar ≤ **nominal kecil** → sukses
6. **Verifikasi DB:**

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->prepare("SELECT merchant_ref, amount, json_extract(payload,\"$.base_amount\") AS base, json_extract(payload,\"$.unique_code\") AS uniq, json_extract(payload,\"$.demo\") AS demo, status FROM payment_transactions ORDER BY id DESC LIMIT 1");
$r = $st->fetch(PDO::FETCH_ASSOC);
echo json_encode($r)."\n";
// Ekspektasi: amount = payable; base = base; unique = amount - base; demo false
'
exit
```

7. **Rekonsiliasi:**
   - [ ] `GET /admin/reconciliation` → baris transaksi + kolom Base/Payable/Unique
   - [ ] Coba **tolak**: konfirmasi dengan nominal **base** (150000, salah) → **ditolak** pesan eksplisit
   - [ ] **Lulus**: konfirmasi dengan nominal **payable** (150055) → invoice paid
   - [ ] `audit_trail` mencatat `reconciliation.confirm`
8. **Verifikasi akhir:** `paid_until` & `service_guaranteed_until` diperpanjang (Fitur C/D).

### C10b.4 — T11.D — Kode unik konflik (dua transaksi base sama)

Buat **2 invoice / order base sama** (mis. dua order hotspot 1000) yang masih pending & belum expire:

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->query("SELECT json_extract(payload,\"$.base_amount\") b, amount FROM payment_transactions WHERE status=\"pending\" AND expires_at > strftime(\"%s\",\"now\") ORDER BY id DESC LIMIT 2");
foreach ($st as $r) echo json_encode($r)."\n";
'
```

- [ ] **Payable keduanya BERBEDA** (kode unik beda via `isUsed`)
- [ ] Jika sama → **bug** — cek `UniqueCodeService::isUsed`

### C10b.5 — T11.E — Expire transaksi (15 menit) & kode unik baru

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$db->prepare("UPDATE payment_transactions SET expires_at=strftime(?,?)-10 WHERE status=?")->execute(["%s","now","pending"]);
'
exit
```

1. Refresh halaman payment-status → state **expired**, polling berhenti, tombol "coba lagi/bayar lagi" muncul.
2. **Buang transaksi lama**: klik bayar lagi → transaksi **baru** dengan **kode unik baru** + QR baru.
3. **Jangan konfirmasi transaksi expired** — konfirmasi harus ditolak.

### C10b.6 — T11.F — Hotspot / captive flow (poster, variabel `order`)

1. `POST /api/pay/create` (portal publik) atau `POST /api/wifi/pay/create` (captive) — base dari paket test.
2. `GET /voucher/{orderId}` / `GET /wifi/voucher/{orderId}`:
   - [ ] Poster tampil (satu partial `qris-poster.php`, bukan copy-paste beda)
   - [ ] **Payable tersimpan di `orders.amount`**; `gateway_qr_string` Tag 01 12 + Tag 54 payable
   - [ ] **Tidak ada teks `qr_string` dalam HTML**
3. Scan → bayar payable → rekonsiliasi manual payable → voucher terbit.

### C10b.7 — T11.G — Poster OFF → QR polos lama

1. Matikan poster (Admin → Pengaturan atau SQL): `features.qris_dynamic_poster = 0` → restart app.
2. Buat order → halaman QRIS:
   - [ ] **QR polos lama** tampil — **tanpa poster**
   - [ ] `qr_string` dalam QR **TETAP Tag 01 12 + Tag 54 payable** (poster toggle hanya UI)
3. Kembalikan `features.qris_dynamic_poster = 1` → restart.

### C10b.8 — T11.H — Demo payload (hanya di lab; WAJIB tidak dipakai production)

Jika Anda men-set `QRIS_STATIC_PAYLOAD=""` di lab (bukan production):
- [ ] `payment_transactions.payload.demo=true`
- [ ] Template menampilkan **badge "DEMO — Jangan Bayar"** yang jelas
- [ ] `QrisUtil::demoPayload` menghasilkan QR tanpa payload merchant asli

> **⚠️ Kembalikan production ke payload asli langsung setelah test.**

### C10b.9 — T11.I — v4.3 kompatibilitas (rollback aman)

- [ ] Jalankan migrate 2× (`console migrate`) → exit 0, tidak ada duplikasi seed/kolom
- [ ] `PRAGMA table_info(payment_transactions)` → kolom opsional `qris_base_amount`/`qris_unique_code` **nullable** (jika di-generate)
- [ ] (Opsional, di staging) jalankan image **v4.3** memakai DB v4.4 → boot sukses***(migrasi additive; v4.3 mengabaikan setting/kolom baru)***

**Pass criteria T11 (Fitur H):**
- [ ] `qris:inspect` valid, tanpa leak payload
- [ ] Invoice E2E: base → payable → poster → scan → nominal terkunci → rekonsiliasi **lulus payable**, **tolak base**
- [ ] Kode unik beda untuk base sama
- [ ] Expired → kode baru, konfirmasi expired ditolak
- [ ] Hotspot/captive poster OK (satu partial)
- [ ] Poster OFF → QR polos (flag hanya UI)
- [ ] Demo badge (lab)
- [ ] Migrasi idempotent; image v4.3 baca DB v4.4

**Rollback C10b:**

```sh
php -r '
# Hapus transaksi/order/invoice test
$db = new PDO("sqlite:/data/billas.db");
$db->exec("DELETE FROM payment_transactions WHERE merchant_ref LIKE \"<PREFIKS_TEST>%\"");
$db->exec("DELETE FROM orders WHERE merchant_ref LIKE \"<PREFIKS_TEST>%\"");
'
```

---

# 🛡️ FASE C11 — Guards W9–W16 (Rate Limit, Session, Recovery)

**Identik dengan Revisi 3.1:**

### W9 — Rate limit captive portal
Setting **benar**: `wifi.rate_limit_create_per_ip` (default `5`) & `wifi.rate_limit_create_per_mac` (default `3`). Verifikasi di DB → curl 10x POST `/api/wifi/pay/create` → 5x 200 lalu 5x 429; per-MAC 3x.

### W10 — Max pending orders per MAC — `wifi.max_pending_orders_per_mac` (default `2`) → order ke-3 → 429/403.

### W11 — Session expiry captive — `captive_portal_sessions` expired → `cron:run --tasks=captive_sessions --force` → semua expired.

### W12 — PPPoE isolir & reaktivasi — isolir admin → `disabled=yes`; reaktivasi via `simulate:webhook persistent_account ... PAID --mode=bypass` → `disabled=no`.

### W13 — Production guard simulator — `allow_in_production=1` → boot OK; allow=0 + simulator ON → **crash loop**; reset.

### W14 — Failover gateway — default `tripay` tanpa kredensial → fallback `qris_static`; reset ke `qris_static`.

### W15 — Backup & restore — `console backup`; WAL checkpoint; restore simulation (maintenance window; integrity selalu di VM).

### W16 — Worker crash recovery — stop worker → order paid → `pushed_to_router=0`, app sehat → start worker → resume ≤ 60s.

**Pass criteria C11:** (8 checkbox, idem Revisi 3.1).

---

# 🔒 FASE C12 — W17–W29: Security Guards

**Identik dengan Revisi 3.1, dengan W19 ditulis ulang untuk v4.4:**

### W17 — CSRF — POST admin tanpa CSRF/cookie → 401/403.

### W18 & W27 — Cookie flags — `HttpOnly` + `SameSite` + `Secure`.

### W19 — `/ready` payload kosong → **REVISI 4.0 (fail-safe)**

> **⚠️ Perilaku v4.4 berbeda dari v4.3.** Payload kosong **tidak** boot crash. `/ready` menandai `qris_static.configured=false` dengan `reason`; `QRIS_STATIC_PAYLOAD` **tidak boleh muncul** di response.

Backup payload (di container→ text file sementara) → kosongkan env `QRIS_STATIC_PAYLOAD` → restart app:

```routeros
/container/stop [find where comment="Billas app v4.4"]
:delay 3s
/container/envs/set [find where name=billas-env and key=QRIS_STATIC_PAYLOAD] value=
/container/start [find where comment="Billas app v4.4"]
```

**Verifikasi:**
- [ ] App **boot SUKSES** (bukan crash loop) — fail-safe v4.4
- [ ] `/ready` return **status tidak sehat untuk qris_static**: `{"qris_static":{"configured":false,"reason":"QRIS_STATIC_PAYLOAD kosong"}}`
- [ ] **TIDAK ada payload penuh di `/ready`** (grep `000201|6304` → CLEAN)
- [ ] Buat order via `qris_static` → **throw** "QRIS statis belum dikonfigurasi" & **TIDAK 500 stack trace**
- [ ] Kredensial gateway lain (jika ada) tetap jalan

**Restore payload:**
```routeros
/container/stop [find where comment="Billas app v4.4"]
:delay 3s
/container/envs/set [find where name=billas-env and key=QRIS_STATIC_PAYLOAD] value="<payload-asli>"
/container/start [find where comment="Billas app v4.4"]
:center /body/center → kembali `/ready` `configured:true`.
```

> **Jika build Anda masih crash loop (perilaku v4.3 lama)** → gunakan W19b (disable flags sementara) sebagai fallback, catat sebagai deviation dari kontrak v4.4 di state file, dan pertimbangkan patch `Env::validate()`.

### W19b — (Opsional) workaround disable flags — HANYA jika W19 gagal (build lama): disable `features.wifi_captive_portal` & `features.pppoe_qris_unique` → boot sukses → restore.

### W20 — SSID gating — SSID salah → 403; SSID benar → 200.

### W21 — Flag OFF → 403 — `features.wifi_captive_portal=false` → restart → `/wifi` 403 → reset.

### W22 — Backup retention 14 hari — PHP `touch()` mtime -20d → `cron:run --tasks=backup --force` → file terhapus.

### W23 — Migrasi idempotent — `console migrate` 2× → exit 0;** 🆕 v4.4: `api_tester_runs` & seed `qris_dynamic` tetap ada, tidak ter-duplicate.**

### W24 — Admin password change — Via UI; alternatif SQL + restart; lama gagal, baru berhasil.

### W25 — `SEED_DEMO` — Tidak ada customer DEMO001.

### W26 — `APP_DEBUG=false` — `/nonexistent-route` → **CLEAN** (tidak stack trace).

### W28 — Cron HMAC — Default `false`; test opsional: true + POST tanpa signature → 401; reset.

### W29 — `APP_DEBUG=true` di production ditolak — crash loop; reset.

**Pass criteria C12:** W17–W29 (dengan W19 perilaku fail-safe baru), 13 checkbox.

---

# 🛡️ FASE C12b — W30–W34: Guards Khusus Tailscale Funnel

**Identik dengan Revisi 3.1:**

### W30 — Funnel URL tidak bocor ke publik non-target — `/admin` 200, `/admin/dashboard` 302, `/api/admin/settings` 401.

### W31 — Funnel URL tidak ter-index & tidak bocor di log — `robots.txt` → `Disallow: /`; grep log `TS_AUTHKEY|CRON_TOKEN|API key` → CLEAN.

### W32 — Rate limit global — test app dulu (429 di ~20 req) → firewall hanya **mitigasi tambahan** (`connection-limit=30,32` drop) jika perlu.

### W33 — Funnel persistence setelah restart — stop all → start ts → worker → app → `tailscale funnel status` mapping tetap ada.

### W34 — Funnel tidak membocorkan metadata internal

```bash
curl -sI https://billas-funnel.<tailnet>.ts.net/health
# Ekspektasi: tidak ada "Server: nginx/1.x", "X-Powered-By: PHP/8.x"
```

Opsi workaround: rebuild (`expose_php=Off` di php.ini Dockerfile) / mount `php-custom.ini` (`mount-php`) / terima risiko. Verifikasi `X-Powered-By` → CLEAN.

**Pass criteria C12b:** (5 checkbox, idem Revisi 3.1).

---

# 🆕 FASE C12d — W39–W43: Guards Fitur H (BARU v4.4)

> **⚠️ Guard Fitur H memastikan poster tidak pernah membocorkan secret atau mengubah QR. Wajib lulus SEMUA jika Fitur H ON di production.**

### W39 — Payload QRIS & `qr_string` anti-leak

```bash
# 1. Halaman payment-status publik DAN admin → TIDAK ada payload/qr_string sebagai teks
curl -s -b cookies.txt https://billas-funnel.<tailnet>.ts.net/admin/reconciliation \
  | grep -iE "000201|6304[0-9A-F]{4}" && echo "❌ LEAK" || echo "✅ CLEAN"
# 2. Logs app
```

```routeros
/container/shell [find where comment="Billas app v4.4"]
grep -iE "00020101021126|6304" /app/logs/app-$(date +%Y-%m-%d).log | head -5 || echo "CLEAN"
# Ekspektasi: CLEAN — log hanya Tag 01/54/NMID/merchant_ref terstruktur
exit
```

```routeros
/container/shell [find where comment="Billas app v4.4"]
# 3. DB: connection payload tidak ada kolom payload asli di settings
php -r '
$db = new PDO("sqlite:/data/billas.db");
foreach ($db->query("SELECT key FROM settings WHERE key LIKE \"%payload%\"") as $r) echo $r["key"]."\n";
'
# Ekspektasi: TIDAK ada storage payload asli di settings (payload hanya env)
exit
```

- [ ] Halaman publik/voucher/admin: `qr_string` **tidak muncul sebagai teks**
- [ ] Log: tidak ada QRIS payload penuh — hanya Tag terstruktur
- [ ] `QRIS_STATIC_PAYLOAD` tak muncul di `/ready`, `/health`, log, UI

### W40 — QR invoice wajib login (akses terautentikasi)

Tanpa cookies: GET `GET /portal/payment-status/<tx>` & `GET /portal/invoice/<id>` milik customer A → redirect login (bukan poster). Dengan cookies customer B (buatan): 403/404 (cek kepemilikan). Dengan cookies customer A: 200 + poster.

### W41 — Poster tidak mengubah QR (render, bukan gambar)

Bandingkan `qr_string` yang tersimpan dengan yang ter-render (decode dari `qr_data_uri` via `endroid/qr-code` Reader) → **harus identik**. Test manual: screenshot poster → decode → sama dengan berkas `qr_string` transaction; logo tidak menimpa QR.

### W42 — Logo fallback (file tidak ada → teks, jangan 500)

Set env logo ke path tidak ada + restart app: `QRIS_DYNAMIC_POSTER_LOGO_BRI=/assets/tidak-ada.png` (opsional juga dua lainnya). Buat order → halaman QRIS: header+tampil **teks "BRI", "Danantara", "R.NET WIFI"**, **HTTP 200 bukan 500**, **QR tetap scan-able**. Reset ke `/assets/...`.

### W43 — Demo badge & fail-safe produksi

Lab (payload KOSONG + production-like env):
- [ ] Buat transaksi via `qris_static` (di lab) → `payload.demo=true`
- [ ] Template tampilkan **badge "DEMO — Jangan Bayar"**
- [ ] Tombol bayar diperjanjikan/di-warning
- [ ] Setelah payload merchant diset & restart → demo=false, badge hilang

### W44 — 🆕 v4.4 — `QRIS_STATIC_UNIQUE_CODE=false` (opsional/risiko)

Jika flag false: payable = base (dinamis terkunci tanpa kode unik). Rekonsiliasi dua transaksi base sama → **payable SAMA → rekonsiliasi ambigu**. Verifikasi aplikasi memberikan **warning** di log (per §10 v4.4dok: "warning: rekonsiliasi tanpa kode unik berisiko"). Kembalikan `true`.

**Pass criteria C12d:**
- [ ] W39 — **No leak**: payload & `qr_string` tidak muncul di HTML/log/`/ready`
- [ ] W40 — **QR invoice wajib login** + kepemilikan
- [ ] W41 — **Poster tidak mengubah QR** (bit-identik)
- [ ] W42 — **Logo fallback** teks, bukan 500
- [ ] W43 — **Demo badge** tampil (lab), tidak di production
- [ ] W44 — `QRIS_STATIC_UNIQUE_CODE=false` warning tercatat (opsional-info)

---

# 💾 FASE C13 — Backup, Restore, dan Uji Integritas

**Identik dengan Revisi 3.1** — dengan update qris_dynamic:

### C13.1 — Backup rutin via `console backup` → nama file persis.

### C13.2 — Integrity DB aktif di container → `ok` (untuk DB aktif saja).

### C13.3 — Download offsite (nama file persis).

### C13.4 — ⭐ Integrity check **di VM** — Python3/sqlite3: `integrity=ok`, `tables>0`, `settings>0`, **`api_tester_runs` ada**, **seed `qris_dynamic` = 8** (script sama B9.2c).

### C13.5 — WAL checkpoint — `billas.db-wal` kecil/nol setelah backup.

### C13.6 — Retention 14 hari — idem W22.

**Pass criteria C13:** (6 checkbox, idem + seed qris_dynamic = 8 di backup).

---

# 🆕 FASE C17 — Admin Dashboard Verification (NEW v4.3/v4.4)

**Identik dengan Revisi 3.1:**

### C17.1 — Stat cards (Pendapatan, Pelanggan aktif isolir, Order sukses, Voucher aktif, Order pending, Invoice, Sesi captive) cocok SQL:

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
echo "customers_active=" . $db->query("SELECT COUNT(*) FROM customers WHERE status=\"active\"")->fetchColumn() . "\n";
echo "orders_paid=" . $db->query("SELECT COUNT(*) FROM orders WHERE status=\"paid\"")->fetchColumn() . "\n";
echo "vouchers_active=" . $db->query("SELECT COUNT(*) FROM vouchers WHERE revoked=0")->fetchColumn() . "\n";
'
exit
```

### C17.2 — Kesehatan cron (job dots): semua task `job_state` dengan dot ok/warn/idle, timestamp WIB.

### C17.3 — Retry queue (4 badge: pending/processing/done/failed cocok SQL).

### C17.4–C17.6 — Order terbaru (8), Voucher terbaru (6), Journey captive (timeline), navigasi benar.

**Pass criteria C17:** (5 checkbox, idem Revisi 3.1).

---

# 🆕 FASE C18 — Customer Portal E2E Comprehensive

**Identik dengan Revisi 3.1:**

- C18.1 Login via kode customer ✅
- C18.2 Login via telepon ✅
- C18.3 Password salah → error jelas (bukan 500)
- C18.4 check_billing: header, stat card (masa aktif, garansi, tagihan), callout invoice, riwayat, **QRIS teaser (label "QRIS Unik (Bayar Manual)" 🆕)**, aksi sesuai state
- C18.5 Invoice detail: badge, total, summary, notice garansi, pending payment resume, form bayar / notice lunas, riwayat pembayaran, tombol Kelola akun pembayaran
- C18.6 Pay flow E2E ≤ 10 detik
- C18.7 payment_status expired state
- C18.8 Account page + akun pembayaran persisten
- C18.9 QRIS unique page (QR / empty state → aktifkan)
- C18.10 Logout hapus session
- C18.11 Session expiry redirect

**Pass criteria C18:** (11 checkbox, idem Revisi 3.1 + label benar).

---

# 🆕 FASE C19 — Public/WiFi Polling & UX

**Identik dengan Revisi 3.1:**

- C19.1 Public `/qris` polling → paid (3–5s interval; redirect)
- C19.2 Public `/qris` expired state
- C19.3 Countdown timer akurat
- C19.4 Copy button (kode + password)
- C19.5 WiFi `/wifi/qris` polling → paid
- C19.6 WiFi `/wifi/qris` expired — 🆕 verifikasi polling berhenti & **poster tidak menghalangi** tombol
- C19.7 WiFi `/wifi/voucher` copy password
- C19.8 Portal `/portal/payment-status` polling
- C19.9 Portal `/portal/payment-status` expired — 🆕 badge "Kedaluwarsa"+ notice "buat transaksi baru (kode unik baru)"
- C19.10 Cross-page polling stability (3 tab simultan)
- C19.11 Polling di network lambat (Slow 3G)

**Pass criteria C19:** (11 checkbox, idem Revisi 3.1).

---

## 📊 Ringkasan Pass Criteria Bagian 3 (v4.4)

| Test | Total Checkbox | Status |
|---|---|---|
| C1 (Hotspot setup) | 4 | ⬜ |
| C2 (T2 Packages) | 5 | ⬜ |
| C3 (T3 Hotspot Voucher) | 12 | ⬜ |
| C4 (T4 PPPoE + Customer Portal) | 11 | ⬜ |
| C5 (T5 QRIS Unik + Garansi) | 11 | ⬜ |
| C6 (T6 Captive Portal) | 9 | ⬜ |
| C7 (T7 Expire & Revoke) | 5 | ⬜ |
| C8 (T8 Simulator) | 15 | ⬜ |
| C9 (T9 Rekonsiliasi + kolom v4.4) | 10 | ⬜ |
| C10 (T10 API Tester) | 11 | ⬜ |
| **🆕 C10b (T11 Fitur H)** | **8** | ⬜ |
| C11 (W9–W16) | 8 | ⬜ |
| C12 (W17–W29, W19 revisi) | 13 | ⬜ |
| C12b (W30–W34) | 5 | ⬜ |
| C12c (W35–W38) | 5 | ⬜ |
| **🆕 C12d (W39–W44)** | **6** | ⬜ |
| C13 (Backup) | 6 | ⬜ |
| C17 (Dashboard) | 5 | ⬜ |
| C18 (Customer Portal E2E) | 11 | ⬜ |
| C19 (Polling & UX) | 11 | ⬜ |

**Total: ~171 checklist** untuk Bagian 3 (revisi 3.1: 161).

---

## 📝 Dokumentasi Bagian 3 — Update `BILLAS-DEPLOY-STATE.md` (`TEST RESULTS BAGIAN 3 (v4.4)`)

```markdown
### Core Features
- C1 Hotspot setup, C2 Packages, C3 Hotspot Voucher, C4 PPPoE Portal, C5 QRIS Unik, C6 Captive, C7 Expire & Revoke, C8 Simulator, C9 Rekonsiliasi: PASS / FAIL — notes
- 🆕 C10b T11 Fitur H (CLI, invoice E2E, scan e-wallet, rekonsiliasi payable/lulus-tolak-base, unique codes, expiry, poster flag): PASS / FAIL

### Guards
- C11/C12/C12b/C12c: idem Revisi 3.1 — PASS / FAIL
- 🆕 C12d: W39 no-leak, W40 login QR invoice, W41 poster tak ubah QR, W42 logo fallback, W43 demo badge, W44 unique-code off warning: PASS / FAIL

### Known Deviations dari Revisi 3.1 (v4.3)
- B5.1 fail-safe: worker TIDAK crash loop saat payload kosong (perilaku baru)
- W19 fail-safe: /ready unhealthy untuk qris_static, bukan crash
- Eksoektasi settings count bergeser (+8 seed qris_dynamic)
- Tag worker = v4.4 (walked-through B2.5)
- Kolom rekonsiliasi Base/Payable/Unique baru
- Label Fitur D "QRIS Unik (Bayar Manual)" vs Fitur H "QRIS Dinamis Terkunci (Nominal Otomatis)"
```

---

## ✅ Syarat GO — Lanjut ke Bagian 4

**Semua wajib ✅:**

| # | Syarat | Bukti |
|---|---|---|
| 1 | C1–C9 semua pass (C9 termasuk kolom Base/Payable/Unique + tolak amount salah) | Ringkasan |
| 2 | **C10 T10 API Tester pass** | C10 |
| 3 | **🆕 C10b T11 Fitur H pass** — CLI, E2E, scan e-wallet, tolak/lulus, unique codes, expiry, poster flag | C10b |
| 4 | C11–C12c pass (W9–W38) | Fases |
| 5 | **🆕 C12d W39–W43 pass (W44 opsional-info)** | C12d |
| 6 | C13 backup pass (**seed qris_dynamic=8 di backup**) | C13.4 |
| 7 | C17–C19 pass | Fases |
| 8 | Fitur H aktif hanya untuk yang diizinkan; demo tidak dipakai di production | C10b/W43 |
| 9 | Simulator & API Tester **OFF** setelah cleanup | C8.16, C10.12 |
| 10 | `BILLAS-DEPLOY-STATE.md` Bagian 3 ter-update | Dokumentasi |

**Jika ada yang ❌:** sebutkan nomor fase (C?.? atau W?) dan gejala (log, screenshot, output DB) — saya bantu troubleshoot spesifik.

**Jika semua ✅, ketik:**
> **"Lanjut Bagian 4"**

---

> **Versi 4.0 — Bagian 3 v4.4** — terakhir diperbarui: 2026-11-23
> **Fokus:** C10b (T11 Fitur H), C12d (W39–W43), C9 diperluas, W19 fail-safe, label Fitur D/H

# 🧪 BILLAS v4.4 — BAGIAN 4 dari 4 — **REVISI 4.0 (FINAL)**
## **DoD & Go-Live, Runbook Operator, Rollback Plan, Ringkasan 4 Bagian, dan Referensi Silang Lengkap**

> **📋 Bagian 4 (Final v4.4):**
> 1. **DoD & Go/No-Go final** — termasuk Fitur G guard **dan Fitur H guards**
> 2. **Runbook Operator** — ~35 setting, `last_run_at`, manual recovery, **matching payable**, `qris:inspect`, test API Tester terkontrol
> 3. **Rollback Plan** — funnel reset, restore DB, restore RouterOS, **image v4.3 baca DB v4.4**
> 4. **Ringkasan 4 Bagian** — ~330 verifikasi end-to-end
> 5. **Referensi Silang Lengkap** + **Go/No-Go Final**

> **✅ Prasyarat Bagian 4:** Bagian 1–3 selesai; Simulator OFF, API Tester OFF; state file ter-update; backup pre/post testing tersedia.

---

# 📋 FASE C14 — DoD & Go-Live Checklist (v4.4 Final)

### C14.1 — Definition of Done (produksi + Tailscale Funnel + Fitur H)

#### A. Infrastructure

- [ ] 3 container running: `billas-app` v4.4, `billas-worker` v4.4, `tailscale`
- [ ] `/health` & `/ready` 200 dari publik + LAN; **`/ready` memuat `qris_static` granular**
- [ ] Funnel aktif & persist setelah restart (W33)
- [ ] Timezone `Asia/Jakarta` di app + worker (env `TZ` + mount)
- [ ] Boot order aman (B9.3.2)
- [ ] 3 file backup RouterOS (`before-billas-containers`, `after-billas-deployed-v44`, `pre-reboot-test-v44`)
- [ ] **Tag image worker = tag app = v4.4** (samakan, no legacy)
- [ ] **Aset poster (`/assets/{bri,danantara,rnet}.png`) ada di image** (atau fallback teks terdokumentasi)

#### B. Database

- [ ] `billas.db` + `.db-wal` + `.db-shm` ada (WAL aktif)
- [ ] Backup offsite + integrity `ok` **di VM**
- [ ] `api_tester_runs` ada di backup
- [ ] **🆕 Seed `qris_dynamic` = 8 di backup**
- [ ] Migrasi `001`–`007` idempotent (2× migrate exit 0)
- [ ] `job_state` schema `last_run_at`

#### C. Application Config

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL=https://...`, `ALLOW_HTTP_IN_PRODUCTION=false`
- [ ] `CRON_HMAC_ENABLED=false`
- [ ] Secret produksi (bukan placeholder): SESSION/ENCRYPTION/CRON/WEBHOOK_SECRET + ADMIN/MIKROTIK
- [ ] `AUTO_SEED=0`, `AUTO_MIGRATE=1`
- [ ] 5 feature flags v4.2 ON; simulator & API Tester OFF
- [ ] 🆕 `features.qris_dynamic_poster=1` (atau OFF terdokumentasi)
- [ ] 🆕 `QRIS_STATIC_UNIQUE_CODE=true` — WAJIB
- [ ] 🆕 `QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION=true`
- [ ] `QRIS_STATIC_PAYLOAD` terisi (env, bukan DB) — `/ready` `configured:true`
- [ ] `MIKROTIK_USER = billing-api`

#### D. Testing — Core Features

- [ ] C1–C9 pass (dengan C9 kolom Base/Payable/Unique + tolak amount salah)
- [ ] C10 (T10 API Tester) pass
- [ ] 🆕 **C10b (T11 Fitur H)** pass — lihat §18.9 dokumen v4.4 & fase C10b di Bagian 3

#### E. Testing — Guards

- [ ] C11 (W9–W16), C12 (W17–W29 dengan W19 fail-safe), C12b (W30–W34), C12c (W35–W38)
- [ ] 🆕 **C12d (W39–W43)** — W39 no-leak, W40 login QR, W41 poster tak ubah QR, W42 logo fallback, W43 demo badge

#### F. Testing — Backup & UX

- [ ] C13 backup (integrity di VM + seed qris_dynamic = 8)
- [ ] C17 Dashboard, C18 Customer Portal E2E, C19 Polling & UX

#### G. Operational & Security

- [ ] Password admin diganti; user API `billing-api`
- [ ] `TS_AUTHKEY` aman + rotasi 90 hari
- [ ] SSH key auth berfungsi
- [ ] Settings baseline dot-notation terdokumentasi
- [ ] Rollback plan siap (C16)
- [ ] Simulator & API Tester OFF setelah cleanup

#### H. Funnel-Specific

- [ ] Tidak ada WAF/DDoS — dipahami dan diterima
- [ ] Rate limit aplikasi terbukti (W9, W32, W37)
- [ ] Cron `last-run < 3 menit` + `job_state` terisi
- [ ] MagicDNS & HTTPS cert aktif; Funnel persistence terverifikasi

#### I. v4.3-Specific (Fitur G)

- [ ] `api_tester_runs` ada, count = 0; `/admin/api-tester` 302/403; audit `api_tester.dispatch` = 0 (atau hanya dispatch terkontrol terdokumentasi); fail-fast guard diverifikasi (W38)

#### 🆕 J. v4.4-Specific (Fitur H)

- [ ] `QrisUtil::withAmount` Tag 01 12 + Tag 54 payable + CRC baru, valid untuk payable nyata (150055 & 100022 pattern)
- [ ] `UniqueCodeService::forPayment` — dua transaksi base sama → payable beda
- [ ] `POST /portal/pay` → `payment_transactions.amount=payable`, `payload.base_amount` & `payload.unique_code`, `qr_string` Tag 01 12
- [ ] Poster tampil di `/portal/payment-status`, `/voucher`, `/wifi/voucher` — satu partial, bukan copy-paste
- [ ] **E-wallet scan nyata** — merchant + NMID + nominal terkunci sesuai DB (tes manual GoPay/OVO/M-Banking)
- [ ] **Rekonsiliasi 1 transaksi nyata** — lulus payable + **tolak base**, sampai invoice paid
- [ ] `qris:inspect --payload-file` & `--transaction-id` (jika ada) — tanpa leak payload
- [ ] `qr_string` & `QRIS_STATIC_PAYLOAD` tak muncul sebagai teks (W39)
- [ ] Poster OFF → QR polos lama (C10b.7)
- [ ] Migrasi `007` idempotent; **rollback aman (image v4.3 tetap baca DB v4.4)**
- [ ] Kredibel: **0 kolom lama diubah; 0 perilaku berubah saat flag mati**

### C14.2 — Go / No-Go Decision

**GO** jika semua checkbox C14.1 ✅.

**NO-GO** jika ❌ pada kategori kritis:

| Kategori | Alasan |
|---|---|
| A. Infrastructure | Fondasi akses |
| B. Database (WAL + backup integrity + seeds) | Data loss risk |
| C. Application Config | Security & stability |
| D. Core C3, C4, C6 | Fitur utama customer |
| E. Guards W9, W13, W17, W26, **W35, W36, W38** | Security kritis tanpa edge protection |
| E. Guards **W30, W32, W33** | Khusus Funnel |
| 🆕 **J. Fitur H: withAmount, rekonsiliasi payable, W39–W41** | **Fitur pembayaran kritis — nominal salah = uang nyata salah rekonsiliasi** |
| F. Backup C13.4 | Recovery guarantee |
| G. Security (password, user API, simulator/API Tester OFF) | Default credential = NO-GO |

**Warning (boleh GO dengan catatan):**
- W34 `X-Powered-By` leaking (minor)
- W42 logo fallback dari teks (jika logo file belum siap — tetap siapkan sebelum go-live nyata)
- 🆕 `QRIS_STATIC_UNIQUE_CODE=false` (TIDAK disarankan — rekonsiliasi ambigu)

---

# 📖 FASE C15 — Runbook Operator (Produksi v4.4)

### C15.1 — Cek kesehatan harian

```bash
curl -s https://billas-funnel.<tailnet>.ts.net/health
curl -s https://billas-funnel.<tailnet>.ts.net/ready   # cek qris_static.configured
curl -s -o /dev/null -w "api-tester=%{http_code}\n" https://billas-funnel.<tailnet>.ts.net/admin/api-tester   # 302/403
```

```routeros
/container/print detail
/system scheduler print detail where name=billas-cron
/container/shell [find where name=tailscale]
tailscale funnel status
exit
/container/shell [find where comment="Billas worker v4.4"]
php /app/bin/worker.php --health
exit
```

**🆕 v4.4 — cek audit `qris_dynamic.created` harian:**

```sh
php -r '
$db = new PDO("sqlite:/data/billas.db");
$st = $db->query("SELECT COUNT(*) n, date(datetime(created_at,\"unixepoch\",\"+7 hours\")) d FROM audit_trail WHERE action=\"qris_dynamic.created\" GROUP BY d ORDER BY d DESC LIMIT 3");
foreach ($st as $r) echo $r["d"].": ".$r["n"]."\n";
'
exit
```

### C15.2 — Lihat log (identik Revisi 3.1 — worker log ke `app-*.log`)

```routeros
/container/shell [find where comment="Billas app v4.4"]
tail -100 /app/logs/app-$(date +%Y-%m-%d).log
tail -500 /app/logs/app-$(date +%Y-%m-%d).log | grep -iE "\[ERROR\]|\[CRITICAL\]|SQLITE_BUSY|api_tester.*fail|qris" | head -20
exit
```

**🆕 v4.4 — log QRIS hanya Tag terstruktur:** pastikan tidak ada `000201...`/`6304...` di log (W39).

### C15.3 — Restart aman (urutan: stop app→worker→ts; start ts→worker→app; **WAJIB cek Funnel**)

```routeros
/container/stop [find where comment="Billas app v4.4"]
:center :delay 5s
/container/stop [find where comment="Billas worker v4.4"]
:center :delay 5s
/container/stop [find where name=tailscale]
:center :delay 5s
/container/start [find where name=tailscale]
:center :delay 20s
/container/start [find where comment="Billas worker v4.4"]
:center :delay 15s
/container/start [find where comment="Billas app v4.4"]
:center :delay 20s
/container/shell [find where name=tailscale]
tailscale funnel status
exit
```

**Jika Funnel hilang:** `tailscale funnel --bg --https=443 http://172.17.0.2:8080`.

### C15.4 — Restart worker saja — stop→start worker; app tak perlu restart; verifikasi `--health`.

### C15.5 — Daftar lengkap ~35 setting via Admin (dot-notation — WAJIB)

> Semua key **dot-notation**. Snake di SQL = `UPDATE` 0 rows (silent failure).

**Feature Flags (`features.*`):** `hotspot_calendar_expiry` (1), `persistent_account` (1), `subscription_paid_until` (1), `pppoe_qris_unique` (1), `wifi_captive_portal` (1), `webhook_simulator` (0 ⚠), `api_tester` (0 ⚠), **`qris_dynamic_poster` (1 🆕)**

**QRIS unik PPPoE (`pppoe_qris.*`):** `providers` (`midtrans,xendit,duitku`), `guarantee_days` (0), `auto_create` (1)

**Payment (`payment.*`):** `default_gateway` (qris_static), `fallback_chain`, `order_ttl` (900)

**WiFi publik (`wifi.*`):** `ssid`, `allowed_ssids`, `brand_name`, `logo_url`, `terms_url`, `session_token_ttl` (1800), `password_length` (8), `calendar_days_default` (1), `max_pending_orders_per_mac` (2), `rate_limit_create_per_ip` (5), `rate_limit_create_per_mac` (3)

**Webhook Simulator (`webhook_simulator.*`):** `mode`, `allow_in_production` (0 ⚠)

**API Tester (`api_tester.*`):** `allow_production_requests` (0 ⚠)

**🆕 QRIS Dinamis (`qris_dynamic.*`):** `poster_brand` (R.NET WIFI), `poster_show_nmid` (1), `poster_show_base` (1), `poster_show_unique` (1), `poster_logo_bri` (/assets/bri.png), `poster_logo_danantara` (/assets/danantara.png), `poster_logo_rnet` (/assets/rnet.png)

**Cron (`cron.*`):** `grace_isolir_days` (3)

**QRIS Static (`qris_static.*`):** `payload` (SECRETS — ada/panjang, jangan isinya), `unique_code` (WAJIB 1), `enabled` (1)

### C15.6 — Rekonsiliasi QRIS statis / QRIS Dinamis Fitur H (diperbarui)

Admin → **Rekonsiliasi** → cari **merchant_ref + payable** → cocokkan mutasi BRI dengan **nominal payable** (bukan base) → **Konfirmasi**.

**Kolom Base / Payable / Unique 🆕** membantu mencocokkan:
- Baris: Base=`150000`, Payable=`150055`, Unique=`55`
- Mutasi BRI menunjukkan `150055` → ✅ cocok → Konfirmasi
- Mutasi menyebut `150000` → kemungkinan pelanggan salah bayar nominal → **sampling manual** (pelanggan mengedit nominal di e-wallet / Tag 01 11 QR lama) → **jangan konfirmasi** sebagai payable

**Batch:** centang → Pratinjau → Terapkan; atau "Batch manual" textarea → Pratinjau → Terapkan.

> **⚠️ ATURAN GOLD v4.4:** `confirmManual` / `processInvoice` **tolak** cashier `amount != payment_transactions.amount` EXACT. Jika pelanggan bayar salah nominal → **jangan paksa** — buat transaksi baru / hubungi pelanggan. Jangan konfirmasi transaksi **expired**.

### C15.7 — Rekonsiliasi QRIS unik (Fitur D — Bayar Manual) — idem Revisi 3.1 (Nominal + Ref. mutasi per baris).

### C15.8 — Ganti password admin — idem (UI → Profil → Ganti Password; fallback SQL + restart; cek AUTO_SEED=0).

### C15.9 — Update aplikasi (v4.4 → v4.5) — idem Revisi 3.1: backup DB → build → export → skopeo → scp → stop app/worker → remove → add → **worker dulu** → start app → verifikasi. **Tag worker samakan** v4.5.

### C15.10 — Cek SQLite WAL health — idem (`.db-wal`, `.db-shm` harus ada).

### C15.11 — Backup rutin — idem (cron harian; download offsite mingguan; rotasi).

### C15.12 — Rotasi `TS_AUTHKEY` — idem Revisi 3.1 (90 hari; update envlist → restart → balikan key lama dihapus).

### C15.13 — Cek `job_state` cron (last_run_at + PHP date) — idem Revisi 3.1.

### C15.14 — Manual revoke voucher — idem Revisi 3.1 (UI Cabut / SQL + force push).

### C15.15 — Mark-paid invoice manual — idem Revisi 3.1 (UI Tandai lunas / SQL transaksional + extend paid_until manual).

### C15.16 — Test gateway via Admin — idem (/admin Pengaturan → "Gateway terkonfigurasi" → "Tes").

### C15.17 — Cek audit trail — idem + filter `qris_dynamic.created`; investigasi dispatch API Tester.

### C15.18 — Analytics & CSV export — idem (chart 14 hari, top packages, captive daily, Unduh CSV 30 hari).

### C15.19 — Test API Tester terkontrol — idem Revisi 3.1 (aktifkan sebentar → CLI → verifikasi masking + audit → matikan → opsional cleanup runs).

### C15.20 — Emergency: isolate production

```routeros
/container/shell [find where name=tailscale]
tailscale funnel reset
exit
/container/stop [find where comment="Billas app v4.4"]
```

Rotasi `CRON_TOKEN` + `QRIS_STATIC_PAYLOAD` **JANGAN dirotasi via email** (payload merchant tidak berubah; jika payload bocor, **hubungi penyedia QRIS** untuk publikasi ulang payload merchant). Reset password admin (W24). Investigasi `app-*.log` + `audit_trail`. Restore DB (C16.5).

### 🆕 C15.21 — Operasional Fitur H (QRIS Dinamis) —iah

**C15.21.1 — Inspeksi transaksi QRIS:**

```routeros
/container/shell [find where comment="Billas app v4.4"]
php /app/bin/console qris:inspect --transaction-id=<TX_ID>
exit
```

Output: `merchant_ref`, base, payable, unique, Tag 01, Tag 54, NMID, merchant, demo — **tanpa payload penuh**.

**C15.21.2 — Ganti payload merchant (mis. rotasi NMID):**

1. Backup DB.
2. Update `QRIS_STATIC_PAYLOAD` (envlist atau Admin) dengan payload baru.
3. Restart app.
4. **Transaksi lama TIDAK berubah** — `qr_string` tersimpan per transaksi; hanya transaksi baru yang memakai payload baru.
5. Uji transaksi kecil + scan:
   - E-wallet menampilkan merchant/NMID **dari payload → cocokkan di poster (tagian data `qris:inspect`)**.
6. Jika e-wallet menampilkan NMID/merchant TIDAK diharapkan
   → **payload salah**. Ganti payload, transaksi baru. Transaksi lama tidak berubah.

**C15.21.3 — Pelanggan bayar nominal salah:**
- Rekonsiliasi **menolak** (amount ≠ exact) — **by design**.
- Pelanggan buat transaksi baru (tolong nominal tepat dari poster).
- Kalau transaksi expired, beli kode unik baru; JANGAN konfirmasi yang expired.

**C15.21.4 — Poster ter-shaped salah?** Periksa:
- `qris_dynamic.poster_*` di settings + envlist
- Aset `/assets/*.png` di image
- Website QRIS dinamis TIDAK boleh di-screenshot-share sebagai pembayaran permanen (TTL 15 menit).

### 🆕 C15.22 — Toggle poster (Fitur H) live

Admin → Pengaturan → toggle **QRIS Dynamic Poster** → Save → restart app → halaman payment-status → poster ON/OFF benar. Flag env & settings harus konsisten (DB menang untuk flag feature).

---

# 🔙 FASE C16 — Rollback Plan (v4.4)

### C16.1 — Kapan rollback?

Feature testing merusak data; update boot loop; gateway konfigurasi error; security incident; DB corrupt (`integrity_check != ok`). **Plus v4.4: rekonsiliasi Fitur H salah (amount mismatch) / payload merchant salah massal** → disable Fitur H / rollback payload.

### C16.2 — Rollback decision tree

```
Ada masalah?
  ├─ Masalah kecil (UI, error non-kritis)?          → Fix forward
  ├─ Masalah aplikasi (boot loop, migration error)? → Rollback image (C16.4)
  ├─ Masalah data?                                  → Restore DB (C16.5)
  ├─ Masalah jaringan (Funnel, router config)?      → Restore RouterOS (C16.6)
  ├─ 🆕 Masalah Fitur H (payload salah / poster)?    → C16.9 (toggle poster / rollback payload / C15.21)
  └─ Security incident? → Isolate (C15.20) → Investigasi → Restore DB clean → Rotasi secret
```

### C16.3 — Matikan akses publik dulu

```routeros
# Opsi A (paling aman)
/container/shell [find where name=tailscale]
tailscale funnel reset
exit

# Opsi B
/container/stop [find where comment="Billas app v4.4"]

# Opsi C — Tailscale admin console → Machine billas-funnel → Disable Funnel
```

### C16.4 — Rollback aplikasi (v4.5 → v4.4, atau v4.4 → v4.3)

Identik Revisi 3.1: stop app→worker; remove; add ulang image lama (file tar masih di `disk1/billas/`); tunggu ekstraksi; **start worker dulu**; start app.

> **🆕 v4.4 — Rollback ke image v4.3 AMAN terhadap DB:**
> - Migrasi `007` hanya menambah seed settings + kolom **opsional nullable** → image v4.3 **tetap membaca DB v4.4** (kolom baru diabaikan).
> - Setting `qris_dynamic.*` diabaikan oleh v4.3. Template v4.3 tetap jalan.
> - **Jika** migrasi v4.4 di build Anda menambah kolom NON-nullable (melanggar kontrak), **jangan** deploy — catat sebagai pelanggaran §11/kontrak additive.
> - Jika migration breaking (melanggar additive) → restore DB (C16.5).

### C16.5 — Restore DB dari backup

Identik Revisi 3.1 — **maintenance window**; stop app→worker → backup current → copy backup → **hapus `-wal`/`-shm`** → start worker → app → verifikasi `/health`,`/ready`,`worker --health`, login admin, dan **🆕 mutate transaksi Fitur H terkini** (payment_transactions/payment_terakhir sesuai backup) → periksa `qris_dynamic` seeds = 8 tetap ada.

### C16.6 — Restore RouterOS config — idem Revisi 3.1 (`/system/backup/load`) → reboot → verifikasi 3 container + Funnel.

### C16.7 — Cleanup `api_tester_runs` setelah insiden — idem Revisi 3.1 (forensic JSON dump → DELETE → rotasi kredensial gateway).

### 🆕 C16.8 — Insiden Fitur H

**Skenario A — Payload merchant salah / kompromi:**
1. Stop pembuatan baru: set `QRIS_STATIC_ENABLED=false` (env) atau toggle Admin → restart → QRIS Dinamis tidak bisa dibuat (fallback gateway lain/galat eksplisit).
2. (Opsional off-lab) hinggap transaksi pending & catat `merchant_ref` yang ter-ekspose.
3. Ganti payload (hubungi penyedia QRIS / bank) → update envlist → restart.
4. Verifikasi transaksi **lama** memakai `qr_string` tersimpan — **tidak berubah** (payload per transaksi tertanam).
5. Rekonsiliasi transaksi lama secara manual dengan peduli (QR lama masih valid sampai expire 15 menit).

**Skenario B — Rekonsiliasi salah (confirmed salah nominal):**
1. Identifikasi transaksi (C15.21.1 `qris:inspect --transaction-id`).
2. Inventarisasi dampak (invoice marked paid salah? `paid_until` salah extended?).
3. Perbaiki manual: `UPDATE invoices SET status=...`, restore `paid_until` dari backup (C16.5) atau adjust manual + catat di `audit_trail`.
4. Titip feedback: kenapa guard amount-exact tidak mencegah → cek log `WebhookService`. (Jika guard tidak jalan → **bug kritis** — patch sebelum Fitur H dipakai lebih lanjut.)

**Skenario C — Poster pasca-insiden halaman rusak (frontend):**
- Toggle `features.qris_dynamic_poster = 0` → QR polos legacy tampil → **payment flow tetap berjalan** (poster hanya UI) → perbaiki view/script di next release.

### C16.9 — Post-mortem template — idem Revisi 3.1 (Tanggal WIB, Timeline, root cause, action items, lessons learned).

---

# 📊 Ringkasan 4 Bagian (v4.4 Final)

### 📈 Total Verifikasi End-to-End

| Bagian | Fokus | Total Checkbox |
|---|---|---|
| **Bagian 1** | MikroTik x86 prep, container mode, storage, bridge, Tailscale Funnel | **V1–V8** (8) |
| **Bagian 2** | Build image v4.4, envlist lengkap, deploy, DST-NAT, cron, V1–V8, B9 hardening | **V1–V8 + B9** (~35) |
| **Bagian 3** | T2–T11 + **🆕 T11 Fitur H**, guards W9–W38 + **🆕 W39–W43**, backup, C17–C19 | **~171** |
| **Bagian 4** | DoD, Runbook, Rollback, Go-Live | **~116** |
| **TOTAL** | **End-to-end v4.4** | **~330 verifikasi** |

### 🗂️ Peta File & Dokumen

| File | Fungsi | Lokasi |
|---|---|---|
| `README.md` | Dokumentasi resmi Billas v4.4 | Repo root |
| `Changelog.md` | Riwayat perubahan | Repo root |
| **Tutorial ini (4 bagian)** | **Panduan deployment & testing v4.4** | Workspace Anda |
| `MASTER TROUBLESHOOTING & FIX GUIDE` | Catatan emas debugging | Workspace Anda |
| `BILLAS-DEPLOY-STATE.md` | State deployment Anda | Password manager / repo private |
| `after-billas-deployed-v44.backup`, `pre-reboot-test-v44.backup` | Backup RouterOS config | VM offsite |
| `billas-<timestamp>.db` (multiple) | Backup DB | VM offsite |
| `SHA256SUMS.txt` | Checksum backup | VM offsite |
| 🆕 `public/assets/{bri,danantara,rnet}.png` | Aset poster (dalam image) | Repo + image |

### 🎯 Fitur yang Sudah Terverifikasi (v4.4)

| Area | Fitur | Status Test |
|---|---|---|
| Hotspot | Voucher, uptime/calendar, QRIS, portal | ✅ T3 |
| PPPoE | Invoice bulanan, isolir otomatis, reaktivasi | ✅ T4 |
| Fitur D | QRIS unik + `service_guaranteed_until` (Bayar Manual) | ✅ T5 |
| Fitur E | Captive portal RTRWNET, password unik | ✅ T6 |
| Fitur F | Webhook Simulator (inbound, flag-gated) | ✅ T8 |
| Fitur G | Gateway API Tester (outbound, SSRF-safe, masked) | ✅ T10 |
| **🆕 Fitur H** | **QRIS Dinamis Terkunci + Poster BRI R.NET WIFI** | **✅ T11 (C10b) + W39–W43** |
| Router | CRUD + guard referensi | ✅ via admin |
| Payment | Tripay, Midtrans, Xendit, Duitku, QRIS statis **+ QRIS Dinamis Terkunci** | ✅ T4, T5, T9, T11 |
| Operasional | Admin, portal, audit, retry, backup, health | ✅ C17, C18 |
| Cron | `POST /internal/cron/run`, idempotent, WIB | ✅ B7, C15.13 |
| Deployment | FPM83 + Nginx + OpenRC, worker CLI, Funnel | ✅ Bagian 1–2 |

---

# 📚 Referensi Silang Lengkap (Tutorial v4.4 ↔ Master Guide ↔ README v4.4)

| Topik | Tutorial v4.4 | Master Guide | README v4.4 |
|---|---|---|---|
| Container mode / Device-mode | B1.2 | §3.1 | — |
| Storage prep | B1.3 | §3.2 | — |
| Dot-notation | B1.3.3, B5.7, B5.9, W19, C15.5 | §3.3, §4.1, §4.4 | §Konfigurasi |
| Feature toggles | B4.3, B5.9, C11, C15.5 | §4.1–4.5 | §Fitur |
| CRON_HMAC trap | B7, C15.13 | §3.4 | §Cron |
| Timezone | B4.1, B7.1, B9.3.3, C15.13 | §3.7, §8.3a | — |
| Tar format | B2.2–B2.3 | §3.2 | — |
| `cpu-list` error | B1.3, B5.1 | §5.1 | — |
| `root-dir already used` | — | §5.2 | — |
| Container lifecycle | B5.4, B5.8, C15.3, B9.3.2 | §7.1–7.2 | §Arsitektur |
| Health check | B8, C15.1 | §2, §8 | §Runbook |
| Log locations | B8.1, C15.2 | §8.3 | — |
| WAL health | B1.5, B5.5, C13.5, C15.10 | §8.5 | — |
| Backup/restore | B9.2, C13, C16.5 | §9.2–9.3 | §Backup |
| QRIS payload malformed | B5.9, W19 | §5.4 | §Gateway |
| SSID mismatch | C6.1, W20 | §5.3 | §Fitur E |
| Gateway chain kosong | B5.9, W14 | §5.5 | §Pembayaran |
| Typo env key | B4.3 | §5.6 | — |
| Recovery | C16 | §9 | — |
| Rate limit captive | W9 (`wifi.rate_limit_create_per_ip=5`) | — | §Fitur E |
| Max pending orders | W10 (`wifi.max_pending_orders_per_mac=2`) | — | §Fitur E |
| Backup retention | W22 (PHP `touch()`) | — | — |
| Rate limit global | W32 (app first) | — | §Keamanan |
| Manual revoke / mark-paid / test gateway / audit / analytics CSV | C15.14–C15.18 | — | §Operasional |
| Admin Dashboard / Customer Portal E2E / Polling & UX | C17, C18, C19 | — | §Halaman Penting |
| Fitur G API Tester | C10, W35–W38, C15.19, C16.7 | — | §Gateway API Tester |
| Fail-fast guard (F/G) | B1.7 Test A/B, W38, C10.11 | — | §Gateway API Tester |
| `api_tester_runs` | B5.9, C10.9, C13.4 | — | §Gateway API Tester |
| Masking pipeline (G) | C10.6, W36 | — | §Gateway API Tester |
| SSRF guard (G) | C10.5, W35 | — | §Gateway API Tester |
| **🆕 Fitur H QRIS Dinamis + Poster** | **B1.1, B1.7 Test C/D, B5.5, B5.9, C10b, W39–W44, C15.21, C16.8** | — | **§"QRIS Dinamis Terkunci + Poster"** |
| **🆕 Fail-safe `qris_static`** | **B1.7 Test C, B5.9 Langkah 0, W19 (revisi)** | — | **§10 dok. v4.4** |
| **🆕 `qris:inspect`** | **B5.9 Langkah 7, C10b.2, C15.21.1** | — | **§14.9 dok. v4.4** |
| **🆕 Migration `007` / seeds `qris_dynamic`** | **B5.5, B9.2c, C13.4, C23** (migrate idempotent) | — | **§23.5 dok. v4.4** |
| **🆕 Aset poster / fallback logo** | **B1.4, B6.4, B8.4, W42** | — | **§15 dok. v4.4** |
| **🆕 Rekonsiliasi Base/Payable/Unique** | **C9, C10b.3, C15.6, C16.8** | — | **§15 dok. v4.4** |
| **🆕 Tag worker samakan** | **B2.5, C14** | — | **§17 dok. v4.4** |

---

# 🎯 Perubahan Inti v4.3 → v4.4 (Ringkas)

1. **Fitur H QRIS Dinamis Terkunci + Poster BRI R.NET WIFI** ditambahkan
   - TLV: `QrisUtil::withAmount(payload, amount)` — Tag 01 12, Tag 54 payable, CRC16 baru (kontrak normatif, tidak diubah)
   - Kode unik: `UniqueCodeService::forPayment` (101..999, cek `isUsed`, fallback scan, throw)
   - `QrisPosterService` (BARU): `posterData`, decode Merchant/NMID dari `qr_string`, mask payload
   - UI: `partials/qris-poster.php` untuk invoice + hotspot + captive
   - CLI: `bin/console qris:inspect`
2. **Guard baru v4.4:**
   - `FEATURE_QRIS_DYNAMIC_POSTER` (default true) + `QRIS_DYNAMIC_POSTER_*` + `QRIS_DYNAMIC_REQUIRE_PAYLOAD_IN_PRODUCTION=true`
   - `QRIS_STATIC_UNIQUE_CODE` (WAJIB true untuk rekonsiliasi) + `QRIS_STATIC_*` lengkap
   - Fail-safe: payload kosong → boot lulus, `/ready` `configured:false`, **bukan boot throw**
   - Audit `qris_dynamic.created`; tabel/kolom **tidak wajib baru** (opsional nullable via 007)
3. **Security Fitur H:**
   - Poster bukan QR (CSS/HTML); tidak mengubah `qr_string`
   - Payload tidak pernah ke frontend (hanya `qr_data_uri`); tak disimpan di DB; tak muncul di log
   - Rekonsiliasi tolak amount ≠ persis; transaksi expired tak bisa dikonfirmasi
   - NMID boleh tampil; payload asli = secret
   - QR invoice wajib login; QR hotspot/captive expire 15 menit
   - Demo → badge "DEMO — Jangan Bayar"

---

# 🎉 Final: Go / No-Go

### ✅ Sistem Anda SIAP PRODUKSI jika:

- **Bagian 1** — V1–V8 semua ✅
- **Bagian 2** — V1–V8 + B9.0–B9.5 semua ✅ (termasuk seed `qris_dynamic=8` di backup, tag worker = v4.4)
- **Bagian 3** — C1–C19 semua ✅ (termasuk **C10b T11, C12d W39–W43**)
- **Bagian 4** — C14.1 (A–J) semua ✅ + C16 rollback plan siap
- **Guard kritis:** W9, W13, W17, W26, W30, W32, W33, W35–W38, **W39–W41** semua ✅
- **Fitur H nyata:** 1 transaksi rekonsiliasi sukses di nominal kecil dengan scan e-wallet nyata
- Simulator & API Tester **OFF**; `QRIS_STATIC_PAYLOAD` terisi; `QRIS_STATIC_UNIQUE_CODE=true`
- `BILLAS-DEPLOY-STATE.md` v4.4 lengkap

### ❌ Sistem TIDAK SIAP jika:

- Ada ❌ pada kategori kritis A–J di C14.1
- Simulator/API Tester masih ON di production
- `FEATURE_API_TESTER=true` tanpa `API_TESTER_ALLOW_PRODUCTION_REQUESTS=true` (crash loop)
- `QRIS_STATIC_PAYLOAD` kosong (`/ready` qris_static `configured=false` — payment utama tidak jalan)
- 🆕 `QRIS_STATIC_UNIQUE_CODE=false` (rekonsiliasi ambiguous)
- 🆕 W39–W41 tidak lulus (payload/qr_string bisa bocor / poster mengubah QR)
- Backup integrity di VM = failed, atau seed `qris_dynamic` < 8
- `AUTO_SEED=1` / password default / `CRON_HMAC_ENABLED=true` tanpa driver

---

## 🚀 Selamat Go-Live!

Anda telah menyelesaikan **~330 verifikasi end-to-end** untuk **Billas v4.4 dengan Tailscale Funnel**.

### Checklist akhir sebelum tidur:

- [ ] Backup DB + RouterOS config downloaded offsite (integrity di VM OK, seeds lengkap)
- [ ] `BILLAS-DEPLOY-STATE.md` disimpan (password manager + repo private)
- [ ] Password manager: SESSION/ENCRYPTION/CRON/WEBHOOK_SECRET, ADMIN_PASSWORD, MIKROTIK_PASS, TS_AUTHKEY, **QRIS_STATIC_PAYLOAD**
- [ ] Tanggal rotasi TS_AUTHKEY dicatat (90 hari)
- [ ] Scheduler `billas-cron` aktif (interval 2m)
- [ ] Funnel `tailscale funnel status` = `443 → 172.17.0.2:8080`
- [ ] `/ready` — `qris_static.configured=true`, demo=false, tanpa payload leak
- [ ] 🆕 Poster tampil di payment-status & voucher; logo aman/sah
- [ ] 🆕 1 transaksi e-wallet nyata terkonfirmasi (payable); rekonsiliasi lulus payable & tolak base
- [ ] Simulator & API Tester **OFF**
- [ ] `AUTO_SEED=0`
- [ ] Monitor `/health`, `/ready`, cron `job_state`, audit `qris_dynamic.created`

### Trade-off yang Anda terima dengan Tailscale Funnel + Fitur H:

| Keuntungan | Kerugian |
|---|---|
| ✅ HTTPS otomatis | ❌ Tidak ada WAF/DDoS edge |
| ✅ Tanpa IP publik / port forwarding | ❌ URL tidak bisa domain kustom |
| ✅ End-to-end encrypted | ❌ Satu hostname per node; port 443/8443/10000 |
| ✅ Gratis (personal) | ❌ Funnel beta |
| ✅ Mudah di CHR | ❌ Funnel tidak persisten default |
| 🆕 ✅ Nominal terkunci + poster profesional | 🆕 ❌ Settlement & payload merchant di luar Billas (BRI/QRIS) |
| 🆕 ✅ Rekonsiliasi nominal tepat otomatis-lewat-admin | 🆕 ❌ Tidak ada webhook otomatis untuk qris_static (manual, by design) |

**Semua pertahanan ada di aplikasi.** Guard W9–W43 (terutama **W35–W38 API Tester** dan **W39–W43 Fitur H**) adalah satu-satunya garis pertahanan. **Jangan pernah** aktifkan Simulator / API Tester di production tanpa izin dan audit terkontrol, **jangan pernah** log atau tampilkan `QRIS_STATIC_PAYLOAD` / `qr_string`, dan **selalu** rekonsiliasi dengan nominal **payable** yang sama persis.

---

## 📝 Changelog Tutorial (untuk dokumentasi Anda)

| Tanggal | Versi | Perubahan |
|---|---|---|
| 2026-11-07 | 3.0 (Bagian 1–4 v4.3) | Initial rewrite v4.2 → v4.3, Fitur G, dot-notation, guard fail-fast |
| 2026-11-23 | 3.1 (semua bagian) | Build VM-native: source langsung di Linux VM (`~/billas-src`) tanpa `/mnt/hgfs` |
| 2026-11-23 | **4.0 (semua bagian v4.4)** | **Basis aplikasi v4.4: Fitur H QRIS Dinamis Terkunci + Poster BRI R.NET WIFI; fail-safe payload (revisi B5.1 & W19); envlist lengkap v4.4 (~65 env); 8 seed settings `qris_dynamic.*`; guard 4-test B1.7; `/ready` granular; C10b T11 + C12d W39–W43; C9 diperluas (kolom Base/Payable/Unique, tolak amount); C15.21 runbook Fitur H; C16.8 rollback Fitur H; tag worker = v4.4; total verifikasi ~330.** |

---

## 🏁 Terima Kasih

Anda telah menyelesaikan **4 bagian tutorial Revisi 4.0** yang mencakup:

- **Persiapan** infrastruktur MikroTik x86 + Tailscale Funnel
- **Deploy** app + worker v4.4 (FPM83 + Nginx + OpenRC) dengan envlist lengkap
- **Feature testing** T2–T11 (termasuk Fitur G API Tester & **Fitur H QRIS Dinamis Terkunci + Poster**) + guards W9–W43
- **DoD, Runbook, Rollback, Go-Live** checklist final

**Simpan dokumen ini**, backup RouterOS + DB offsite, dan password manager Anda — itu aset paling berharga saat recovery cepat.

Selamat mengoperasikan **Billas v4.4** — *Satu billing, satu QR terkunci dalam satu poster.* 🚀

---

> **Versi 4.0 — Bagian 4 v4.4 (FINAL)** — terakhir diperbarui: 2026-11-23
> **Berdasarkan:** README v4.4 + dokumen v4.4-final-unified + Master Guide v1.3 + Tutorial Revisi 3.1
> **Status:** ✅ **SERI TUTORIAL v4.4 REVISI 4.0 SELESAI — 4 dari 4 bagian.**


