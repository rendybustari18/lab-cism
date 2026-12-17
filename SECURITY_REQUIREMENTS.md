# Security Requirements — CISM

Dokumen ini menurunkan security requirement dari seluruh komponen yang ada di repositori: Laravel REST API (`backend/`), Vue 3 SPA (`frontend/`), PostgreSQL, Docker Compose, Nginx/Apache, akun demo, dan endpoint Training Lab (`TrainingController`).

Status awal mengacu pada kode saat dokumen dibuat (commit `492d190`). `Wajib` berarti harus dipenuhi sebelum aplikasi dipakai di luar lingkungan pelatihan lokal.

## 1. Ruang lingkup dan aset

### 1.1 Komponen

| Komponen | Lokasi | Peran |
|---|---|---|
| API aplikasi | `backend/app/Http/Controllers/CismController.php`, `backend/routes/api.php` | Autentikasi, otorisasi role, persediaan, request, SDS, laporan, audit |
| Training Lab API | `backend/app/Http/Controllers/TrainingController.php` | Endpoint latihan terpisah dengan DB `cism_training` |
| SPA | `frontend/src/App.vue`, `frontend/src/main.ts` | UI role-based, token disimpan di `localStorage` |
| Database utama | PostgreSQL database `cism` | User, supplier, material, request, movement, document, audit |
| Database latihan | PostgreSQL database `cism_training` | Fixture `training_lab`, `training_audits` |
| Reverse proxy/static | `frontend/nginx.conf` | Menyajikan SPA, mem-proxy `/api/` dan `/up` ke backend |
| Orkestrasi | `docker-compose.yml` | Menjalankan `db`, `backend`, `frontend`; port web terikat `127.0.0.1` |

### 1.2 Aset yang dilindungi

- Kredensial akun dan personal access token Sanctum.
- Data pengguna: nama, email, role, status aktif, hash password.
- Data operasional: supplier, material, stok, reservasi, movement, request, purpose.
- Dokumen SDS PDF pada volume `sdsdata`.
- Audit log aktivitas.
- Integrity alur persetujuan dan stok (tidak boleh ada approve/issue tanpa role, reservasi ganda, atau stok negatif).
- Rahasia deployment: `APP_KEY`, password DB, kredensial `cism_lab`.
- Fixture dan sesi Training Lab, termasuk isolasi dari data produksi.

### 1.3 Role dan batas akses yang diharapkan

| Kapabilitas | Admin | Warehouse | Requester |
|---|---:|---:|---:|
| Login/logout/profile | Ya | Ya | Ya |
| Dashboard | Ya | Tidak | Tidak |
| CRUD users/suppliers/materials | Ya | Tidak | Tidak |
| Lihat materials | Ya | Ya | Ya |
| Lihat movements, upload/download/delete SDS | Tidak* | Ya | Tidak |
| Request create | Tidak | Tidak | Ya |
| Lihat semua request | Ya | Hanya `approved`/`issued` | Hanya milik sendiri |
| Approve/reject request | Ya | Tidak | Tidak |
| Issue request approved | Tidak | Ya | Tidak |
| Stock movement in/out | Tidak | Ya | Tidak |
| Report inventory/movements & CSV export | Ya | Ya | Tidak |
| Audit logs | Ya | Tidak | Tidak |

\* Mengikuti implementasi saat ini; bila Admin perlu akses dokumen, izin harus ditetapkan eksplisit.

## 2. Klasifikasi requirement

Prioritas: **P1** kritis, **P2** tinggi, **P3** sedang. Status: **Gap** = belum terpenuhi berdasarkan inspeksi kode; **Sebagian** = ada kontrol tetapi belum lengkap; **Terpenuhi** = kontrol terlihat memadai untuk scope lokal.

### 2.1 Autentikasi dan sesi (AUTH)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-AUTH-01 | Hanya user `active=true` dengan password valid yang dapat memperoleh token. Password dibandingkan memakai hash (bcrypt) dan respons error tidak membedakan email tidak ada vs password salah. | P1 | Terpenuhi | `CismController::login` memakai `Hash::check` dan pesan generik `Invalid credentials`. |
| SR-AUTH-02 | Rate limit login dan pembuatan sesi harus mencegah brute force/credential stuffing; 20 request/menit per IP saat ini dipakai. Pertimbangkan limit per akun dan lockout bertahap. | P2 | Sebagian | `routes/api.php:8-9`; hanya `/login` dan `/sessions` yang di-throttle. |
| SR-AUTH-03 | Token API harus memiliki masa berlaku, dapat dicabut, dan tidak lagi valid setelah user dinonaktifkan, dihapus, atau ganti password/role. | P1 | Gap | `config/sanctum.php` default `expiration=null`; `active` hanya dicek saat login; logout hanya menghapus current token. |
| SR-AUTH-04 | Logout harus mencabut token aktif; operasi sensitif (ganti password/role, disable user) harus mencabut seluruh token user. | P2 | Gap | `logout` hanya `currentAccessToken()->delete()`. |
| SR-AUTH-05 | Endpoint Training Lab unauthenticated (`/sessions`) tidak boleh menjadi jalur autentikasi aplikasi utama dan tidak boleh menerima sesi hanya berdasarkan email. | P1 | Gap | `TrainingController::authenticate` (`TrainingController.php:68-73`) hanya mengecek `email === training@cism.local`; password nullable/abaikan. |
| SR-AUTH-06 | Token tidak boleh disimpan di `localStorage` bila XSS dapat terjadi; gunakan cookie `HttpOnly`, `Secure`, `SameSite` atau mitigasi XSS ketat dengan CSP. | P2 | Gap | `frontend/src/App.vue:7,14,16`. |
| SR-AUTH-07 | Password user baru minimal memenuhi kebijakan kuat (mis. minimal 12 karakter, dicek terhadap password umum); password demo tidak boleh aktif di luar training. | P2 | Sebagian | Validasi `min:10` (`CismController.php:29`); kredensial demo ada di repo. |
| SR-AUTH-08 | Tidak boleh ada kredensial default/hardcoded (`APP_KEY`, password DB, password demo) pada konfigurasi deployment yang dapat dipakai ulang di luar lab. | P1 | Gap | `docker-compose.yml:7,21,28,33`; `DEMO_ACCOUNTS.md`; `DatabaseSeeder.php:14`. |

### 2.2 Otorisasi dan kontrol akses (AUTHZ)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-AUTHZ-01 | Setiap endpoint API harus menolak request tanpa token (`401`) dan memeriksa role yang diizinkan (`403`). Pemeriksaan dilakukan di server, bukan hanya UI. | P1 | Sebagian | `auth:sanctum` ada di group utama, tetapi banyak endpoint Training Lab hanya memakai `auth()->check()` tanpa pemeriksaan role/owner. |
| SR-AUTHZ-02 | Requester hanya dapat melihat detail dan daftar request miliknya (`user_id = auth()->id()`); akses ID milik user lain harus `404`/`403`. | P1 | Terpenuhi (aplikasi utama); Gap (lab) | `CismController::detail` memfilter `user_id`; `TrainingController::requestDetail` (`:46-51`) mengembalikan record berdasarkan `id` tanpa cek `owner_id`. |
| SR-AUTHZ-03 | Warehouse hanya dapat melihat request berstatus `approved`/`issued` dan tidak dapat melihat request `pending`/`rejected`; Admin melihat semua. | P2 | Terpenuhi | `index`/`requests`/`detail` di `CismController.php:27,36-37`. |
| SR-AUTHZ-04 | Perubahan role, aktivasi user, konfigurasi, dan reset fixture hanya boleh dilakukan Admin. | P1 | Gap | `/users/access` (`TrainingController::privilege`, `:53-59`) dapat dipanggil semua user terautentikasi untuk mengubah role. |
| SR-AUTHZ-05 | Perubahan data supplier, material, workflow approval, dan reservasi pada Training Lab harus tunduk pada role yang sama atau diisolasi total dari user bisnis. | P1 | Gap | `supplier`, `workflow`, `material`, `race` di `TrainingController.php` tidak memeriksa role/owner. |
| SR-AUTHZ-06 | Admin tidak boleh menghapus/menonaktifkan akun admin terakhir atau menghapus role yang masih dipakai tanpa perlindungan integritas; user tidak boleh menaikkan role sendiri. | P2 | Gap | `update`/`destroy` (`CismController.php:33-34`) tanpa pengecekan last-admin/self-protection. |
| SR-AUTHZ-07 | Objek harus diakses berdasarkan ID dan kepemilikan/role secara atomik; akses lintas-tenant/lintas-user tidak boleh mengandalkan filter UI. | P1 | Sebagian | Aplikasi utama memfilter, endpoint lab tidak. |

### 2.3 Validasi input, injection, dan output (INPUT)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-IN-01 | Semua query database harus memakai parameter binding/query builder; input pengguna tidak boleh diinterpolasi ke string SQL. | P1 | Gap | `TrainingController::report` (`:35`) menyusun `LIKE '%{$search}%'` langsung ke `select()`. |
| SR-IN-02 | Validasi server-side memakai whitelist tipe, panjang, enum, rentang, dan keberadaan relasi; validasi tidak boleh hanya di frontend. | P1 | Sebagian | Banyak field divalidasi; endpoint lab menerima input umum; tidak ada validasi lampiran ketat di lab. |
| SR-IN-03 | Output yang dirender ke DOM harus di-escape; hindari `v-html`/HTML mentah untuk data pengguna. | P2 | Terpenuhi (saat ini) | `App.vue` merender via template/`h()` tanpa `v-html`. Perlu dipertahankan. |
| SR-IN-04 | Ekspor CSV harus mencegah CSV/formula injection (`=`, `+`, `-`, `@`, tab, CR) dan meng-encode dengan aman. | P2 | Gap | `CismController::report` (`:45`) menulis nilai mentah via `fputcsv`. |
| SR-IN-05 | Pencarian `search` harus memperlakukan `%`/`_` sebagai literal atau mendokumentasikan wildcard; tidak boleh mengubah hasil secara tak terduga. | P3 | Gap | `ilike '%'.$search.'%'` (`CismController.php:28,45`) tanpa escape wildcard. |
| SR-IN-06 | Error response tidak boleh membocorkan stack trace, SQL, path internal, atau konfigurasi. | P2 | Sebagian | `APP_DEBUG=false` di Compose; default `.env.example` debug true hanya lokal. |

### 2.4 Manajemen file/SDS dan upload (FILE)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-FILE-01 | Upload SDS hanya menerima PDF valid (MIME + ekstensi + magic bytes), ukuran dibatasi, dan disimpan di luar web root dengan nama server-generated. | P1 | Terpenuhi (utama) / Gap (lab) | `CismController::upload` (`:42`) memakai `mimes:pdf|max:10240`, `store('sds','local')`; `TrainingController::upload` (`:61-66`) menerima file apa pun tanpa validasi tipe/ukuran aplikasi. |
| SR-FILE-02 | Nama file asli hanya boleh dipakai sebagai metadata; unduhan harus memakai `Content-Disposition: attachment` dan tidak boleh memicu XSS/header injection. | P2 | Sebagian | `basename(getClientOriginalName())` disimpan; `Storage::download` mengatur attachment, tetapi perlu sanitasi nama. |
| SR-FILE-03 | Hanya Warehouse (atau role eksplisit) yang boleh upload/download/hapus SDS; akses berdasarkan ID tidak boleh membuka path arbitrer. | P1 | Terpenuhi (utama) | `download`/`removeDocument` memakai `$this->warehouse()` dan ID DB. |
| SR-FILE-04 | File yang diunggah harus dipindai malware atau setidaknya divalidasi ulang; kegagalan simpan/hapus harus ditangani dan dicatat. | P3 | Gap | Tidak ada malware scan; error handling minim. |
| SR-FILE-05 | Dokumen harus dihapus konsisten saat material dihapus (cascade DB) dan file fisik tidak boleh yatim; penghapusan harus tercatat audit. | P3 | Sebagian | FK `documents.material_id` cascade DB (`migration:14`) tetapi file di storage lokal tidak ikut terhapus; `removeDocument` mencatat audit. |

### 2.5 Integritas bisnis dan konkurensi (BIZ)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-BIZ-01 | Stok tidak boleh negatif; stok keluar dibatasi `stock - reserved`; reservasi/issue harus atomik dengan row lock/transaksi dan idempoten. | P1 | Terpenuhi (utama) / Gap (lab) | `decide`/`issue`/`movement` memakai `DB::transaction` + `lockForUpdate` (`CismController.php:38-41`); `TrainingController::reserve` (`:90-94`) cek lalu `usleep` tanpa lock sehingga race. |
| SR-BIZ-02 | Approval hanya untuk status `pending`, issue hanya untuk `approved`; transisi status tidak boleh dilewati oleh role yang salah. | P1 | Terpenuhi (utama) / Gap (lab) | `decide`/`issue` memeriksa status; `TrainingController::workflow` (`:75-79`) langsung set `approved` tanpa cek role/status. |
| SR-BIZ-03 | Semua perubahan stok/role/approval harus memiliki jejak audit yang tidak dapat dimanipulasi user biasa dan mencatat aktor, waktu, IP, serta detail. | P1 | Sebagian | `audit_logs` dipakai `CismController::log`; `TrainingController::logging` (`:96-100`) hanya menghitung record, tidak menulis event. Audit log tidak immutable. |
| SR-BIZ-04 | Operasi berulang (approve/issue/movement) harus aman dari replay/double-submit dan menghasilkan error terdefinisi. | P2 | Terpenuhi (utama) | Cek status dan row lock; perlu test idempotensi. |
| SR-BIZ-05 | Reset fixture hanya boleh Admin dan tidak boleh menghapus data bisnis utama. | P1 | Terpenuhi | `TrainingController::reset` memeriksa role admin dan memakai koneksi `training`. |

### 2.6 Data, rahasia, dan infrastruktur (INFRA)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-INF-01 | Rahasia (`APP_KEY`, password DB, token) tidak boleh dikomit ke repo atau ditaruh sebagai default di Compose; gunakan secret manager/env file yang tidak ter-track. | P1 | Gap | `docker-compose.yml` berisi `APP_KEY` dan password DB plaintext. |
| SR-INF-02 | Database aplikasi dan database training harus memakai kredensial least-privilege terpisah; user `cism_lab` tidak boleh punya hak yang tidak perlu. | P2 | Sebagian | `postgres-init.sql:1` membuat `cism_lab` NOSUPERUSER/NOCREATEDB/NOCREATEROLE, tetapi password statis di repo; user utama `cism` dipakai sebagai owner. |
| SR-INF-03 | Hanya port frontend yang terekspos dan tetap terikat localhost; backend/db tidak boleh dipublikasikan langsung. | P2 | Terpenuhi | Compose hanya publish `127.0.0.1:${CISM_HTTP_PORT:-8081}:80`. |
| SR-INF-04 | Security headers minimum di reverse proxy/API: `Content-Security-Policy`, `X-Content-Type-Options`, `X-Frame-Options`/`frame-ancestors`, `Referrer-Policy`, `Permissions-Policy`, HSTS bila TLS. | P2 | Gap | `frontend/nginx.conf` tidak mengatur header. |
| SR-INF-05 | Transport data harus terenkripsi (TLS) di luar localhost; cookie/token tidak boleh terkirim tanpa `Secure`. | P2 | Gap untuk non-lokal | Compose hanya HTTP localhost; requirement untuk deployment luar lab. |
| SR-INF-06 | Container harus berjalan non-root bila memungkinkan, image dipin/scan, dependency diperbarui, dan `.dockerignore` tidak membawa secret. | P3 | Sebagian | Dockerfile memakai image resmi; belum ada pin digest/scan/non-root. |
| SR-INF-07 | File `.env`, dokumen internal, dan file debug tidak boleh disajikan web; endpoint `/up` hanya healthcheck minimal. | P3 | Terpenuhi (sebagian) | `nginx.conf:7` memblokir beberapa `.md`; `routes/web.php` menyajikan welcome. Pastikan `.env` di luar docroot. |

### 2.7 Logging, monitoring, dan respons insiden (OPS)

| ID | Requirement | Prioritas | Status | Bukti / target |
|---|---|---|---|---|
| SR-OPS-01 | Event keamanan penting (login sukses/gagal, logout, perubahan user/role, approval, issue, mutasi, upload/hapus SDS, reset) tercatat di audit log. | P2 | Sebagian | `CismController` mencatat event utama; login gagal details `{}`; akses ditolak/otorisasi tidak dicatat; `TrainingController::logging` tidak insert. |
| SR-OPS-02 | Audit log harus terlindungi dari modifikasi/hapus oleh user aplikasi dan memiliki retensi/backup. | P3 | Gap | Tabel `audit_logs` biasa; tidak ada proteksi append-only. |
| SR-OPS-03 | Secret dan token tidak boleh muncul di log/error/response. | P1 | Terpenuhi (inspeksi awal) | Token tidak dilog di kode; pastikan error handler produksi. |
| SR-OPS-04 | Backup database dan volume SDS harus tersedia dan diuji restore untuk deployment non-latihan. | P3 | Gap | Compose memakai named volume tanpa backup otomatis. |

## 3. Batasan dan asumsi

- Aplikasi ini adalah demo lokal untuk pelatihan; requirement berstatus **Gap** pada kredensial demo/HTTP lokal harus diselesaikan sebelum dipakai di luar lab.
- Training Lab memang memiliki endpoint latihan yang rentan secara desain (SQLi, auth email-only, IDOR, privilege escalation, race, workflow bypass, upload bebas). Requirement keamanan bisnis tetap menuntut isolasi ketat: endpoint `/sessions` dan seluruh endpoint Training Lab tidak boleh dapat diakses dari jaringan non-lab atau memengaruhi database `cism`.
- Tidak ada endpoint registrasi publik; pembuatan user hanya oleh Admin melalui API.
- Tidak ada MFA, SSO, atau password reset di kode saat ini; bila fitur ditambahkan, requirement baru (reset token single-use, MFA, audit) wajib dibuat.

## 4. Kriteria penerimaan keamanan

Rilis dianggap memenuhi requirement minimum jika seluruh **P1** berstatus Terpenuhi, seluruh **P2** memiliki mitigasi/risk acceptance tertulis, dan Security Test Plan terkait lulus tanpa temuan Critical/High yang terbuka. Untuk lingkungan lab, endpoint Training Lab wajib terisolasi, tidak terekspos publik, dan tidak berbagi kredensial dengan aplikasi utama.
