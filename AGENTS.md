# SISAMSUL — Agent Guide

## Stack
- Laravel 13.3 / PHP 8.5 / Inertia 3 / Vue 3 / Tailwind 4 / shadcn-vue (reka-ui)
- MariaDB, spatie/laravel-permission, barryvdh/laravel-dompdf, tightenco/ziggy
- WA gateway via HTTP POST (SSL verify disabled)

## Dev Commands
```bash
composer run dev          # concurrently: artisan serve + queue:listen + pail + npm run dev
composer run test         # config:clear + artisan test
composer run setup        # full bootstrap (composer install, .env, key, migrate, npm build)
npm run dev               # vite dev server
npm run build             # vite build
```

## DB & Env
- **DB:** MariaDB (`.env` — not sqlite; `.env.example` is misleading)
- session/cache/queue: all `database` driver
- **queue:listen MUST run** for notifications (WA + in-app)
- WA gateway config in `.env`: `WA_GATEWAY_*` → mapped via `config/services.php`

## Architecture
- Monolith. Entry: `resources/js/app.ts` (Vue + Inertia + Ziggy). Root template: `resources/views/app.blade.php`
- Layout: `resources/js/Layouts/AuthenticatedLayout.vue`
- UI components: `resources/js/components/ui/` (shadcn-vue style, reka-ui)
- Lib/utils: `resources/js/lib/utils.ts` (tailwind-merge + clsx)
- Shared Inertia props: `app/Http/Middleware/HandleInertiaRequests.php` (auth, roles, unread notifications count, flash)

## Models — PHP 8 Attributes
Use `#[Table]`, `#[Fillable]`, `#[Hidden]` attributes (not `$table`/`$fillable` properties).
`DepartemenTerlibat` casts `data_tambahan` & `item_pemeriksaan` as `array` (JSON).
Relasi `qcUser()` / `spvUser()` — method name differs from DB column (`paraf_qc` / `paraf_spv`).

## Role-Based Routing
`DashboardController` auto-redirects:
- `QC Manager|Factory Manager|General Manager` → persetujuan manager
- `Manager|Supervisor|Leader|Operator` → tugas produksi
- `admin|Quality Control` → dashboard utama

Route middleware: `role:admin|Quality Control` etc. via spatie `RoleMiddleware`.

## Workflow
1. Sarah creates a **Sample**, then creates a **Formulir** based on that sample.
2. Sarah edits the formulir and selects the involved departments, then changes status from `Draft` to `Proses`.
3. Users in each involved department log in, accept their pending task in sequence, enter actual results, and sign the formulir after completing their work.
4. For the next department to accept a task, Sarah must apply QC paraf through the **Paraf QC** menu when the workflow requires it.
5. **QS / Susun** and **Oven** accept tasks sequentially and do not require Sarah's QC paraf between those two stages. **Bongkar** can accept only after Sarah has QC-parafed the preceding required process.
6. **FQC** can accept only after Sarah has QC-parafed the preceding required process.
7. After FQC data is entered, Sarah must apply QC paraf before FQC can receive its next paraf. Once Sarah has parafed, FQC applies its supervisor paraf through **Menunggu Paraf Saya**.
8. After FQC parafs are complete, Bu Afrida opens **Persetujuan Manager** and selects **PARAF QC MANAGER**.
9. Pak Parinton then opens **Persetujuan Manager** and selects **Setujui Dokumen**.
10. After Pak Parinton approves, formulir status becomes `Selesai`.
11. Special acceptance/paraf rules for QS / Susun, Oven, Bongkar, and FQC must be preserved. Confirm with the user before changing workflow rules.
12. If `running_ke > 1`, `departemen_terlibat` is duplicated from the previous run; reset `actual`, `tanggal_diterima`, and `paraf_*` as implemented.
13. Changing the workflow or its hard-coded assignee routing requires explicit confirmation; do not infer new factory or role mappings.

## WhatsApp Notification Toggle
- `WHATSAPP_NOTIFIKASI=true` enables WhatsApp notifications; `false` disables WhatsApp sends.
- Local testing must use `WHATSAPP_NOTIFIKASI=false`; in-app notifications remain enabled.
- Keep the production server's WhatsApp configuration and API untouched. Verify production explicitly sets `WHATSAPP_NOTIFIKASI=true` before deploying code with this toggle.

## WA Gateway
Reused `kirimWhatsApp()` private method in 4 controllers. Uses `Http::withoutVerifying()`.
Format: `withBasicAuth` + `X-Device-Id` header → POST JSON `{phone, message}`.

## PDF
`PdfController::pdf()` → `resources/views/pdf.blade.php`. Uses `public_path('icon_mark.png')` for logo.
Eager load + join `sub_departemen` for ordering: `->join('sub_departemen', ...)->orderBy('sub_departemen.urutan')`.

## Tests
Only ExampleTest placeholders. No RefreshDatabase, no factories, no seed setup for tests.
Run: `composer run test`.

## Conventions
- All UI text in **Bahasa Indonesia**
- Flash messages: `session('success'|'error')` → shared as `flash` prop
- Pagination: 7–10 items per page, `withQueryString()`
- Git commits in Indonesian

## Deployment
Project under Apache subdirectory: `http://localhost/sisamsul/public`