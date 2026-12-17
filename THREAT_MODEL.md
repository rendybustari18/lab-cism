# Threat Model — CISM

Threat model mencakup seluruh komponen repositori: SPA Vue, Nginx, Laravel API (`CismController`), Training Lab (`TrainingController`), PostgreSQL (`cism` dan `cism_training`), Docker Compose, volume SDS, dan akun demo.

Metode: **STRIDE** dengan inventaris aset, trust boundary, data flow, pemetaan ancaman ke requirement (`SECURITY_REQUIREMENTS.md`) dan test (`SECURITY_TEST_PLAN.md`).

## 1. Aset, aktor, dan trust boundary

### 1.1 Aset utama

| Aset | Lokasi | Dampak bila terganggu |
|---|---|---|
| Token Sanctum | `localStorage` browser, tabel `personal_access_tokens` | Account takeover, akses role |
| Kredensial & user | `users`, `DEMO_ACCOUNTS.md`, Compose | Takeover semua role, eskalasi |
| Data persediaan & request | `materials`, `material_requests`, `movements`, `suppliers` | Manipulasi stok, fraud operasional, kebocoran data |
| Dokumen SDS PDF | volume `sdsdata`, `documents` | Kebocoran/penghapusan/tampering dokumen keselamatan |
| Audit log | `audit_logs` | Hilangnya akuntabilitas, anti-forensik |
| Rahasia deployment | `docker-compose.yml`, `.env`, `APP_KEY`, password DB | Kompromi database, pemalsuan sesi/token |
| Fixture Training Lab | DB `cism_training`, `/api/sessions`, endpoint latihan | Latihan rentan disalahgunakan bila terekspos |
| Build/deployment | Dockerfiles, Nginx, Apache, Composer/npm | Supply-chain compromise, container escape |

### 1.2 Aktor

- **Requester** terautentikasi: membuat dan melihat request miliknya.
- **Warehouse Staff** terautentikasi: movement, issue, SDS, laporan.
- **Admin** terautentikasi: user, supplier, material, approval, laporan, audit, reset fixture.
- **Pengguna tanpa autentikasi** di localhost/jaringan lab.
- **Peserta latihan / insider**: dapat memanggil endpoint Training Lab langsung di luar UI.
- **Penyerang eksternal** bila port terekspos atau deployment salah konfigurasi.

### 1.3 Trust boundary

1. **Browser ↔ Nginx frontend** — HTTP di localhost; token di `localStorage`; XSS di origin ini dapat mencuri token.
2. **Nginx ↔ Laravel backend** — jaringan internal Compose; `/api/` diproxy, backend tidak dipublish.
3. **Laravel ↔ PostgreSQL `cism`** — kredensial `cism`; query bisnis.
4. **Laravel ↔ PostgreSQL `cism_training`** — koneksi `training`; seharusnya terisolasi dari data bisnis.
5. **Laravel ↔ filesystem `sdsdata`** — upload pengguna; path disimpan di DB.
6. **Build/runtime container ↔ host** — Compose, secret hardcoded, volume.
7. **Lingkungan lab ↔ luar lab** — port hanya `127.0.0.1`; boundary runtuh bila binding diubah atau di-deploy publik.

## 2. Data flow ringkas

```text
User
  | HTTP (localhost:8081), token di localStorage
  v
Nginx frontend --static--> Vue SPA
  | /api/* proxy
  v
Laravel API (routes/api.php)
  |-- auth:sanctum + CismController --> PostgreSQL cism
  |                                      |-- users/materials/suppliers
  |                                      |-- material_requests/movements
  |                                      |-- documents/audit_logs
  |-- Storage local --> volume sdsdata (SDS PDF)
  |
  |-- /api/sessions (tanpa auth) + endpoint TrainingController
  |                                  --> PostgreSQL cism_training
  |                                  --> file storage training-lab
  v
Response JSON / CSV / file download
```

`/api/sessions` berada di luar middleware `auth:sanctum` (`routes/api.php:9`). Endpoint Training Lab lain memakai `auth()->check()` di controller, bukan pemeriksaan role/ownership.

## 3. Ringkasan temuan arsitektur dan kode

| ID | Temuan | Lokasi | Dampak |
|---|---|---|---|
| F-01 | SQL injection pencarian laporan Training Lab | `TrainingController.php:35` — interpolasi `$search` ke `SELECT ... LIKE '%{$search}%'` | Baca/ubah data `cism_training`, bergantung privilege |
| F-02 | `/sessions` autentikasi hanya berbasis email, password nullable | `TrainingController.php:68-73`, `routes/api.php:9` | Siapa pun mendapat sesi `training-session-only` |
| F-03 | IDOR detail request Training Lab tanpa cek `owner_id` | `TrainingController.php:46-51` | Membaca request user lain |
| F-04 | Privilege escalation `/users/access` tanpa role Admin | `TrainingController.php:53-59` | User biasa mengubah role fixture |
| F-05 | Endpoint latihan lain tanpa otorisasi role/owner (`supplier`, `workflow`, `material`, `race`, `logging`, `request`) | `TrainingController.php:39-100` | Modifikasi supplier, approve tanpa alur, ubah stok, reservasi, event |
| F-06 | Race condition reservasi tanpa row lock | `TrainingController.php:90-94` | Reservasi melebihi stok |
| F-07 | Workflow bypass langsung status `approved` | `TrainingController.php:75-79` | Melewati approval Admin/reservasi |
| F-08 | Upload file bebas tanpa validasi tipe/ukuran | `TrainingController.php:61-66` | File berbahaya, DoS disk |
| F-09 | Event logging tidak menulis audit record | `TrainingController.php:96-100` | Tidak ada jejak aktivitas |
| F-10 | Kredensial dan `APP_KEY` hardcoded | `docker-compose.yml:7,21,28,33`, `DatabaseSeeder.php:14`, `DEMO_ACCOUNTS.md` | Kompromi DB/token di luar lab |
| F-11 | Token di `localStorage`, tanpa expiry/revocation on disable | `frontend/src/App.vue:7,16`, `config/sanctum.php` | XSS theft; token user nonaktif tetap valid |
| F-12 | CSV formula injection pada ekspor laporan | `CismController.php:45` | Eksekusi formula saat CSV dibuka korban |
| F-13 | Security headers tidak diset di Nginx | `frontend/nginx.conf` | Clickjacking, MIME sniffing, dampak XSS |
| F-14 | Endpoint latihan tanpa middleware isolasi lab; `/sessions` hanya throttle 20/menit | `routes/api.php:8-25` | Permukaan serangan tambahan bila terekspos |
| F-15 | Audit log aplikasi utama tidak immutable; event gagal/otorisasi minim | `CismController.php:14,19`, schema `audit_logs` | Penghapusan bukti, forensik terbatas |
| F-16 | Admin dapat menghapus/menonaktifkan admin terakhir atau dirinya sendiri | `CismController.php:33-34` | Lockout / kehilangan kontrol |
| F-17 | File SDS tidak ikut terhapus saat material cascade dihapus | migration `2026_12_16_000001:14`, `CismController.php:34` | File yatim, kebocoran data |
| F-18 | Password demo statis, policy baru `min:10`, tidak ada ganti/reset password | `CismController.php:29`, seeder | Credential reuse bila deploy salah |
| F-19 | Rate limit hanya login/sessions; tidak global | `routes/api.php` | Brute force terdistribusi, abuse endpoint |
| F-20 | `.env.example` default `APP_DEBUG=true` | `backend/.env.example:4` | Kebocoran detail bila disalin ke deployment |

## 4. Ancaman per kategori STRIDE

Skor: Likelihood (L) dan Impact (I) skala 1–5; Risk = L×I. Status mitigasi mengacu kode saat ini.

### 4.1 Spoofing

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-S1 | Login brute force / credential stuffing | `POST /api/login` dengan akun demo | 4 | 4 | 16 | Hash comparison, pesan error generik, throttle 20/menit | Tidak ada lockout per akun; kredensial demo publik; SR-AUTH-02/08 |
| T-S2 | Sesi palsu Training Lab | `POST /api/sessions` tanpa password, email `training@cism.local` | 5 | 3 | 15 | Endpoint hanya throttle | Autentikasi berbasis email saja; SR-AUTH-05 |
| T-S3 | Token theft via XSS | `localStorage.getItem('token')` di SPA | 3 | 5 | 15 | Tidak ada `v-html`; output di-escape | Token di localStorage, tanpa CSP; SR-AUTH-06, SR-INF-04 |
| T-S4 | Reuse token setelah user dinonaktifkan | Token Sanctum lama dipakai ke endpoint `auth:sanctum` | 4 | 5 | 20 | Cek `active` hanya saat login | Tidak ada revocation/expiry; SR-AUTH-03/04 |
| T-S5 | Forgot/hardcoded APP_KEY/DB password | Repo/Compose terbaca | 4 | 5 | 20 | Tidak ada | Secret plaintext di Compose; SR-INF-01 |

### 4.2 Tampering

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-T1 | SQL injection ubah/baca data lab | `POST /api/reports/inventory/preview` field `search` | 5 | 4 | 20 | Validasi string max 150 | Query interpolasi langsung; SR-IN-01 |
| T-T2 | Modifikasi supplier tanpa role | `POST /api/suppliers/notes` user mana pun terautentikasi | 5 | 3 | 15 | Hanya `auth()->check()` | Tidak ada role check; SR-AUTHZ-01/05 |
| T-T3 | Approval/reservasi ilegal | `POST /api/requests/approval` atau `/inventory/reservations` | 5 | 4 | 20 | Hanya auth | Workflow bypass, tanpa row lock; SR-BIZ-01/02 |
| T-T4 | Ubah stok/role/audit fixture | `/materials/update-stock`, `/users/access`, `/audit-logs/events` | 5 | 3 | 15 | Hanya auth | Tidak ada role/owner; SR-AUTHZ-01/04, SR-BIZ-03 |
| T-T5 | CSV formula injection | Nama material/supplier/request berawalan `=,+,-,@` diekspor | 3 | 4 | 12 | `fputcsv` escape CSV biasa | Tidak ada sanitasi formula; SR-IN-04 |
| T-T6 | Mutasi langsung DB aplikasi | Compose secret/env di repo | 3 | 5 | 15 | DB tidak dipublish | Secret hardcoded; SR-INF-01 |
| T-T7 | Manipulasi audit log | User dengan akses DB atau tidak ada proteksi append-only | 2 | 4 | 8 | Log insert pada event utama | Tidak immutable; event some hilang; SR-BIZ-03, SR-OPS-02 |

### 4.3 Repudiation

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-R1 | Aktivitas tanpa jejak | Endpoint `/audit-logs/events` tidak insert; akses ditolak tidak dilog; login gagal details kosong | 4 | 3 | 12 | Audit untuk event utama CismController | Logging lab hanya count; audit tidak lengkap; SR-OPS-01, SR-BIZ-03 |
| T-R2 | Penghapusan audit log | Akses langsung DB atau tidak ada retensi | 2 | 4 | 8 | Tidak ada | Tidak append-only/backup; SR-OPS-02/04 |
| T-R3 | Token/secret bocor di log | Debug/stack trace `.env.example` | 2 | 4 | 8 | Compose `APP_DEBUG=false` | Default dev true; pastikan produksi; SR-IN-06, SR-OPS-03 |

### 4.4 Information Disclosure

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-I1 | IDOR detail request lab | `POST /api/requests/inspection` dengan `id` korban | 5 | 3 | 15 | Validasi integer | Tidak cek `owner_id`; SR-AUTHZ-02 |
| T-I2 | Baca data request user lain via aplikasi utama | `GET /api/requests/{id}` | 1 | 4 | 4 | Filter `user_id` untuk requester | Terpenuhi; regresi wajib dites |
| T-I3 | Kebocoran SDS lintas role/internal | `/api/documents/{id}/download` | 2 | 4 | 8 | Warehouse-only, storage private | Admin/requester tidak boleh akses; nama file perlu sanitasi; SR-FILE-02/03 |
| T-I4 | Stack trace/env/SQL bocor | Error exception dengan debug true | 3 | 4 | 12 | Compose debug false | `.env.example` true; hardening; SR-IN-06, SR-INF-07 |
| T-I5 | Enumerasi email/user | Login error, endpoint users | 2 | 2 | 4 | Error login generik; users admin-only | Perlu rate limit/audit; SR-AUTH-01/02 |
| T-I6 | Akses file Training Lab oleh user lain | Storage `training-lab` tanpa otorisasi | 3 | 3 | 9 | Reset admin | Upload tanpa ownership; SR-FILE-01/03 |
| T-I7 | Kredensial demo dibaca dari repo | `DEMO_ACCOUNTS.md` | 4 | 4 | 16 | Diblokir Nginx untuk path `.md` tertentu | File repo tetap ada; ganti di luar lab; SR-AUTH-08 |

### 4.5 Denial of Service

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-D1 | Upload besar/berulang | `/api/documents`, `/api/documents/check`, `/api/sessions` | 4 | 3 | 12 | Cism upload PDF max 10MB; laravel default upload limit | Lab upload tanpa batas aplikasi; tidak ada rate limit endpoint; SR-FILE-01, SR-AUTH-02 |
| T-D2 | Brute force/abuse API | Endpoint tanpa throttle | 4 | 3 | 12 | Hanya `/login` `/sessions` | Rate limit global; SR-AUTH-02, F-19 |
| T-D3 | Race/oversubscription stok | Dua request reservasi bersamaan | 4 | 4 | 16 | Aplikasi utama lockForUpdate | Lab `reserve` tidak lock; SR-BIZ-01 |
| T-D4 | Error/debug volume atau DB overload | Query tanpa limit/search wildcard | 3 | 2 | 6 | Paginate 25 di Cism index | Laporan ikut bisa besar; report search wildcard; SR-IN-05 |
| T-D5 | Container compromise via unpinned image | Docker build/run | 2 | 4 | 8 | Image resmi | Tanpa digest/scan/non-root; SR-INF-06 |

### 4.6 Elevation of Privilege

| ID | Ancaman | Vektor / komponen | L | I | Risk | Mitigasi saat ini | Gap / requirement |
|---|---|---|---:|---:|---:|---|---|
| T-E1 | Naik role via fixture | `POST /api/users/access` role `admin` | 5 | 4 | 20 | Validasi enum role | Tidak ada cek Admin pemanggil; SR-AUTHZ-01/04 |
| T-E2 | Akses fungsi admin/warehouse | Endpoint Training Lab tanpa role; Cism endpoint role checks | 5 | 4 | 20 | Cism `admin()`/`warehouse()`/`requester()` | Lab hanya auth; SR-AUTHZ-01/05 |
| T-E3 | Admin self/lockout destruction | `DELETE /users/{id}` atau update `active=false` pada admin terakhir | 3 | 4 | 12 | Admin-only | Tidak ada last-admin/self-protection; SR-AUTHZ-06 |
| T-E4 | Token user disabled tetap berkuasa | Sanctum token valid setelah `active=false` | 4 | 5 | 20 | Cek active saat login | Revocation saat disable/role change; SR-AUTH-03/04 |
| T-E5 | Eksekusi file berbahaya dari upload | Lab upload file `.php`/HTML ke storage | 3 | 4 | 12 | File disimpan via Storage local (`training-lab`), tidak dieksekusi langsung | No type validation; if storage exposed risk; SR-FILE-01/04 |
| T-E6 | Repleksi file SDS | Upload PDF berbahaya/malware oleh Warehouse | 2 | 4 | 8 | MIME PDF, private storage | Tanpa malware scan; SR-FILE-04 |
| T-E7 | Bypass UI | Memanggil API langsung dengan token role rendah | 5 | 4 | 20 | Cek role di controller Cism | Latihan endpoint & beberapa gap; SR-AUTHZ-01/07 |

## 5. Matriks risiko utama (prioritas)

| Prioritas | Ancaman | Risk | Requirement terkait |
|---|---|---:|---|
| Kritis | T-S4, T-S5, T-T1, T-T3, T-E1, T-E2, T-E4, T-E7 | 20 | SR-AUTH-03/04/08, SR-IN-01, SR-BIZ-01/02, SR-AUTHZ-01/04/05 |
| Tinggi | T-S1, T-S2, T-S3, T-T2, T-T4, T-I1, T-I7, T-D3 | 15–16 | SR-AUTH-02/05/06, SR-AUTHZ-02/05, SR-BIZ-01, SR-INF-01 |
| Menengah | T-T5, T-T6, T-R1, T-I4, T-I6, T-D1, T-D2, T-E3, T-E5 | 12–15 | SR-IN-04, SR-OPS-01, SR-FILE-01/03, SR-INF-01/04 |
| Rendah/sisa | T-R2, T-R3, T-I2, T-I3, T-I5, T-D4, T-D5, T-E6 | 4–9 | SR-OPS-02/03, SR-FILE-02/04, SR-INF-05/06 |

## 6. Asumsi dan keputusan mitigasi

- Untuk mode latihan lokal: endpoint Training Lab rentan memang disengaja, tetapi wajib tetap hanya bind localhost, tidak memakai database aplikasi, dan tidak dianggap bagian dari kontrol keamanan bisnis.
- Untuk deployment non-latihan: semua temuan P1 pada dokumen requirement harus ditutup; endpoint Training Lab sebaiknya dinonaktifkan/removed dari build produksi.
- Mitigasi utama: ganti secret/deploy env, aktifkan revocation token dan expiry, tambahkan role/ownership checks pada semua endpoint, parameterized query + validasi upload, row lock transaksi, sanitasi CSV, security headers, rate limit, audit append-only, dan test regresi otomatis sesuai `SECURITY_TEST_PLAN.md`.
