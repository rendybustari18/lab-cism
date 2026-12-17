# Security Remediation Progress

Progress is updated per issue. `VERIFIED` means the stated isolated check passed; it does not imply production deployment verification.

## Context

- Worktree: isolated; production database and deployment were not modified.
- `AGENTS.md` was not found in the repository root or checked parent directories.
- The source review/remediation documents were read from the original checkout and copied into this worktree.
- User-authorized live UI testing was read-only after login. User Management exposed password hash fields; values were not captured. No CRUD, approval, upload, reset, or business data change was performed. Browser context disappeared before logout could be confirmed; operator should revoke/expire the test session.
- Host lacks PHP/Composer; application tests ran inside a Docker test image with SQLite `:memory:` and an ephemeral key.

## P0

| ID | Status | Changes and evidence | Residual action |
|---|---|---|---|
| FE-02 | VERIFIED | Login defaults removed; frontend build passed. Demo seeding is explicit opt-in and disabled by default/production-guarded. | Operator should confirm deployed frontend is rebuilt. |
| BE-01 | FIXED_UNVERIFIED | Static Compose secrets removed; required env interpolation, `.env` ignore/example, local secret generator, production admin provisioning command. | Rotate previously exposed/deployed secrets and provision admin out-of-band; not performed. |
| BE-02 | FIXED_UNVERIFIED | Training routes/assets split into opt-in overlay/image; migration and seeding guarded. Business and training Docker images built. | Fresh-volume PostgreSQL init and deployed image/volume isolation still require operator confirmation. |
| BE-07 | VERIFIED | User query/response allowlists; test confirms no password/remember-token fields on list/update. | Previously exposed hashes cannot be recalled; assess password rotation. |

## P1

| ID | Status | Changes and evidence | Residual action |
|---|---|---|---|
| FE-01 / BE-03 | VERIFIED | Bearer token now memory-only; 30-minute Sanctum default; expiry and access-change revocation tests pass. | Re-login after refresh is expected; verify deployed config. |
| FE-03 / LV-02 | FIXED_UNVERIFIED | Nginx security headers, explicit configurable CORS, PHP version banner disabled; CORS test passes. | Verify headers/CORS at live proxy and HTTPS endpoint. |
| FE-04 / BE-05 | IN_PROGRESS | Feature tests cover admin-only user/supplier management, warehouse SDS listing, requester ownership. | Full role/object matrix and workflow/stock regression remain incomplete. |
| LV-01 | VERIFIED_ISOLATED | No-Accept API auth regression reproduced `Route [login] not defined`; API auth now responds JSON. Test confirms 401 rather than 500. | Live host not retested; rebuild/redeploy required. |
| LV-03 | BLOCKED | No TLS/reverse-proxy/firewall changes made. | Infrastructure owner must verify TLS, exposure, DB network policy. |

## P2

| ID | Status | Changes and evidence | Residual action |
|---|---|---|---|
| BE-04 | VERIFIED | Per-identity/IP login rate limiter; feature test passes. | Ensure production cache is shared across replicas and monitor throttles. |
| BE-06 | VERIFIED_PARTIAL | SDS upload size/MIME/signature and filename validation; malformed PDF tests pass. | Valid-PDF, download authorization, backup/retention checks remain. |
| ST-01–ST-12 | IN_PROGRESS | Isolated suite: 17 tests passed, 37 assertions. | Full plan, live module matrix, dependency audit and infrastructure evidence remain. |

## Verification log

- Docker-isolated PHP feature/unit suite: **17 passed, 37 assertions** (SQLite in-memory; ephemeral APP_KEY).
- Frontend `npm run build`: **passed**.
- Backend business and training Docker images: **built**; business image excludes training controller/routes/migration/seeders/init artifacts.
- Compose fail-closed check: missing required APP_KEY rejected configuration. Compose validation/build checks were run; production deployment was not.
- Live read-only test: GET `/` and `/up` returned 200; unauthenticated `/api/profile` without Accept header returned 500 before fix. Root cause reproduced and fixed in isolated app; live target was not retested.
- `scripts/test-security.sh` could not run via host shell because WSL bash was unavailable; equivalent Docker test-image command succeeded.
- No dependency audit, production DB migration, or deployment was performed.
