# Ringkasan temuan dan perbaikan CISM

Versi ini disiapkan untuk retest tugas pelatihan. Perubahan utama mencakup keamanan akun, pemisahan fitur training, integritas stok, dokumen, dan konfigurasi deployment lokal.

| Item | Status | Tindak lanjut atau blocker |
|---|---|---|
| Perbaikan source | Diterapkan | Review perubahan pada branch `fix/security-retest`. |
| Retest backend lokal | **PASS** | PHP 8.3.37 dan PostgreSQL 16.16 menyelesaikan **9 tes, 55 assertion**, termasuk migrasi dan pemeriksaan izin role runtime secara terpisah. |
| Build frontend dan audit dependency | **PASS** | Build Vue berhasil. Audit akhir npm dan Composer melaporkan nol advisory. Audit image final masih perlu dilakukan. |
| Deployment Compose dan browser | Belum diuji | Reviewer menjalankan [setup lokal](../README.md) dengan volume baru, lalu menguji alur aplikasi pada deployment tersebut. |

## Temuan dan perbaikan

| Referensi | Temuan awal | Perbaikan |
|---|---|---|
| ISS-01–03, 05, 08 | Endpoint latihan tersedia bersama API utama, termasuk autentikasi simulasi, query mentah, dan alur yang melewati pemeriksaan role atau stok. | Lepas route, controller, dan provisioning fixture latihan dari versi retest. [Route API](../backend/routes/api.php) |
| ISS-04, 06, 11, 15 | Respons user berpotensi menyertakan field sensitif. Token belum punya masa berlaku, tersimpan di browser, dan audit login sukses berpotensi salah atribusi. | Batasi field respons, tetapkan masa berlaku 30 menit, cabut token ketika logout, akun dinonaktifkan atau role berubah, dan simpan token di memori halaman. Audit login mencatat ID akun terverifikasi. Refresh halaman memerlukan login ulang. [Controller](../backend/app/Http/Controllers/CismController.php), [Vue](../frontend/src/App.vue) |
| ISS-07, 12 | Stok dan audit perubahan bisnis perlu perlindungan tambahan di database. | Tambahkan constraint PostgreSQL untuk saldo dan status. Pindahkan audit persetujuan, penerbitan, dan mutasi ke transaksi perubahan bisnis. [Migrasi](../backend/database/migrations/2026_12_17_000003_harden_inventory.php) |
| ISS-09, 10, 16 | CSV dapat diperlakukan sebagai formula pada aplikasi spreadsheet. Validasi SDS dan pembatasan resource perlu diperkuat. | Perlakukan nilai berawalan formula sebagai teks, batasi ekspor 10.000 baris, validasi PDF dan akses unduh, batasi 20 SDS per bahan, dan tambahkan throttle API. [Controller](../backend/app/Http/Controllers/CismController.php) |
| ISS-13, 14, 17, 18 | Kredensial demo tetap, identitas database dengan hak berlebih, dan cakupan tes serta build yang belum memadai. | Hasilkan secret lokal, pisahkan role bootstrap, migrasi dan runtime, perbarui dependency yang terdampak advisory, gunakan lockfile saat build dan pin digest image. Sertakan suite regresi. [Compose](../docker-compose.yml), [Konfigurasi role](../backend/docker/postgres-init.sql), [Suite tes](../backend/tests/Feature/SecurityAcceptanceTest.php) |

## Retest reviewer

1. Jalankan Compose dari [panduan setup](../README.md) dengan volume baru. Periksa health aplikasi dan gunakan akun demo yang dihasilkan lokal.
2. Uji login dan keluar, pembatasan role, persetujuan dan penerbitan stok, unggah dan unduh SDS, serta ekspor CSV melalui browser.
3. Periksa header pada deployment, jalankan uji transaksi bersamaan dan kegagalan audit pada database disposable, lalu catat hasil aktual.

Risiko yang masih perlu dinilai mencakup kapasitas storage, perilaku CSV di aplikasi pembaca, konkurensi, dan konfigurasi TLS bila aplikasi diakses melalui jaringan. [Bukti dan batas retest lokal](security-retest.md)
