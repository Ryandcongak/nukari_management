<?php

require_once __DIR__ . '/attendance_overtime_helper.php';
require_once __DIR__ . '/payroll_freshness_helper.php';

function attendance_import_defaults(PDO $pdo): array
{
    return [
        'overtime_method' => 'pending',
        'overtime_rate' => 0.0,
        'overtime_amount' => 0.0,
    ];
}

function attendance_import_assert_payroll_editable(PDO $pdo, int $employeeId, string $date): void
{
    payroll_assert_attendance_editable($pdo, $employeeId, $date, 'diimpor ulang');
}

function save_simple_import(PDO $pdo, int $employeeId, string $date, array $scanTimes, array $defaults, int &$imported, int &$updated, int &$skipped, array &$manualConflicts): void
{
    attendance_import_assert_payroll_editable($pdo, $employeeId, $date);
    sort($scanTimes);
    $checkIn = $scanTimes[0] ?? null;
    $checkOut = count($scanTimes) >= 2 ? $scanTimes[count($scanTimes) - 1] : null;
    $check = $pdo->prepare("SELECT a.id,a.check_in,a.check_out,a.status,a.source,a.overtime_method,a.overtime_rate,a.overtime_amount,a.reviewed_at,a.reviewed_by,a.review_note,e.full_name FROM attendances a JOIN employees e ON e.id=a.employee_id WHERE a.employee_id=:employee_id AND a.attendance_date=:attendance_date LIMIT 1 FOR UPDATE");
    $check->execute([':employee_id' => $employeeId, ':attendance_date' => $date]);
    $existing = $check->fetch(PDO::FETCH_ASSOC);
    if ($existing) {
        if (($existing['source'] ?? '') !== 'fingerprint') {
            $skipped++;
            $manualConflicts[] = [
                'employee_id' => $employeeId,
                'full_name' => $existing['full_name'] ?? ('ID ' . $employeeId),
                'attendance_date' => $date,
                'source' => $existing['source'] ?? 'manual',
            ];
            return;
        }
    }

    $calculationSource = [
        'attendance_date' => $date,
        'check_in' => $checkIn,
        'check_out' => $checkOut,
        'overtime_method' => $existing['overtime_method'] ?? $defaults['overtime_method'],
        'overtime_rate' => $existing['overtime_rate'] ?? $defaults['overtime_rate'],
        'overtime_amount' => $existing['overtime_amount'] ?? $defaults['overtime_amount'],
    ];
    // Import ulang boleh memperbarui scan, tetapi tidak mengganti histori tarif.
    $snapshotRate = $existing ? (float)$existing['overtime_rate'] : null;
    $calculationInput = attendance_apply_employee_overtime_policy(
        $pdo,
        $employeeId,
        $date,
        $calculationSource,
        $snapshotRate
    );
    // Tarif kosong pada impor ulang juga tidak boleh menggagalkan absensi.
    if ($calculationInput['overtime_method'] === 'hourly'
        && ($calculationInput['overtime_formula'] ?? '') === 'tiered'
        && (float)($calculationInput['overtime_rate'] ?? 0) <= 0) {
        $calculationInput['overtime_method'] = 'pending';
    }
    $calculated = attendance_simple_calculate($calculationInput);
    $params = [
        ':employee_id' => $employeeId, ':attendance_date' => $date,
        ':morning_in' => $calculated['morning_in'], ':afternoon_out' => $calculated['afternoon_out'],
        ':check_in' => $calculated['check_in'], ':check_out' => $calculated['check_out'],
        ':late_minutes' => $calculated['late_minutes'], ':early_leave_minutes' => $calculated['early_leave_minutes'],
        ':work_minutes' => $calculated['work_minutes'], ':overtime_minutes' => $calculated['overtime_minutes'],
        ':overtime_method' => $calculated['overtime_method'], ':overtime_rate' => $calculated['overtime_rate'],
        ':overtime_amount' => $calculated['overtime_amount'], ':status' => $calculated['status'],
        ':attendance_type' => $calculated['attendance_type'], ':attendance_day_value' => $calculated['attendance_day_value'],
        ':raw_scan_times' => json_encode($scanTimes),
    ];

    if ($existing) {
        $sameReviewInputs = ($existing['check_in'] ?? null) === $calculated['check_in']
            && ($existing['check_out'] ?? null) === $calculated['check_out']
            && ($existing['status'] ?? null) === $calculated['status'];
        $params[':reviewed_at'] = $sameReviewInputs ? ($existing['reviewed_at'] ?? null) : null;
        $params[':reviewed_by'] = $sameReviewInputs ? ($existing['reviewed_by'] ?? null) : null;
        $params[':review_note'] = $sameReviewInputs ? ($existing['review_note'] ?? null) : null;
        $params[':id'] = $existing['id'];
        // employee_id dan attendance_date hanya dipakai untuk pencarian/INSERT.
        // PDO native prepare menolak parameter tambahan pada query UPDATE.
        unset($params[':employee_id'], $params[':attendance_date']);
        $stmt = $pdo->prepare("UPDATE attendances SET morning_in=:morning_in,morning_out=NULL,afternoon_in=NULL,afternoon_out=:afternoon_out,overtime_in=NULL,overtime_out=NULL,check_in=:check_in,check_out=:check_out,late_minutes=:late_minutes,early_leave_minutes=:early_leave_minutes,work_minutes=:work_minutes,overtime_minutes=:overtime_minutes,overtime_method=:overtime_method,overtime_rate=:overtime_rate,overtime_amount=:overtime_amount,raw_scan_times=:raw_scan_times,status=:status,attendance_type=:attendance_type,attendance_day_value=:attendance_day_value,notes='Imported from horizontal fingerprint report',source='fingerprint',reviewed_at=:reviewed_at,reviewed_by=:reviewed_by,review_note=:review_note,updated_at=NOW() WHERE id=:id");
        $stmt->execute($params); $updated++;
    } else {
        $stmt = $pdo->prepare("INSERT INTO attendances (employee_id,attendance_date,morning_in,afternoon_out,check_in,check_out,late_minutes,early_leave_minutes,work_minutes,overtime_minutes,overtime_method,overtime_rate,overtime_amount,raw_scan_times,status,attendance_type,attendance_day_value,notes,source) VALUES (:employee_id,:attendance_date,:morning_in,:afternoon_out,:check_in,:check_out,:late_minutes,:early_leave_minutes,:work_minutes,:overtime_minutes,:overtime_method,:overtime_rate,:overtime_amount,:raw_scan_times,:status,:attendance_type,:attendance_day_value,'Imported from horizontal fingerprint report','fingerprint')");
        $stmt->execute($params); $imported++;
    }
    payroll_mark_attendance_changed($pdo, $employeeId, $date, 'Absensi fingerprint diimpor ulang; payroll perlu dihitung ulang.');
}

