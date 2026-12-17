# CISM

**Chemical Inventory Management System** adalah aplikasi pelatihan untuk mengelola bahan kimia, persediaan, dan permintaan bahan. Aplikasi memakai Laravel REST API, Vue 3, TypeScript, PostgreSQL, dan Docker Compose.

## Menjalankan aplikasi

1. Pastikan Docker dan Docker Compose tersedia.
2. Salin `.env.example` menjadi `.env`, lalu isi semua nilainya. Buat `APP_KEY` dengan `echo "base64:$(openssl rand -base64 32)"`. Jangan commit `.env`.
3. Dari folder proyek, jalankan:

   ```bash
   sudo docker compose up --build -d
   ```

4. Buka <http://127.0.0.1:8081>.

Backend menjalankan migrasi dan seeder demo saat mulai. Port web hanya terikat ke localhost. Ubah port dengan variabel `CISM_HTTP_PORT`, misalnya `CISM_HTTP_PORT=8082 sudo docker compose up --build -d`.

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

Hapus container dan volume database beserta seluruh data lokal:

```bash
sudo docker compose down -v
```

## Menguji perbaikan keamanan

`security-tests/verify.sh` menguji 21 issue keamanan (I-01 sampai I-21) lewat API aplikasi yang sedang berjalan, lalu mencetak `PASS` atau `FAIL` per issue. Penjelasan setiap issue ada di PDF dokumentasi perbaikan keamanan.

Syarat: `.env` berisi `CISM_TRAINING_ENABLED=true`, aplikasi sudah berjalan, dan skrip dijalankan dari bash (Linux, macOS, atau Git Bash di Windows).

```bash
MODE=docker bash security-tests/verify.sh
```

Skrip ini mengubah data: fixture training di-reset, dan user, bahan serta supplier uji dibuat. Jalankan paling sering sekali per menit, karena batas login dan upload akan membuat run kedua gagal. Hanya untuk instalasi lokal.

## Cakupan aplikasi

Fitur meliputi autentikasi dan profil, dashboard, pengelolaan pengguna/pemasok/bahan, permintaan dan persetujuan, mutasi stok, penerbitan bahan, dokumen SDS PDF, ekspor CSV, dan audit log.

Ini aplikasi demo lokal. Ganti kredensial demo dan kunci aplikasi sebelum menggunakannya di luar lingkungan pelatihan.
# lab-cism
