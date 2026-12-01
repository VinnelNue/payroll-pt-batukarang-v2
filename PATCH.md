# Patch: Perbaikan Import Fingerprint Setelah Cut Off

Patch ini ditujukan untuk source yang diperiksa pada 30 November 2026:
- `app/Http/Controllers/PayrollController.php`
- `app/Imports/AttendanceImport.php`

`PayrollCalendarAttendanceImport.php` dan `resources/views/payrolls/local/create.blade.php` tidak perlu diubah untuk perbaikan inti ini.

## Kenapa perlu perbaikan

Form payroll mengirim nilai absensi yang tampil, termasuk nilai yang tidak diubah. Pada cabang periode terkunci, controller lama selalu menjalankan `updateOrCreate(... source = manual)`. Akibatnya dummy `H` bersumber `cutoff_auto` yang sekadar dikirim ulang sebagai `H` dapat berubah menjadi `manual`, lalu sengaja dilindungi oleh importer fingerprint.

Patch ini mempertahankan `source` saat status yang dikirim sama dengan status database. Jika HRD benar-benar mengganti status, sumber berubah menjadi `manual` sesuai perilaku lama.

Patch juga membuat jumlah dummy yang diganti terlihat pada notifikasi import dan menyegarkan snapshot gantungan payroll setelah import fingerprint, tanpa menghitung ulang gaji periode yang sudah terkunci.

---

## 1. PayrollController.php — lindungi source jika status tidak berubah

Di `store()`, pada blok `if ($existingPeriodLocked)`, cari query `$existingAttendance` yang sekarang berakhir dengan `->first();` lalu pemeriksaan maternity.

Ganti seluruh bagian dari query `$existingAttendance` sampai tepat sebelum `AttendanceRecord::updateOrCreate(...)` dengan blok di bawah ini. Pertahankan blok `updateOrCreate` setelahnya.

```php
// Ambil row aktual dan kunci row selama transaksi agar tidak dibaca
// sebagai status lama ketika ada proses import bersamaan.
$existingAttendance = AttendanceRecord::query()
    ->where('employee_id', $empId)
    ->whereDate('attendance_date', $dateString)
    ->lockForUpdate()
    ->first();

// Record maternity dimiliki scheduler CM dan tidak boleh disentuh form ini.
if (strtolower((string) ($existingAttendance?->source ?? '')) === 'maternity') {
    continue;
}

if ($normalizedStatus === 'HB') {
    AttendanceRecord::query()
        ->where('employee_id', $empId)
        ->where('attendance_date', $dateString)
        ->where(function ($query) {
            $query->whereNull('source')
                ->orWhere('source', '!=', 'maternity');
        })
        ->delete();

    continue;
}

if ($normalizedStatus === '') {
    AttendanceRecord::query()
        ->where('employee_id', $empId)
        ->where('attendance_date', $dateString)
        ->where(function ($query) {
            $query->whereNull('source')
                ->orWhere('source', '!=', 'maternity');
        })
        ->delete();

    continue;
}

// PENTING:
// Semua select tanggal tetap dikirim browser saat form disimpan.
// Jika status tidak berubah, jangan mengubah source.
// Contoh: cutoff_auto H yang terkirim kembali sebagai H harus tetap
// cutoff_auto agar import fingerprint berikutnya boleh menggantinya.
$currentStatus = strtoupper(trim((string) ($existingAttendance?->status ?? '')));

if ($existingAttendance && $currentStatus === $normalizedStatus) {
    continue;
}
```

Setelah blok ini, biarkan kode lama berikut tetap ada:

```php
AttendanceRecord::updateOrCreate(
    [
        'employee_id' => $empId,
        'attendance_date' => $dateString,
    ],
    [
        'status' => $normalizedStatus,
        'source' => 'manual',
    ]
);
```

Jangan menambahkan kondisi yang mengizinkan fingerprint menimpa `manual`, `manual_excel`, atau `maternity`. Source manual yang benar-benar diubah oleh HRD harus tetap diprioritaskan.

---

## 2. AttendanceImport.php — tambah ringkasan penggantian dan employee yang terdampak

Di awal `saveSummaryToDatabase()`, pada array `$summary`, tambahkan tiga nilai ini. Jangan menghapus counter yang sudah ada:

```php
'replaced_cutoff_auto' => 0,
'resolved_employee_ids_by_period' => [],
'skipped_next_period_locked' => 0,
```

Jadi array summary tetap memuat counter lama (`inserted`, `updated`, `unchanged`, `skipped_locked`, `skipped_manual`, `unmatched`, `raw_logs_processed`, `raw_logs_unmatched`, `auto_alpha`) ditambah tiga nilai di atas.

### 2A. Pakai lock periode untuk karyawan tanpa row payroll

Di bagian yang sekarang mengambil `$payrollRows` dan membuat `$payrollByEmployee`, setelah loop pengisian `$payrollByEmployee`, tambahkan:

```php
// Cut Off mengunci seluruh periode, termasuk karyawan eligible yang belum
// memiliki row payroll tetapi memiliki dummy attendance cutoff_auto.
$periodLockRow = Payroll::query()
    ->where('period_month', $targetPeriod)
    ->where('is_locked', true)
    ->orderByDesc('id_payroll')
    ->first(['cutoff_day']);

$periodIsLocked = $periodLockRow !== null;
$periodCutoffDay = max(
    1,
    min(31, (int) ($periodLockRow?->cutoff_day ?? 26))
);

$nextPeriod = $periodStart->copy()->addMonth()->format('Y-m');
$nextPeriodIsLocked = Payroll::query()
    ->where('period_month', $nextPeriod)
    ->where('is_locked', true)
    ->exists();
```

### 2B. Ganti bagian pemeriksaan lock dan penggantian source di loop `$resolvedRows`

Di dalam `foreach ($resolvedRows as $row)`, ganti mulai dari:

```php
$payroll = $payrollByEmployee[$employeeId] ?? null;
```

sampai tepat sebelum `$upserts[] = [` dengan blok berikut:

```php
$payroll = $payrollByEmployee[$employeeId] ?? null;

// Jika employee tidak memiliki row payroll, gunakan lock dan cutoff
// periode yang sama dengan payroll yang sudah di-Close.
$isLocked = (bool) ($payroll?->is_locked ?? $periodIsLocked);
$cutoffDay = max(
    1,
    min(31, (int) ($payroll?->cutoff_day ?? $periodCutoffDay))
);

if ($isLocked && $row['day'] < $cutoffDay) {
    $summary['skipped_locked']++;
    continue;
}

// Mengikuti aturan halaman payroll: setelah periode berikutnya di-lock,
// attendance gantungan periode ini tidak boleh diubah lagi.
if ($isLocked && $nextPeriodIsLocked && $row['day'] >= $cutoffDay) {
    $summary['skipped_next_period_locked']++;
    continue;
}

$key = $employeeId . '|' . $row['attendance_date'];
$existing = $existingRecords->get($key);
$existingSource = strtolower(trim((string) ($existing?->source ?? '')));

// Manual dan maternity tetap mempunyai prioritas atas fingerprint.
if ($existing && in_array($existingSource, self::MANUAL_SOURCES, true)) {
    $summary['skipped_manual']++;
    continue;
}

$status = strtoupper(trim((string) $row['status']));
$currentStatus = strtoupper(trim((string) ($existing?->status ?? '')));

if ($status === 'A') {
    $summary['auto_alpha']++;
}

// Dummy Cut Off dibuat selalu dengan status H.
// Scan aktual H harus tetap mengubah source menjadi fingerprint walau
// teks statusnya sama. Status A otomatis berbeda dari dummy H dan juga
// masuk ke proses update.
$replacesCutoffAuto = $existing && $existingSource === 'cutoff_auto';
$replacesCutoffAutoWithPunch = $replacesCutoffAuto && $status === 'H';

if ($existing && $currentStatus === $status && !$replacesCutoffAutoWithPunch) {
    $summary['unchanged']++;
    continue;
}

if ($existing) {
    $summary['updated']++;

    if ($replacesCutoffAuto) {
        $summary['replaced_cutoff_auto']++;
    }
} else {
    $summary['inserted']++;
}
```

Setelah blok tersebut, pertahankan array `$upserts[]` yang sudah ada dan tetap menggunakan:

```php
'source' => 'fingerprint',
```

### 2C. Catat employee yang berhasil dipetakan untuk periode import

Di dalam loop periode, tepat setelah `DB::transaction(function () use ($upserts, $resolvedRawLogs, $historyUpdates): void { ... });`, tambahkan:

```php
// Employee yang berhasil dipetakan ke fingerprint/Contract History
// untuk periode ini dipakai untuk menyegarkan snapshot gantungan.
// Ini juga memperbaiki snapshot lama ketika file di-import ulang
// tetapi status attendance sudah lebih dulu menjadi fingerprint.
foreach ($resolvedEmployeeIds as $resolvedEmployeeId) {
    $summary['resolved_employee_ids_by_period'][$targetPeriod][
        (int) $resolvedEmployeeId
    ] = true;
}
```

Di akhir method, tepat sebelum `Log::info('Import fingerprint selesai.', $summary);`, tambahkan normalisasi:

```php
foreach ($summary['resolved_employee_ids_by_period'] as $affectedPeriod => $employeeMap) {
    $summary['resolved_employee_ids_by_period'][$affectedPeriod] = array_values(
        array_map('intval', array_keys($employeeMap))
    );
}
```

---

## 3. PayrollController.php — tambahkan helper penyegaran snapshot

Tambahkan method private berikut di dalam class `PayrollController`, misalnya tepat sebelum komentar `// IMPORT ABSENSI`.

```php
/**
 * Refresh snapshot attendance/gantungan untuk employee yang attendance-nya
 * berubah karena import fingerprint pada periode yang sudah locked.
 *
 * Tidak menghitung ulang basic salary, allowance, gross salary, net salary,
 * PPh21, BPJS, atau komponen payroll lainnya.
 */
private function refreshLockedPayrollAttendanceSnapshots(
    string $period,
    array $employeeIds
): int {
    $employeeIds = collect($employeeIds)
        ->map(static fn ($id): int => (int) $id)
        ->filter(static fn (int $id): bool => $id > 0)
        ->unique()
        ->values()
        ->all();

    if ($employeeIds === []) {
        return 0;
    }

    $cutoffDay = $this->getPeriodCutoffDay($period);
    $holidayMap = $this->getHolidayMap($period);
    $standardWorkDays = $this->periodStandardWorkDays($period);

    return DB::transaction(function () use (
        $period,
        $employeeIds,
        $cutoffDay,
        $holidayMap,
        $standardWorkDays
    ): int {
        $payrolls = Payroll::query()
            ->where('period_month', $period)
            ->where('is_locked', true)
            ->whereIn('employee_id', $employeeIds)
            ->orderBy('id_payroll')
            ->lockForUpdate()
            ->get()
            ->unique('employee_id');

        foreach ($payrolls as $payroll) {
            $employeeId = (int) $payroll->employee_id;

            $attendanceRecords = $this->loadAttendanceRecords(
                $employeeId,
                $period
            );

            $dailyAttendance = $this->buildEffectiveDailyAttendance(
                $attendanceRecords,
                $period,
                $holidayMap
            );

            $attendanceSummary = $this->summarizeAttendance(
                $dailyAttendance,
                $period,
                $cutoffDay
            );

            $gantunganDays = $this->calculateCurrentGantungan(
                $attendanceRecords,
                $cutoffDay
            );

            $basicSalary = (float) ($payroll->basic_salary ?? 0);
            $allowance = (float) ($payroll->allowance ?? 0);

            $payrollStandardWorkDays = in_array(
                (int) ($payroll->standard_work_days ?? 0),
                [26, 27],
                true
            )
                ? (float) $payroll->standard_work_days
                : $standardWorkDays;

            $gantunganDeduction = $payrollStandardWorkDays > 0
                ? (($basicSalary + $allowance) / $payrollStandardWorkDays) * $gantunganDays
                : 0.0;

            // Hanya field snapshot/rekap attendance yang diperbarui.
            // Nilai salary dan status lock tidak disentuh.
            $payroll->update([
                'standard_work_days' => $payrollStandardWorkDays,
                'daily_attendance' => $dailyAttendance,
                'work_days' => $attendanceSummary['total_days'],
                'paid_days' => $attendanceSummary['paid_days'],
                'unpaid_days' => $attendanceSummary['unpaid_days'],
                'gantungan_days' => round($gantunganDays, 1),
                'gantungan_deduction' => round($gantunganDeduction, 2),
            ]);
        }

        return $payrolls->count();
    });
}
```

---

## 4. PayrollController.php — panggil refresh setelah fingerprint import

### 4A. Jalur ZIP

Cari:

```php
$fingerprintSummary = AttendanceImport::saveSummaryToDatabase($period);
```

Di cabang ZIP, ganti satu baris tersebut dengan:

```php
[$fingerprintSummary, $snapshotRefreshed] = DB::transaction(function () use ($period): array {
    $summary = AttendanceImport::saveSummaryToDatabase($period);

    $affectedEmployeeIds = $summary['resolved_employee_ids_by_period'][$period] ?? [];

    $refreshed = $this->refreshLockedPayrollAttendanceSnapshots(
        $period,
        $affectedEmployeeIds
    );

    return [$summary, $refreshed];
});
```

Lalu ganti pesan sukses ZIP yang lama dengan:

```php
return redirect()
    ->back()
    ->with(
        'success',
        'File ZIP Absensi (' . count($extractedFiles) . ' file) berhasil diproses. '
        . 'Scan mentah: ' . ($fingerprintSummary['raw_logs_processed'] ?? 0) . '; '
        . 'dummy Cut Off diganti: ' . ($fingerprintSummary['replaced_cutoff_auto'] ?? 0) . '; '
        . 'record diperbarui: ' . ($fingerprintSummary['updated'] ?? 0) . '; '
        . 'record baru: ' . ($fingerprintSummary['inserted'] ?? 0) . '; '
        . 'dilewati karena manual: ' . ($fingerprintSummary['skipped_manual'] ?? 0) . '; '
        . 'dilewati karena periode berikutnya terkunci: ' . ($fingerprintSummary['skipped_next_period_locked'] ?? 0) . '; '
        . 'snapshot payroll disegarkan: ' . $snapshotRefreshed . '; '
        . 'scan tidak cocok: ' . ($fingerprintSummary['raw_logs_unmatched'] ?? 0) . '.'
    );
```

### 4B. Jalur file tunggal XLS/XLSX/CSV

Cari pemanggilan kedua:

```php
$fingerprintSummary = AttendanceImport::saveSummaryToDatabase($period);
```

Di cabang fingerprint file tunggal, ganti dengan blok `DB::transaction()` yang sama seperti bagian ZIP di atas.

Lalu ganti pesan sukses file tunggal dengan:

```php
return redirect()
    ->back()
    ->with(
        'success',
        'File absensi fingerprint berhasil diimpor. '
        . 'Scan mentah: ' . ($fingerprintSummary['raw_logs_processed'] ?? 0) . '; '
        . 'dummy Cut Off diganti: ' . ($fingerprintSummary['replaced_cutoff_auto'] ?? 0) . '; '
        . 'record diperbarui: ' . ($fingerprintSummary['updated'] ?? 0) . '; '
        . 'record baru: ' . ($fingerprintSummary['inserted'] ?? 0) . '; '
        . 'dilewati karena manual: ' . ($fingerprintSummary['skipped_manual'] ?? 0) . '; '
        . 'dilewati karena periode berikutnya terkunci: ' . ($fingerprintSummary['skipped_next_period_locked'] ?? 0) . '; '
        . 'snapshot payroll disegarkan: ' . $snapshotRefreshed . '; '
        . 'scan tidak cocok: ' . ($fingerprintSummary['raw_logs_unmatched'] ?? 0) . '.'
    );
```

---

## 5. Yang tidak perlu diubah

- `PayrollCalendarAttendanceImport.php`: tetap memprioritaskan data manual dari workbook kalender.
- `create.blade.php`: seluruh select tanggal tetap boleh mengirim nilai; controller sekarang tidak akan mengubah `source` jika statusnya sama.
- `MANUAL_SOURCES` pada `AttendanceImport.php`: jangan menghapus `manual`, `manual_excel`, atau `maternity` dari daftar perlindungan.
- Bagian importer yang memperlakukan `cutoff_auto + status H` sebagai penggantian khusus: pertahankan. Ini diperlukan agar scan hadir `H` dapat mengganti source meskipun statusnya sama.

## 6. Wajib periksa unique index database

Importer memakai `upsert()` dengan key `employee_id + attendance_date`. Pada MySQL/MariaDB, pastikan tabel mempunyai unique index gabungan untuk dua kolom ini.

Jalankan:

```sql
SHOW INDEX FROM attendance_records;

SELECT
    employee_id,
    attendance_date,
    COUNT(*) AS total
FROM attendance_records
GROUP BY employee_id, attendance_date
HAVING COUNT(*) > 1;
```

Jangan menambah unique index sebelum query kedua menghasilkan 0 baris. Jika sudah ada duplikasi, tentukan row yang benar terlebih dahulu. Jangan menghapus data otomatis.

Jika tidak ada duplikasi dan belum ada unique index gabungan, baru buat migration unique index. Nama index harus dipastikan belum dipakai.

## 7. Verifikasi setelah patch

1. Backup database.
2. Pastikan satu record dummy punya `source = cutoff_auto`.
3. Simpan halaman payroll tanpa mengubah status tanggal dummy. Pastikan source tetap `cutoff_auto`.
4. Import file fingerprint yang memuat tanggal tersebut.
5. Periksa record yang sama: source harus berubah menjadi `fingerprint`; status `H` jika ada scan valid, atau `A` untuk hari kerja lampau tanpa scan dalam rentang file yang diproses.
6. Import ulang file yang sama. Record harus idempotent: tidak membuat duplikat dan tidak menaikkan jumlah update dummy lagi selain kondisi yang memang berubah.
7. Pastikan payroll tetap `is_locked = 1`, `status`, `basic_salary`, `allowance`, `gross_salary`, dan `net_salary` tidak berubah. Yang boleh berubah hanya snapshot attendance/gantungan yang disebutkan di helper.

### Penting untuk data lama

Patch ini mencegah source dummy berubah menjadi `manual` saat form hanya disimpan ulang. Namun, record yang telanjur memiliki `source = manual` akibat penyimpanan sebelumnya tidak otomatis dibuka untuk fingerprint. Source `manual` juga bisa berarti koreksi HRD yang benar-benar disengaja. Periksa record tersebut dan cocokkan dengan `FingerprintLog` sebelum melakukan koreksi data historis.

## 8. Catatan hasil pemeriksaan file XLS contoh

File `260826.xls` berhasil dibaca saat audit. Sheet bernama `260826.xls`, dengan header `PIN`, `NIK`, `Nama Karyawan`, `Tanggal`, `Jam`, `SN Mesin`, `Nama Mesin`, `Verifikasi`, `Mode`, `Mode Update`, `Cabang`, `Departemen`, `Jabatan`. Ini sesuai dengan nama kolom yang dibaca `AttendanceImport` (`pin`, `nik`, `namakaryawan`, `tanggal`, `jam`).

File berisi 972 baris, 471 PIN/NIK unik, dan hanya tanggal 26 Agustus 2026 (633 baris bertanggal `26/08/2026`, 339 baris `26-08-2026`). Kedua format tanggal didukung parser. Karena file hanya memuat tanggal 26, file tersebut tidak mungkin meng-update tanggal 27–31; upload file harian untuk tanggal-tanggal itu atau ZIP yang berisi rentang tanggal yang diperlukan.
