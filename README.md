# CISM Security Retest

CISM adalah aplikasi latihan pengelolaan stok, permintaan, penerbitan, dan dokumen SDS. Versi ini menggunakan Laravel API, Vue, PostgreSQL, dan Docker Compose untuk retest defensif.

## Mulai dari lingkungan uji baru

Dari root proyek di PowerShell dengan Docker Compose aktif:

```powershell
./setup-local.ps1
docker compose -p cism-retest config --quiet
docker compose -p cism-retest up --build -d
docker compose -p cism-retest ps -a
```

Buka <http://127.0.0.1:8081>. Lihat akun di [DEMO_ACCOUNTS.md](DEMO_ACCOUNTS.md) dan referensi retest di [App_Data](App_Data/). Password demo dan konfigurasi database dihasilkan ke `.env`. Simpan `.env` secara lokal dan jangan sertakan dalam arsip penyerahan atau bukti tes.

Nama proyek `cism-retest` memberi namespace volume baru. Jika sudah pernah dipakai untuk versi lama, pilih nama proyek baru. Bila port 8081 sibuk, set `$env:CISM_HTTP_PORT='8082'` sebelum menjalankan Compose. Jalankan `docker compose -p cism-retest stop` untuk menghentikan layanan sambil mempertahankan data.

Layanan `migrate` menjalankan migrasi dan seed demo dengan role khusus. Layanan `backend` memakai role runtime terbatas. Konfigurasi ini ditujukan untuk HTTP di loopback. Gunakan TLS, secret tersendiri, serta proses provision akun yang sesuai jika membuat deployment jaringan. Jangan gunakan Compose retest ini dengan volume lama atau data produksi.

Token aktif selama 30 menit dan berada di memori halaman. Refresh halaman mengharuskan login ulang. Warehouse mengakses permintaan berstatus `approved` dari antrean dan detail. Hapus dokumen SDS sebelum menghapus bahan terkait. Ekspor dibatasi 10.000 baris per permintaan.

## Tes backend

Dengan PHP dan Composer, jalankan `composer install` lalu `php artisan test` dari `backend/`. Konfigurasi default tes memakai SQLite in-memory. Untuk tes dengan PostgreSQL, arahkan `DB_CONNECTION=pgsql` serta `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, dan `DB_PASSWORD` ke database **kosong dan disposable**, karena suite memakai `RefreshDatabase`. Variabel runtime lingkungan yang sudah diatur sebelum PHPUnit mengambil prioritas atas default XML. Verifikasi grant Compose dan browser secara terpisah.
