PAYROLL LOCAL - HARDENING CONTRACT HISTORY
Versi kerja: 1 Desember 2026

TUJUAN
Paket ini memperkuat alur Local sebagai acuan sebelum pola yang sama diterapkan ke Outer Island.
Paket tidak mengganti PayrollController, ContractHistoryResolver, atau AttendanceEmployeeScope.
Ketiganya dibaca sebagai dependency pembanding; resolver yang ada sudah memakai rentang tanggal inklusif.

FILE YANG DIGANTI / DITAMBAHKAN
1. app/Http/Controllers/ContractLocalController.php
2. app/Imports/EmployeeImport.php
3. app/Imports/AttendanceImport.php
4. app/Models/FingerprintNameMapping.php (baru bila belum ada)
5. database/migrations/2026_11_30_220000_add_fingerprint_name_and_create_fingerprint_name_mappings.php
6. resources/views/contracts/local/contract.blade.php
7. resources/views/contracts/local/history.blade.php

ATURAN YANG DIPERKUAT
- Setiap Contract History wajib memiliki start_date. end_date boleh NULL untuk kontrak berjalan.
- Satu tanggal mulai tanpa tanggal akhir pada Excel dibaca sebagai kontrak open-ended, bukan diisi tanggal hari ini.
- Riwayat yang lebih lama ditutup pada sehari sebelum start_date riwayat berikutnya hanya jika masih terbuka/overlap. Gap yang memang ada tidak dihapus.
- Normalisasi timeline yang akan mengubah bulan payroll terkunci ditolak. Import per karyawan dibungkus transaksi sendiri sehingga kegagalan satu baris tidak membatalkan seluruh workbook.
- Form Contract aktif tidak boleh menimpa atribut historis (jabatan, level, gaji, BPJS, PTKP, tanggal, PIN/NIK). Perubahan resmi harus menjadi Contract Period baru.
- Ditambahkan change_type fingerprint_update. PIN/NIK fingerprint berubah melalui history baru dengan atribut pekerjaan dan payroll disalin dari history acuan.
- Setelah terminasi, hanya contract_renewal baru yang eksplisit yang dapat mengaktifkan kembali Employee dan Contract.
- Import tidak membuat history palsu saat tanggal kontrak kosong. Employee Master boleh masuk tanpa Contract History.
- Status Resign/PHK/Pensiun/End Contract/Nonaktif saat import harus memiliki tanggal keluar yang jelas. Untuk End_Contract, end_date kontrak terakhir dapat menjadi tanggal keluar. Tanpa tanggal, baris ditolak agar history terbuka tidak terus-menerus masuk eligibility payroll.
- Status Excel kosong/tidak dikenal tidak mengaktifkan kembali employee yang sebelumnya nonaktif.
- Attendance memakai batas akhir inklusif dan mempertimbangkan exit_date. Auto-binding PIN/NIK dilakukan secara aman dengan row lock, hanya untuk identifier yang masih kosong.
- Halaman Detail Riwayat Kontrak dibuat read-only sampai endpoint koreksi historis resmi tersedia.

CATATAN INTEGRASI PENTING
- File routes/web.php tidak disertakan pada sesi ini. Periksa route contracts.local.period.update. Controller yang dipaketkan belum memiliki method updateHistory(), sehingga halaman history sengaja read-only. Hapus/nonaktifkan route updateHistory yang tidak valid, atau kirim routes/web.php agar dapat diselaraskan.
- PayrollController tetap memakai ContractHistoryResolver::forPayrollPeriod(). Perubahan basis kompensasi di tengah bulan masih berstatus compensation_change dan diblokir karena aturan prorata belum ditetapkan. Paket ini tidak mengarang aturan prorata.
- Migration harus dijalankan hanya jika belum ada di project dan belum tercatat di tabel migrations. Jika migration dengan nama/tujuan sama sudah ada, gabungkan perubahan schema ke migration yang benar; jangan membuat duplikat.
- Sebelum deploy, backup database dan file asli. Jangan menjalankan migrate:fresh pada database payroll.

LANGKAH PASANG
1. Backup project dan database.
2. Salin file paket ke path Laravel yang sama, setelah membandingkan file tujuan dengan versi project saat ini.
3. Periksa migration fingerprint_name. Bila memang belum ada, jalankan php artisan migrate --pretend, lalu php artisan migrate.
4. Jalankan php artisan optimize:clear.
5. Jalankan pengujian manual di bawah sebelum dipakai payroll produksi.

UJI WAJIB
A. Import tanggal mulai saja -> end_date NULL dan history tetap eligible sesuai tanggal.
B. Import tanpa tanggal kontrak -> Employee Master dapat tersimpan tetapi tidak ada Contract History buatan.
C. Riwayat A terbuka, riwayat B mulai 15 Februari -> A berakhir 14 Februari.
D. A berakhir 31 Januari, B mulai 3 Februari -> gap 1-2 Februari tetap ada.
E. Normalisasi yang perlu mengubah bulan payroll terkunci -> row import gagal/rollback; tidak boleh tersimpan overlap.
F. Mengubah gaji/jabatan/level/PIN dari form Contract aktif -> ditolak; gunakan Contract Period baru.
G. Perubahan PIN/NIK dengan fingerprint_update -> membuat history baru dan atribut gaji/jabatan tetap sama.
H. Resign/PHK tanpa tanggal keluar -> row import ditolak.
I. Resign/PHK dengan tanggal keluar -> history terakhir mendapat exit_date; karyawan baru nonaktif setelah tanggal akhir inklusif berlalu.
J. Rehire dengan contract_renewal setelah history terminasi -> master aktif kembali saat history baru berlaku.
K. Scan tepat pada end_date atau exit_date -> diterima sebagai tanggal terakhir yang tercakup.
L. Nama fingerprint exact tetapi PIN/NIK tak berlaku pada tanggal scan -> boleh fallback hanya jika satu employee + satu history valid.
M. Dua karyawan dengan nama sama dan tidak ada identitas unik -> tidak boleh auto-match.

STATUS PENGUJIAN
Semua file PHP di paket lolos php -l menggunakan PHP 8.4.24 pada environment kerja.
Ini adalah pemeriksaan sintaks, bukan pengujian integrasi Laravel. Belum ada akses ke .env, vendor project,
atau database aktif pengguna, jadi migrasi, query database, route runtime, dan hasil payroll aktual belum
bisa dinyatakan lulus. Selesaikan uji manual/otomatis pada salinan database sebelum deployment produksi.
