# CISM

**Chemical Inventory Management System** adalah aplikasi pelatihan untuk mengelola bahan kimia, persediaan, dan permintaan bahan. Aplikasi memakai Laravel REST API, Vue 3, TypeScript, PostgreSQL, dan Docker Compose.

## Menjalankan aplikasi

1. Pastikan Docker dan Docker Compose tersedia.
2. Salin `.env.example` menjadi `.env`, lalu isi `CISM_APP_KEY` dengan key Laravel berformat `base64:` dari 32 byte acak, serta isi `CISM_DB_PASSWORD` dan `CISM_LAB_DB_PASSWORD` dengan nilai acak yang berbeda. Jangan commit `.env`.
3. Untuk instance latihan lokal yang terisolasi, set `CISM_DEMO_SEED=true` agar akun pada [DEMO_ACCOUNTS.md](DEMO_ACCOUNTS.md) dibuat dan `CISM_LAB_ENABLED=true` agar endpoint fixture latihan tersedia. Biarkan keduanya `false` untuk deployment nonlokal.
4. Dari folder proyek, jalankan:

   ```bash
   docker compose up --build -d
   ```

5. Buka <http://127.0.0.1:8095>.

Backend menjalankan migrasi saat mulai. Akun demo hanya dibuat jika `CISM_DEMO_SEED=true`; menonaktifkan opsi ini tidak menghapus akun demo yang sudah tersimpan. Endpoint fixture latihan mengembalikan 404 kecuali `CISM_LAB_ENABLED=true`. Port web terikat ke localhost. Ubah port dengan variabel `CISM_HTTP_PORT`, misalnya set `CISM_HTTP_PORT=8082` di `.env`.

Gunakan key dan password yang berbeda pada setiap lingkungan. Jika database telah dibuat sebelumnya, mengubah password di `.env` tidak otomatis merotasi role PostgreSQL pada volume yang sudah ada; rotasi role harus dilakukan di database sebelum mengganti nilainya.

Gunakan akun pelatihan di [DEMO_ACCOUNTS.md](DEMO_ACCOUNTS.md). Untuk panduan peserta, baca [STUDENT_GUIDE.md](STUDENT_GUIDE.md). Deskripsi fitur, role, dan tanggung jawab ada di [documentation.md](documentation.md). 

Tinjauan keamanan OWASP dan hasil pemeriksaan runtime tersedia dalam [laporan HTML](OWASP_SECURITY_REPORT.html) dan [dokumentasi Markdown](OWASP_SECURITY_REVIEW.md).
## Menghentikan dan menjalankan kembali

Hentikan container tanpa menghapus data:

```bash
docker compose stop
```

Jalankan kembali container yang sudah ada:

```bash
docker compose start
```

Hapus container dan volume database beserta seluruh data lokal:

```bash
docker compose down -v
```

## Cakupan aplikasi

Fitur meliputi autentikasi dan profil, dashboard, pengelolaan pengguna/pemasok/bahan, permintaan dan persetujuan, mutasi stok, penerbitan bahan, dokumen SDS PDF, ekspor CSV, dan audit log.

Ini aplikasi demo lokal. Ganti kredensial demo dan kunci aplikasi sebelum menggunakannya di luar lingkungan pelatihan.
# lab-cism
