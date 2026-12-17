# Dokumentasi Review Keamanan CISM

**Status:** Review statis awal; bukan sertifikasi keamanan atau penetration test.  
**Cakupan:** Frontend Vue, backend Laravel API, Docker Compose, PostgreSQL, dan Nginx yang ada di repository.  
**Catatan:** Hasil live (bila tersedia) harus dibedakan dari analisis source. Belum ada test suite atau exploit dijalankan.

## Ringkasan

Aplikasi memiliki kontrol dasar seperti autentikasi Sanctum, beberapa pemeriksaan role di backend, validasi request, storage SDS privat, dan transaksi/row lock untuk sebagian perubahan stok. Repository juga menunjukkan konfigurasi demo/lab: kredensial dan key statis, akun demo, serta endpoint latihan yang sengaja rentan. Jangan menganggap konfigurasi ini siap untuk deployment publik sebelum temuan prioritas tinggi ditangani.

Prioritas sebelum penggunaan di luar lab: rotasi/hilangkan secret dan akun demo; pisahkan endpoint latihan dari aplikasi bisnis; tetapkan expiry/pencabutan token; uji matriks otorisasi; tinjau TLS, firewall, reverse proxy, dan database pada server aktual.

## Frontend

### FE-01 — Token disimpan di localStorage
- **Severity:** Tinggi bila terjadi XSS; sedang sebagai risiko desain.
- **Lokasi:** `frontend/src/App.vue`.
- **Issue:** Bearer token dibaca/disimpan di `localStorage` dan dikirim pada request API.
- **Root cause:** Implementasi SPA memilih penyimpanan token yang dapat dibaca JavaScript; konfigurasi backend yang diperiksa tidak menetapkan expiry.
- **Impact:** XSS atau dependensi frontend terkompromi dapat mencuri token dan bertindak sebagai pengguna sampai token dicabut.
- **Mitigation/fix:** Pertimbangkan cookie `HttpOnly; Secure; SameSite` beserta CSRF, atau pertahankan bearer token dengan expiry pendek, pencabutan, CSP ketat, dan mitigasi XSS. Jangan log token.
- **Verifikasi:** Inspeksi browser storage/cookie; uji token setelah logout/expiry/revoke; cek response dan log tidak membocorkan token.
- **Risiko residual:** Cookie HttpOnly tidak menghilangkan aksi XSS yang berjalan di browser; perpindahan strategi memerlukan evaluasi CSRF/CORS.

### FE-02 — Kredensial demo menjadi nilai awal form
- **Severity:** Tinggi jika akun demo aktif pada deployment.
- **Lokasi:** `frontend/src/App.vue`, `backend/database/seeders/DatabaseSeeder.php`, `DEMO_ACCOUNTS.md`.
- **Issue:** Form login mengisi kredensial demo dan seeder membuat akun demo dengan password tetap.
- **Root cause:** Kenyamanan lab dipakai sebagai default, bukan konfigurasi khusus environment.
- **Impact:** Pengunjung/repository reader dapat mencoba login sebagai akun demo, termasuk admin.
- **Mitigation/fix:** Hapus default kredensial dari UI; pisahkan seeder demo dan wajibkan flag eksplisit; ganti/nonaktifkan akun sebelum deployment.
- **Verifikasi:** Scan bundle build untuk password demo; cek akun di database target; pastikan login demo ditolak.
- **Risiko residual:** Password yang pernah masuk Git dianggap sudah diketahui publik; menghapus dari UI saja tidak cukup.

### FE-03 — Header keamanan browser belum tampak
- **Severity:** Sedang; konfigurasi proxy publik belum diperiksa.
- **Lokasi:** `frontend/nginx.conf`.
- **Issue:** Konfigurasi ini belum menetapkan CSP, `X-Content-Type-Options`, `Referrer-Policy`, atau HSTS.
- **Root cause:** Nginx repo hanya mendefinisikan SPA fallback dan proxy API.
- **Impact:** Browser tidak mendapat lapisan pertahanan tambahan terhadap konten/script tidak diharapkan.
- **Mitigation/fix:** Tetapkan header di entry point publik; susun CSP sesuai kebutuhan aktual; aktifkan HSTS hanya setelah HTTPS stabil.
- **Verifikasi:** Inspeksi response halaman dan API melalui host publik; uji CSP tidak mematahkan fungsi UI.
- **Risiko residual:** Header bukan pengganti output encoding atau pencegahan XSS; reverse proxy server belum diperiksa.

### FE-04 — UI role bukan otorisasi
- **Severity:** Tinggi bila server tidak menegakkan kontrol secara konsisten.
- **Lokasi:** `frontend/src/App.vue`; kontrol server di `backend/app/Http/Controllers/CismController.php`.
- **Issue:** Menu disaring berdasarkan role, tetapi pengguna dapat memanggil API langsung.
- **Root cause:** Browser dan kode frontend dikendalikan pengguna.
- **Impact:** Bila backend mengandalkan menu tersembunyi, pengguna dapat melewati pembatasan UI.
- **Mitigation/fix:** Pastikan otorisasi role dan kepemilikan objek dilakukan backend untuk setiap endpoint.
- **Verifikasi:** Panggil endpoint langsung sebagai setiap role; uji perubahan ID untuk request/dokumen milik pengguna lain; harapkan 401/403.
- **Risiko residual:** Review statis tidak membuktikan cakupan tiap route; perlu regression test.

## Backend

### BE-01 — Secret dan kredensial statis
- **Severity:** Kritis untuk deployment publik/non-demo.
- **Lokasi:** `docker-compose.yml`, `backend/database/seeders/DatabaseSeeder.php`, `DEMO_ACCOUNTS.md`.
- **Issue:** Compose menetapkan APP_KEY dan password DB tetap; seeder memakai akun/password demo tetap.
- **Root cause:** Konfigurasi lab dijalankan tanpa pemisahan secret per environment.
- **Impact:** Repository/image dapat mengungkap kredensial. Akun demo dapat memberi akses aplikasi; secret bersama menambah risiko terhadap fitur enkripsi/signing.
- **Mitigation/fix:** Gunakan secret manager/env deployment, rotasi APP_KEY dan password DB per environment, jangan jalankan demo seeder di produksi, bootstrap admin dengan password unik.
- **Verifikasi:** Secret scan repo/image; cek konfigurasi container tanpa mencetak secret; pastikan akun demo tidak aktif dan DB tidak terekspos.
- **Risiko residual:** Secret historis Git/image lama tetap dianggap bocor dan harus dirotasi.

### BE-02 — Endpoint training sengaja rentan ikut aktif
- **Severity:** Kritis jika dipakai sebagai aplikasi bisnis/public; tinggi pada lab yang dapat diakses pengguna lain.
- **Lokasi:** `backend/routes/api.php`, `backend/app/Http/Controllers/TrainingController.php`, `backend/config/database.php`, `backend/docker/postgres-init.sql`.
- **Issue:** `/api/sessions` memberi hasil autentikasi berdasar email tetap tanpa memverifikasi password atau membuat sesi aplikasi. Route training lain mengubah fixture; laporan memakai input tersisip langsung dalam SQL.
- **Root cause:** Skenario edukasi kerentanan berjalan pada deployment/API yang sama dengan fungsi bisnis.
- **Impact:** Sesi training dapat disalahartikan sebagai autentikasi; pengguna login dapat mengubah fixture; SQL rentan berdampak pada koneksi training. Batas dampak bergantung pada isolasi DB yang perlu dibuktikan.
- **Mitigation/fix:** Untuk deployment bisnis, hilangkan route/controller training dari image. Untuk produk pelatihan, pisahkan host/database dan jaringan, gunakan data dummy serta privilege minimum; parameter binding di luar demonstrasi yang sengaja rentan.
- **Verifikasi:** Inventarisasi route; pastikan route tak tersedia di image bisnis; di lab terisolasi uji bahwa DB user training tidak dapat mengakses DB CISM dan bukan superuser.
- **Risiko residual:** Bila fitur rentan dipertahankan untuk latihan, risiko manipulasi fixture adalah risiko yang disengaja dan harus dibatasi pada lab terisolasi.

### BE-03 — Token Sanctum tidak punya masa berlaku default
- **Severity:** Tinggi bila token dicuri.
- **Lokasi:** `backend/config/sanctum.php`, login/logout di `backend/app/Http/Controllers/CismController.php`.
- **Issue:** Expiration diset `null`; login membuat personal access token.
- **Root cause:** Kebijakan expiry token tidak dikonfigurasi.
- **Impact:** Token curian dapat digunakan lama sampai dicabut/logout pada token tersebut.
- **Mitigation/fix:** Tetapkan expiry; cabut token saat password berubah/akun dinonaktifkan; sediakan pengelolaan sesi bila dibutuhkan.
- **Verifikasi:** Uji token sebelum/sesudah expiry, setelah logout/revoke, dan untuk akun nonaktif.
- **Risiko residual:** Token tetap bisa disalahgunakan selama masa berlaku.

### BE-04 — Perlindungan brute-force perlu penguatan/validasi
- **Severity:** Sedang.
- **Lokasi:** `backend/routes/api.php`.
- **Issue:** Login memakai throttle umum 20 request/menit; belum terlihat pembatasan/monitoring tambahan per akun.
- **Root cause:** Rate limit route adalah kontrol eksplisit yang terlihat.
- **Impact:** Percobaan terdistribusi berpotensi menghindari limit per IP.
- **Mitigation/fix:** Evaluasi limit IP+identitas, backoff aman, alerting, serta MFA untuk admin bila sesuai.
- **Verifikasi:** Uji limit di staging dari satu/beberapa IP; pastikan respons tidak membocorkan status akun dan proxy meneruskan IP secara tepercaya.
- **Risiko residual:** Rate limit tidak menghilangkan credential stuffing terdistribusi.

### BE-05 — Cakupan otorisasi dan business rule belum dites
- **Severity:** Tinggi sampai matriks akses diverifikasi.
- **Lokasi:** `backend/app/Http/Controllers/CismController.php`, `backend/routes/api.php`, `backend/tests`.
- **Issue:** Ada pemeriksaan role server, tetapi tests yang terlihat hanya contoh dasar dan tidak mencakup role × endpoint, IDOR, workflow, atau konsistensi stok.
- **Root cause:** Belum ada regression suite security/API.
- **Impact:** Perubahan route dapat membuka data/aksi, approval atau stok secara tidak sah.
- **Mitigation/fix:** Tambah feature tests untuk role dan ownership; terapkan policy/helper yang konsisten; validasi transisi status di dalam transaksi.
- **Verifikasi:** Uji setiap endpoint sebagai admin, warehouse, requester, dan anonim; uji ID objek pengguna lain, transisi berulang, stok kurang, dan request paralel.
- **Risiko residual:** Test otomatis tidak mencakup semua kombinasi atau konfigurasi operasional.

### BE-06 — SDS: kontrol ada tetapi perlu diuji runtime
- **Severity:** Sedang.
- **Lokasi:** `CismController.php` upload/download/delete, `backend/config/filesystems.php`, volume di Compose.
- **Issue:** Source membatasi PDF dan menggunakan disk privat; permission volume, validasi konten sesungguhnya, otorisasi lintas role, backup/retensi belum diverifikasi.
- **Root cause:** Review source tidak melihat file maupun permission host aktual.
- **Impact:** Salah konfigurasi dapat membocorkan SDS atau mengizinkan konten yang tidak diharapkan.
- **Mitigation/fix:** Pertahankan storage privat dan auth; validasi signature/content, nama/ukuran, permission, backup terenkripsi, dan retensi.
- **Verifikasi:** Uji PDF valid/palsu, file besar/nama khusus, akses tanpa token/per role, direct path, download/delete.
- **Risiko residual:** SDS tetap berpotensi berisi informasi sensitif dan dapat diakses oleh staf yang memang berwenang.

### BE-07 — Endpoint user mengembalikan password hash

- **Severity:** Tinggi.
- **Lokasi:** `backend/app/Http/Controllers/CismController.php` (`index` dan `update` untuk `users`); `frontend/src/App.vue` (`RecordsTable`).
- **Issue:** Pengujian UI terotorisasi memperlihatkan tabel User Management menampilkan field password hash. Query builder mengembalikan semua kolom user, dan response update juga sebelumnya menyertakan seluruh record.
- **Root cause:** Endpoint memilih seluruh kolom tabel dan mengandalkan UI generik untuk membentuk tabel; model `User::$hidden` tidak berlaku pada `DB::table()`.
- **Impact:** Hash password dapat diambil oleh admin API/UI dan dipakai untuk offline cracking; paparan memperbesar dampak kompromi admin.
- **Mitigation/fix:** Select allowlist kolom untuk response index/update user; tambahkan regression test yang memastikan field password dan remember token tak pernah keluar. Jangan menampilkan hash di UI.
- **Verifikasi:** Test feature untuk GET `/api/users` dan PUT `/api/users/{id}` memeriksa ketiadaan field sensitif; uji UI pada environment dummy.
- **Risiko residual:** Pengguna admin tetap dapat melihat PII akun yang memang diperlukan untuk administrasi. Hash yang telah terekspos harus dianggap berisiko; rotasi password akun melalui prosedur operator setelah penilaian dampak.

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

## Risiko residual dan batas review

- Ini review statis; belum menjalankan penetration test, test suite, dependency scan, atau inspeksi live container.
- Reverse proxy, TLS, firewall/security group, backup, monitoring, dan secret aktual server belum diperiksa.
- Endpoint lab mungkin sengaja rentan; risikonya hanya dapat diterima pada lingkungan terisolasi dengan data dummy.
- Mengganti token ke cookie memerlukan evaluasi CSRF, CORS, domain, dan regresi frontend.
- Secret yang pernah berada di Git/image lama tetap harus dirotasi.

## Pengamatan live read-only — `http://192.168.40.217:8811/`

- Halaman login berhasil dimuat; form mengisi akun demo otomatis. Nilai password tidak dicatat di dokumen ini. Ini mengonfirmasi FE-02 pada target yang diperiksa.
- Atas instruksi eksplisit pengguna, login dilakukan menggunakan nilai yang telah diisi pada form; Dashboard dan User Management dibuka untuk observasi baca saja.
- User Management menampilkan field password hash. Tidak ada hash, token, atau kredensial yang disalin ke dokumen.
- Tombol create/edit/delete/disable tidak digunakan; tidak ada perubahan data bisnis yang dilakukan. Login dapat membuat audit event.
- Logout tidak dapat dikonfirmasi karena browser page context tidak tersedia setelah pemeriksaan; operator perlu mencabut token sesi uji atau memastikan sesi telah berakhir.

### Hasil GET read-only ke host live

Tanggal pemeriksaan: 17 Desember 2026. Tidak ada token atau data autentikasi yang dikirim.

| Request | Hasil teramati | Interpretasi |
|---|---|---|
| `GET /` | `200 OK`, server Nginx | Frontend dapat dijangkau melalui alamat tersebut. |
| `GET /up` | `200 OK`, diteruskan ke PHP | Health endpoint merespons; ini tidak membuktikan fungsi bisnis sehat. |
| `GET /api/profile` tanpa token | `500 Internal Server Error` | **Tidak sesuai harapan** untuk endpoint terproteksi (umumnya 401). Root cause direproduksi terisolasi: request API tanpa `Accept: application/json` mencoba redirect ke route `login` yang tidak ada. Handler API diperbaiki dan regresi terisolasi kini menghasilkan 401; host live belum diuji ulang. |

Pada response yang diperiksa tidak tampak CSP, `X-Content-Type-Options`, `Referrer-Policy`, atau HSTS. Response API juga mengirim `Access-Control-Allow-Origin: *` dan mengungkap header versi PHP. Patch menambahkan konfigurasi CORS eksplisit, header keamanan pada Nginx, dan menonaktifkan banner PHP; kondisi host live belum diverifikasi ulang. HSTS hanya relevan setelah HTTPS dipasang.

**Batas:** Baseline terdiri dari tiga GET tanpa autentikasi, lalu login yang diizinkan pengguna dan navigasi baca pada Dashboard/User Management. Tidak ada exploit/payload injection, CRUD, approval, upload, reset, atau perubahan data bisnis yang dilakukan. Logout tidak dapat dikonfirmasi; penyebab 500 hanya diperbaiki dan diverifikasi pada suite terisolasi. Konfigurasi jaringan, akses role lain secara live, TLS, dan log server belum diverifikasi. Suite regresi terisolasi Docker: 17 test / 37 assertions lulus; frontend build dan kedua Docker image berhasil dibangun.

