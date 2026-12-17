# CISM Security Retest

Retest lokal pada 2026-12-17 15:18 SE Asia Standard Time. Lihat [workbook review](CISM-Security-Review.xlsx) untuk pemetaan REQ, TM, ST dan ISS.

| Item | Status | Tindak lanjut atau blocker |
|---|---|---|
| Build Vue | PASS | Verifikasi tampilan dan header pada Compose. [Bukti](../frontend/Dockerfile) |
| Regresi backend | PASS | Jalankan lagi pada aplikasi terdeploy dan periksa matriks role lengkap. [Bukti](../backend/tests/Feature/SecurityAcceptanceTest.php) |
| Migrasi, seed dan izin SQL | PASS | Ulangi pada container dan uji dua transaksi sah bersamaan. [Bukti](../backend/docker/postgres-init.sql) |
| Setup lokal | PASS | Reviewer membuat .env lokal baru. [Bukti](../setup-local.ps1) |
| Audit dependency | PASS | Scan image final dan perbarui digest serta lockfile secara berkala. [Bukti](../backend/composer.lock) |
| Compose dan browser end-to-end | BLOCKED | Jalankan Compose dengan volume baru, cek health dan ulangi test plan. [Bukti](../README.md) |

| Run ID | Lingkungan | Hasil aktual |
|---|---|---|
| RT-01 | Node lokal, npm ci dari lockfile | TypeScript dan Vite build selesai. |
| RT-02 | PHP 8.3.37 dan PostgreSQL 16.16 disposable | 9 tes lulus pada PostgreSQL. Cakupan termasuk route latihan, izin akun, sesi, stok, audit, CSV, dan SDS. |
| RT-03 | PostgreSQL 16.16 portable di loopback | Migrasi dan seed berhasil. Role runtime tidak bisa membuat tabel, membaca migrations atau mengubah/menghapus audit. |
| RT-04 | PowerShell di salinan sementara | Lima secret 32-byte unik dibuat dan setup ulang mempertahankan konfigurasi. |
| RT-05 | npm registry dan Composer audit | npm 0 advisory. Composer 26 advisory awal ditangani dengan update 7 paket dan audit ulang 0 advisory. |
| RT-06 | Docker tidak tersedia di host | YAML dan pengaturan loopback diperiksa. Image dan alur browser belum dijalankan pada Compose. |

## Cakupan perbaikan

- **ISS-01, 02, 03, 05, 08**. Route dan controller latihan dikeluarkan dari versi retest. Koneksi, fixture, dan akun semu training tidak diprovisikan.
- **ISS-04, 06, 11, 15**. Respons user memakai allowlist, token berlaku 30 menit, logout/disable/perubahan role mencabut token, login sukses mencatat actor, dan browser menyimpan token hanya di memori. Refresh memerlukan login lagi.
- **ISS-07, 10, 12, 16**. PostgreSQL memeriksa invariant stok. Persetujuan, penerbitan, mutasi dan event audit terkait berada dalam transaksi. SDS dibatasi PDF dan maksimum 20 dokumen per bahan. Ekspor maksimum 10.000 baris dan API dilindungi throttle.
- **ISS-09**. CSV menulis nilai teks dengan awalan formula sebagai teks. Pengujian membaca byte CSV hasil ekspor tanpa membuka konten aktif.
- **ISS-13, 14, 17, 18**. Secret unik dibuat lokal, role migrasi dan runtime dipisah, paket terdampak advisory diperbarui, base image memakai digest, frontend memakai `npm ci`, dan tes regresi disertakan.

## Verifikasi yang masih diperlukan

- Docker Compose, Apache/Nginx, dan Chrome belum diverifikasi bersama di host ini. Periksa header, alur login/logout dan permintaan untuk setiap role, serta browser download SDS dan CSV pada setup reviewer.
- Uji concurrency paralel, kegagalan penulisan audit, kuota mendekati batas, dan pemindaian image final masih menunggu lingkungan retest. Risiko residual belum diterima reviewer.
- Kompatibilitas CSV dapat berbeda antar-aplikasi. PDF yang valid masih dapat memiliki konten kompleks. Volume SDS tetap memerlukan pengelolaan kapasitas dan retensi. Deployment jaringan memerlukan TLS dan konfigurasi deployment yang sesuai.
- Gunakan volume PostgreSQL baru. Versi ini mencabut token lama saat migrasi dan menerapkan constraint pada data persediaan. Untuk migrasi data lama, lakukan review data dan rotasi kredensial secara terpisah.

Langkah setup dan akun retest tersedia di [README](../README.md) dan [akun demo](../DEMO_ACCOUNTS.md).
