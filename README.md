# CISM

**Chemical Inventory Management System** adalah aplikasi pelatihan untuk mengelola bahan kimia, persediaan, dan permintaan bahan. Aplikasi memakai Laravel REST API, Vue 3, TypeScript, PostgreSQL, dan Docker Compose.

## Menjalankan aplikasi bisnis

Konfigurasi default membangun image bisnis: akun demo dan endpoint training tidak disertakan. Buat secret lokal terlebih dahulu (jangan gunakan script ini untuk mengelola secret produksi):

```bash
sh scripts/create-local-env.sh
sudo docker compose up --build -d
```

Buka <http://127.0.0.1:8081>. Untuk deployment bisnis, sediakan secret melalui secret manager dan URL HTTPS; Compose menolak konfigurasi tanpa `APP_KEY` serta password database. Setelah migrasi, provision admin secara interaktif tanpa menaruh password pada command line:

```bash
sudo docker compose exec backend php artisan app:provision-admin
```

Demo seeder tidak berjalan pada environment production. Jangan menyalakan flag demo/training pada deployment bisnis.

## Security/regression tests

Jalankan suite backend dalam container test terisolasi dengan SQLite in-memory (tidak memakai database aplikasi):

```bash
sh scripts/test-security.sh
```

Script membuat `APP_KEY` sementara, tidak menampilkannya, dan menghapusnya setelah test.

## Menjalankan lab pelatihan

Lab adalah opt-in, memakai image training dan database terpisah. Gunakan project name baru agar volume lab terisolasi dari volume bisnis:

```bash
sh scripts/create-local-env.sh
sudo docker compose -f docker-compose.yml -f docker-compose.training.yml -p cism-training up --build -d
```

Kredensial demo lab dibuat acak dan disimpan hanya di `.env` lokal yang di-ignore Git. Ambil nilainya secara lokal bila diperlukan; jangan salin ke tiket, log, atau chat. Jangan gunakan volume/data produksi untuk lab.

Port web hanya terikat ke localhost. Ubah port dengan `CISM_HTTP_PORT` pada `.env` sebelum menjalankan Compose.

Gunakan akun pelatihan di [DEMO_ACCOUNTS.md](DEMO_ACCOUNTS.md). Untuk panduan peserta, baca [STUDENT_GUIDE.md](STUDENT_GUIDE.md). Deskripsi fitur, role, dan tanggung jawab ada di [documentation.md](documentation.md). 
## Menghentikan dan menjalankan kembali

Hentikan container tanpa menghapus data:

```bash
sudo docker compose stop
```

Jalankan kembali container yang sudah ada:

```bash
sudo docker compose start
```

Menghapus container dan volume database beserta seluruh data lokal (jangan jalankan pada environment yang menyimpan data penting):

```bash
sudo docker compose down -v
```

## Cakupan aplikasi

Fitur meliputi autentikasi dan profil, dashboard, pengelolaan pengguna/pemasok/bahan, permintaan dan persetujuan, mutasi stok, penerbitan bahan, dokumen SDS PDF, ekspor CSV, dan audit log.

Ini aplikasi demo lokal. Ganti kredensial demo dan kunci aplikasi sebelum menggunakannya di luar lingkungan pelatihan.
# lab-cism
