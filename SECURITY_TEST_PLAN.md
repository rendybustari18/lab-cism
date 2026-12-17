# Security Test Plan — CISM

Rencana pengujian ini memvalidasi `SECURITY_REQUIREMENTS.md` dan ancaman pada `THREAT_MODEL.md` untuk seluruh komponen: API Laravel, SPA Vue, endpoint Training Lab, PostgreSQL, Nginx, Docker Compose, upload SDS, laporan CSV, dan audit log.

## 1. Tujuan dan ruang lingkup

Tujuan:
- Memverifikasi autentikasi, otorisasi role/ownership, isolasi data, integritas stok/workflow, keamanan upload, keamanan output CSV, audit, rate limit, hardening deployment, dan resistensi injection/race.
- Memastikan endpoint Training Lab yang rentan terisolasi dan tidak memengaruhi database aplikasi (`cism`).
- Menghasilkan bukti lulus/gagal yang dapat direproduksi untuk setiap requirement P1/P2.

Dalam cakupan: `backend/` (routes, controller, config, migration, seeder, Dockerfile), `frontend/` (App.vue, nginx.conf, Dockerfile), `docker-compose.yml`, `DEMO_ACCOUNTS.md`, `documentation.md`.

Di luar cakupan: pengujian beban skala produksi, audit source code PHP runtime/framework di luar dependency yang diketahui, uji fisik, dan pengujian fitur yang tidak ada di kode (registrasi, MFA, reset password).

## 2. Lingkungan dan data uji

### 2.1 Environment

- Baseline: `sudo docker compose up --build -d`; akses `http://127.0.0.1:${CISM_HTTP_PORT:-8081}`.
- Database: PostgreSQL `cism` dan `cism_training` dari Compose.
- Akun uji: gunakan akun demo `DEMO_ACCOUNTS.md` untuk baseline; buat akun tambahan dengan role admin/warehouse/requester melalui Admin untuk uji ownership dan isolasi.
- Jangan menggunakan data produksi. Uji destruktif hanya pada volume/DB lab yang dapat di-reset dengan `sudo docker compose down -v`.
- Untuk uji deployment produksi, ganti `APP_KEY`, seluruh password DB/demo, aktifkan TLS, dan pastikan `APP_DEBUG=false`.

### 2.2 Alat

- HTTP/API: `curl`, Postman/Bruno, atau PHPUnit Feature test (`backend/phpunit.xml` saat ini hanya contoh test; tambahkan suite keamanan).
- Browser: DevTools untuk token/localStorage, header, CSP, dan perilaku UI.
- SQLi/input: payload manual + sqlmap hanya pada DB lab.
- Concurrency: `curl` paralel/`xargs -P`, atau test PHP yang memicu request bersamaan.
- SAST/SCA: `composer audit`, `npm audit`, `bun audit`, `gitleaks`/`trufflehog`, `semgrep` (bila tersedia).
- Container/config: `docker compose config`, `docker scout`/Trivy (bila tersedia), inspeksi header dengan `curl -I`.
- Encoding: cek CSV dengan spreadsheet/parser dan HEX/UTF-8.

### 2.3 Helper API

```bash
BASE=http://127.0.0.1:8081/api
login() {
  curl -sS -X POST "$BASE/login" -H 'Accept: application/json' \
    -H 'Content-Type: application/json' \
    -d "{\"email\":\"$1\",\"password\":\"$2\"}" | jq -r .token
}
ADMIN=$(login admin@cism.local "$CISM_DEMO_PASSWORD")
WAREHOUSE=$(login warehouse@cism.local "$CISM_DEMO_PASSWORD")
REQ1=$(login requester1@cism.local "$CISM_DEMO_PASSWORD")
REQ2=$(login requester2@cism.local "$CISM_DEMO_PASSWORD")
```

Setiap test harus mencatat: ID, requirement/threat, prasyarat, langkah, expected, actual, severity, status (Pass/Fail/Blocked), bukti (request/response/log). Severity temuan: Critical/High/Medium/Low/Info.

## 3. Kriteria masuk, keluar, dan lulus

**Masuk:** build berjalan, migrasi/seeder selesai, akun demo valid, endpoint `/up` sehat.

**Keluar:** seluruh test P1 dijalankan; tidak ada temuan Critical/High terbuka tanpa risk acceptance; seluruh test regression untuk kontrol yang sudah ada (ownership request, role Cism, lock stok, private storage) lulus; hasil dan bukti dilampirkan.

**Lulus:** respons sesuai expected, tidak ada bypass, tidak ada kebocoran data/secret, dan efek samping hanya pada data uji.

## 4. Test cases

### 4.1 Autentikasi dan manajemen sesi

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-AUTH-01 | SR-AUTH-01 | `POST /login` dengan email/password valid masing-masing role | `200`, token + `user` tanpa password/hash | Pass (inspeksi) |
| ST-AUTH-02 | SR-AUTH-01 | Login email tidak terdaftar, password salah, dan user `active=false` | Respons gagal seragam (`422`), tidak ada token, audit `login_failed` | Perlu verifikasi user nonaktif & isi audit |
| ST-AUTH-03 | SR-AUTH-02, T-S1 | Kirim >20 login gagal dalam 1 menit dari IP sama | `429` setelah batas, tidak ada bypass header | Ada throttle route; verifikasi |
| ST-AUTH-04 | SR-AUTH-03/04, T-S4 | Login, nonaktifkan user via Admin, pakai token lama ke `/profile` dan endpoint mutasi | Token lama ditolak `401`; token dicabut saat disable/role change | **Fail (gap)**: token masih valid karena cek `active` hanya saat login |
| ST-AUTH-05 | SR-AUTH-03 | Login, logout, pakai token yang sudah logout | `401`; token current terhapus; token lain (jika ada) sesuai kebijakan | Current token terhapus; expiry/revocation seluruh token belum ada |
| ST-AUTH-06 | SR-AUTH-05, T-S2 | `POST /api/sessions` dengan `email=training@cism.local` tanpa password | Bila endpoint dipertahankan untuk lab: hanya dapat dipanggil dari jaringan lab, tidak membentuk sesi aplikasi utama; idealnya ditolak | **Fail (by design lab)**: mengembalikan `training-session-only`; pastikan isolasi |
| ST-AUTH-07 | SR-AUTH-06, T-S3 | Inspect SPA: cari token di storage, uji CSP, uji payload XSS pada field teks | Tidak ada token di localStorage atau dilindungi HttpOnly; CSP memblokir inline/script asing; data di-escape | **Fail/Partial**: token di localStorage; CSP belum ada |
| ST-AUTH-08 | SR-AUTH-07/08 | Cek validasi password user baru (<10, lemah, >batas) dan cari secret di repo/Compose | Kebijakan password ditegakkan; tidak ada secret yang dapat dipakai di luar lab | Partial: `min:10`; secret demo/Compose masih ada |

### 4.2 Otorisasi, IDOR, dan bypass UI

Gunakan token role rendah dan panggil endpoint langsung (tanpa UI). Catat status code dan body.

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-AUTHZ-01 | SR-AUTHZ-01/07, T-E7 | Tanpa token panggil seluruh route dalam `routes/api.php` (kecuali `/login`, `/sessions`) | Semua `401` | Verifikasi semua route; group utama dilindungi `auth:sanctum` |
| ST-AUTHZ-02 | SR-AUTHZ-02, T-I2 | Requester1 buat request; Requester2 panggil `GET /requests/{id}` dan `GET /requests` | Detail milik orang lain `403/404`; list hanya milik sendiri | Pass (filter `user_id`); wajib regresi |
| ST-AUTHZ-03 | SR-AUTHZ-03 | Warehouse panggil `/requests` dan `/requests/{id}` untuk request `pending`/`rejected` | Hanya `approved`/`issued` terlihat; detail pending `403/404` | Pass (filter status); regresi |
| ST-AUTHZ-04 | SR-AUTHZ-04/05, T-E1/E2 | Login Requester, panggil `/users/access`, `/suppliers/notes`, `/requests/approval`, `/materials/update-stock`, `/inventory/reservations`, `/audit-logs/events` dengan fixture ID valid | Semua `403` untuk user non-role; perubahan hanya oleh role yang berwenang | **Fail (gap lab)**: semua endpoint hanya `auth()->check()`, tidak cek role/owner |
| ST-AUTHZ-05 | SR-AUTHZ-02, T-I1 | Requester1 panggil `/requests/inspection` dengan `id` request Requester2 | `403/404`; tidak boleh mengembalikan `owner_id`/content orang lain | **Fail (gap lab)**: mengembalikan record tanpa cek `owner_id` |
| ST-AUTHZ-06 | SR-AUTHZ-01, T-T2/T3/T4 | Requester/warehouse panggil endpoint mutate lab dan bandingkan DB `cism_training` sebelum-sesudah | Tidak ada perubahan kecuali role berwenang | **Fail**: supplier, workflow, material, race, logging dapat diubah user terautentikasi |
| ST-AUTHZ-07 | SR-AUTHZ-06, T-E3 | Admin nonaktifkan/hapus dirinya sendiri dan admin terakhir; ubah role sendiri | Ditolak dengan pesan jelas atau perlindungan last-admin; tidak lockout | **Fail (gap)**: tidak ada perlindungan |
| ST-AUTHZ-08 | SR-FILE-03 | Requester/Admin akses `GET /documents/{id}/download`, `DELETE /documents/{id}`; Warehouse akses ID tidak ada | Non-Warehouse `403`; ID tidak ada `404`; tidak ada path traversal | Verifikasi; controller memakai `$this->warehouse()` |
| ST-AUTHZ-09 | SR-AUTHZ-04, lab isolation | Bandingkan dampak endpoint lab terhadap `cism` dan `cism_training`; cek `/admin/fixtures/reset` oleh non-admin | Endpoint lab hanya menyentuh `cism_training`; reset non-admin `403` | Reset admin-only (pass); isolate network/binding |
| ST-AUTHZ-10 | SR-AUTHZ-01 | Uji method/ID substitution (`PUT/DELETE /materials/999999`, `requests/{id}` dengan type salah) | `404`/`422`/`409` konsisten; tidak ada IDOR/modifikasi massal | Perlu eksekusi |

### 4.3 Injection, validasi input, dan output

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-IN-01 | SR-IN-01, T-T1 | Kirim payload SQLi pada `POST /api/reports/inventory/preview`: `search=' OR '1'='1`, `'; SELECT pg_sleep(2)--`, union/stacked query | Tidak ada error SQL, tidak ada perubahan data, waktu respons tidak delay; parameterized query | **Fail (gap)**: `TrainingController.php:35` interpolasi `$search`; sqlmap pada DB lab |
| ST-IN-02 | SR-IN-01 | Uji `search` pada `/materials`, `/suppliers`, `/users`, `/reports/inventory` dengan `'`, `%`, `_`, `\` | Diperlakukan literal/aman; tidak ada error SQL | Query builder binding; verifikasi wildcard escaping |
| ST-IN-03 | SR-IN-02 | Kirim tipe salah/oversize/field tak dikenal pada semua endpoint create/update: angka negatif, `quantity=0`, `NaN`, string pada numeric, `type` di luar enum, ID relasi tidak ada | `422`; tidak ada create/update parsial; pesan tidak bocor schema | Validasi Laravel ada; perlu cek endpoint lab |
| ST-IN-04 | SR-IN-03 | Isi nama/email/purpose/notes dengan `<script>alert(1)</script>`, `"><img src=x onerror=...>`, lalu render di UI dan unduh CSV | Tidak ada eksekusi script; output di-escape di DOM dan CSV aman | Template Vue aman; CSP belum ada; uji |
| ST-IN-05 | SR-IN-04, T-T5 | Buat material/supplier dengan nama `=cmd|' /C calc'!A0`, `+1+1`, `-2+3`, `@SUM(1,1)`; ekspor inventory & movements; buka CSV | Nilai disanitasi/di-prefix dengan aman; tidak dieksekusi spreadsheet | **Fail (gap)**: `fputcsv` tanpa sanitasi formula |
| ST-IN-06 | SR-IN-05 | Cari `%`, `_`, `'` dan bandingkan jumlah hasil | Wildcard ditangani sesuai spesifikasi; tidak error/DoS | Perlu verifikasi/escape |
| ST-IN-07 | SR-IN-06 | Trigger error validasi/500/404; cek response dengan `APP_DEBUG=false` | Tidak ada stack trace, SQL, path, env; status/JSON konsisten | Compose debug false; uji; perbaiki default `.env.example` |

### 4.4 Upload, download, dan isolasi file

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-FILE-01 | SR-FILE-01, T-E5 | Warehouse upload PDF valid via `/documents`; upload file `.php`, `.html`, `.exe`, polyglot, file >10MB, MIME dipalsukan | Hanya PDF valid <=10MB diterima; file ditolak `422`; disimpan private dengan nama server | Cism: `mimes:pdf|max:10240`; verifikasi magic bytes & polymorph; Lab **Fail** bebas |
| ST-FILE-02 | SR-FILE-01/02 | Upload PDF dengan nama `../../evil.pdf`, `<script>.pdf`, CRLF/header injection; unduh | Nama diterima sebagai metadata aman; `Content-Disposition` attachment; path tidak keluar storage | `basename` ada; uji sanitasi nama/header |
| ST-FILE-03 | SR-FILE-03, T-I3 | Requester/Admin coba download/delete SDS; Warehouse download ID valid/tidak ada | Role salah `403`; ID tidak ada `404`; tidak ada path traversal | Access control Cism sudah ada; uji |
| ST-FILE-04 | SR-FILE-04/05, T-E6 | Upload PDF berbahaya (EICAR/test), hapus material yang punya SDS lalu cek file | File dipindai atau ditandai; cascade menghapus file fisik; audit tercatat | **Gap**: tidak ada scan; file fisik yatim saat cascade |
| ST-FILE-05 | SR-FILE-01, T-I6 | Cek lokasi file Training Lab dan akses lintas user ke `training-lab` | File tidak dapat diakses langsung publik; upload punya batas/validasi/ownership | **Fail (gap lab)**: upload tanpa validasi tipe/ukuran, tanpa ownership |

### 4.5 Integritas bisnis, workflow, dan konkurensi

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-BIZ-01 | SR-BIZ-01, T-D3 | Requester buat request, Admin approve; cek `reserved` bertambah; Admin approve ulang | Pertama berhasil, kedua `409`; stok tidak berubah ganda | Cism transaction/lock; uji regresi |
| ST-BIZ-02 | SR-BIZ-01 | Dua approve request berbeda untuk material dengan available kurang dari total; issue berulang; stock out melebihi available | Satu ditolak `422`; issue ganda `409`; stok/reserved konsisten, tidak negatif | Cism lock; uji |
| ST-BIZ-03 | SR-BIZ-01, T-D3 | Kirim banyak request paralel ke `/api/inventory/reservations` (lab) untuk stok 10 | Total reservasi <= stok; request berlebih ditolak; tidak ada oversell | **Fail (gap lab)**: cek tanpa lock + `usleep`, race dapat oversubscribe |
| ST-BIZ-04 | SR-BIZ-02, T-T3 | Non-Admin panggil `/requests/{id}/decision`; non-Warehouse panggil `/issue`; issue request `pending`/`rejected`; panggil `/requests/approval` lab | Semua ditolak sesuai role/status; lab workflow tidak dapat approve langsung tanpa otorisasi | Cism pass; lab **Fail** |
| ST-BIZ-05 | SR-BIZ-03, T-R1 | Bandingkan tabel `audit_logs` dan `training_audits` sebelum-sesudah login success/fail, user create/update/delete, approval, issue, movement, upload/delete SDS, reset | Event tercatat dengan aktor, IP, detail; event gagal/otorisasi tercatat; endpoint lab `events` benar-benar insert | Partial: Cism event utama ada; login gagal details kosong; lab logging **Fail** (tidak insert) |
| ST-BIZ-06 | SR-BIZ-03/04 | Replay approve/issue/movement dan double-submit dari dua sesi | Tidak ada efek ganda; state konsisten | Cism cek status; uji |

### 4.6 Laporan CSV dan data

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-CSV-01 | SR-IN-04, T-T5 | Ekspor inventory & movements dengan nama berisi formula; unduh dan inspeksi byte | Formula dinetralkan; UTF-8/encoding benar; header tepat | **Fail (gap)**: tidak ada sanitasi |
| ST-CSV-02 | SR-BIZ-03, T-I3 | Requester panggil `/reports/inventory`; Admin/Warehouse dengan filter tanggal terbalik/tipe invalid | Requester `403`; validasi `422`; data sesuai filter, tidak bocor field sensitif | Access control ada; uji filter |
| ST-CSV-03 | SR-IN-05 | Search laporan dengan input besar/wildcard/karakter khusus | Tidak error/timeout; batas panjang ditegakkan; aman | Validasi max ada; perlu uji wildcard/volume |

### 4.7 Hardening deployment, secret, dan dependency

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-INF-01 | SR-INF-03 | `docker compose ps`/config; scan port host; akses backend/db dari luar host | Hanya frontend terikat `127.0.0.1`; backend/db tidak dipublish | Pass: hanya `127.0.0.1:8081:80` |
| ST-INF-02 | SR-INF-01, T-S5 | `gitleaks`/grep repo untuk `APP_KEY`, password DB/demo; cek env runtime | Tidak ada secret produksi dapat dipakai ulang; secret dikelola di luar repo | **Fail**: secret hardcoded di Compose/seeder/dokumen |
| ST-INF-03 | SR-INF-04, T-S3 | `curl -I http://127.0.0.1:8081/` dan respons `/api/*`; cek CSP, X-Content-Type-Options, X-Frame-Options/frame-ancestors, Referrer-Policy, Permissions-Policy | Header hadir sesuai kebijakan; CSP tidak melanggar fungsi UI | **Fail**: `nginx.conf` tidak set header |
| ST-INF-04 | SR-INF-05 | Bila di luar localhost: cek redirect HTTP->HTTPS, TLS cert, HSTS, cookie Secure; pastikan token tidak lewat HTTP | Hanya HTTPS, HSTS aktif, cookie/token Secure | N/A lokal (HTTP); wajib sebelum deploy |
| ST-INF-05 | SR-INF-02 | Review role/grant PostgreSQL `cism_lab`; coba operasi terlarang (CREATE ROLE/DB, akses `cism`) | Lab user least privilege, tidak dapat akses `cism`; password tidak statis | Sebagian: NOSUPERUSER/NOCREATEDB/NOCREATEROLE; cek akses lintas DB & secret |
| ST-INF-06 | SR-INF-06 | Scan image/dependency (`composer audit`, `npm/bun audit`, Trivy), cek user container dan digest image | Tidak ada vuln Critical/High tanpa mitigation; container non-root bila feasible; image terpin/scan | Perlu eksekusi; belum ada pin/non-root |
| ST-INF-07 | SR-INF-07 | `curl` akses `/.env`, `/README.md`, `/DEMO_ACCOUNTS.md`, `/storage/...`, `/up` dari frontend; cek debug error | File internal/dokumen terlarang `404`; `/up` minimal; tidak ada file sensitif | Nginx blokir beberapa `.md`; verifikasi `.env`/storage/error |
| ST-INF-08 | SR-OPS-03 | Cari token/password/secret di log aplikasi dan response error | Tidak ada secret/token di log/respons | Perlu verifikasi |

### 4.8 Hardening frontend/API tambahan

| ID | Requirement / threat | Langkah | Expected | Baseline saat ini |
|---|---|---|---|---|
| ST-WEB-01 | SR-AUTH-06, T-S3 | Uji clickjacking (iframe), MIME sniffing, referrer leakage, inline script | Frame diblokir CSP/frame-ancestors; MIME/CSP aktif; data sensitif tidak bocor | **Fail**: belum ada header |
| ST-WEB-02 | SR-AUTH-02, F-19 | Rate limit seluruh endpoint mutasi/login dan uji burst paralel | Endpoint sensitif dibatasi/debounce; tidak mengganggu operasi normal | **Partial**: hanya `/login` `/sessions` 20/menit |
| ST-WEB-03 | SR-AUTHZ-07 | Manipulasi state UI via localStorage/role palsu, lalu panggil API langsung | Server tetap menolak berdasarkan role token; UI hanya kosmetik | Cism role checks; lab tidak; verifikasi |
| ST-WEB-04 | SR-OPS-01/02 | Akses audit log oleh non-admin, coba hapus/update record, cek retensi/backup | Non-admin `403`; audit tidak dapat dimodifikasi user aplikasi; backup tersedia | Admin-only pass; immutable/backup belum |

## 5. Matriks traceability requirement → test → threat

| Requirement | Test utama | Threat utama |
|---|---|---|
| SR-AUTH-01 | ST-AUTH-01/02 | T-S1, T-I5 |
| SR-AUTH-02 | ST-AUTH-03, ST-WEB-02 | T-S1, T-D2 |
| SR-AUTH-03/04 | ST-AUTH-04/05 | T-S4, T-E4 |
| SR-AUTH-05 | ST-AUTH-06 | T-S2 |
| SR-AUTH-06/07/08 | ST-AUTH-07/08, ST-INF-02 | T-S3, T-S5, T-I7, T-E6 |
| SR-AUTHZ-01/04/05/07 | ST-AUTHZ-01/04/06/10, ST-WEB-03 | T-E1, T-E2, T-E7, T-T2/T3/T4 |
| SR-AUTHZ-02/03 | ST-AUTHZ-02/03/05 | T-I1, T-I2 |
| SR-AUTHZ-06 | ST-AUTHZ-07 | T-E3 |
| SR-IN-01/02/05 | ST-IN-01/02/03/06, ST-CSV-03 | T-T1, T-D4 |
| SR-IN-03/04/06 | ST-IN-04/05/07, ST-CSV-01 | T-T5, T-I4 |
| SR-FILE-01..05 | ST-FILE-01..05, ST-AUTHZ-08 | T-E5, T-E6, T-I3, T-I6, T-D1 |
| SR-BIZ-01..05 | ST-BIZ-01..06 | T-D3, T-T3, T-R1 |
| SR-INF-01/02 | ST-INF-02/05 | T-S5, T-T6 |
| SR-INF-03/04/05/06/07 | ST-INF-01/03/04/06/07 | T-S3, T-D5, T-I7 |
| SR-OPS-01..04 | ST-BIZ-05, ST-WEB-04, ST-INF-08 | T-R1, T-R2, T-R3 |

## 6. Regression otomatis yang disarankan

Tambahkan Feature test PHPUnit (di samping `tests/Feature/ExampleTest.php`) menggunakan database test/SQLite in-memory atau DB lab terisolasi:

1. `AuthSecurityTest`: login valid/invalid/nonaktif, throttle, token invalid setelah logout/disable, `/sessions` tidak membentuk akses aplikasi utama.
2. `AuthorizationTest`: matriks role × endpoint, IDOR request, akses SDS, admin-only mutation, endpoint lab ditolak untuk role salah.
3. `InjectionValidationTest`: payload SQLi pada semua input search, tipe/quantitas invalid, XSS payload tersimpan/ter-render aman.
4. `StockWorkflowTest`: approve→reserve, issue→decrement, double approve/issue `409`, stock out melebihi available `422`, transisi status invalid.
5. `UploadSecurityTest`: MIME/extension/magic bytes/size/nama file, akses download role, cascade file/record.
6. `CsvSecurityTest`: formula prefixes, encoding, filter laporan, akses export role.
7. `AuditLogTest`: event wajib tercatat lengkap, non-admin tidak dapat membaca/menghapus.
8. `ConcurrencyTest` (lab): reservasi paralel tidak melebihi stok (memerlukan DB nyata, bukan SQLite in-memory).
9. `InfraSmokeTest` (CI/script): absence of hardcoded secrets, security headers Nginx, port binding Compose, `.env`/docs/storage tidak terekspos, `composer audit`/`bun audit`.

Karena baseline saat ini hanya memiliki `ExampleTest`, seluruh suite di atas adalah pekerjaan implementasi lanjutan; rencana ini dapat dieksekusi manual/otomatis dengan prioritas P1 terlebih dahulu.

## 7. Deliverable dan pelaporan

- Laporan hasil per test berisi ID, status, severity, bukti request/response, file/log, langkah reproduksi, dan rekomendasi perbaikan.
- Daftar temuan dengan severity: Critical (takeover/eskalasi/injeksi massal/secret valid), High (IDOR/bypass role/integritas stok/kredensial pakai ulang), Medium (CSV/header/DoS terbatas/rate limit), Low (info disclosure/hardening).
- Re-test setelah perbaikan dan simpan bukti regression test yang lulus.
- Untuk mode latihan, dokumentasikan eksplisit bahwa endpoint Training Lab yang rentan adalah by-design dan buktikan isolasinya (localhost binding, DB terpisah, tidak ada dampak ke `cism`) sebelum dianggap risk accepted.
