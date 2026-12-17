# CISM – Security Assessment & Remediation

Dokumen ini memuat: (1) Security Requirement, (2) Threat Model, (3) Security Test Plan, (4) register temuan beserta *root cause, impact, mitigasi, langkah verifikasi*, dan (5) risiko tersisa.

- Sistem: CISM (Laravel 12 REST API + Sanctum, Vue 3 SPA, PostgreSQL 16, Docker Compose, nginx → Apache/PHP).
- Metode: review kode statis (white-box) seluruh `backend/`, `frontend/`, konfigurasi Docker/nginx, dan seed data.
- Severity: **Critical / High / Medium / Low** (dampak × kemudahan eksploitasi pada konteks aplikasi ini).

> **Status verifikasi (jujur):** perbaikan sudah diterapkan pada kode. Build frontend (`npm ci && npm run build`) dan `npm audit` (0 kerentanan) sudah dijalankan. Kode PHP/Docker **belum** dieksekusi di lingkungan penulisan (tidak ada PHP lokal; Docker tidak dijalankan atas permintaan), sehingga seluruh test case di bagian 3 perlu dijalankan dengan `scripts/security-tests.sh` setelah stack dinaikkan — lihat bagian 3.3.

---

## 1. Security Requirements

| ID | Kebutuhan keamanan | Dasar |
|---|---|---|
| **SR-01** | Semua endpoint selain `/login` wajib terautentikasi; token berumur terbatas dan **dicabut** saat akun dinonaktifkan, dihapus, atau role berubah. | OWASP ASVS V2/V3 |
| **SR-02** | Login harus tahan brute force (lockout per akun+IP, rate limit per IP), tidak membocorkan keberadaan akun (pesan & waktu respons seragam). | ASVS V2.2 |
| **SR-03** | Password: min. 10 karakter, kompleks, maks. 72 (batas bcrypt); disimpan hash; tidak ada kredensial default/hard-coded di repo atau UI. | ASVS V2.1, V2.10 |
| **SR-04** | Otorisasi di sisi server per fungsi (RBAC admin/warehouse/requester) **dan** per objek (requester hanya miliknya). Penolakan dicatat. | ASVS V4, API1/API5 |
| **SR-05** | Tidak ada eskalasi hak: admin tidak boleh mengunci dirinya sendiri / menghapus admin aktif terakhir; perubahan hak berlaku segera. | ASVS V4.1 |
| **SR-06** | Respons API tidak boleh memuat data sensitif (hash password, path file internal). | ASVS V8, API3 |
| **SR-07** | Semua input divalidasi (tipe, panjang, rentang); query berparameter; wildcard LIKE di-escape; angka dibatasi sesuai `decimal(12,2)`. | ASVS V5 |
| **SR-08** | Operasi stok/permintaan atomik (transaksi + row lock); stok tersedia tidak boleh negatif; status hanya berpindah via alur sah. | Business-logic / CWE-362 |
| **SR-09** | Unggahan SDS: hanya PDF (ekstensi + MIME + *magic bytes*), ≤10 MB, nama file di server acak, nama tampilan disanitasi, diunduh dengan `nosniff`. | ASVS V12 |
| **SR-10** | Ekspor CSV tidak boleh mengeksekusi formula spreadsheet. | CWE-1236 |
| **SR-11** | Audit log mencatat aktor, IP klien asli, waktu, dan peristiwa penting (login sukses/gagal/terkunci, akses ditolak, CRUD, keputusan, mutasi stok, ekspor/unduh). | ASVS V7 |
| **SR-12** | Secret (APP_KEY, password DB, password demo) tidak disimpan di repo; compose menolak start bila belum diisi. | ASVS V6/V14 |
| **SR-13** | Header keamanan (CSP, nosniff, X-Frame-Options, Referrer-Policy, no-store pada API), tanpa versi server, CORS ketat. | ASVS V14.4 |
| **SR-14** | Build reproducible & minim hak: dependency dari lockfile, image dipin, nginx non-root, `APP_DEBUG=false`, error selalu JSON tanpa stack trace. | ASVS V14.2 |
| **SR-15** | Endpoint latihan (SQLi/IDOR/race) nonaktif secara default; bila aktif tetap menerapkan SR-01…SR-08. | Defense in depth |

---

## 2. Threat Model

### 2.1 Aset
Akun & token pengguna · stok & reservasi bahan kimia (integritas) · data pemasok/permintaan · dokumen SDS (keselamatan) · audit log (non-repudiation) · secret konfigurasi · ketersediaan layanan gudang.

### 2.2 Aktor
Penyerang anonim (internet/LAN) · Requester berniat jahat/iseng · Warehouse staff berniat jahat · Admin yang akunnya diambil alih · akun yang sudah dinonaktifkan (mantan karyawan) · insider dengan akses repo/Docker.

### 2.3 Diagram alur & batas kepercayaan

```
 Browser (SPA Vue) ──HTTP──▶ [TB1] nginx :8080 ──▶ [TB2] Apache+Laravel :80 ──▶ [TB3] PostgreSQL
   token di sessionStorage      CSP, rate-limit       Sanctum, RBAC, validasi      DB `cism` + DB `cism_training`
                                                      └──▶ storage/app/private (SDS PDF)
```
TB1 = internet→aplikasi, TB2 = jaringan Docker internal (hanya nginx boleh mengirim `X-Forwarded-*`), TB3 = aplikasi→data.

### 2.4 STRIDE per komponen

| Komponen | Ancaman (STRIDE) | Skenario | Temuan | Kontrol |
|---|---|---|---|---|
| Login `/api/login` | **S**poofing, **I**nfo disclosure, **D**oS | Brute force/credential stuffing; enumerasi akun dari selisih waktu; semua klien tampak berasal dari IP nginx sehingga satu penyerang memblokir semua user | F-12 | Lockout akun+IP, `Hash::make` dummy, limit nginx, trust proxy |
| `/api/sessions` (lab) | **S** | Password tidak diperiksa → login sebagai `training@cism.local` | F-02 | Verifikasi hash |
| Token Sanctum | **S**, **E**levation | Token tak pernah kedaluwarsa & tetap hidup setelah akun dinonaktifkan/role diubah | F-11 | Expiry 480 mnt, revoke, middleware `active` |
| API CRUD/Requests | **E**, **T** | Requester membaca/mengubah objek lain (IDOR); admin menghapus admin terakhir | F-03, F-13 | Filter kepemilikan, guard admin terakhir |
| Endpoint lab `/users/access`, `/requests/approval`, `/materials/update-stock` | **E**, **T** | Requester menaikkan role / menyetujui / mengubah stok | F-04, F-06 | Role gate + validasi + transaksi |
| Query laporan lab | **T**, **I** | SQL injection pada `LIKE '%{$search}%'` | F-01 | Query berparameter |
| Reservasi stok | **T**, **D** | Race condition → reservasi > stok | F-05 | Transaksi + `lockForUpdate` |
| Daftar user/dokumen | **I** | Hash password & path file bocor | F-10 | Whitelist kolom |
| Upload SDS | **T**, **E**, **D** | File berbahaya berekstensi `.pdf`, nama file jahat, file besar | F-07, F-15 | Magic-byte, nama acak, limit |
| Ekspor CSV | **T**, **E** (client) | Nama bahan `=HYPERLINK(...)` dieksekusi di Excel | F-14 | Prefix `'` |
| Audit log | **R**epudiation | Login tercatat tanpa user; IP selalu IP proxy; akses ditolak tak tercatat; endpoint "logging" tak mencatat apa pun | F-08, F-21 | Perbaikan logging |
| nginx/Apache | **I**, **T** | Tanpa CSP/headers, versi server terlihat, upload >1 MB ditolak | F-18 | Header, `server_tokens off` |
| Repo/Compose | **I** | `APP_KEY`, password DB, password demo ada di git & UI | F-09 | `.env` wajib |
| Build/Supply chain | **T** | `bun install` tanpa lockfile; image tak dipin; root | F-19 | `npm ci`, pin, non-root |
| SPA | **I**, **E** | XSS mencuri token di storage | F-17 | CSP, sessionStorage, token pendek |

### 2.5 Top risk (sebelum perbaikan)
1. Eskalasi hak & manipulasi stok oleh requester via endpoint lab (F-04). 2. SQL injection (F-01). 3. Secret & kredensial default (F-09). 4. Hash password bocor + token abadi (F-10/F-11). 5. IDOR (F-03).

---

## 3. Security Test Plan

### 3.1 Ruang lingkup & lingkungan
Black-box via HTTP terhadap stack Docker; role uji: admin, warehouse, requester1, requester2, anonim. Data uji: akun demo + fixture lab (`LAB_ENABLED=true`).

### 3.2 Test case (otomatis oleh `scripts/security-tests.sh`)

| ID | Temuan | Langkah | Hasil yang diharapkan |
|---|---|---|---|
| TC-AUTH-01 | F-12 | Login password salah | 422 |
| TC-AUTH-02 | F-12 | 8× login gagal untuk satu email | ≥1 respons **429** |
| TC-AUTH-03 | F-22 | `GET /api/profile` tanpa header Accept | 401 JSON (bukan 500/redirect) |
| TC-AUTH-04 | F-11 | Bearer token sampah | 401 |
| TC-AUTH-05a-c | F-11 | Buat user → login → admin nonaktifkan → pakai token lama / login ulang | token lama **401**, login ulang 422 |
| TC-AUTH-06 | F-09/SR-03 | Buat user dengan password lemah | 422 |
| TC-AUTHZ-01…05 | F-04 | Requester → `/users`, `/audit_logs`, approve; warehouse → buat user; admin → issue | 403 semua |
| TC-AUTHZ-06…08 | F-13 | Admin menonaktifkan/menurunkan/menghapus akunnya sendiri | 422 |
| TC-DATA-01…03 | F-10 | Daftar & update user; daftar dokumen | tidak ada `password`/`$2y$`/`path` |
| TC-VAL-01…03 | F-16 | Qty `999999999999999`; `search[]=a`; material `hazard_class:""` | 422 / 422 / 200 (bukan 500) |
| TC-IDOR-01…03 | F-03 | Requester2 membaca/list request milik requester1 | 404 / tidak muncul |
| TC-UP-01…03 | F-15 | File palsu `.pdf` (header `MZ`); PDF valid; requester upload | 422 / 200 / 403 |
| TC-CSV-01 | F-14 | Material bernama `=HYPERLINK(..)` → ekspor CSV | sel diawali `'` |
| TC-HDR-* | F-18 | Header frontend & API, `/.env`, `/README.md` | header ada; versi server tak tampak; 404 |
| TC-LAB-01…13 | F-01…F-08 | SQLi, IDOR, role change, approve, stok, `/sessions`, upload, 20 reservasi paralel, reset | lihat skrip |

### 3.3 Cara menjalankan
```bash
cp .env.example .env            # isi APP_KEY, DB_PASSWORD, LAB_DB_PASSWORD, DEMO_PASSWORD; LAB_ENABLED=true untuk uji lab
docker compose up --build -d
BASE=http://127.0.0.1:8081 DEMO_PASSWORD='<nilai di .env>' LAB=1 ./scripts/security-tests.sh
```
Exit code = jumlah test gagal (CI-friendly). Uji manual tambahan: (a) `LAB_ENABLED=false` → semua rute lab 404; (b) cek `audit_logs` memuat IP klien asli (bukan IP kontainer nginx) dan event `access_denied`; (c) `docker compose config` gagal bila `.env` kosong; (d) tampilan login tidak berisi kredensial.

### 3.4 Pengujian lanjutan yang disarankan
`composer audit`, OWASP ZAP baseline scan, Trivy image scan, SAST (Larastan/Psalm taint), uji beban untuk validasi limiter, DAST authenticated per role.

---

## 4. Register Temuan & Perbaikan

Ringkasan:

| ID | Temuan | Severity | Berkas utama |
|---|---|---|---|
| F-01 | SQL Injection pada pratinjau laporan (lab) | **Critical** | `TrainingController` |
| F-02 | Bypass autentikasi `/api/sessions` (password tak dicek) | **High** | `TrainingController` |
| F-03 | IDOR/BOLA (request inspection, supplier notes) | **High** | `TrainingController` |
| F-04 | Broken function-level authz (ubah role, ubah stok, approve oleh siapa saja) | **Critical** | `TrainingController` |
| F-05 | Race condition reservasi stok | Medium | `TrainingController` |
| F-06 | Persetujuan tanpa cek stok / status | Medium | `TrainingController` |
| F-07 | Unrestricted file upload (lab) | Medium | `TrainingController` |
| F-08 | Endpoint audit "logging" tidak mencatat | Low | `TrainingController` |
| F-09 | Secret & kredensial default di repo/UI | **High** | `docker-compose.yml`, `App.vue`, seeder |
| F-10 | Kebocoran hash password & path internal | **High** | `CismController` |
| F-11 | Token tak kedaluwarsa & tak dicabut | **High** | `CismController`, `sanctum.php` |
| F-12 | Brute force, enumerasi akun, IP proxy salah | Medium | `CismController`, nginx |
| F-13 | Admin lockout / admin terakhir / FK → 500 | Medium | `CismController` |
| F-14 | CSV/formula injection | Medium | `CismController` |
| F-15 | Validasi unggahan SDS lemah | Medium | `CismController` |
| F-16 | Validasi input & error 500 | Low | `CismController` |
| F-17 | Token di `localStorage` | Medium | `App.vue` |
| F-18 | Header keamanan/CORS/disclosure | Medium | nginx, Apache, middleware |
| F-19 | Supply chain & hardening container | Medium | Dockerfile, compose |
| F-20 | Endpoint latihan aktif di semua lingkungan | Medium | `routes/api.php` |
| F-21 | Audit log tidak akurat/tidak lengkap | Medium | `CismController`, `bootstrap/app.php` |
| F-22 | Error auth → HTML/500 | Low | `bootstrap/app.php` |


---

### F-01 — SQL Injection pada `POST /reports/inventory/preview` · Critical
- **Issue:** parameter `search` disisipkan langsung ke SQL: `... WHERE name LIKE '%{$search}%'` (`select()` mentah).
- **Root cause:** konkatenasi string ke query; tidak ada binding; tidak ada pembatasan role.
- **Impact:** pembacaan seluruh tabel database lab (dan, tergantung hak, lebih jauh) lewat `UNION`/boolean injection; kebocoran data & integritas.
- **Fix:** Query Builder dengan binding `where('name','ilike', '%'.addcslashes($search,'%_\\').'%')`; kolom di-whitelist; hanya `admin`/`warehouse`.
- **Verifikasi:** TC-LAB-01 (`zzz' OR '1'='1` → `count: 0`), TC-LAB-02 (requester → 403). Manual: `' UNION SELECT id,content,stock FROM training_lab--` tidak mengembalikan baris.
- **Risiko tersisa:** Rendah. Role DB lab (`cism_lab`) sudah dipisah dan non-superuser.

### F-02 — Bypass autentikasi `POST /sessions` · High
- **Issue:** endpoint hanya membandingkan email dengan `training@cism.local`; password tak pernah diperiksa dan mengembalikan "session" statis.
- **Root cause:** `password` opsional, `password_hash` di DB tidak dipakai.
- **Impact:** siapa pun dapat "login" sebagai akun lab tanpa password.
- **Fix:** `password` wajib; `Hash::check` terhadap `password_hash` (waktu konstan, hash dummy bila baris tak ada); tanpa token statis; throttle `5/menit`; password fixture dari `LAB_ACCOUNT_PASSWORD` atau acak.
- **Verifikasi:** TC-LAB-10 (password salah → 401).
- **Risiko tersisa:** Rendah; endpoint tidak menerbitkan sesi apa pun.

### F-03 — IDOR/BOLA pada `/requests/inspection` dan `/suppliers/notes` · High
- **Issue:** baris dicari hanya dengan `id`; `owner_id` dikembalikan tetapi tidak pernah dicocokkan. `/suppliers/notes` selalu mengubah baris pertama tanpa cek kepemilikan.
- **Root cause:** tidak ada otorisasi level-objek.
- **Impact:** membaca/menimpa data milik pengguna lain; enumerasi `id`.
- **Fix:** helper `ownedRow()` – non-admin hanya dapat mengakses baris dengan `owner_id = auth()->id()`; baris asing menjawab **404** (tidak membocorkan keberadaan). Konten catatan di-`strip_tags`.
- **Verifikasi:** TC-LAB-03/04/09.
- **Risiko tersisa:** Rendah.

### F-04 — Broken Function-Level Authorization · Critical
- **Issue:** `/users/access` (ubah role), `/requests/approval` (setujui), `/materials/update-stock` (set `stock` & `reserved`) dapat dipanggil oleh **role apa pun**; `update-stock` menerima `reserved` dari klien (mass assignment).
- **Root cause:** hanya `auth:sanctum`; tak ada pemeriksaan role per fungsi.
- **Impact:** requester menjadi admin, menyetujui sendiri permintaan, memalsukan stok/reservasi → kerugian operasional & keselamatan (bahan berbahaya).
- **Fix:** `allow()` per fungsi (privilege: admin; workflow: admin; material: admin/warehouse); `reserved` tidak lagi dapat diisi klien; stok tak boleh < reserved; perubahan dicatat; penolakan dicatat.
- **Verifikasi:** TC-LAB-05/06/08/13.
- **Risiko tersisa:** Rendah.

### F-05 — Race condition reservasi (`/inventory/reservations`) · Medium
- **Issue:** *check-then-act* dengan `usleep(250000)` di antara cek dan update tanpa transaksi.
- **Root cause:** tidak ada transaksi/lock → TOCTOU.
- **Impact:** reservasi melebihi stok (oversell) lewat request paralel.
- **Fix:** `transaction()` + `lockForUpdate()`; penundaan buatan dihapus.
- **Verifikasi:** TC-LAB-12 (20 request paralel qty 1 pada stok 10 → `reserved ≤ 10`).
- **Risiko tersisa:** Rendah.

### F-06 — Persetujuan workflow tanpa cek stok/status · Medium
- **Issue:** `/requests/approval` selalu men-set `approved` (fixture: stok 4 < qty 6) dan tidak menambah reservasi; dapat dipanggil ulang.
- **Root cause:** aturan bisnis tidak ditegakkan di server.
- **Impact:** persetujuan melebihi stok; status tidak konsisten.
- **Fix:** hanya dari `pending` (409 selain itu), 422 bila `stok - reserved < qty`, menambah `reserved`, atomik.
- **Verifikasi:** TC-LAB-07 (→ 422).
- **Risiko tersisa:** Rendah.

### F-07 — Unrestricted upload (`/documents/check`) · Medium
- **Issue:** menerima file apa pun ≤10 MB, disimpan dengan nama dari `store()` tanpa pengecekan jenis.
- **Root cause:** hanya `file|max`.
- **Impact:** unggah HTML/skrip/executable; penyalahgunaan penyimpanan.
- **Fix:** `mimes:pdf` + `mimetypes:application/pdf` + cek *magic bytes* `%PDF-`; nama acak UUID; nama tampilan disanitasi.
- **Verifikasi:** TC-LAB-11 / TC-UP-01.
- **Risiko tersisa:** Medium-rendah — tidak ada pemindaian malware; PDF dapat memuat konten aktif (JavaScript) → lihat §5.

### F-08 — `/audit-logs/events` tidak mencatat · Low
- **Issue:** hanya menghitung baris; event yang dikirim tak ditulis.
- **Root cause:** implementasi tidak lengkap.
- **Impact:** repudiation; kontrol audit semu.
- **Fix:** menulis event (aktor, waktu) ke `training_audits`; nama event divalidasi regex.
- **Verifikasi:** jumlah `recorded` bertambah per panggilan; baris memiliki `actor_id`.
- **Risiko tersisa:** Rendah.

### F-09 — Secret & kredensial default di repo/UI · High
- **Issue:** `APP_KEY`, password DB (`cism-local-only`, `cism-lab-local`), password demo `CismDemo!2026` ditulis di `docker-compose.yml`, `postgres-init.sql`, `DEMO_ACCOUNTS.md`, seeder; form login **sudah terisi** `admin@cism.local` / password demo.
- **Root cause:** kenyamanan lab dibawa ke konfigurasi yang berjalan sebagai `APP_ENV=production`.
- **Impact:** siapa pun dengan akses repo/jaringan dapat login sebagai admin, memalsukan *encrypted payload* (APP_KEY dapat ditebak), dan mengakses DB.
- **Fix:** semua secret dari `.env` (`${VAR:?}` – compose gagal bila kosong; `.env` di-`gitignore`; `.env.example` disediakan); `postgres-init.sh` membaca `LAB_DB_PASSWORD`; seeder membaca `DEMO_PASSWORD` dan **tidak membuat user** di production bila kosong; form login tidak lagi terisi.
- **Verifikasi:** `docker compose config` tanpa `.env` → error; `grep -R "CismDemo\|cism-local" .` hanya muncul di dokumen ini/`DEMO_ACCOUNTS.md`; login page kosong.
- **Risiko tersisa:** **Wajib tindakan operator:** (1) *rotasi* — volume `pgdata` lama masih memakai password lama & akun demo lama (lihat §6); (2) nilai lama masih ada di **riwayat git** → anggap bocor; (3) `DEMO_ACCOUNTS.md` masih mendokumentasikan password lama (hanya untuk pelatihan) — perbarui.

### F-10 — Kebocoran hash password & path internal · High
- **Issue:** `GET /users` mengembalikan `DB::table('users')` penuh (kolom `password`, `remember_token`); `PUT /users/{id}` juga; `GET /documents` memuat `path` penyimpanan.
- **Root cause:** `SELECT *` pada query builder tanpa serialisasi/`$hidden`.
- **Impact:** hash bcrypt diambil untuk *offline cracking*; struktur penyimpanan terekspos. UI bahkan menampilkan kolom tabel apa adanya.
- **Fix:** whitelist kolom (`USER_COLUMNS`, `DOCUMENT_COLUMNS`) pada list, update, dan upload.
- **Verifikasi:** TC-DATA-01…03.
- **Risiko tersisa:** Rendah. Hash yang pernah terekspos sebelum patch → paksa rotasi password.

### F-11 — Token tak kedaluwarsa & tak dicabut · High
- **Issue:** `sanctum.expiration = null`; menonaktifkan/menghapus user atau mengubah role tidak mematikan token yang ada; middleware tidak memeriksa `active`.
- **Root cause:** pengecekan `active` hanya saat login.
- **Impact:** mantan karyawan/akun yang diturunkan tetap punya akses penuh tanpa batas waktu; token yang dicuri berlaku selamanya.
- **Fix:** `SANCTUM_EXPIRATION=480` menit; `EnsureUserActive` (alias `active`) di semua rute terproteksi; pencabutan semua token saat nonaktif/ganti role/hapus.
- **Verifikasi:** TC-AUTH-05a-c.
- **Risiko tersisa:** Medium-rendah: tidak ada tombol "logout semua perangkat" & tidak ada idle-timeout; token kedaluwarsa tidak otomatis dihapus dari tabel (jadwalkan `sanctum:prune-expired`).

### F-12 — Brute force, enumerasi akun, IP klien salah · Medium
- **Issue:** hanya `throttle:20,1` per IP; waktu respons berbeda bila email tak ada (tak ada `Hash::check`); nginx tak meneruskan IP → semua klien memakai IP kontainer (limit global & audit IP salah).
- **Root cause:** proteksi login minimal; konfigurasi proxy kurang.
- **Impact:** tebak password tanpa batas efektif; satu penyerang dapat mengunci semua pengguna; forensik tak akurat.
- **Fix:** lockout 5 gagal/15 mnt per *email+IP* (429 + `Retry-After`, tercatat `login_locked`); `Hash::make` dummy menyamakan waktu; nginx `limit_req` 10/mnt pada `/api/login`; `X-Forwarded-For $remote_addr` + `trustProxies` hanya untuk rentang IP privat; email dinormalisasi lowercase.
- **Verifikasi:** TC-AUTH-02; periksa `audit_logs.ip` ≠ IP kontainer.
- **Risiko tersisa:** Medium-rendah: tanpa MFA; penyerang terdistribusi (banyak IP) dapat menyiasati limit per IP; lockout per email+IP memungkinkan *targeted nuisance* terbatas (hanya dari IP yang sama).

### F-13 — Admin lockout, admin terakhir, FK → 500 · Medium
- **Issue:** admin dapat menghapus/menonaktifkan/menurunkan dirinya atau admin aktif terakhir; menghapus entitas yang direferensikan menghasilkan error 500.
- **Root cause:** tak ada invarian bisnis; `QueryException` tak ditangani.
- **Impact:** *denial of administration*; error mentah.
- **Fix:** tolak (422) aksi pada diri sendiri dan pada admin aktif terakhir; FK violation → **409** dengan pesan jelas; file SDS ikut dibersihkan saat material dihapus.
- **Verifikasi:** TC-AUTHZ-06…08.
- **Risiko tersisa:** Rendah. Cek "admin terakhir" belum memakai lock (dua admin yang saling menurunkan secara bersamaan dapat lolos) – sangat kecil kemungkinannya.

### F-14 — CSV/Formula injection · Medium
- **Issue:** nilai seperti `=HYPERLINK(...)`, `+cmd`, `@SUM` dari nama bahan/pemasok ditulis apa adanya ke CSV.
- **Root cause:** `fputcsv` tanpa sanitasi untuk spreadsheet.
- **Impact:** eksekusi formula/DDE/eksfiltrasi di Excel milik admin/warehouse yang membuka laporan.
- **Fix:** sel string non-numerik berawalan `= + - @ \t \r` diawali `'`.
- **Verifikasi:** TC-CSV-01.
- **Risiko tersisa:** Rendah.

### F-15 — Validasi unggahan SDS lemah · Medium
- **Issue:** hanya `mimes:pdf`; nama asli klien disimpan (dapat >255 karakter → 500, karakter kontrol); unduhan tanpa `nosniff`; batas PHP (`upload_max_filesize` 2 MB) & nginx (1 MB) membuat batas 10 MB tak pernah berlaku.
- **Fix:** `mimetypes` + magic bytes; penyimpanan `sds/<uuid>.pdf`; nama tampilan disanitasi ≤120; header `Content-Type: application/pdf` + `nosniff`; unduhan dicatat; `client_max_body_size 11m`, `upload_max_filesize=10M`.
- **Verifikasi:** TC-UP-01…03; unggah PDF 5 MB berhasil.
- **Risiko tersisa:** lihat F-07 (tanpa antivirus; PDF aktif).

### F-16 — Validasi input & error 500 · Low
- **Issue:** `search` bertipe array → 500; `%`/`_` tidak di-escape; `quantity` tanpa batas atas melimpah `decimal(12,2)`; `hazard_class` kosong → INSERT `NULL` pada kolom NOT NULL (500); `index` mengabaikan batas panjang.
- **Fix:** `search` string ≤100; `like()` meng-escape wildcard; `max` pada angka; default `General`/`L`/`10`; semua `abort` memakai kode yang tepat (404/409/422).
- **Verifikasi:** TC-VAL-01…03.
- **Risiko tersisa:** Rendah.

### F-17 — Token di `localStorage` · Medium
- **Issue:** token bearer bertahan lintas sesi browser dan dapat dibaca skrip apa pun.
- **Fix (parsial):** pindah ke `sessionStorage` (hilang saat tab ditutup), CSP ketat `script-src 'self'`, token 8 jam, penanganan 401 membersihkan sesi.
- **Verifikasi:** DevTools → Application: tidak ada `token` di Local Storage; header CSP ada (TC-HDR).
- **Risiko tersisa:** **Medium** — jika terjadi XSS, token masih dapat dicuri. Perbaikan tuntas: cookie `HttpOnly; Secure; SameSite=Strict` + CSRF (Sanctum SPA mode) — perubahan arsitektur, direkomendasikan sebagai tahap berikut.

### F-18 — Header keamanan, CORS, disclosure · Medium
- **Issue:** tidak ada CSP/X-Frame-Options/nosniff/Referrer-Policy; versi nginx & Apache/PHP terlihat; CORS default framework `*`.
- **Fix:** header di nginx (CSP, `X-Frame-Options: DENY`, nosniff, Referrer-Policy, Permissions-Policy, COOP) dan middleware `SecurityHeaders` (API `no-store`); `server_tokens off`, `ServerTokens Prod`, `expose_php=Off`; `config/cors.php` default tanpa origin lintas; file dotfile ditolak.
- **Verifikasi:** TC-HDR-*; `curl -I`.
- **Risiko tersisa:** CSP mengizinkan `fonts.googleapis.com`/`fonts.gstatic.com` (lihat §5). Tidak ada HSTS karena layanan berjalan HTTP lokal — **wajib** ditambahkan saat TLS dipasang.

### F-19 — Supply chain & hardening container · Medium
- **Issue:** `bun install` tanpa lockfile (hanya `package.json` yang disalin → versi mengambang); image `latest`-like (`composer:2`, `oven/bun:1`); nginx root; `php.ini` default; `.dockerignore` backend minimal; DB/compose tanpa `no-new-privileges`.
- **Fix:** `npm ci` dari `package-lock.json` (build teruji, `npm audit` 0 temuan); image dipin (`composer:2.8`, `node:22-alpine`, `nginx-unprivileged:1.27`); nginx non-root (port 8080); `php.ini-production` + `php-security.ini`; `.dockerignore` diperketat; `no-new-privileges`; izin `storage` `o=` .
- **Verifikasi:** `docker compose build` sukses; `docker compose exec frontend id` ≠ root; `docker compose exec backend php -i | grep expose_php`.
- **Risiko tersisa:** image dipin per tag (bukan digest); Apache master process tetap root (worker `www-data`); belum ada pemindaian image (Trivy) maupun `composer audit` otomatis — **belum dijalankan**.

### F-20 — Endpoint latihan selalu aktif · Medium
- **Issue:** 10 endpoint fixture terdaftar di semua lingkungan, termasuk `APP_ENV=production`.
- **Fix:** didaftarkan hanya bila `LAB_ENABLED=true` (default `false`), seeding fixture ikut bergantung pada flag; kontrol F-01…F-08 tetap berlaku bila diaktifkan.
- **Verifikasi:** `LAB_ENABLED=false` → `POST /api/reports/inventory/preview` = 404.
- **Risiko tersisa:** Rendah. Catatan: fixture kini *aman*; bila instruktur butuh versi rentan untuk latihan, simpan di cabang terpisah (jangan di `main`).

### F-21 — Audit log tak akurat/tak lengkap · Medium
- **Issue:** event `login` tercatat dengan `user_id = NULL`; IP = IP proxy; akses ditolak, unduhan SDS, ekspor laporan tidak tercatat.
- **Fix:** user diset sebelum log login; `trustProxies`; event baru: `login_locked`, `access_denied`, `sds_downloaded`, `report_exported`, `users_updated` (daftar field).
- **Verifikasi:** setelah menjalankan skrip uji, `GET /api/audit_logs` (admin) memuat event tersebut dengan IP klien.
- **Risiko tersisa:** Medium — log berada di DB yang sama dan dapat dihapus oleh DBA; tidak ada *tamper-evidence*/pengiriman ke SIEM; tidak ada retensi.

### F-22 — Error autentikasi → HTML/500 · Low
- **Issue:** `Unauthenticated` tanpa `Accept: application/json` memicu redirect ke rute `login` yang tidak ada → 500 + potensi bocor jejak bila debug.
- **Fix:** `shouldRenderJsonWhen` untuk `api/*`; `APP_DEBUG=false` default (`.env.example` ikut diubah).
- **Verifikasi:** TC-AUTH-03.
- **Risiko tersisa:** Rendah.

---

## 5. Risiko Tersisa (Residual Risk Register)

| # | Risiko | Level | Alasan belum ditutup | Rekomendasi |
|---|---|---|---|---|
| R-1 | Token bearer di `sessionStorage` dapat dicuri via XSS | Medium | Perlu perubahan arsitektur auth | Cookie HttpOnly + CSRF (Sanctum SPA) |
| R-2 | Tidak ada TLS/HSTS; trafik & token plaintext di luar `127.0.0.1` | **High bila dipublikasikan** | Ditujukan lokal | Reverse proxy HTTPS, HSTS, `Secure` cookie |
| R-3 | Tanpa MFA, tanpa fitur ganti/reset password, tanpa kebijakan kedaluwarsa | Medium | Di luar cakupan fitur | MFA (TOTP) untuk admin, alur ganti password |
| R-4 | Secret lama ada di riwayat git & volume lama | **High sampai dirotasi** | Perlu tindakan operator | Rotasi APP_KEY/password; `git filter-repo` bila repo dibagikan |
| R-5 | PDF SDS tanpa pemindaian malware / konten aktif | Medium | Butuh komponen tambahan | ClamAV + CDR; `Content-Disposition: attachment` (sudah via download) |
| R-6 | Audit log tidak *tamper-evident*, tanpa retensi/SIEM | Medium | Infrastruktur | Kirim ke log terpusat/append-only |
| R-7 | Font Google (pihak ketiga) di CSS | Low | Dampak desain | Self-host font lalu cabut allowlist CSP |
| R-8 | Image dipin per tag, belum digest; belum ada Trivy/`composer audit`/SAST di CI | Medium | Tidak dapat dijalankan di lingkungan ini | Tambah ke CI |
| R-9 | PostgreSQL tanpa TLS antar-kontainer, tanpa enkripsi at-rest, tanpa backup | Low–Medium | Jaringan Docker privat | `sslmode=require`, enkripsi volume, backup terenkripsi |
| R-10 | Satu tahap persetujuan oleh admin (tanpa *four-eyes* untuk mutasi stok manual) | Medium (proses) | Keputusan bisnis | Persetujuan ganda untuk stok-out besar |
| R-11 | Guard "admin terakhir" tanpa lock; rate limiter memakai cache DB | Low | Kemungkinan sangat kecil | Lock/constraint DB; Redis |
| R-12 | **Perbaikan belum dieksekusi di runtime** (PHP/Docker tak tersedia saat penulisan) | **Perlu dikonfirmasi** | Keterbatasan lingkungan | Jalankan §3.3 dan perbaiki bila ada test gagal |
| R-13 | Tidak ada test otomatis PHPUnit untuk logika bisnis (hanya skrip HTTP) | Medium | Cakupan waktu | Tambah feature test per aturan SR-04…SR-08 |

---

## 6. Catatan Deploy / Migrasi

1. `cp .env.example .env` lalu isi semua nilai (`openssl rand -base64 24` untuk password; `echo "base64:$(openssl rand -base64 32)"` untuk `APP_KEY`). Mengganti `APP_KEY` membuat data terenkripsi lama tak terbaca (aplikasi ini tidak menyimpan data terenkripsi; token Sanctum hanya di-hash sehingga tidak terpengaruh).
2. **Instalasi baru:** `docker compose up --build -d`.
3. **Instalasi lama (volume sudah ada):** init DB hanya berjalan pada volume kosong, jadi — `docker compose down -v` (menghapus data lokal) **atau** ganti manual: `ALTER ROLE cism PASSWORD '…'; ALTER ROLE cism_lab PASSWORD '…';` dan ubah password akun demo (`php artisan tinker`). Hapus/rotasi akun demo lama.
4. Port internal nginx berubah ke `8080` (mapping host tetap `127.0.0.1:${CISM_HTTP_PORT:-8081}`).
5. Jadwalkan `php artisan sanctum:prune-expired --hours=24` agar tabel token tidak membengkak.
6. Mengaktifkan latihan: `LAB_ENABLED=true` (+ `LAB_ACCOUNT_PASSWORD` opsional) lalu `docker compose up -d --force-recreate backend`.
