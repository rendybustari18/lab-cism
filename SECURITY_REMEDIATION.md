# SECURITY REMEDIATION CISM

Rencana perbaikan CISM | 17 Desember 2026 | Versi 1.0

Status: usulan remediasi, belum diimplementasikan atau diuji. Sumber: SECURITY_REVIEW.md, review statis dan tiga GET read-only. Cakupan: Vue, Laravel Sanctum, PostgreSQL, Docker Compose, Nginx. Target bisnis dipisahkan dari lab. P0 = containment/release blocker; P1 = sebelum rilis bisnis; P2 = penguatan sebelum penutupan review. Prioritas dan parameter baru adalah usulan, bukan hasil pengujian.

## Prosedur implementasi untuk coding agent
1. Baca AGENTS.md, instruksi repository dan skill lokal yang tersedia serta SECURITY_REVIEW.md. Identifikasi versi framework, git status, route, konfigurasi dan test runner. Jangan menimpa perubahan pengguna. Gunakan pencarian terarah; baca file relevan per fase, hindari dump repository dan log panjang.
2. Buat baseline test dan inventaris route, role, ownership, state transition, secret references serta konfigurasi efektif tanpa menampilkan nilai rahasia. Simpan ringkasan di SECURITY_PROGRESS.md. Jika test tidak dapat dijalankan, catat blocker.
3. Kerjakan P0 lalu P1 lalu P2 dalam perubahan kecil. Jangan berhenti pada rencana; implementasikan source dan regression test yang dapat dijalankan lokal. Pertahankan kontrak API dan workflow sah, kecuali perubahan keamanan yang didokumentasikan. Jangan menambah dependency tanpa alasan.
4. Default-nya jangan mengakses host live atau menjalankan exploit. Uji live hanya setelah instruksi eksplisit pengguna, batasi pada aksi non-destruktif yang disetujui, dan jangan mengubah database produksi. Jangan deploy, merotasi secret nyata, menjalankan migration/seeder produksi, atau menghapus volume/data. Buat migration/skrip operator bila perlu dengan precheck, backup, urutan dan rollback. Test code lokal hanya pada environment dummy terisolasi setelah memverifikasi target.
5. Jalankan test Laravel, build/test Vue sesuai package scripts, validasi Compose tanpa mencetak secret, lint dan scan dependency/image bila alat tersedia. Jangan menyatakan PASS tanpa output aktual. Perbaiki regresi dan ulangi test terkait.
6. Perbarui SECURITY_PROGRESS.md per ID: status OPEN/IN_PROGRESS/FIXED_UNVERIFIED/VERIFIED/BLOCKED, file berubah, test, expected/actual, evidence yang disanitasi, risiko residual, tindakan operator. Akhiri dengan ringkasan perubahan dan blocker; jangan mengklaim sertifikasi.

## Backlog per temuan

### FE-01 — Token disimpan di localStorage
- **Severity:** Tinggi bila terjadi XSS; sedang sebagai risiko desain.
- **Lokasi:** `frontend/src/App.vue`.
- **Issue:** Bearer token dibaca/disimpan di `localStorage` dan dikirim pada request API.
- **Root cause:** Implementasi SPA memilih penyimpanan token yang dapat dibaca JavaScript; konfigurasi backend yang diperiksa tidak menetapkan expiry.
- **Impact:** XSS atau dependensi frontend terkompromi dapat mencuri token dan bertindak sebagai pengguna sampai token dicabut.
- **Mitigation/fix:** Pertimbangkan cookie `HttpOnly; Secure; SameSite` beserta CSRF, atau pertahankan bearer token dengan expiry pendek, pencabutan, CSP ketat, dan mitigasi XSS. Jangan log token.
- **Verifikasi:** Inspeksi browser storage/cookie; uji token setelah logout/expiry/revoke; cek response dan log tidak membocorkan token.
- **Risiko residual:** Cookie HttpOnly tidak menghilangkan aksi XSS yang berjalan di browser; perpindahan strategi memerlukan evaluasi CSRF/CORS.
- **Prioritas usulan:** P1
- **Implementasi:** Pertahankan bearer token sementara untuk mengurangi regresi. Simpan token di memori SPA, hapus penyimpanan lama, tangani 401 dengan reset sesi. Jika sesi persisten diperlukan, ajukan desain cookie HttpOnly dengan CSRF dan CORS sebelum implementasi.
- **Test terkait:** ST-02, ST-09
- **Status:** OPEN

### FE-02 — Kredensial demo menjadi nilai awal form
- **Severity:** Tinggi jika akun demo aktif pada deployment.
- **Lokasi:** `frontend/src/App.vue`, `backend/database/seeders/DatabaseSeeder.php`, `DEMO_ACCOUNTS.md`.
- **Issue:** Form login mengisi kredensial demo dan seeder membuat akun demo dengan password tetap.
- **Root cause:** Kenyamanan lab dipakai sebagai default, bukan konfigurasi khusus environment.
- **Impact:** Pengunjung/repository reader dapat mencoba login sebagai akun demo, termasuk admin.
- **Mitigation/fix:** Hapus default kredensial dari UI; pisahkan seeder demo dan wajibkan flag eksplisit; ganti/nonaktifkan akun sebelum deployment.
- **Verifikasi:** Scan bundle build untuk password demo; cek akun di database target; pastikan login demo ditolak.
- **Risiko residual:** Password yang pernah masuk Git dianggap sudah diketahui publik; menghapus dari UI saja tidak cukup.
- **Prioritas usulan:** P0
- **Implementasi:** Kosongkan form login. Pisahkan DemoSeeder dari bootstrap bisnis; default flag demo false dan tolak demo di production. Siapkan daftar akun demo untuk dinonaktifkan operator tanpa menghapus histori.
- **Test terkait:** ST-01, ST-10
- **Status:** OPEN

### FE-03 — Header keamanan browser belum tampak
- **Severity:** Sedang; konfigurasi proxy publik belum diperiksa.
- **Lokasi:** `frontend/nginx.conf`.
- **Issue:** Konfigurasi ini belum menetapkan CSP, `X-Content-Type-Options`, `Referrer-Policy`, atau HSTS.
- **Root cause:** Nginx repo hanya mendefinisikan SPA fallback dan proxy API.
- **Impact:** Browser tidak mendapat lapisan pertahanan tambahan terhadap konten/script tidak diharapkan.
- **Mitigation/fix:** Tetapkan header di entry point publik; susun CSP sesuai kebutuhan aktual; aktifkan HSTS hanya setelah HTTPS stabil.
- **Verifikasi:** Inspeksi response halaman dan API melalui host publik; uji CSP tidak mematahkan fungsi UI.
- **Risiko residual:** Header bukan pengganti output encoding atau pencegahan XSS; reverse proxy server belum diperiksa.
- **Prioritas usulan:** P1
- **Implementasi:** Tambahkan CSP report-only di staging, inventarisasi sumber script/style, lalu enforce. Tambahkan nosniff, Referrer-Policy dan frame-ancestors; HSTS hanya setelah HTTPS tervalidasi.
- **Test terkait:** ST-09, ST-10
- **Status:** OPEN

### FE-04 — UI role bukan otorisasi
- **Severity:** Tinggi bila server tidak menegakkan kontrol secara konsisten.
- **Lokasi:** `frontend/src/App.vue`; kontrol server di `backend/app/Http/Controllers/CismController.php`.
- **Issue:** Menu disaring berdasarkan role, tetapi pengguna dapat memanggil API langsung.
- **Root cause:** Browser dan kode frontend dikendalikan pengguna.
- **Impact:** Bila backend mengandalkan menu tersembunyi, pengguna dapat melewati pembatasan UI.
- **Mitigation/fix:** Pastikan otorisasi role dan kepemilikan objek dilakukan backend untuk setiap endpoint.
- **Verifikasi:** Panggil endpoint langsung sebagai setiap role; uji perubahan ID untuk request/dokumen milik pengguna lain; harapkan 401/403.
- **Risiko residual:** Review statis tidak membuktikan cakupan tiap route; perlu regression test.
- **Prioritas usulan:** P1
- **Implementasi:** Inventarisasi route dan role aktual; buat policy ownership untuk setiap objek. Jangan mengubah hak akses sah tanpa persetujuan pemilik proses.
- **Test terkait:** ST-03, ST-04
- **Status:** OPEN

### BE-01 — Secret dan kredensial statis
- **Severity:** Kritis untuk deployment publik/non-demo.
- **Lokasi:** `docker-compose.yml`, `backend/database/seeders/DatabaseSeeder.php`, `DEMO_ACCOUNTS.md`.
- **Issue:** Compose menetapkan APP_KEY dan password DB tetap; seeder memakai akun/password demo tetap.
- **Root cause:** Konfigurasi lab dijalankan tanpa pemisahan secret per environment.
- **Impact:** Repository/image dapat mengungkap kredensial. Akun demo dapat memberi akses aplikasi; secret bersama menambah risiko terhadap fitur enkripsi/signing.
- **Mitigation/fix:** Gunakan secret manager/env deployment, rotasi APP_KEY dan password DB per environment, jangan jalankan demo seeder di produksi, bootstrap admin dengan password unik.
- **Verifikasi:** Secret scan repo/image; cek konfigurasi container tanpa mencetak secret; pastikan akun demo tidak aktif dan DB tidak terekspos.
- **Risiko residual:** Secret historis Git/image lama tetap dianggap bocor dan harus dirotasi.
- **Prioritas usulan:** P0
- **Implementasi:** Ganti nilai statis dengan referensi secret deployment tanpa fallback. Sediakan .env.example tanpa nilai nyata; fail closed jika secret wajib kosong. Operator merotasi DB password dan APP_KEY setelah inventarisasi data terenkripsi, backup dan rencana migrasi/re-enkripsi. Jangan mencetak secret.
- **Test terkait:** ST-01, ST-10
- **Status:** OPEN

### BE-02 — Endpoint training sengaja rentan ikut aktif
- **Severity:** Kritis jika dipakai sebagai aplikasi bisnis/public; tinggi pada lab yang dapat diakses pengguna lain.
- **Lokasi:** `backend/routes/api.php`, `backend/app/Http/Controllers/TrainingController.php`, `backend/config/database.php`, `backend/docker/postgres-init.sql`.
- **Issue:** `/api/sessions` memberi hasil autentikasi berdasar email tetap tanpa memverifikasi password atau membuat sesi aplikasi. Route training lain mengubah fixture; laporan memakai input tersisip langsung dalam SQL.
- **Root cause:** Skenario edukasi kerentanan berjalan pada deployment/API yang sama dengan fungsi bisnis.
- **Impact:** Sesi training dapat disalahartikan sebagai autentikasi; pengguna login dapat mengubah fixture; SQL rentan berdampak pada koneksi training. Batas dampak bergantung pada isolasi DB yang perlu dibuktikan.
- **Mitigation/fix:** Untuk deployment bisnis, hilangkan route/controller training dari image. Untuk produk pelatihan, pisahkan host/database dan jaringan, gunakan data dummy serta privilege minimum; parameter binding di luar demonstrasi yang sengaja rentan.
- **Verifikasi:** Inventarisasi route; pastikan route tak tersedia di image bisnis; di lab terisolasi uji bahwa DB user training tidak dapat mengakses DB CISM dan bukan superuser.
- **Risiko residual:** Bila fitur rentan dipertahankan untuk latihan, risiko manipulasi fixture adalah risiko yang disengaja dan harus dibatasi pada lab terisolasi.
- **Prioritas usulan:** P0
- **Implementasi:** Pisahkan build bisnis dan lab; keluarkan controller/route training dari artefak bisnis. Lab memakai jaringan, database, akun dan fixture terpisah. Uji privilege minimum dan gunakan parameter binding pada semua query bisnis.
- **Test terkait:** ST-05, ST-06
- **Status:** OPEN

### BE-03 — Token Sanctum tidak punya masa berlaku default
- **Severity:** Tinggi bila token dicuri.
- **Lokasi:** `backend/config/sanctum.php`, login/logout di `backend/app/Http/Controllers/CismController.php`.
- **Issue:** Expiration diset `null`; login membuat personal access token.
- **Root cause:** Kebijakan expiry token tidak dikonfigurasi.
- **Impact:** Token curian dapat digunakan lama sampai dicabut/logout pada token tersebut.
- **Mitigation/fix:** Tetapkan expiry; cabut token saat password berubah/akun dinonaktifkan; sediakan pengelolaan sesi bila dibutuhkan.
- **Verifikasi:** Uji token sebelum/sesudah expiry, setelah logout/revoke, dan untuk akun nonaktif.
- **Risiko residual:** Token tetap bisa disalahgunakan selama masa berlaku.
- **Prioritas usulan:** P1
- **Implementasi:** Usulkan expiry 30 menit sebagai nilai awal configurable, validasi terhadap kebutuhan operasional. Cabut token saat logout, perubahan password dan deaktivasi; jadwalkan pembersihan token expired.
- **Test terkait:** ST-02
- **Status:** OPEN

### BE-04 — Perlindungan brute-force perlu penguatan/validasi
- **Severity:** Sedang.
- **Lokasi:** `backend/routes/api.php`.
- **Issue:** Login memakai throttle umum 20 request/menit; belum terlihat pembatasan/monitoring tambahan per akun.
- **Root cause:** Rate limit route adalah kontrol eksplisit yang terlihat.
- **Impact:** Percobaan terdistribusi berpotensi menghindari limit per IP.
- **Mitigation/fix:** Evaluasi limit IP+identitas, backoff aman, alerting, serta MFA untuk admin bila sesuai.
- **Verifikasi:** Uji limit di staging dari satu/beberapa IP; pastikan respons tidak membocorkan status akun dan proxy meneruskan IP secara tepercaya.
- **Risiko residual:** Rate limit tidak menghilangkan credential stuffing terdistribusi.
- **Prioritas usulan:** P2
- **Implementasi:** Gunakan limiter identitas ternormalisasi dan IP dengan cache bersama; usulkan 5 percobaan/menit per identitas dan 20/IP, respons generik 429, audit tanpa password. Evaluasi MFA admin dan risiko lockout.
- **Test terkait:** ST-01, ST-11
- **Status:** OPEN

### BE-05 — Cakupan otorisasi dan business rule belum dites
- **Severity:** Tinggi sampai matriks akses diverifikasi.
- **Lokasi:** `backend/app/Http/Controllers/CismController.php`, `backend/routes/api.php`, `backend/tests`.
- **Issue:** Ada pemeriksaan role server, tetapi tests yang terlihat hanya contoh dasar dan tidak mencakup role × endpoint, IDOR, workflow, atau konsistensi stok.
- **Root cause:** Belum ada regression suite security/API.
- **Impact:** Perubahan route dapat membuka data/aksi, approval atau stok secara tidak sah.
- **Mitigation/fix:** Tambah feature tests untuk role dan ownership; terapkan policy/helper yang konsisten; validasi transisi status di dalam transaksi.
- **Verifikasi:** Uji setiap endpoint sebagai admin, warehouse, requester, dan anonim; uji ID objek pengguna lain, transisi berulang, stok kurang, dan request paralel.
- **Risiko residual:** Test otomatis tidak mencakup semua kombinasi atau konfigurasi operasional.
- **Prioritas usulan:** P1
- **Implementasi:** Buat feature test matriks route/role/ownership. Validasi state dan stok dalam transaksi PostgreSQL dengan row lock; cegah approval/issue ganda dan stok negatif. Jalankan uji konkurensi pada PostgreSQL staging, bukan hanya SQLite.
- **Test terkait:** ST-03, ST-04, ST-06, ST-07
- **Status:** OPEN

### BE-06 — SDS: kontrol ada tetapi perlu diuji runtime
- **Severity:** Sedang.
- **Lokasi:** `CismController.php` upload/download/delete, `backend/config/filesystems.php`, volume di Compose.
- **Issue:** Source membatasi PDF dan menggunakan disk privat; permission volume, validasi konten sesungguhnya, otorisasi lintas role, backup/retensi belum diverifikasi.
- **Root cause:** Review source tidak melihat file maupun permission host aktual.
- **Impact:** Salah konfigurasi dapat membocorkan SDS atau mengizinkan konten yang tidak diharapkan.
- **Mitigation/fix:** Pertahankan storage privat dan auth; validasi signature/content, nama/ukuran, permission, backup terenkripsi, dan retensi.
- **Verifikasi:** Uji PDF valid/palsu, file besar/nama khusus, akses tanpa token/per role, direct path, download/delete.
- **Risiko residual:** SDS tetap berpotensi berisi informasi sensitif dan dapat diakses oleh staf yang memang berwenang.
- **Prioritas usulan:** P2
- **Implementasi:** Validasi MIME, signature dan struktur PDF, batas ukuran configurable, nama internal acak, storage non-public, policy download/delete. Uji permission volume dan rancang backup terenkripsi serta retensi bersama operator.
- **Test terkait:** ST-08, ST-11
- **Status:** OPEN

### LV-01 | Profile anonim menghasilkan HTTP 500
- **Prioritas usulan:** P1
- **Issue:** GET /api/profile tanpa token menghasilkan 500 pada 17 Desember 2026. Root cause belum diketahui.
- **Implementasi:** Periksa log Laravel dan Nginx dengan correlation ID, route middleware, guard, exception handler dan negosiasi JSON. Perbaiki penyebab aktual; jangan menelan exception. APP_DEBUG=false pada bisnis.
- **Verifikasi:** Anonim 401 JSON tanpa stack trace; token valid 200 sesuai kontrak; kegagalan internal tetap 500 generik.
- **Test terkait:** ST-02, ST-10
- **Status:** OPEN

### LV-02 | CORS wildcard dan banner PHP
- **Prioritas usulan:** P1
- **Issue:** Response API menunjukkan Access-Control-Allow-Origin: * dan versi PHP; konfigurasi efektif belum diketahui.
- **Implementasi:** Periksa Laravel CORS dan proxy; same-origin tidak membutuhkan CORS lintas origin. Jika diperlukan, allowlist origin eksplisit, metode/header minimum; jangan gunakan wildcard dengan credentials. Hilangkan banner PHP melalui konfigurasi runtime/proxy.
- **Verifikasi:** Origin tidak sah tidak mendapat izin CORS; origin sah bekerja; header versi tidak muncul.
- **Test terkait:** ST-09, ST-10
- **Status:** OPEN

### LV-03 | TLS dan exposure
- **Prioritas usulan:** P1
- **Issue:** Host review memakai HTTP; TLS, firewall dan port aktual belum diverifikasi.
- **Implementasi:** Operator menyiapkan HTTPS, trusted proxy, firewall allowlist dan DB private; jangan membuka port baru. Aktifkan HSTS setelah HTTPS stabil.
- **Verifikasi:** Bukti konfigurasi TLS dan firewall, akses DB hanya dari backend, HTTP redirect sesuai kebijakan.
- **Test terkait:** ST-10
- **Status:** OPEN

## Threat model ringkas

**Aset:** akun/password hash, token, APP_KEY, DB credentials, stok/reservasi, request/approval, SDS, audit, fixture training.  
**Aktor:** anonim, requester, warehouse, admin.  
**Trust boundaries:** browser → reverse proxy/Nginx → Laravel → PostgreSQL; DB bisnis dan training; host Docker, volumes, secrets, firewall.

| Ancaman | Dampak | Kontrol yang perlu dibuktikan |
|---|---|---|
| Kredensial demo/secret statis bocor | Account/database takeover | Rotasi secret, nonaktif akun demo, secret per environment |
| Token dicuri dari browser | API abuse | Expiry, revoke, mitigasi XSS, no token logging |
| ID/role dimanipulasi | IDOR/aksi tidak sah | Otorisasi server per role dan objek |
| Endpoint lab disalahgunakan | Fixture/data lab diubah atau diekspos | Hapus dari build bisnis, isolasi lab dan DB |
| Proxy/firewall salah konfigurasi | API/DB terekspos | TLS, port policy, DB private, inspeksi konfigurasi live |
| Request paralel/transisi status salah | Stok/status tidak konsisten | Transaction/locking tests dan validasi state |

## Security test plan

Jalankan hanya di staging/data dummy. Catat versi commit/image, role, langkah, hasil harapan/aktual; jangan simpan token atau SDS sensitif pada bukti.

| ID | Area dan skenario | Kriteria lulus |
|---|---|---|
| ST-01 | Login valid/invalid, akun nonaktif/demo, percobaan berulang | Tidak ada default login; respons tidak membocorkan status akun; throttle berfungsi |
| ST-02 | Token valid, logout, expiry, revoke, akun nonaktif | Anonim ditolak; token revoked/expired tidak bekerja |
| ST-03 | Semua route bisnis dipanggil tiap role | Salah role 403, anonim 401 |
| ST-04 | Ubah ID request, dokumen, user, material | Data/aksi milik objek lain ditolak |
| ST-05 | Route training tanpa token/per role dan pada image bisnis | Route training tidak ada di image bisnis; lab hanya memakai fixture terisolasi |
| ST-06 | SQL/XSS payload, tipe/range/panjang input salah | Ditolak/di-escape, tidak ada query leakage atau stack trace |
| ST-07 | Approval/issue berulang, stok kurang, request paralel | Transisi sah saja; stok/reserved konsisten dan tidak negatif |
| ST-08 | PDF valid/palsu, ukuran/nama khusus, download/delete per role | Validasi benar; storage privat; akses lintas role ditolak |
| ST-09 | XSS pada field yang ditampilkan, CSP/security headers | Input tampil sebagai teks; tidak mengeksekusi script; headers sesuai kebijakan |
| ST-10 | Secret scan, APP_DEBUG, port, TLS, firewall, DB | Tak ada default/secret; debug off; DB private; HTTPS dan exposure sesuai desain |
| ST-11 | Audit login, CRUD, approval, stock, SDS, lab reset | Event penting punya actor/waktu dan tidak memuat secret |
| ST-12 | Composer/npm/image dependency scan | Temuan ditangani atau pengecualian memiliki alasan dan owner |

**Exit criteria:** issue Critical/High diperbaiki atau mendapat persetujuan risiko eksplisit sebelum exposure publik; ST-01–ST-12 yang relevan memiliki status/evidence; test terkait diulang sesudah fix.


## Release gate dan rollback
- P0: batasi exposure, nonaktifkan demo, pisahkan lab dan rotasi secret oleh operator. Jangan rollback ke secret bocor atau mengaktifkan kembali route training pada bisnis.
- P1: semua route memiliki policy yang diuji; 401/403 konsisten; token expired/revoked ditolak; stok dan approval konsisten; konfigurasi proxy dan HTTPS diverifikasi.
- P2: verifikasi SDS, rate limit, audit dan dependency scan. Semua ST-01 sampai ST-12 harus memiliki hasil aktual atau alasan N/A yang disetujui.
- Sebelum deploy: backup database dan SDS, simpan image/config versi sebelumnya secara aman, uji restore, tinjau migration dan kompatibilitas key. Deploy staging dahulu; jika regresi, hentikan rollout, pulihkan versi aman yang kompatibel dan ulangi smoke test. Jangan restore data produksi tanpa persetujuan operator.
- Penutupan: Critical/High wajib diperbaiki atau mendapat persetujuan risiko eksplisit sebelum exposure publik. Usulan tambahan: P0 tidak boleh dikecualikan untuk rilis bisnis. Owner risiko, tanggal kedaluwarsa pengecualian dan bukti retest wajib dicatat.
## Tanggung jawab dan bukti
Developer: patch dan regression test. IT Security: review policy, scan, validasi evidence. Infrastruktur/DBA: secret, TLS, firewall, backup, migration dan deployment. Pemilik proses: persetujuan matriks role dan workflow. Nama PIC belum ditetapkan.
Format bukti: ID | commit/image | environment | role | langkah | expected | actual | status | evidence | PIC | tanggal | risiko residual. Semua status awal OPEN; tidak ada hasil PASS yang diklaim.

### BE-07 — Endpoint user mengembalikan password hash
- **Severity:** Tinggi.
- **Lokasi:** `backend/app/Http/Controllers/CismController.php` (`index` dan `update` users) serta `frontend/src/App.vue`.
- **Issue:** Pengujian UI live terotorisasi memperlihatkan field password hash pada User Management.
- **Root cause:** Query builder mengembalikan semua kolom; `$hidden` model tidak berlaku pada `DB::table()`.
- **Impact:** Hash dapat dipakai untuk cracking offline dan meningkatkan dampak kompromi admin.
- **Mitigation/fix:** Gunakan select allowlist di seluruh response user; regression test list/update; jangan menguji ulang dengan data live.
- **Verifikasi:** Feature tests memeriksa password/remember token absen dari GET dan PUT user; uji pada database dummy.
- **Risiko residual:** Hash yang sempat terpapar tidak dapat ditarik kembali; operator menilai rotasi password setelah dampak dipahami.
- **Prioritas usulan:** P0
- **Implementasi:** Select allowlist pada list/update; observasi live hanya sebagai bukti tanpa merekam nilainya.
- **Test terkait:** ST-03, ST-10
- **Status:** VERIFIED_ISOLATED — allowlisted fields verified by regression tests for user list/update; Docker-isolated suite passed 17 tests / 37 assertions. Live target is not re-tested; previously exposed hashes may require password rotation.
