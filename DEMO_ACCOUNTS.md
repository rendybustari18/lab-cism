# Akun demo CISM

Password awal seluruh akun demo dibuat saat menjalankan `setup-local.ps1` dan tersimpan sebagai `CISM_DEMO_PASSWORD` pada `.env` lokal. Seed hanya membuat akun yang belum ada. Gunakan database retest baru untuk memastikan password yang dihasilkan berlaku.

| Akun | Role |
|---|---|
| `admin@cism.local` | Admin |
| `warehouse@cism.local` | Warehouse |
| `requester1@cism.local` | Requester |
| `requester2@cism.local` | Requester |

Gunakan akun ini hanya untuk deployment lokal yang dibuat dari Compose retest. Reviewer bisa membuat konfigurasi dan akun demo sendiri saat menyiapkan salinan proyek.
