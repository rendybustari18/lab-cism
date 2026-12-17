# Tinjauan Keamanan OWASP

Dokumen ini merangkum persyaratan keamanan, threat model, rencana pengujian, serta temuan untuk CISM berdasarkan **OWASP Top 10:2021**. Ini bukan sertifikasi ASVS atau penetration test menyeluruh.

> **Status: belum final sebagai security sign-off.** `docker compose up -d --build` berhasil; frontend aktif serta backend dan PostgreSQL healthy. GET `/` merespons HTTP 200 dan `GET /api/dashboard` tanpa maupun dengan `Accept: application/json` memberikan HTTP 401 JSON. Backend feature-test suite dan matriks keamanan lengkap masih belum dijalankan.
>
> Pengujian seluruh matriks role, akses lintas pemilik, validasi perbaikan SQL injection, penonaktifan akun terhadap token lama, integritas stok secara paralel, upload SDS, audit, serta konfigurasi TLS/CSP dan deployment nonlokal belum selesai. Lihat status tiap pengujian di bagian **Rencana pengujian keamanan**.

## Status remediasi

Build frontend dan Compose lokal sudah berhasil serta aplikasi sudah dijalankan ulang. Perubahan berikut ditinjau melalui source/runtime terbatas; kontrol yang memerlukan feature tests atau skenario role/mutasi tetap belum dianggap terverifikasi:

| Area | Perubahan | Verifikasi yang ditambahkan / dibutuhkan |
|---|---|---|
| SQL injection training | Pencarian laporan memakai query builder dan binding. | Feature test mengirim nilai pencarian khusus dan mengharapkan hasil literal tanpa record. |
| Otorisasi/isolasi lab | Operasi fixture hanya untuk Admin; semua endpoint fixture, termasuk login training, ditutup dengan 404 kecuali `CISM_LAB_ENABLED=true` dan endpoint login dibatasi rate. Compose default menonaktifkannya. | Feature test untuk role non-Admin dan mode lab nonaktif; tetap perlu uji konfigurasi Compose aktual. |
| Token dan akun nonaktif | Middleware memeriksa status aktif setiap request; deaktivasi menghapus token dalam transaksi; expiry Sanctum 60 menit. | Feature test token akun nonaktif dan revokasi token setelah deaktivasi. |
| Frontend auth | Token hanya berada di memori halaman; kredensial tidak terisi otomatis; kegagalan logout ditampilkan agar dapat dicoba ulang. Nginx menambahkan CSP dan security headers. | Build frontend serta uji browser/CSP dan kegagalan logout belum dilakukan. |
| Respons API | Exception untuk route API dirender sebagai JSON termasuk tanpa header `Accept`. | Feature test 401 JSON tanpa `Accept`; belum dieksekusi. |
| Secrets/seeding | Compose membaca key/password dari `.env`; akun demo opt-in; password role lab dibaca dari environment saat inisialisasi database. | Compose/container dan database fresh perlu diuji. Volume PostgreSQL lama tidak otomatis mengganti password role. |

Feature tests berada di `backend/tests/Feature/SecurityControlsTest.php`. Build frontend (`npm ci`, `npm run build`) berhasil dan instalasi melaporkan 0 dependency vulnerabilities. Docker Compose build/start, database fresh initialization, status healthcheck ketiga service, respons halaman, respons 401 JSON, dan security headers browser sudah diverifikasi. Feature-test suite belum dijalankan karena image backend sengaja dibangun dengan `composer install --no-dev`; matriks role dan pengujian keamanan end-to-end masih tertunda.

Untuk mempertahankan perintah `docker compose up -d --build` pada workspace lokal ini, file `.env` lokal dibuat dengan key/password acak yang berbeda dan tidak dilacak Git. `CISM_DEMO_SEED=true` serta `CISM_LAB_ENABLED=true` hanya diatur pada file lokal agar alur latihan tetap tersedia; jangan menyalin file atau mode ini ke deployment nonlokal. Checkout baru tetap perlu menyiapkan `.env`.

## 1. Persyaratan keamanan

Persyaratan berikut adalah target sebelum rilis nonlokal. Persyaratan yang belum diuji tidak boleh dianggap terpenuhi.

| ID | Persyaratan | Kriteria penerimaan | Prioritas / OWASP |
|---|---|---|---|
| SR-01 | Autentikasi API | Semua endpoint bisnis yang memuat/mengubah data mensyaratkan token valid; autentikasi gagal ditolak dengan 401 JSON generik. Endpoint latihan tidak boleh memberikan identitas atau token bisnis. | P0 · A07 |
| SR-02 | Otorisasi role dan kepemilikan | Setiap operasi memeriksa role dan pemilik record di server; pengguna tidak dapat membaca atau mengubah permintaan, fixture, pengguna, atau dokumen milik pihak lain. | P0 · A01 |
| SR-03 | SQL injection | Semua input diperlakukan sebagai data melalui parameter binding/query builder; input tidak dapat mengubah struktur query atau memperluas hasil. | P0 · A03 |
| SR-04 | Integritas stok dan alur persetujuan | Perubahan stok, reservasi, status persetujuan, mutasi, dan audit dilakukan atomik; permintaan tidak dapat diterbitkan/disetujui dua kali dan stok tersedia tidak menjadi negatif. | P0 · A04 |
| SR-05 | Validasi upload SDS | Hanya PDF yang tervalidasi (jenis/ukuran), disimpan di lokasi privat non-eksekusi; unduh/hapus hanya untuk role yang berwenang. Nama/path dari klien tidak dipercaya. | P1 · A04 |
| SR-06 | Perlindungan kredensial dan konfigurasi | Deployment tidak memakai akun demo, kata sandi/kunci tetap, atau `APP_DEBUG=true`; rahasia disuntikkan dari secret store dan unik per lingkungan. | P0 sebelum nonlokal · A02/A05 |
| SR-07 | Siklus hidup token | Token memiliki masa berlaku/revokasi yang jelas, tidak dicatat ke log, dan risiko penyimpanan di browser diterima atau dimitigasi. Logout mencabut token aktif. | P1 · A07 |
| SR-08 | Audit | Aksi penting dan kegagalan autentikasi dicatat dengan aktor/waktu/hasil; pencatatan tidak mengklaim sukses jika tidak ada record yang dibuat. | P1 · A09 |
| SR-09 | Respons error | API konsisten memberi status dan JSON generik, tidak membocorkan stack trace, SQL, path, atau rahasia, termasuk bila klien tidak mengirim `Accept`. | P1 · A05 |
| SR-10 | Isolasi lab | Fixture latihan memakai data sintetis dan hak akses terpisah; seluruh route lab hanya aktif jika `CISM_LAB_ENABLED=true`, yang default-nya mati di Compose. | P0 sebelum nonlokal · A01/A05 |
| SR-11 | Transport dan header browser | Akses nonlokal memakai HTTPS; header keamanan/CSP membatasi sumber skrip dan koneksi ke origin yang diperlukan. | P1 · A05 |
| SR-12 | Pembatasan penyalahgunaan | Login dan endpoint mahal/berisiko memiliki rate limit; batas payload dan ukuran upload diuji pada konfigurasi produksi. | P1 · A04 |

## 2. Threat model

### Aset yang dilindungi

Token API, kata sandi dan kunci aplikasi, data pengguna dan role, persediaan/reservasi, permintaan bahan, dokumen SDS, audit log, serta fixture/database training.

### Aktor dan asumsi

- Admin, Warehouse Staff, dan Requester adalah pengguna sah dengan hak yang berbeda.
- Pengguna terautentikasi yang berniat menyalahgunakan akses tetap dianggap ancaman; role UI bukan batas keamanan.
- Penyerang tanpa akun dapat mencoba login dan endpoint publik; penyerang lokal dapat mengakses layanan yang terikat ke loopback.
- Operator dapat salah mengonfigurasi port, rahasia, atau mode lab saat deployment.
- Google Fonts adalah dependensi pihak ketiga yang diminta browser, bukan bagian dari trust boundary aplikasi.

### Alur data dan trust boundary

Browser/Vue menyimpan token dalam memori halaman lalu mengirim bearer token ke Laravel API. API menerapkan autentikasi/otorisasi dan mengakses database bisnis. Route training memakai koneksi/database `training` yang terpisah dan sekarang memerlukan opt-in konfigurasi. File SDS disimpan lokal. Docker Compose menghubungkan container di jaringan internal dan menerbitkan port web ke host. Browser juga memuat font dari origin eksternal.

### Ancaman STRIDE dan kontrol

| Kategori STRIDE | Skenario ancaman | Kontrol terkait |
|---|---|---|
| Spoofing | Kredensial demo/endpoint login training disalahgunakan atau token dicuri dari browser. | SR-01, SR-06, SR-07; kredensial unik, autentikasi nyata untuk bisnis, token berumur terbatas. |
| Tampering | Pengguna mengubah fixture/status/role atau stok tanpa otorisasi dan transaksi yang benar. | SR-02, SR-04, SR-10; policy server-side, transaksi/locking, isolasi lab. |
| Repudiation | Aksi dianggap tercatat padahal jalur training hanya mengembalikan penghitung tanpa menyimpan audit. | SR-08; audit terverifikasi dan tes persistensi log. |
| Information disclosure | SQLi, IDOR, atau akses route berdasarkan token saja membuka data yang tidak semestinya. | SR-02, SR-03, SR-09, SR-10; parameter binding, ownership, respons minimum. |
| Denial of Service | Login atau endpoint publik/terautentikasi dipanggil berulang; upload menghabiskan ruang. | SR-05, SR-12; batas ukuran, rate limit, kuota/monitoring. |
| Elevation of privilege | Pengguna mengubah role fixture atau memanggil fungsi admin tanpa policy bisnis. | SR-02, SR-10; deny-by-default dan pengecekan role di setiap handler. |

## 3. Rencana pengujian keamanan

Jalankan pengujian negatif dan pengujian yang mengubah data hanya pada salinan sementara dengan fixture sintetis. Jangan jalankan payload eksploitasi atau pengujian mutasi pada instance aktif `localhost:8095`. Catat hasil, versi aplikasi, konfigurasi, role, dan waktu untuk setiap eksekusi.

| ID | Area / prasyarat | Langkah pengujian | Hasil yang diharapkan | Status saat ini |
|---|---|---|---|---|
| ST-01 | Login; gunakan akun demo pada lingkungan lokal saja. | Login melalui UI dengan kredensial sah, lalu logout; ulangi dengan kredensial salah dan akun nonaktif di fixture disposable. | Login sah berhasil; gagal/nonaktif ditolak tanpa token; logout mencabut token. | Login Admin dan dashboard lulus; pengujian negatif/revokasi belum diverifikasi. |
| ST-02 | API tanpa sesi pada browser/context bersih. | `GET /api/dashboard` dengan `Accept: application/json`. | HTTP 401 JSON generik; tidak ada data dashboard. | Lulus: HTTP 401 `Unauthenticated.` |
| ST-03 | API tanpa sesi. | Ulangi ST-02 tanpa header `Accept`. | Tetap HTTP 401 JSON generik, bukan redirect/500/HTML. | Baseline gagal; setelah rebuild, HTTP 401 JSON terverifikasi dengan dan tanpa `Accept`. Automated feature test ditambahkan tetapi belum dijalankan. |
| ST-04 | Matriks role; token Admin, Warehouse, Requester. | Uji GET/POST/PUT/DELETE pada dashboard, users, suppliers, materials, movements, documents, requests, reports, audit logs. | Hanya role dan operasi yang diizinkan berhasil; operasi lain 403/404 dan tidak mengubah data. | Runtime Admin: endpoint baca dashboard/profile/users/suppliers/materials/requests/reports/audit_logs memberi 200; movements/documents memberi 403. Role lain dan operasi mutasi belum diuji. |
| ST-05 | Requester A/B dan permintaan sintetis di database disposable. | Sebagai A, baca daftar/detail permintaan milik B; coba ubah keputusan/terbitkan. | Data B tidak terlihat; akses lintas pemilik ditolak dan data tetap. | Belum diuji runtime; kode bisnis memiliki filter pemilik pada beberapa jalur. |
| ST-06 | Training report pada database disposable. | Tinjau implementasi query; uji pencarian biasa dan input berkarakter khusus sebagai data literal. | Query memakai binding; hasil hanya fixture laporan yang sesuai dan query tidak berubah bentuk. | Baseline menemukan interpolasi SQL; query builder dan regression test sudah ditambahkan, belum dijalankan. |
| ST-07 | Endpoint fixture training; semua role, DB disposable. | Uji role/owner berbeda untuk baca detail, ubah role fixture, dan persetujuan fixture. | Akses yang tidak sah ditolak; fixture tidak berubah; route dinonaktifkan bila mode lab mati. | Admin-only dan gate `CISM_LAB_ENABLED` sudah diterapkan; test akses role/mode lab ditambahkan, belum dijalankan. |
| ST-08 | Alur stok dengan fixture disposable dan dua request paralel. | Uji persetujuan stok tidak cukup, penerbitan ganda, dan reservasi bersamaan. | Operasi tidak valid ditolak; stok/reservasi konsisten dan tidak negatif/oversold; satu mutasi per penerbitan. | Belum diuji runtime. |
| ST-09 | Upload/download SDS; dokumen sintetis di disposable. | Uji PDF valid, file non-PDF, file melewati batas, unduh/hapus berdasarkan role. | Hanya PDF sesuai batas diterima; file tetap privat; role lain ditolak. | Belum diuji runtime. |
| ST-10 | Audit log; lakukan aksi sintetis di disposable. | Bandingkan event log untuk login berhasil/gagal, keputusan, mutasi stok, dan upload. | Event penting berisi aktor, waktu, hasil; tidak ada token/rahasia; endpoint tidak mengklaim pencatatan jika tidak tersimpan. | Belum diuji runtime; handler audit training perlu pemeriksaan khusus. |
| ST-11 | Konfigurasi deployment nonlokal. | Periksa Compose/env/image/log/response untuk key, password, akun demo, debug, binding port, dan secret store. | Tidak ada rahasia tetap atau akun demo aktif; debug mati; akses jaringan hanya sesuai desain; rahasia unik dan dapat dirotasi. | Fresh Compose stack dan database berhasil dimulai dengan `.env` lokal dan volume terisolasi; audit secret store/deployment nonlokal dan rotasi volume lama belum dilakukan. |
| ST-12 | Klien API tanpa sesi dan klien browser. | Periksa error 401/403/422, response headers, HTTPS, CSP, dan sumber font/script. | Tidak ada stack trace/SQL/path; HTTPS dan header sesuai baseline deployment; dependensi eksternal dibatasi. | 401 JSON tanpa/dengan `Accept`, CSP, dan X-Frame-Options terverifikasi pada localhost. TLS deployment dan seluruh response/error cases belum diverifikasi. |
| ST-13 | Token dan browser storage. | Periksa lokasi token, expiry, logout, dan invalidasi token lama setelah logout/reset password; simulasikan kegagalan endpoint logout pada DB disposable. | Token tidak memiliki umur tak terbatas; revokasi konsisten; kegagalan logout dilaporkan dan dapat dicoba ulang; risiko XSS terhadap token ditangani. | Token kini in-memory, expiry 60 menit, dan error logout terlihat di source; regression/browser tests belum dijalankan. |
| ST-14 | Penonaktifan akun; akun uji dan token pada database disposable. | Login sebagai akun uji, nonaktifkan akun tersebut sebagai Admin, lalu gunakan token lama pada endpoint terlindungi. | Token lama ditolak segera dan token akun dicabut; akun aktif lain tetap dapat login. | Middleware aktif dan pencabutan token saat deaktivasi diterapkan; feature tests ditambahkan, belum dijalankan. |

### Kriteria kelulusan

Semua pengujian P0 harus lulus. Temuan Medium/High harus diperbaiki atau risikonya disetujui pemilik sistem. Deployment tidak boleh memakai kredensial atau kunci tetap. Pengujian regresi role, stok, dan audit harus lulus pada database bersih.

## 4. Pemeriksaan runtime

Pemeriksaan baseline dilakukan pada `http://localhost:8095/` pada 17 Desember 2026, sebelum source remediation. Sesudah perubahan, Compose stack dibangun dan dijalankan ulang menggunakan project/volume baru `cism-remediated`.

- **Ketersediaan:** halaman login merespons HTTP 200; listener hanya terikat ke `127.0.0.1` dan `::1`.
- **Login dan dashboard:** login Admin, `GET /api/dashboard`, serta dashboard berhasil (HTTP 200). Dashboard menampilkan 4 bahan dan 0 permintaan menunggu.
- **Akses Admin:** GET `profile`, `dashboard`, `users`, `suppliers`, `materials`, `requests`, `reports/inventory`, dan `audit_logs` merespons HTTP 200.
- **Pembatasan role:** GET `movements` dan `documents` sebagai Admin ditolak HTTP 403, sesuai pembatasan role Warehouse.
- **Logout dan sesi:** logout merespons HTTP 200; GET dashboard setelah logout ditolak HTTP 401.
- **Negosiasi error pascaremediasi:** `GET /api/dashboard` tanpa header `Accept` maupun dengan `Accept: application/json` sama-sama merespons HTTP 401 JSON generik. Baseline sebelumnya memberi 500 HTML tanpa header; redirect tamu API ke route `login` yang tidak tersedia telah diperbaiki.
- **Header browser:** CSP dan `X-Frame-Options: DENY` terpasang pada respons halaman.

Ketiga service healthy dan halaman login merespons HTTP 200. Pengujian pascaremediasi hanya memakai GET tanpa sesi; tidak ada record bisnis yang dibuat/diubah dan tidak ada payload eksploitasi yang dijalankan. Feature tests, login/logout aktual, seluruh role/mutasi, expiry token, serta pengujian upload tetap belum dijalankan.

## 5. Temuan dan risiko keamanan

Tabel berikut merangkum akar masalah awal, dampak, perubahan remediasi, cara verifikasi, dan risiko tersisa. Temuan kode 1-3 sudah diremediasi tetapi feature tests masih menunggu; temuan 4 telah diverifikasi pada stack lokal; konfigurasi Compose lokal pada temuan 5 berhasil dijalankan. Deployment nonlokal dan pengujian keamanan menyeluruh belum tervalidasi.

| # | Severity / OWASP | Lokasi / status | Temuan dan akar masalah | Dampak | Mitigasi / perbaikan | Langkah verifikasi | Risiko tersisa |
|---|---|---|---|---|---|---|---|
| 1 | 🟡 Medium · Confidence 9/10 · A03 Injection · **remediated in source; unverified** | [TrainingController.php](backend/app/Http/Controllers/TrainingController.php); route lab [api.php](backend/routes/api.php). | Baseline menemukan SQL injection pada pencarian laporan training karena input disisipkan ke SQL tanpa binding. | Sebelum perbaikan, pemegang token dapat mengubah cakupan hasil baca database training yang terpisah dari data bisnis. | Query builder/binding sudah diterapkan; semua endpoint lab default-off melalui `CISM_LAB_ENABLED`. | Feature test input literal sudah ditambahkan. Perlu jalankan test dan uji mode lab pada database/container disposable. | Belum diverifikasi oleh test/runtime; lab masih bisa diaktifkan secara sengaja dan hanya boleh memakai data sintetis. |
| 2 | ⚪ Low · Confidence 9/10 · A01 Broken Access Control · **remediated in source; unverified** | [TrainingController.php](backend/app/Http/Controllers/TrainingController.php); [EnsureTrainingLabEnabled.php](backend/app/Http/Middleware/EnsureTrainingLabEnabled.php); [api.php](backend/routes/api.php). | Baseline menemukan handler fixture yang hanya memeriksa autentikasi dan tidak konsisten memeriksa role/pemilik. | Sebelum perbaikan, pengguna bertoken berpotensi membaca atau mengubah fixture lab; tidak ada bukti akses ke stok bisnis. | Operasi fixture kini admin-only dan route lab ditutup dengan 404 kecuali `CISM_LAB_ENABLED=true`; login training diberi rate limit. | Feature tests untuk akses non-Admin dan mode lab mati sudah ditambahkan; belum dijalankan. | Admin tetap dapat mengubah fixture bila mode lab diaktifkan. Jangan aktifkan mode lab pada deployment bisnis. |
| 3 | 🟡 Medium · Confidence 9/10 · A01/A07 · **remediated in source; unverified** | [CismController.php](backend/app/Http/Controllers/CismController.php); [EnsureActiveAccount.php](backend/app/Http/Middleware/EnsureActiveAccount.php); [sanctum.php](backend/config/sanctum.php); [App.vue](frontend/src/App.vue). | Baseline menemukan token akun nonaktif tetap dapat dipakai, tidak ada expiry eksplisit, token disimpan di `localStorage`, dan error logout ditelan. | Sebelum perbaikan, akses akun dapat berlanjut setelah dinonaktifkan; token browser rentan dibaca JavaScript jika terjadi XSS. | Middleware menolak akun nonaktif; deaktivasi mencabut semua token dalam transaksi; expiry 60 menit; token frontend hanya di memori; error logout terlihat; CSP/security headers ditambahkan. | Feature tests token nonaktif/revokasi ditambahkan; build frontend, uji browser, dan validasi expiry belum dilakukan. | XSS aktif tetap dapat membaca token in-memory. Logout yang gagal mempertahankan sesi agar retry; token curian masih dapat dipakai paling lama sampai expiry/revokasi. |
| 4 | Observasi runtime · Confidence tinggi · **remediated and verified on local stack** | `GET /api/dashboard` tanpa `Accept`; [bootstrap/app.php](backend/bootstrap/app.php). | Baseline API memberikan 500 HTML tanpa header `Accept`, karena middleware mencoba redirect ke route `login` yang tidak tersedia. | Klien tanpa header JSON menerima 500; tidak ada bukti bypass autentikasi. | Redirect guest dikonfigurasi agar API memicu respons JSON, bersama aturan render JSON API. | Setelah rebuild, tanpa/dengan `Accept` keduanya menghasilkan 401 JSON; halaman dan CSP juga diperiksa. | Automated regression suite dan seluruh variasi exception belum dijalankan; validasi ini terbatas pada satu endpoint lokal. |
| 5 | Risiko deployment · A02/A05 · **local Compose deployment verified; production deployment pending** | [docker-compose.yml](docker-compose.yml); [DatabaseSeeder.php](backend/database/seeders/DatabaseSeeder.php); [postgres-init.sql](backend/docker/postgres-init.sql); [.env.example](.env.example). | Baseline menemukan kredensial tetap di konfigurasi, akun demo dibuat otomatis, dan endpoint lab tidak dibatasi oleh konfigurasi deployment. | Rahasia yang pernah digunakan berisiko diketahui; akun demo/lab berbahaya bila ikut terpasang pada lingkungan bisnis. | Compose memakai secrets dari `.env`; template default mematikan demo seed/lab. Workspace lokal memakai `.env` ignored dengan secrets acak serta demo/lab aktif hanya untuk localhost. | Fresh isolated database, Compose build/start, service health, dan halaman HTTP 200 lulus. Audit secret store dan deployment nonlokal belum dilakukan. | Jangan salin `.env` lokal ke deployment nonlokal. Volume PostgreSQL lama tidak otomatis merotasi password; mematikan seed tidak menghapus akun demo yang sudah ada. Rahasia lama tetap perlu dirotasi. |
| 6 | 🟠 High · Confidence 10/10 · A01/A02 Excessive Data Exposure · **remediated and verified on local stack** | [CismController.php](backend/app/Http/Controllers/CismController.php) (`index`). | Re-check pascaremediasi: `GET /api/users` (admin) mengembalikan semua kolom tabel `users` via `DB::table`, termasuk hash bcrypt `password` dan `remember_token`. | Admin/token admin yang bocor dapat mengekstrak hash seluruh akun untuk cracking offline; hash tampil di respons/log klien. | Query users dibatasi ke `id,name,email,role,active,created_at,updated_at`. | Login admin lokal lalu `GET /api/users`: respons tidak lagi memuat `password`/`remember_token` (sebelumnya terkonfirmasi bocor). | Hash lama yang pernah terkirim sebaiknya dianggap terekspos; ganti password bila ini bukan data demo. |
| 7 | 🟡 Medium · Confidence 9/10 · A05 Security Misconfiguration · **remediated and verified on local stack** | [cors.php](backend/config/cors.php) (baru); [nginx.conf](frontend/nginx.conf); [Dockerfile](backend/Dockerfile). | API membalas `Access-Control-Allow-Origin: *` (default Laravel) dan membocorkan `X-Powered-By: PHP/8.3.x`; respons API tanpa `Cache-Control: no-store`. | Situs lain dapat membaca respons API bila memperoleh bearer token; versi PHP memudahkan fingerprinting; data sensitif dapat tersimpan di cache. | CORS allowlist kosong (same-origin; opsional `CORS_ALLOWED_ORIGINS`); `expose_php=Off`, `proxy_hide_header X-Powered-By`; `no-store` + security headers untuk `/api/`. | Request dengan `Origin: http://evil.example`: tidak ada `Access-Control-Allow-Origin` dan `X-Powered-By`; ada `Cache-Control: no-store`. | HSTS/TLS tidak berlaku di localhost dan harus dipasang di reverse proxy produksi. |
| 8 | 🟡 Medium · Confidence 9/10 · A04 Insecure Design · **remediated and verified on local stack** | [CismController.php](backend/app/Http/Controllers/CismController.php) (`update`, `destroy`). | Admin dapat menghapus/menonaktifkan akun sendiri atau admin aktif terakhir; penghapusan user tidak mencabut token. | Lockout administrasi permanen; salah klik/penyalahgunaan membuat sistem tak terkelola. | Larangan hapus diri sendiri, larangan menghapus/mendemosi/menonaktifkan admin aktif terakhir, token dicabut saat user dihapus. | Admin tunggal: `DELETE /api/users/1` dan `PUT {active:false}` ditolak 422. | Admin lain tetap bisa menurunkan admin lain; perlu proses persetujuan bila dibutuhkan. |
| 9 | ⚪ Low · Confidence 8/10 · A03 Injection (CSV/formula) · **remediated; export normal verified** | [CismController.php](backend/app/Http/Controllers/CismController.php) (`report`). | Ekspor CSV menulis nilai mentah; nama material berawalan `=`, `+`, `-`, `@` dapat dieksekusi sebagai formula saat dibuka di Excel. | Eksekusi formula/eksfiltrasi data di workstation pengguna yang membuka CSV. | Sel berawalan karakter formula diberi prefiks `'`. | Ekspor inventory tetap valid (header & baris normal). Uji payload formula belum dijalankan. | Perilaku di berbagai aplikasi spreadsheet belum diuji. |

> **Re-check kedua (OWASP Top 10:2021):** A01–A10 ditinjau ulang terhadap kode `CismController` dan stack berjalan; temuan 6–9 ditambahkan dan diperbaiki. Belum dijalankan: `composer audit`, feature tests PHPUnit, uji upload dengan file berbahaya, dan matriks role penuh. Password akun demo (`CismDemo!2026`) bersifat publik—aktifkan seed hanya di lokal.

### Mengapa masih ada risiko yang tersisa?

“Risiko tersisa” bukan berarti seluruh temuan belum diperbaiki. Ada tiga jenis hal yang perlu dibedakan:

- **Batas teknis:** token yang hanya disimpan di memori tidak tertinggal di `localStorage`, tetapi script XSS yang sedang aktif pada origin aplikasi tetap dapat membaca token. CSP membantu membatasi script, namun bukan bukti XSS mustahil. Pengurangan lebih lanjut memerlukan audit XSS menyeluruh atau perubahan desain autentikasi ke cookie `HttpOnly` dengan proteksi CSRF.
- **Pekerjaan operasional:** password role pada volume PostgreSQL lama tidak otomatis berubah hanya karena `.env` diperbarui; role database harus dirotasi. `CISM_DEMO_SEED=false` mencegah pembuatan akun demo baru, tetapi tidak menghapus akun yang sudah tersimpan. Rahasia lama yang pernah digunakan juga perlu dirotasi.
- **Kesenjangan verifikasi:** Compose sudah dibangun dan diuji secara dasar, tetapi feature-test suite tidak disertakan dalam image production (`composer install --no-dev`) dan belum dieksekusi. GET 401 JSON membuktikan kontrol pada endpoint itu aktif, bukan bahwa seluruh matriks role, mutasi, dan alur bisnis lulus. Karena itu laporan belum menjadi security sign-off.

## 6. Batasan pemeriksaan

- Pemeriksaan runtime hanya mencakup halaman login, login Admin demo, dashboard, dan beberapa endpoint GET; tidak mencakup seluruh role, endpoint bisnis, upload dokumen, atau konfigurasi produksi.
- Pemeriksaan frontend berfokus pada autentikasi/token dan pencarian pola HTML/JavaScript berisiko; tidak merupakan audit XSS menyeluruh. Tidak ditemukan pemakaian `v-html`, `innerHTML`, `outerHTML`, atau `eval` pada source yang diperiksa.
- Endpoint training terlihat di kode, tetapi payload eksploitasi dan operasi mutasi tidak diuji pada aplikasi aktif. Source remediation telah diterapkan; validasi harus dilakukan pada lingkungan disposable sebelum dinyatakan selesai.
- Saat aplikasi aktif memuat Google Fonts dari `fonts.googleapis.com` dan `fonts.gstatic.com`; ini menambah ketergantungan jaringan pihak ketiga dan pengungkapan metadata koneksi pengguna ke penyedia tersebut.
- Dokumen ini merangkum bukti yang diamati, bukan jaminan bahwa tidak ada kerentanan lain.
