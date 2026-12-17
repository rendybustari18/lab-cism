# Demo accounts

These accounts are created only by the opt-in local training seeder. Their shared password is generated uniquely into the ignored local `.env` file; do not copy or share it. The seeder is disabled in production and refuses to run there.

| Role | Email | Access |
|---|---|---|
| Admin | admin@cism.local | Dashboard, user management, supplier/material management, approval, reports, audit |
| Warehouse Staff | warehouse@cism.local | Inventory movements, issue approved requests, SDS documents, reports |
| Requester | requester1@cism.local | Submit requests and view own requests |
| Requester | requester2@cism.local | Submit requests and view own requests |

Use the training Compose overlay to create these accounts. For the business image, provision an administrator interactively with `php artisan app:provision-admin`; the demo accounts are not available there.
