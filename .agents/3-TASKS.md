# 3 — TASKS: SISAMSUL

## Multi-pabrik — progres aktual 2 Desember 2026

- [x] Inspeksi status Git, panduan, spesifikasi, model, route, controller utama, dan akun lama baca-saja.
- [x] Fondasi migrasi enam tabel, master pabrik, anggota, tanggung jawab, kode tahap stabil, dan unik kode sampel per pabrik.
- [x] Scope model transaksi/master dengan kolom berkualifikasi; autentikasi PDF; pemeriksaan induk-anak pada mutasi alur.
- [x] Konfigurasi admin untuk pabrik/anggota/tanggung jawab; pemilih konteks header dan pabrik sampel.
- [x] Pembatasan paraf QC/FQC/manager berdasarkan penugasan dan peran; admin termasuk mixed-role ditolak.
- [x] Uji SQLite dasar: master tanpa akun tebakan, isolasi model/binding, akses bersama, backfill ID tetap, dan larangan admin paraf.
- [x] Audit kode end-to-end seluruh 86 endpoint aplikasi di `routes/web.php`: middleware, binding factory, route langsung, nested parent-child, daftar/search/join/eager loading, mutasi transaksi, CRUD master, konteks admin, notifikasi, monitoring, persetujuan, dan PDF. Regresi SQLite direct foreign ID mencakup 24 endpoint transaksi serta 12 endpoint detail/mutasi user/departemen/subdepartemen. Tidak ada kebocoran tenant terkonfirmasi tersisa dalam audit kode dan tes terisolasi; batas verifikasi runtime nyata dicatat pada ringkasan audit di bawah.
- [x] Master Departemen index/detail memakai membership `factory_user` pada `FactoryAccess::ids()` untuk jumlah dan payload user; `DepartemenTerlibatController` tidak lagi mengirim `list_users` yang tidak dipakai. Regresi SQLite shared-department mencakup jumlah, membership per pabrik, dan duplikasi petugas bersama.
- [x] Lengkapi pembuatan pengguna/SSO dengan pemilihan keanggotaan; sinkronisasi departemen lama dengan pivot; lindungi manajemen role dari eskalasi QC.
- [ ] Lengkapi otorisasi baca tugas per departemen serta penugasan pada daftar Menunggu Paraf Saya; audit monitor QC FQC sebelum SPV. Antrean persetujuan manager mengikuti penugasan sesuai role. Tes `MonitoringParafFactoryIsolationTest` memverifikasi empat daftar monitoring untuk QC satu/dua pabrik dan konteks admin; aturan tahapan FQC dan regresi workflow penuh masih perlu diaudit.
- [x] Selesaikan resolver semua penerima penugasan (bukan hanya first), peran penerima, factory label seluruh pesan WA, jumlah belum dibaca, dan tandai-semua-dibaca per pabrik.
- [ ] Tambahkan label pabrik pada seluruh daftar/detail/PDF. Pada giliran ini label ditambahkan ke Formulir Preview/Edit/Create, Sample Show/Create, formulir departemen Create/Edit, Tugas Produksi Edit/Show, detail Manager, Dashboard recent activity, dan daftar notifikasi. Pilihan sampel pada formulir edit dibatasi ke factory formulir; pilihan subdepartemen dibatasi ke factory formulir atau master bersama. Regresi `FactoryUiPayloadIsolationTest` memverifikasi pengguna QC dengan membership dua pabrik tetap hanya menerima pilihan sampel dari pabrik formulir; pilihan subdepartemen create/edit berisi master pabrik formulir atau bersama dan mengecualikan pabrik lain; POST/PUT subdepartemen asing ditolak tanpa mutasi; serta label pabrik pada Formulir Preview/Edit, Tugas Produksi Edit/Show, detail Manager, Sample Show, dan notifikasi. Audit seluruh tampilan lainnya masih pending.
- [ ] Perbaiki listener header konteks frontend agar tidak terdaftar berulang saat layout berganti; uji tab admin lama. Cleanup listener sudah ditulis; uji tab admin lama masih pending.
- [x] Izinkan perubahan pabrik sampel Draft secara transaksional; tolak jika pernah Proses atau lebih lanjut serta jika alur memakai tahap khusus pabrik asal; assignment/keanggotaan tidak dipindahkan diam-diam.
- [ ] Selesaikan pengujian regresi workflow DALU1, QS/Oven/Bongkar/FQC, akses URL lintas pabrik, join/search, assignment membership, admin context, copy running, notifikasi, dan backfill riwayat enam tabel. `Dalu1ProductionWorkflowTest` memakai parent OVEN bersama untuk QS/OVEN/BONGKAR dan FQC terpisah; menguji urutan terima, paraf QC/SPV melalui endpoint, actual melalui update, prasyarat paraf QC, paraf ganda, persetujuan manager, admin dengan header konteks, membership departemen, dan akses lintas pabrik. `FormulirCopyRunningTest` menguji copy running milik pabrik sendiri, reset state sesuai implementasi, riwayat lama tetap, sampel/formulir lama asing tidak disalin, kode sampel sama lintas pabrik tetap terisolasi, dan running pertama tidak menyalin. `FactoryNotificationIsolationTest` menguji endpoint nyata notifikasi afirmatif non-FQC SPV ke dua QC, FQC QC ke semua FQC SPV, FQC SPV ke semua QC Manager, dan QC Manager ke semua Factory Manager; penerima pabrik asing ditolak serta metadata, label, URL, WA nonaktif, dan larangan HTTP diverifikasi. Semua setup memakai SQLite `:memory:` dan HTTP palsu. Backfill MariaDB terisolasi dan smoke browser sudah dijalankan; workflow manual browser penuh tetap belum dilakukan.
- [ ] Migrasi memiliki preflight duplikasi kode sampel dan orphan sebelum DDL serta rollback otomatis diblokir. Regresi SQLite memverifikasi kedua penolakan terjadi sebelum tabel `factories`/kolom `factory_id` dibuat, dan `down()` menolak rollback otomatis. Pemeriksaan 3 Desember 2026: 51 tes/850 assertion, Pint file tes, TypeScript, build, dan diff check lulus. Ini bukan bukti uji MariaDB atau pemulihan cadangan; keduanya masih pending. Jangan jalankan pada DB impor lokal.
- [x] Pemeriksaan tipe `npx tsc --noEmit` berhasil setelah konfigurasi TypeScript 6 dan deklarasi Vue/Vite dilengkapi; tidak ada paket ditambah.
- [ ] Pilih akun DALU2 nyata oleh admin; Dina Anggriani/Teguh/Yohanes belum dipetakan.

Hasil pemeriksaan 3 Desember 2026: `php artisan test` 64 lulus (1102 assertion); Pint terfokus pada shared master/controller/model, `npx tsc --noEmit`, `npm run build`, dan `git diff --check` lulus. Tes memakai SQLite `:memory:`; tidak membuktikan MariaDB atau pemulihan backup. Kebijakan shared master sudah disetujui dan teruji, bukan lagi keputusan tertunda. Pemeriksaan kesiapan menemukan runner browser proyek dan koneksi MariaDB khusus uji belum tersedia; sebelum uji lanjutan perlu menyediakan lingkungan disposable, bukan memakai DB impor. Tidak ada migrasi ulang pada DB impor, commit, atau operasi remote/server/API.

### Uji MariaDB terisolasi — 3 Desember 2026

- Persetujuan eksplisit pengguna: hanya database disposable `sisamsul_testing`. Runner `tests/isolated-mariadb.php` memverifikasi lingkungan local, host resolved loopback, sumber aktual `SELECT DATABASE() = sisamsul`, server MariaDB, WA nonaktif, lalu CREATE DATABASE melalui koneksi tanpa database. Konfigurasi runtime `isolated_testing` memakai driver mariadb, nama koneksi eksplisit, database sisamsul_testing, dan URL null; koneksi sumber dihapus dari konfigurasi proses sebelum migrasi. `.env` tidak diubah, hash sebelum/sesudah identik.
- Eksekusi berhasil: **291 pemeriksaan**, 13 migrasi pra-fondasi dan satu fondasi; fixture sintetis enam tabel; ID, seluruh kolom lama, tanggal dan paraf tetap; 2 factory, 3 membership, 0 assignment akun tebakan; kode sampel sama ditolak pada factory sama dan diterima lintas factory; 27 kolom FK tanpa orphan; constraint factory dan assignment ditolak saat invalid. Preflight duplikasi/orphan ditolak sebelum DDL; down otomatis ditolak.
- Rehearsal pemulihan awal: snapshot skema `SHOW CREATE TABLE` dan seluruh baris **21 tabel pra-fondasi dalam memori**, tabel target saja dihapus dan dibuat ulang; hash snapshot hasil restore identik; fondasi dijalankan ulang dan paraf tetap. Uji lanjutan memakai `mariadb-dump` dan `mariadb` terpasang: dump file native **24 tabel** berukuran 29.071 byte, mutasi kontrol user sintetis, import ke database yang sama, lalu hash skema/seluruh data identik dan mutasi kembali; **43 pemeriksaan lulus**. Kredensial hanya lewat environment child process, bukan argumen/file; dump sementara dihapus. Ini bukan backup data impor atau pemulihan produksi.
- Percobaan awal berhenti aman karena nama koneksi resolved masih mariadb, lalu karena AUTO_INCREMENT naik meskipun transaksi preflight dibatalkan. Runner diperbaiki; fixture sendiri dikenali melalui daftar/jumlah tabel serta ID/penanda sintetis. Baseline snapshot diambil ulang setelah preflight. Target akhir dipertahankan; runner menolak target berisi fondasi atau data yang tidak dikenali, tanpa reset otomatis.
- Pemeriksaan aktual tambahan: `php artisan test` **64 lulus, 1102 assertion** (SQLite sesuai phpunit.xml); `php vendor/bin/pint --test tests/isolated-mariadb.php`, `php -l tests/isolated-mariadb.php`, `npx tsc --noEmit`, `npm run build`, dan `git diff --check` lulus. Smoke Chrome headless nyata melalui CDP memakai server loopback port 8127, database `sisamsul_testing`, `DB_URL=null`, WA false, akun admin/sample/form sintetis yang kemudian dibersihkan: **15 halaman/langkah lulus**, termasuk login, dashboard, konfigurasi pabrik DALU1/DALU2, daftar/tambah sample, daftar/tambah formulir, user, departemen, subdepartemen, role, SSO application, dan notifikasi; 0 exception, 0 console error, 0 kegagalan request lokal. Dua URL remote tampilan (Google Fonts dan Unsplash login) diblokir sebelum jaringan. Screenshot dan JSON bukti ada di temp opencode. Ini smoke, bukan workflow manual QS/Oven/Bongkar/FQC penuh. Tidak ada instalasi browser/dependensi, commit, migrasi default/fresh, mutasi DB sisamsul/impor, atau akses server/WA API. Mapping akun nyata DALU2 dan verifikasi WA produksi tetap pending.

### Audit route multi-pabrik — 3 Desember 2026

- **86/86 endpoint `routes/web.php` ditinjau secara kode.** Grup publik/auth: dashboard/testing, login/logout, SSO; admin: factory context/config, SSO application, role; admin/QC: user, departemen, subdepartemen, sample, formulir, alur departemen; auth umum: belum diterima, tugas produksi, profile, daftar pengguna, notifikasi; paraf/monitoring: Paraf QC, Menunggu Paraf Saya, empat monitoring paraf, persetujuan manager; dokumen: PDF.
- **Transaksi dan direct foreign ID:** binding global `BelongsToFactory` menutup sample, formulir, dan departemen terlibat asing sebelum controller. Tes langsung mencakup seluruh detail/edit/preview/PDF, create alur pada parent asing, nested edit/update/delete/paraf, update/delete sample/formulir, terima/update/show/edit tugas, dan dua endpoint persetujuan. Nested ID milik formulir lain juga dicek controller dengan 404. Tidak ada mutasi asing pada fixture.
- **Daftar/query:** dashboard, sample, formulir, belum diterima, tugas produksi, Paraf QC, Menunggu Paraf Saya, empat monitoring, persetujuan manager, daftar pengguna, user master, departemen, subdepartemen, notifikasi memakai global scope factory dan/atau membership/assignment factory eksplisit. Search/join tidak melepas global scope tabel utama; regresi search lintas pabrik tersedia.
- **Master direct ID:** user asing ditolak eksplisit; departemen/subdepartemen khusus pabrik asing menjadi 404 melalui binding scope. Tes mencakup show/edit/update/delete ketiganya. Factory dan role hanya admin; update factory mewajibkan factory terpilih dan header konteks mutasi cocok. SSO application/role bersifat global admin, bukan data tenant.
- **Shared master — kebijakan disetujui dan diterapkan:** departemen/subdepartemen `factory_id = NULL` terbaca lintas pabrik, tetapi hanya admin boleh mengubah atau menghapusnya. Penghapusan ditolak jika sudah dipakai, termasuk referensi dari pabrik lain. Akun QC tetap dapat mengelola master khusus pabriknya. `SharedMasterPolicyTest` mencakup otorisasi, master terpakai/tidak terpakai, reparenting, dan konteks admin usang.
- **Bug non-tenant diperbaiki dan diuji:** route `DELETE /profile` yang menunjuk method tidak ada dihapus karena UI profil tidak menyediakan hapus akun; `Formulir::sampel()` kini `belongsTo(Sample::class, 'sampel_id')`; `DepartemenSeeder` mempertahankan ID FQC 9 dan memakai ID berbeda untuk OFFICE QC. Tes relasi dan seeder lulus. Bug status persetujuan `'proses'` sudah tidak ada: controller memakai `'Proses'`.
- **Keputusan bisnis/workflow diblokir, tidak diubah:** readiness paraf manager saat ini memeriksa semua `paraf_spv` dan `tanggal_selesai`, bukan aturan baru yang diinferensikan; hard-coded assignee/tab legacy dan mapping akun DALU2 tetap membutuhkan konfirmasi. Aturan QS/Susun, Oven, Bongkar, FQC tidak disentuh.
- **Batas rilis terpisah dari audit kode:** uji browser seluruh halaman/tab dan redirect notifikasi; uji MariaDB terisolasi untuk preflight/backfill/rollback; verifikasi mapping akun nyata DALU2 dan assignment penanggung jawab; verifikasi produksi menetapkan `WHATSAPP_NOTIFIKASI=true`. Semua belum dijalankan dan bukan klaim lulus.


## Bug Fixes (prioritas)

- [x] **[BUG][Tinggi]** `PersetujuanManagerController::index()` — filter status menggunakan `'Proses'`.
- [x] **[BUG][Tinggi]** `Formulir::sampel()` — relasi diperbaiki ke `belongsTo(Sample::class, 'sampel_id')` dan diuji.
- [x] **[BUG][Sedang]** `DepartemenSeeder` — FQC ID 9 dan OFFICE QC ID 10; regresi memastikan ID berbeda.
- [x] **[BUG][Rendah]** Route `DELETE /profile` dihapus karena controller tidak memiliki method `destroy` dan UI tidak menyediakan penghapusan akun.

## Refactor

- [ ] **[REF][Tinggi]** Hardcoded user IDs (2 Afrida, 3 Parinton, 5 Sarah, 32 Dina) tersebar di `TugasProduksiController::parafSpv`, `DepartemenTerlibatController::parafQc`, `PersetujuanManagerController`. Fix: pindah ke `config/` atau lookup by role/username.
- [ ] **[REF][Sedang]** Duplikasi `kirimWhatsApp()` di 4 controller (Formulir, TugasProduksi, DepartemenTerlibat, PersetujuanManager). Fix: pindah ke trait/service `WhatsAppGateway`.
- [ ] **[REF][Sedang]** Hardcoded `sub_departemen_id = 11` (FQC) di `FormulirController::index` + `PersetujuanManagerController`. Fix: nama konstan/binding.
- [ ] **[REF][Sedang]** `switch($user->id)` di `parafSpv` (TugasProduksiController:221-238) — hanya id 32 khusus, sisanya default. Rapuh. Fix: role-based mapping.
- [ ] **[REF][Sedang]** Kode mati: blok comment besar di `TugasProduksiController::parafSpv` (old 60 baris) + `DepartemenTerlibatController::parafQc` (else-branch commented ~35 baris). Fix: hapus, pindah ke git history.

## Optimasi

- [ ] **[OPT][Sedang]** Format pesan WA dibangun inline berulang (4+ tempat). Pindah ke helper/notifikasi class agar konsisten.
- [ ] **[OPT][Rendah]** `FormulirController::index` + `PersetujuanManagerController::index` transformasi koleksi via `->through()` — bisa digabung dengan eager-load, hindari double-query.

## Dokumentasi

- [ ] **[DOC]** Test setup belum jalan: tidak ada RefreshDatabase, factories, seed khusus test. Tambah `TestCase::setUp` refresh + seed.
- [ ] **[DOC]** README.md masih template default Laravel — belum deskripsi SISAMSUL.

## Prioritas Eksekusi
1. Fix `'proses'` → `'Proses'` (bug kecil, dampak besar)
2. Fix relasi `sampel()`
3. Fix seeder duplikat id
4. Refactor WA gateway + user IDs hardcode
5. Bersihkan kode mati