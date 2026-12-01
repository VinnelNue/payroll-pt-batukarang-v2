<?php

namespace App\Imports;

use App\Models\AttendanceRecord;
use App\Models\ContractHistoryLocal;
use App\Models\Employee;
use App\Models\FingerprintLog;
use App\Models\FingerprintNameMapping;
use App\Models\Holiday;
use App\Models\Payroll;
use App\Support\ContractHistoryResolver;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Concerns\ToCollection;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class AttendanceImport implements ToCollection, WithHeadingRow

{

    protected string $period;

    protected ?string $sourceFile;

    /**

     * Satu proses import dapat membaca beberapa file (misalnya ZIP).

     * Buffer diproses sekaligus agar query database tidak dilakukan

     * berulang kali untuk setiap baris/tanggal.

     */

    protected static array $globalAttendanceBuffer = [];

    private const MANUAL_SOURCES = [

        'manual',

        'manual_excel',

        'maternity',

    ];

    public function __construct($period, ?string $sourceFile = null)

    {

        $this->period = $period ?? date('Y-m');

        $this->sourceFile = $sourceFile;

    }

    public static function resetBuffer(): void

    {

        self::$globalAttendanceBuffer = [];

    }

    public function collection(Collection $rows): void

    {

        foreach ($rows as $index => $row) {

            try {

                $cleanRow = [];

                foreach ($row as $key => $value) {

                    $cleanKey = strtolower(trim(preg_replace(

                        '/[^a-zA-Z0-9_]/',

                        '',

                        (string) $key

                    )));

                    $cleanRow[$cleanKey] = is_string($value)

                        ? trim($value)

                        : $value;

                }

                $pin = trim((string) ($cleanRow['pin'] ?? ''));

                $nik = strtoupper(trim((string) ($cleanRow['nik'] ?? '')));

                $name = trim((string) (

                    $cleanRow['namakaryawan']

                    ?? $cleanRow['nama_karyawan']

                    ?? $cleanRow['nama']

                    ?? ''

                ));

                $rawDate = $cleanRow['tanggal'] ?? $cleanRow['date'] ?? null;

                $rawTime = $cleanRow['jam'] ?? $cleanRow['time'] ?? $cleanRow['waktu'] ?? null;

                if ((($nik === '') && ($pin === '') && ($name === '')) || $rawDate === null || $rawDate === '') {

                    continue;

                }

                $date = $this->parseAttendanceDate($rawDate);

                if (!$date) {

                    continue;

                }

                $targetPeriod = $date->format('Y-m');

                $dateString = $date->format('Y-m-d');

                $normalizedName = self::normalizeFingerprintName($name);

                // Nama menjadi bagian identitas grup ketika PIN/NIK kosong.
                // Ini mencegah semua baris tanpa ID bergabung ke satu grup kosong.
                $mapKey = implode('|', [
                    $targetPeriod,
                    $nik,
                    $pin,
                    $normalizedName,
                ]);

                self::$globalAttendanceBuffer[$targetPeriod] ??= [];

                self::$globalAttendanceBuffer[$targetPeriod][$mapKey] ??= [

                    'period' => $targetPeriod,

                    'nik_mesin' => $nik,

                    'pin_mesin' => $pin,

                    'nama_karyawan' => $name,

                    'daily' => [],

                    'logs' => [],

                ];

                // Satu tanggal dianggap hadir hanya jika benar-benar ada jam scan valid.
                // Jika beberapa baris untuk tanggal yang sama, satu scan valid tetap menang.
                $scanAt = $this->parseAttendanceTimestamp($rawDate, $rawTime);

                if ($scanAt) {
                    self::$globalAttendanceBuffer[$targetPeriod][$mapKey]['daily'][$dateString] = 'H';

                    self::$globalAttendanceBuffer[$targetPeriod][$mapKey]['logs'][] = [
                        'attendance_date' => $dateString,
                        'pin_mesin' => $pin,
                        'nik_mesin' => $nik,
                        'fingerprint_name' => $name,
                        'scan_at' => $scanAt->format('Y-m-d H:i:s'),
                        'device_sn' => $this->nullableString($cleanRow['sn_mesin'] ?? $cleanRow['snmesin'] ?? null, 100),
                        'device_name' => $this->nullableString($cleanRow['nama_mesin'] ?? $cleanRow['namamesin'] ?? null, 150),
                        'verification' => $this->nullableString($cleanRow['verifikasi'] ?? $cleanRow['verification'] ?? null, 50),
                        'mode' => $this->nullableString($cleanRow['mode'] ?? null, 80),
                        'mode_update' => $this->nullableString($cleanRow['mode_update'] ?? $cleanRow['modeupdate'] ?? null, 80),
                        'branch' => $this->nullableString($cleanRow['cabang'] ?? $cleanRow['branch'] ?? null, 100),
                        'department' => $this->nullableString($cleanRow['departemen'] ?? $cleanRow['department'] ?? null, 100),
                        'job_position' => $this->nullableString($cleanRow['jabatan'] ?? $cleanRow['job_title'] ?? null, 100),
                        'source_file' => $this->nullableString($this->sourceFile, 255),
                    ];
                } elseif (!isset(self::$globalAttendanceBuffer[$targetPeriod][$mapKey]['daily'][$dateString])) {
                    // Baris tanggal ada, tetapi tidak mempunyai jam scan valid.
                    self::$globalAttendanceBuffer[$targetPeriod][$mapKey]['daily'][$dateString] = 'A';
                }

            } catch (Throwable $exception) {

                Log::warning('Baris fingerprint gagal dibaca.', [

                    'row_index' => $index,

                    'error' => $exception->getMessage(),

                ]);

            }

        }

    }

    private function nullableString(mixed $value, int $maxLength): ?string

    {

        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $maxLength);

    }

    private function parseAttendanceTimestamp(mixed $rawDate, mixed $rawTime): ?Carbon

    {

        $date = $this->parseAttendanceDate($rawDate);

        if (!$date || $rawTime === null) {

            return null;

        }

        try {

            if ($rawTime instanceof \DateTimeInterface) {

                return $date->copy()->setTime(

                    (int) $rawTime->format('H'),

                    (int) $rawTime->format('i'),

                    (int) $rawTime->format('s')

                );

            }

            if (is_numeric($rawTime)) {

                $numericTime = (float) $rawTime;

                $excelDateTime = ExcelDate::excelToDateTimeObject($numericTime);

                return $date->copy()->setTime(

                    (int) $excelDateTime->format('H'),

                    (int) $excelDateTime->format('i'),

                    (int) $excelDateTime->format('s')

                );

            }

            $timeString = trim((string) $rawTime);

            if ($timeString === '') {

                return null;

            }

            if (preg_match('/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $timeString, $matches)) {

                $hour = (int) $matches[1];

                $minute = (int) $matches[2];

                $second = (int) ($matches[3] ?? 0);

                if ($hour > 23 || $minute > 59 || $second > 59) {

                    return null;

                }

                return $date->copy()->setTime($hour, $minute, $second);

            }

            // Fallback untuk format waktu teks yang tidak standar (mis. 7:10 PM).

            $parsed = Carbon::parse($timeString);

            return $date->copy()->setTime(

                (int) $parsed->format('H'),

                (int) $parsed->format('i'),

                (int) $parsed->format('s')

            );

        } catch (Throwable) {

            return null;

        }

    }

    private function parseAttendanceDate(mixed $rawDate): ?Carbon

    {

        try {

            if (is_numeric($rawDate)) {

                return Carbon::instance(

                    ExcelDate::excelToDateTimeObject((float) $rawDate)

                )->startOfDay();

            }

            $dateString = str_replace(['/', '.'], '-', trim((string) $rawDate));

            if (preg_match('/^\d{1,2}-\d{1,2}-\d{4}$/', $dateString)) {

                return Carbon::createFromFormat('!d-m-Y', $dateString);

            }

            return Carbon::parse($dateString)->startOfDay();

        } catch (Throwable) {

            return null;

        }

    }

    /**

     * Resolves fingerprint identities, lock data and existing attendance in

     * batches, then writes raw punch events and attendance_records using chunked upserts.

     */

    public static function saveSummaryToDatabase($defaultPeriod): array

    {

        $summary = [

            'inserted' => 0,

            'updated' => 0,

            'unchanged' => 0,

            'skipped_locked' => 0,

            'skipped_manual' => 0,

            'unmatched' => 0,

            'raw_logs_processed' => 0,

            'raw_logs_unmatched' => 0,
            'raw_logs_matched_by_name' => 0,
            'raw_logs_name_ambiguous' => 0,
            'raw_logs_name_not_found' => 0,
            'raw_logs_name_no_valid_contract' => 0,
            'auto_alpha' => 0,
            'replaced_cutoff_auto' => 0,
            'resolved_employee_ids_by_period' => [],
            'skipped_next_period_locked' => 0,

        ];

        if (empty(self::$globalAttendanceBuffer)) {

            return $summary;

        }

        try {

            foreach (self::$globalAttendanceBuffer as $periodKey => $employeesData) {

                $targetPeriod = $periodKey ?: $defaultPeriod;

                $periodStart = Carbon::createFromFormat('!Y-m-d', $targetPeriod . '-01');

                $periodEnd = $periodStart->copy()->endOfMonth();

                $periodStartString = $periodStart->toDateString();

                $periodEndString = $periodEnd->toDateString();

                $niks = [];

                $pins = [];

                $names = [];

                foreach ($employeesData as $data) {

                    $nik = trim((string) ($data['nik_mesin'] ?? ''));

                    $pin = trim((string) ($data['pin_mesin'] ?? ''));

                    $name = trim((string) ($data['nama_karyawan'] ?? ''));

                    if ($nik !== '') {

                        $niks[$nik] = $nik;

                    }

                    if ($pin !== '') {

                        $pins[$pin] = $pin;

                    }

                    if ($name !== '') {

                        $names[mb_strtolower($name)] = $name;

                    }

                }

                // Satu query untuk seluruh candidate contract history periode ini.

                $historyQuery = ContractHistoryLocal::query()

                    ->with('contract.employee')

                    ->where(function ($query) use ($niks, $pins): void {

                        if ($niks !== []) {

                            $query->whereIn('nik_fingerprint', array_values($niks));

                        }

                        if ($pins !== []) {

                            if ($niks !== []) {

                                $query->orWhereIn('fingerprint_pin', array_values($pins));

                            } else {

                                $query->whereIn('fingerprint_pin', array_values($pins));

                            }

                        }

                    })

                    ->orderByDesc('start_date');

                $identityHistories = ($niks !== [] || $pins !== [])

                    ? $historyQuery->get()

                    : collect();

                $historiesByNik = [];

                $historiesByPin = [];

                foreach ($identityHistories as $history) {

                    $historyNik = trim((string) ($history->nik_fingerprint ?? ''));

                    $historyPin = trim((string) ($history->fingerprint_pin ?? ''));

                    if ($historyNik !== '') {

                        $historiesByNik[$historyNik][$history->id_contract_history] = $history;

                    }

                    if ($historyPin !== '') {

                        $historiesByPin[$historyPin][$history->id_contract_history] = $history;

                    }

                }

                // Nama sumber dapat dipetakan ke karyawan melalui alias yang dikonfirmasi.
                // Jika belum ada alias, nama master karyawan hanya dicocokkan secara exact
                // setelah normalisasi ringan (huruf besar/kecil, tanda baca, spasi).
                $normalizedNames = array_values(array_unique(array_filter(array_map(
                    static fn (string $name): string => self::normalizeFingerprintName($name),
                    array_values($names)
                ))));

                $nameMappingsByName = $normalizedNames === []
                    ? collect()
                    : FingerprintNameMapping::query()
                        ->with('employee.contract.histories')
                        ->whereIn('normalized_name', $normalizedNames)
                        ->get()
                        ->groupBy('normalized_name');

                // Master employee biasanya jauh lebih kecil daripada log fingerprint.
                // Load sekali agar normalisasi nama dilakukan konsisten di PHP.
                $employeesByNormalizedName = $normalizedNames === []
                    ? collect()
                    : Employee::query()
                        ->with('contract.histories')
                        ->get()
                        ->groupBy(static fn (Employee $employee): string => self::normalizeFingerprintName(
                            (string) $employee->full_name
                        ));

                $resolvedRows = [];

                // Union tanggal yang benar-benar ada di file import (termasuk ZIP).
                // Jangan menganggap tanggal lain dalam bulan ini sudah di-import.
                $importedDateSet = [];

                $resolvedRawLogs = [];

                $resolvedEmployeeIds = [];

                $historyUpdates = [];


                foreach ($employeesData as $data) {

                    $nik = trim((string) ($data['nik_mesin'] ?? ''));

                    $pin = trim((string) ($data['pin_mesin'] ?? ''));

                    $name = trim((string) ($data['nama_karyawan'] ?? ''));

                    $normalizedName = self::normalizeFingerprintName($name);

                    $candidateHistories = [];

                    if ($nik !== '' && !empty($historiesByNik[$nik])) {
                        $candidateHistories += $historiesByNik[$nik];
                    }

                    if ($pin !== '' && !empty($historiesByPin[$pin])) {
                        $candidateHistories += $historiesByPin[$pin];
                    }

                    $groupMatched = false;

                    foreach (($data['daily'] ?? []) as $dateString => $status) {

                        if (!is_string($dateString) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateString)) {

                            continue;

                        }

                        if (substr($dateString, 0, 7) !== $targetPeriod) {

                            continue;

                        }

                        $importedDateSet[$dateString] = true;

                        // Prioritas pertama: PIN/NIK hanya sah jika tepat satu history
                        // mencakup tanggal scan. End date bersifat inclusive melalui resolver.
                        $identityMatches = ContractHistoryResolver::matchingDate(
                            array_values($candidateHistories),
                            $dateString
                        );

                        $history = $identityMatches->count() === 1
                            ? $identityMatches->first()
                            : null;
                        $employee = $history?->contract?->employee;
                        $resolutionMethod = $employee ? 'identity' : null;
                        $nameResolutionStatus = null;

                        // Jika identitas tidak tersedia, tidak dikenal, atau tidak berlaku
                        // pada tanggal scan, coba alias nama / nama master yang exact.
                        if (!$history || !$employee) {
                            [$nameEmployee, $nameHistory, $nameResolutionStatus] = self::resolveByFingerprintName(
                                $name,
                                $dateString,
                                $nameMappingsByName,
                                $employeesByNormalizedName
                            );

                            if ($nameEmployee && $nameHistory) {
                                $employee = $nameEmployee;
                                $history = $nameHistory;
                                $resolutionMethod = 'name';
                            }
                        }

                        $employeeIdForLog = $employee ? (int) $employee->id_employee : null;

                        $historyIdForLog = $history ? (int) $history->id_contract_history : null;

                        foreach (($data['logs'] ?? []) as $rawLog) {

                            if (($rawLog['attendance_date'] ?? null) !== $dateString) {

                                continue;

                            }

                            $resolvedRawLogs[] = self::prepareRawLogRow(

                                $rawLog,

                                $employeeIdForLog,

                                $historyIdForLog

                            );

                            $summary['raw_logs_processed']++;

                            if (!$employeeIdForLog) {
                                $summary['raw_logs_unmatched']++;

                                if ($nameResolutionStatus === 'ambiguous') {
                                    $summary['raw_logs_name_ambiguous']++;
                                } elseif ($nameResolutionStatus === 'no_valid_contract') {
                                    $summary['raw_logs_name_no_valid_contract']++;
                                } elseif ($nameResolutionStatus === 'not_found') {
                                    $summary['raw_logs_name_not_found']++;
                                }
                            } elseif ($resolutionMethod === 'name') {
                                $summary['raw_logs_matched_by_name']++;
                            }

                        }

                        if (!$history || !$employee) {

                            continue;

                        }

                        $groupMatched = true;

                        $employeeId = (int) $employee->id_employee;

                        $resolvedEmployeeIds[$employeeId] = $employeeId;

                        // Auto-bind identifier tetap dipertahankan, tetapi hanya satu kali per history.

                        $historyId = (int) $history->id_contract_history;

                        $historyUpdates[$historyId] ??= [

                            'model' => $history,

                            'changes' => [],

                        ];

                        $identityCanBeBound = $resolutionMethod === 'identity'
                            || ($candidateHistories === [] && $resolutionMethod === 'name');

                        if ($identityCanBeBound && $nik !== '' && empty($history->nik_fingerprint)) {
                            $historyUpdates[$historyId]['changes']['nik_fingerprint'] = $nik;
                            $history->nik_fingerprint = $nik;
                        }

                        if ($identityCanBeBound && $pin !== '' && empty($history->fingerprint_pin)) {
                            $historyUpdates[$historyId]['changes']['fingerprint_pin'] = $pin;
                            $history->fingerprint_pin = $pin;
                        }

                        $resolvedRows[] = [

                            'employee_id' => $employeeId,

                            'attendance_date' => $dateString,

                            'status' => $status ?: 'H',

                            'day' => (int) substr($dateString, 8, 2),

                        ];

                    }

                    if (!$groupMatched) {

                        $summary['unmatched']++;

                        Log::warning('Karyawan fingerprint / contract history tidak ditemukan untuk periode absensi.', [

                            'nik' => $nik,

                            'pin' => $pin,

                            'nama' => $name,

                            'period' => $targetPeriod,

                        ]);

                    }

                }

                // Tambahkan roster karyawan yang memiliki identitas fingerprint
                // tersimpan pada Contract History yang mencakup periode ini.
                // Ini juga menangkap karyawan yang tidak menghasilkan satu pun scan.
                $periodFingerprintHistories = ContractHistoryLocal::query()
                    ->with('contract.employee')
                    ->where('start_date', '<=', $periodEndString)
                    ->where(function ($query) use ($periodStartString): void {
                        $query->whereNull('end_date')
                            ->orWhere('end_date', '>=', $periodStartString);
                    })
                    ->where(function ($query) use ($periodStartString): void {
                        $query->whereNull('exit_date')
                            ->orWhere('exit_date', '>=', $periodStartString);
                    })
                    ->where(function ($query): void {
                        $query->where(function ($identityQuery): void {
                            $identityQuery->whereNotNull('nik_fingerprint')
                                ->where('nik_fingerprint', '<>', '');
                        })->orWhere(function ($identityQuery): void {
                            $identityQuery->whereNotNull('fingerprint_pin')
                                ->where('fingerprint_pin', '<>', '');
                        });
                    })
                    ->get();

                foreach ($periodFingerprintHistories as $periodHistory) {
                    $periodEmployeeId = (int) ($periodHistory->contract?->employee?->id_employee ?? 0);
                    if ($periodEmployeeId > 0) {
                        $resolvedEmployeeIds[$periodEmployeeId] = $periodEmployeeId;
                    }
                }

                // Lengkapi kalender bulanan. Hari kerja dalam masa kontrak tanpa
                // punch fingerprint menjadi Alpha (A); manual entries tetap menang.
                // Minggu/libur, contract gap/overlap, dan tanggal di luar kontrak dikecualikan.
                if ($resolvedEmployeeIds !== []) {
                    $resolvedEmployees = Employee::query()
                        ->with('contract.histories')
                        ->whereIn('id_employee', array_values($resolvedEmployeeIds))
                        ->get()
                        ->keyBy('id_employee');

                    $holidayDates = Holiday::query()
                        ->where('is_active', true)
                        ->whereBetween('holiday_date', [$periodStartString, $periodEndString])
                        ->pluck('holiday_date')
                        ->map(static fn ($date): string => Carbon::parse($date)->format('Y-m-d'))
                        ->flip()
                        ->all();

                    // Gabungkan punch dari file ini dan raw log yang sudah tersimpan.
                    // Re-import tidak boleh mengubah tanggal yang sudah memiliki scan menjadi A.
                    $punchDates = [];
                    foreach ($resolvedRawLogs as $rawLog) {
                        $rawEmployeeId = (int) ($rawLog['employee_id'] ?? 0);
                        $rawScanAt = $rawLog['scan_at'] ?? null;
                        if ($rawEmployeeId > 0 && $rawScanAt) {
                            $rawDate = Carbon::parse($rawScanAt)->format('Y-m-d');
                            $punchDates[$rawEmployeeId . '|' . $rawDate] = true;
                        }
                    }

                    // Import hanya boleh memakai raw log lama yang masih berada di
                    // rentang tanggal upload saat ini. Raw log di luar rentang ZIP
                    // tidak boleh membuat attendance_records ikut terbentuk.
                    $importedDates = array_keys($importedDateSet);
                    sort($importedDates);

                    $existingPunchLogs = collect();
                    $importStart = null;
                    $importEnd = null;

                    if ($importedDates !== []) {
                        $importStart = Carbon::createFromFormat('!Y-m-d', $importedDates[0]);
                        $importEnd = Carbon::createFromFormat('!Y-m-d', $importedDates[count($importedDates) - 1]);

                        $existingPunchLogs = FingerprintLog::query()
                            ->whereIn('employee_id', array_values($resolvedEmployeeIds))
                            ->whereBetween('scan_at', [
                                $importStart->toDateString() . ' 00:00:00',
                                $importEnd->toDateString() . ' 23:59:59',
                            ])
                            ->get(['employee_id', 'scan_at']);
                    }

                    foreach ($existingPunchLogs as $existingPunch) {
                        $rawEmployeeId = (int) $existingPunch->employee_id;
                        $rawDate = Carbon::parse($existingPunch->scan_at)->format('Y-m-d');
                        $punchDates[$rawEmployeeId . '|' . $rawDate] = true;
                    }

                    // Bangun status untuk seluruh hari di antara tanggal paling awal
                    // dan paling akhir yang ditemukan di file/ZIP. Ini memungkinkan
                    // Alpha untuk hari kerja tanpa scan DI DALAM rentang import,
                    // tetapi tidak pernah menyentuh tanggal setelah rentang upload.
                    $resolvedRows = [];

                    if ($importStart && $importEnd) {
                        foreach ($resolvedEmployees as $employee) {
                            $employeeId = (int) $employee->id_employee;
                            $histories = $employee->contract?->histories ?? collect();

                            for ($date = $importStart->copy(); $date->lte($importEnd); $date->addDay()) {
                                $dateString = $date->format('Y-m-d');

                                if (ContractHistoryResolver::statusOnDate($histories, $date) !== 'covered') {
                                    continue;
                                }

                                $hasPunch = isset($punchDates[$employeeId . '|' . $dateString]);
                                $isNonWorkingDate = $date->isSunday() || isset($holidayDates[$dateString]);

                                // Sunday/holiday boleh H bila ada scan nyata, tetapi tidak dibuat A.
                                if ($isNonWorkingDate && !$hasPunch) {
                                    continue;
                                }

                                // Hari ini dan tanggal masa depan belum boleh otomatis dianggap Alpha.
                                if (!$hasPunch && $date->greaterThanOrEqualTo(Carbon::today())) {
                                    continue;
                                }

                                $resolvedRows[] = [
                                    'employee_id' => $employeeId,
                                    'attendance_date' => $dateString,
                                    'status' => $hasPunch ? 'H' : 'A',
                                    'day' => (int) $date->format('d'),
                                ];
                            }
                        }
                    }
                }

                if ($resolvedRows === [] && $resolvedRawLogs === []) {

                    foreach ($historyUpdates as $historyId => $update) {
                        if ($update['changes'] === []) {
                            continue;
                        }

                        // Re-check under a row lock so parallel fingerprint imports
                        // cannot overwrite an identifier filled by another process.
                        $lockedHistory = ContractHistoryLocal::query()
                            ->whereKey($historyId)
                            ->lockForUpdate()
                            ->first();

                        if (!$lockedHistory) {
                            continue;
                        }

                        $safeChanges = [];
                        foreach ($update['changes'] as $field => $value) {
                            if (in_array($field, ['nik_fingerprint', 'fingerprint_pin'], true)
                                && trim((string) ($lockedHistory->{$field} ?? '')) === '') {
                                $safeChanges[$field] = $value;
                            }
                        }

                        if ($safeChanges !== []) {
                            $lockedHistory->update($safeChanges);
                        }
                    }

                    continue;

                }

                // Payroll lock diambil sekali untuk seluruh employee periode ini.

                $payrollRows = $resolvedEmployeeIds === []

                    ? collect()

                    : Payroll::query()

                        ->where('period_month', $targetPeriod)

                        ->whereIn('employee_id', array_values($resolvedEmployeeIds))

                        ->orderBy('id_payroll')

                        ->get(['id_payroll', 'employee_id', 'is_locked', 'cutoff_day']);

                $payrollByEmployee = [];

                foreach ($payrollRows as $payroll) {

                    $employeeId = (int) $payroll->employee_id;

                    $payrollByEmployee[$employeeId] ??= $payroll;

                }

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

                // Attendance existing diambil sekali per periode, bukan per hari.

                $existingRecords = $resolvedEmployeeIds === []

                    ? collect()

                    : AttendanceRecord::query()

                        ->whereIn('employee_id', array_values($resolvedEmployeeIds))

                        ->whereBetween('attendance_date', [$periodStartString, $periodEndString])

                        ->get(['employee_id', 'attendance_date', 'status', 'source'])

                        ->keyBy(static function (AttendanceRecord $record): string {

                            $date = $record->attendance_date instanceof Carbon

                                ? $record->attendance_date->format('Y-m-d')

                                : Carbon::parse($record->attendance_date)->format('Y-m-d');

                            return (int) $record->employee_id . '|' . $date;

                        });

                $upserts = [];

                $now = now();

                foreach ($resolvedRows as $row) {

                    $employeeId = $row['employee_id'];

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

                    $upserts[] = [

                        'employee_id' => $employeeId,

                        'attendance_date' => $row['attendance_date'],

                        'status' => $status,

                        'source' => 'fingerprint',

                        'created_at' => $now,

                        'updated_at' => $now,

                    ];

                }

                DB::transaction(function () use ($upserts, $resolvedRawLogs, $historyUpdates): void {

                    // Simpan auto-binding NIK/PIN satu kali per contract history.

                    foreach ($historyUpdates as $update) {

                        if ($update['changes'] !== []) {

                            $update['model']->update($update['changes']);

                        }

                    }

                    foreach (array_chunk($upserts, 500) as $chunk) {

                        AttendanceRecord::query()->upsert(

                            $chunk,

                            ['employee_id', 'attendance_date'],

                            ['status', 'source', 'updated_at']

                        );

                    }

                    // Raw fingerprint punches disimpan utuh dan idempotent.

                    // Tidak ada interpretasi masuk/pulang atau H/0.5H pada tahap ini.

                    foreach (array_chunk($resolvedRawLogs, 500) as $chunk) {

                        \App\Models\FingerprintLog::query()->upsert(

                            $chunk,

                            ['log_hash'],

                            [

                                'employee_id',

                                'contract_history_id',

                                'fingerprint_name',

                                'updated_at',

                            ]

                        );

                    }

                });

                // Employee yang berhasil dipetakan ke fingerprint/Contract History
                // untuk periode ini dipakai untuk menyegarkan snapshot gantungan.
                // Ini juga memperbaiki snapshot lama ketika file di-import ulang
                // tetapi status attendance sudah lebih dulu menjadi fingerprint.
                foreach ($resolvedEmployeeIds as $resolvedEmployeeId) {
                    $summary['resolved_employee_ids_by_period'][$targetPeriod][
                        (int) $resolvedEmployeeId
                    ] = true;
                }

            }

        } finally {

            // Mencegah buffer tertinggal pada worker PHP yang hidup lebih dari satu request.

            self::$globalAttendanceBuffer = [];

        }

        foreach ($summary['resolved_employee_ids_by_period'] as $affectedPeriod => $employeeMap) {
            $summary['resolved_employee_ids_by_period'][$affectedPeriod] = array_values(
                array_map('intval', array_keys($employeeMap))
            );
        }

        Log::info('Import fingerprint selesai.', $summary);

        return $summary;

    }

    private static function prepareRawLogRow(array $rawLog, ?int $employeeId, ?int $historyId): array

    {

        $identity = [

            trim((string) ($rawLog['pin_mesin'] ?? '')),

            strtoupper(trim((string) ($rawLog['nik_mesin'] ?? ''))),

            (string) ($rawLog['scan_at'] ?? ''),

            (string) ($rawLog['device_sn'] ?? ''),

            (string) ($rawLog['device_name'] ?? ''),

            (string) ($rawLog['mode'] ?? ''),

            (string) ($rawLog['mode_update'] ?? ''),

            (string) ($rawLog['verification'] ?? ''),

        ];

        // Jika mesin tidak memberikan PIN maupun NIK, nama sumber harus menjadi
        // bagian hash supaya punch dari orang berbeda tidak saling menimpa.
        if (trim((string) ($rawLog['pin_mesin'] ?? '')) === ''
            && trim((string) ($rawLog['nik_mesin'] ?? '')) === '') {
            $identity[] = self::normalizeFingerprintName((string) ($rawLog['fingerprint_name'] ?? ''));
        }

        return [

            'employee_id' => $employeeId,

            'contract_history_id' => $historyId,

            'fingerprint_pin' => self::nullableValue($rawLog['pin_mesin'] ?? null, 50),

            'nik' => self::nullableValue($rawLog['nik_mesin'] ?? null, 50),

            'fingerprint_name' => self::nullableValue($rawLog['fingerprint_name'] ?? null, 255),

            'scan_at' => $rawLog['scan_at'],

            'device_sn' => self::nullableValue($rawLog['device_sn'] ?? null, 100),

            'device_name' => self::nullableValue($rawLog['device_name'] ?? null, 150),

            'verification' => self::nullableValue($rawLog['verification'] ?? null, 50),

            'mode' => self::nullableValue($rawLog['mode'] ?? null, 80),

            'mode_update' => self::nullableValue($rawLog['mode_update'] ?? null, 80),

            'branch' => self::nullableValue($rawLog['branch'] ?? null, 100),

            'department' => self::nullableValue($rawLog['department'] ?? null, 100),

            'job_position' => self::nullableValue($rawLog['job_position'] ?? null, 100),

            'source_file' => self::nullableValue($rawLog['source_file'] ?? null, 255),

            'log_hash' => hash('sha256', json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),

            'created_at' => now(),

            'updated_at' => now(),

        ];

    }

    private static function nullableValue(mixed $value, int $maxLength): ?string

    {

        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $maxLength);

    }

    /**
     * Normalisasi konservatif: menyamakan kapitalisasi, tanda baca, dan spasi.
     * Tidak menggunakan kemiripan/substring yang dapat menunjuk orang berbeda.
     */
    private static function normalizeFingerprintName(string $name): string
    {
        $normalized = mb_strtolower(trim($name));
        $normalized = preg_replace('/[^\pL\pN]+/u', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        return trim($normalized);
    }

    /**
     * Resolve source name to exactly one employee with exactly one contract
     * history covering the scan date. Explicit aliases take precedence over
     * an exact normalized match against employees.full_name.
     *
     * @return array{0:?Employee,1:?ContractHistoryLocal,2:string}
     */
    private static function resolveByFingerprintName(
        string $sourceName,
        string $dateString,
        Collection $nameMappingsByName,
        Collection $employeesByNormalizedName
    ): array {
        $normalizedName = self::normalizeFingerprintName($sourceName);

        if ($normalizedName === '') {
            return [null, null, 'not_found'];
        }

        $mappedRows = $nameMappingsByName->get($normalizedName, collect());
        $candidateEmployees = $mappedRows->isNotEmpty()
            ? $mappedRows->map(static fn (FingerprintNameMapping $mapping) => $mapping->employee)
                ->filter()
                ->unique('id_employee')
                ->values()
            : $employeesByNormalizedName->get($normalizedName, collect())->values();

        if ($candidateEmployees->isEmpty()) {
            return [null, null, 'not_found'];
        }

        $validCandidates = [];
        $hasContractButNoMatch = false;
        $hasOverlappingHistory = false;

        foreach ($candidateEmployees as $candidateEmployee) {
            $histories = $candidateEmployee->contract?->histories ?? collect();
            $matches = ContractHistoryResolver::matchingDate($histories, $dateString);

            if ($matches->count() === 1) {
                $validCandidates[(int) $candidateEmployee->id_employee] = [
                    'employee' => $candidateEmployee,
                    'history' => $matches->first(),
                ];
            } elseif ($matches->count() > 1) {
                $hasOverlappingHistory = true;
            } elseif ($histories->isNotEmpty()) {
                $hasContractButNoMatch = true;
            }
        }

        if (count($validCandidates) === 1) {
            $candidate = reset($validCandidates);
            return [$candidate['employee'], $candidate['history'], 'matched'];
        }

        if (count($validCandidates) > 1 || $hasOverlappingHistory) {
            return [null, null, 'ambiguous'];
        }

        return [null, null, $hasContractButNoMatch ? 'no_valid_contract' : 'not_found'];
    }

    /**
     * Pilih contract history hanya bila satu baris tepat mencakup tanggal.
     * start_date, end_date, dan exit_date diperlakukan inclusive.
     */
    private static function findHistoryForDate(iterable $histories, string $dateString): ?ContractHistoryLocal
    {
        return ContractHistoryResolver::uniqueForDate($histories, $dateString);
    }

}
