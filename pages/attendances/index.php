<?php
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/../../includes/activity_log.php';
require_once __DIR__ . '/../../includes/payroll_freshness_helper.php';

attendance_ensure_extended_schema($pdo);
payroll_ensure_freshness_schema($pdo);

$pageTitle = 'Data Absensi - Nukari';

$legacyDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['date'] ?? '') ? $_GET['date'] : null;
$filter_from = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['from'] ?? '') ? $_GET['from'] : ($legacyDate ?? date('Y-m-d'));
$filter_to = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['to'] ?? '') ? $_GET['to'] : ($legacyDate ?? date('Y-m-d'));
if ($filter_from > $filter_to) {
    [$filter_from, $filter_to] = [$filter_to, $filter_from];
}
$search = mb_substr(trim($_GET['q'] ?? ''), 0, 100);
$reviewOnly = in_array(($_GET['review'] ?? ''), ['pending', 'incomplete'], true);
$success = $_SESSION['attendance_success'] ?? ''; unset($_SESSION['attendance_success']);
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $action=$_POST['action'] ?? 'save';
        if (in_array($action, ['bulk_overtime_hourly', 'bulk_overtime_save'], true)) {
            require_role('super_admin', 'admin');
            $bulkMethod = $action === 'bulk_overtime_hourly' ? 'hourly' : attendance_overtime_method($_POST['overtime_method'] ?? 'manual_hourly');
            if ($bulkMethod === 'pending') throw new RuntimeException('Pilih metode untuk mengisi nilai lembur.');
            if ($bulkMethod === 'fixed' && trim((string)($_POST['overtime_amount'] ?? '')) === '') {
                throw new RuntimeException('Isi nominal total lembur. Masukkan 0 hanya jika memang tidak dibayar.');
            }
            $bulkRate = $bulkMethod === 'manual_hourly' ? attendance_overtime_money($_POST['overtime_rate'] ?? 0) : 0.0;
            $bulkAmount = $bulkMethod === 'fixed' ? attendance_overtime_money($_POST['overtime_amount'] ?? 0) : 0.0;
            $attendanceIds = array_values(array_unique(array_filter(array_map('intval', $_POST['attendance_ids'] ?? []))));
            if (!$attendanceIds || count($attendanceIds) > 200) {
                throw new RuntimeException('Pilih minimal satu dan maksimal 200 tanggal lembur.');
            }

            $pdo->beginTransaction();
            $placeholders = implode(',', array_fill(0, count($attendanceIds), '?'));
            $selectedStmt = $pdo->prepare("SELECT a.id,a.employee_id,a.attendance_date,a.overtime_minutes,e.full_name FROM attendances a JOIN employees e ON e.id=a.employee_id WHERE a.id IN ($placeholders) ORDER BY a.attendance_date FOR UPDATE");
            $selectedStmt->execute($attendanceIds);
            $selectedRows = $selectedStmt->fetchAll(PDO::FETCH_ASSOC);
            if (count($selectedRows) !== count($attendanceIds)) {
                throw new RuntimeException('Sebagian data absensi tidak ditemukan. Muat ulang halaman lalu coba kembali.');
            }

            $employeeIds = array_unique(array_column($selectedRows, 'employee_id'));
            if (count($employeeIds) !== 1) {
                throw new RuntimeException('Pembaruan tarif massal hanya dapat dilakukan untuk satu karyawan.');
            }
            foreach ($selectedRows as $selectedRow) {
                if ((int)$selectedRow['overtime_minutes'] <= 0) {
                    throw new RuntimeException('Pilihan memuat tanggal yang tidak memiliki jam lembur.');
                }
            }

            $selectedDates = array_column($selectedRows, 'attendance_date');
            payroll_assert_attendance_range_editable(
                $pdo,
                [(int)$employeeIds[0]],
                min($selectedDates),
                max($selectedDates),
                'diubah tarif lemburnya'
            );

            try {
                $update = $pdo->prepare("UPDATE attendances SET overtime_method=:method,overtime_rate=:rate,overtime_amount=:amount,updated_at=NOW() WHERE id=:id");
                $totalAmount = 0.0;
                $appliedRate = 0.0;
                foreach ($selectedRows as $selectedRow) {
                    $policyInput = attendance_apply_employee_overtime_policy(
                        $pdo,
                        (int)$selectedRow['employee_id'],
                        $selectedRow['attendance_date'],
                        ['overtime_method' => $bulkMethod, 'overtime_rate' => $bulkRate]
                    );
                    if ($bulkMethod === 'hourly' && ($policyInput['overtime_formula'] ?? 'legacy') !== 'tiered') {
                        throw new RuntimeException('Hitung ulang otomatis hanya berlaku pada atau setelah tanggal efektif rumus lembur.');
                    }
                    $appliedRate = (float)($policyInput['overtime_rate'] ?? 0);
                    if ($bulkMethod === 'hourly' && $appliedRate <= 0) {
                        throw new RuntimeException('Upah bulanan acuan lembur karyawan belum diisi. Lengkapi data karyawan terlebih dahulu.');
                    }
                    $amount = attendance_overtime_amount_for_minutes((int)$selectedRow['overtime_minutes'], $bulkMethod, $appliedRate, $bulkAmount, $policyInput['overtime_formula'] ?? 'legacy');
                    $update->execute([':method'=>$bulkMethod, ':rate'=>$appliedRate, ':amount'=>$amount, ':id'=>(int)$selectedRow['id']]);
                    $totalAmount += $amount;
                }
                payroll_mark_attendance_range_changed(
                    $pdo,
                    [(int)$employeeIds[0]],
                    min($selectedDates),
                    max($selectedDates),
                    'Tarif lembur absensi diperbarui; payroll perlu dihitung ulang.'
                );
                log_activity($pdo,'Absensi','UPDATE','Mengisi lembur '.$selectedRows[0]['full_name'].' untuk '.count($selectedRows).' tanggal; metode '.attendance_overtime_method_label($bulkMethod).'; tarif '.rupiah($appliedRate).'; total '.rupiah($totalAmount),null,'attendances');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $_SESSION['attendance_success']='Lembur '.$selectedRows[0]['full_name'].' berhasil diisi untuk '.count($selectedRows).' tanggal. Total nilai lembur: '.rupiah($totalAmount).'. Payroll Draft terkait perlu dihitung ulang.';
            $bulkReturn = ['from'=>$filter_from, 'to'=>$filter_to, 'q'=>$search];
            if ($reviewOnly) $bulkReturn['review'] = 'pending';
            redirect('pages/attendances/index.php?'.http_build_query($bulkReturn));
        }
        if (in_array($action, ['confirm_review', 'reopen_review'], true)) {
            require_permission('operations.manage');
            $id = (int)($_POST['id'] ?? 0);
            $reviewStmt = $pdo->prepare("SELECT a.*,e.full_name FROM attendances a JOIN employees e ON e.id=a.employee_id WHERE a.id=:id");
            $reviewStmt->execute([':id' => $id]);
            $reviewAttendance = $reviewStmt->fetch(PDO::FETCH_ASSOC);
            if (!$reviewAttendance) {
                throw new RuntimeException('Data absensi tidak ditemukan.');
            }
            if (attendance_review_reason($reviewAttendance) === null) {
                throw new RuntimeException('Absensi ini tidak lagi memerlukan review.');
            }

            if ($action === 'confirm_review') {
                $reviewNote = mb_substr(trim((string)($_POST['review_note'] ?? '')), 0, 500);
                if (mb_strlen($reviewNote) < 5) {
                    throw new RuntimeException('Catatan konfirmasi minimal 5 karakter.');
                }
                $updateReview = $pdo->prepare("UPDATE attendances SET reviewed_at=NOW(),reviewed_by=:reviewed_by,review_note=:review_note,updated_at=NOW() WHERE id=:id");
                $updateReview->execute([
                    ':reviewed_by' => (int)$_SESSION['user_id'],
                    ':review_note' => $reviewNote,
                    ':id' => $id,
                ]);
                log_activity($pdo, 'Absensi', 'REVIEW', 'Mengonfirmasi absensi ' . $reviewAttendance['full_name'] . ' tanggal ' . $reviewAttendance['attendance_date'] . ': ' . $reviewNote, $id, 'attendances');
                $_SESSION['attendance_success'] = 'Review absensi berhasil dikonfirmasi tanpa mengubah nilai kehadiran.';
            } else {
                $pdo->prepare("UPDATE attendances SET reviewed_at=NULL,reviewed_by=NULL,review_note=NULL,updated_at=NOW() WHERE id=:id")->execute([':id' => $id]);
                log_activity($pdo, 'Absensi', 'REOPEN_REVIEW', 'Membuka kembali review absensi ' . $reviewAttendance['full_name'] . ' tanggal ' . $reviewAttendance['attendance_date'], $id, 'attendances');
                $_SESSION['attendance_success'] = 'Review absensi dibuka kembali.';
            }

            $returnFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['return_from'] ?? '') ? $_POST['return_from'] : $reviewAttendance['attendance_date'];
            $returnTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['return_to'] ?? '') ? $_POST['return_to'] : $reviewAttendance['attendance_date'];
            $returnParams = ['from' => $returnFrom, 'to' => $returnTo, 'q' => mb_substr(trim((string)($_POST['return_q'] ?? '')), 0, 100)];
            if (($_POST['return_review'] ?? '') === 'pending') $returnParams['review'] = 'pending';
            redirect('pages/attendances/index.php?' . http_build_query($returnParams) . '#attendance-' . $id);
        }
        if ($action==='delete_filtered') {
            require_role('super_admin', 'admin');
            $deleteFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['from'] ?? '') ? $_POST['from'] : '';
            $deleteTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['to'] ?? '') ? $_POST['to'] : '';
            $deleteSearch = mb_substr(trim($_POST['q'] ?? ''), 0, 100);
            if ($deleteFrom === '' || $deleteTo === '' || ($_POST['confirmation'] ?? '') !== 'HAPUS') {
                throw new RuntimeException('Konfirmasi penghapusan tidak valid.');
            }
            if ($deleteFrom > $deleteTo) [$deleteFrom, $deleteTo] = [$deleteTo, $deleteFrom];

            $searchSql = '';
            $searchParams = [];
            if ($deleteSearch !== '') {
                $searchSql = " AND (e.full_name LIKE :name OR e.employee_code LIKE :code OR e.fingerprint_id LIKE :fingerprint OR e.department LIKE :department)";
                $term = '%'.$deleteSearch.'%';
                $searchParams = [':name'=>$term, ':code'=>$term, ':fingerprint'=>$term, ':department'=>$term];
            }

            $pdo->beginTransaction();
            $affectedStmt = $pdo->prepare("
                SELECT a.id, a.employee_id
                FROM attendances a
                JOIN employees e ON e.id = a.employee_id
                WHERE a.attendance_date BETWEEN :filter_from AND :filter_to{$searchSql}
                FOR UPDATE
            ");
            $affectedStmt->execute(array_merge([':filter_from'=>$deleteFrom, ':filter_to'=>$deleteTo], $searchParams));
            $affectedEmployeeIds = array_values(array_unique(array_map('intval', array_column($affectedStmt->fetchAll(PDO::FETCH_ASSOC), 'employee_id'))));
            payroll_assert_attendance_range_editable(
                $pdo,
                $affectedEmployeeIds,
                $deleteFrom,
                $deleteTo,
                'dihapus'
            );

            try {
                payroll_mark_attendance_range_changed(
                    $pdo,
                    $affectedEmployeeIds,
                    $deleteFrom,
                    $deleteTo,
                    'Data absensi dihapus; payroll perlu dihitung ulang.'
                );
                $delete = $pdo->prepare("
                    DELETE a FROM attendances a
                    JOIN employees e ON e.id = a.employee_id
                    WHERE a.attendance_date BETWEEN :filter_from AND :filter_to{$searchSql}
                ");
                $delete->execute(array_merge([':filter_from'=>$deleteFrom, ':filter_to'=>$deleteTo], $searchParams));
                $deletedCount = $delete->rowCount();
                log_activity($pdo,'Absensi','DELETE','Menghapus '.$deletedCount.' data absensi periode '.$deleteFrom.' sampai '.$deleteTo.($deleteSearch !== '' ? ' dengan pencarian "'.$deleteSearch.'"' : ''),null,'attendances');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $_SESSION['attendance_success']=$deletedCount.' data absensi berhasil dihapus. Payroll Draft terkait ditandai perlu dihitung ulang.';
            redirect('pages/attendances/index.php?from='.$deleteFrom.'&to='.$deleteTo.'&q='.urlencode($deleteSearch));
        }
        if ($action==='delete') {
            $id=(int)($_POST['id'] ?? 0);
            $pdo->beginTransaction();
            try {
                $stmt=$pdo->prepare("SELECT a.id,a.employee_id,a.attendance_date,e.full_name FROM attendances a JOIN employees e ON e.id=a.employee_id WHERE a.id=:id FOR UPDATE");$stmt->execute([':id'=>$id]);$old=$stmt->fetch();
                if(!$old) throw new RuntimeException('Data absensi tidak ditemukan.');
                payroll_assert_attendance_editable($pdo, (int)$old['employee_id'], $old['attendance_date'], 'dihapus');
                $pdo->prepare("DELETE FROM attendances WHERE id=:id")->execute([':id'=>$id]);
                $stalePayrolls = payroll_mark_attendance_changed($pdo, (int)$old['employee_id'], $old['attendance_date'], 'Data absensi dihapus; payroll perlu dihitung ulang.');
                log_activity($pdo,'Absensi','DELETE','Menghapus absensi '.$old['full_name'].' tanggal '.$old['attendance_date'],$id,'attendances');
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
            $_SESSION['attendance_success']='Data absensi berhasil dihapus.'.($stalePayrolls > 0 ? ' Payroll Draft terkait harus dihitung ulang.' : ''); redirect('pages/attendances/index.php?from='.$old['attendance_date'].'&to='.$old['attendance_date']);
        }
        $id=(int)($_POST['id'] ?? 0); $employeeId=(int)($_POST['employee_id'] ?? 0); $date=$_POST['attendance_date'] ?? '';
        if($employeeId<=0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/',$date)) throw new RuntimeException('Karyawan dan tanggal wajib diisi.');
        $employee=$pdo->prepare("SELECT full_name FROM employees WHERE id=:id AND employment_status='active'");$employee->execute([':id'=>$employeeId]);$employeeName=$employee->fetchColumn();
        if(!$employeeName) throw new RuntimeException('Karyawan aktif tidak ditemukan.');
        $manualInput = $_POST;
        $manualInput['overtime_method'] = attendance_overtime_method($_POST['overtime_method'] ?? 'pending');
        if ($manualInput['overtime_method'] === 'fixed' && trim((string)($_POST['overtime_amount'] ?? '')) === '') {
            throw new RuntimeException('Isi nominal total lembur. Masukkan 0 hanya jika memang tidak dibayar.');
        }
        $manualInput['overtime_rate'] = in_array($manualInput['overtime_method'], ['hourly', 'manual_hourly'], true)
            ? attendance_overtime_money($_POST['overtime_rate'] ?? 0) : 0.0;
        $manualInput['overtime_amount'] = $manualInput['overtime_method'] === 'fixed'
            ? attendance_overtime_money($_POST['overtime_amount'] ?? 0) : 0.0;
        $calculationInput = attendance_apply_employee_overtime_policy($pdo, $employeeId, $date, $manualInput);
        $calculated=attendance_simple_calculate($calculationInput); $notes=trim($_POST['notes'] ?? '');
        $pdo->beginTransaction();
        $existingAttendance = null;
        if ($id > 0) {
            $existingStmt = $pdo->prepare("SELECT employee_id,attendance_date,check_in,check_out,status,reviewed_at,reviewed_by,review_note FROM attendances WHERE id=:id FOR UPDATE");
            $existingStmt->execute([':id' => $id]);
            $existingAttendance = $existingStmt->fetch(PDO::FETCH_ASSOC);
            if (!$existingAttendance) throw new RuntimeException('Data absensi tidak ditemukan.');
            payroll_assert_attendance_editable($pdo, (int)$existingAttendance['employee_id'], $existingAttendance['attendance_date'], 'diubah');
        }
        payroll_assert_attendance_editable($pdo, $employeeId, $date, $id > 0 ? 'dipindahkan atau diubah' : 'ditambahkan');
        $duplicate=$pdo->prepare("SELECT id FROM attendances WHERE employee_id=:employee AND attendance_date=:date AND id<>:id FOR UPDATE");$duplicate->execute([':employee'=>$employeeId,':date'=>$date,':id'=>$id]);
        if($duplicate->fetchColumn()) throw new RuntimeException('Karyawan sudah memiliki absensi pada tanggal tersebut. Silakan edit data yang ada.');
        $params=[':employee_id'=>$employeeId,':attendance_date'=>$date,':morning_in'=>$calculated['morning_in'],':morning_out'=>$calculated['morning_out'],':afternoon_in'=>$calculated['afternoon_in'],':afternoon_out'=>$calculated['afternoon_out'],':overtime_in'=>$calculated['overtime_in'],':overtime_out'=>$calculated['overtime_out'],':check_in'=>$calculated['check_in'],':check_out'=>$calculated['check_out'],':late_minutes'=>$calculated['late_minutes'],':early_leave_minutes'=>$calculated['early_leave_minutes'],':work_minutes'=>$calculated['work_minutes'],':overtime_minutes'=>$calculated['overtime_minutes'],':overtime_method'=>$calculated['overtime_method'],':overtime_rate'=>$calculated['overtime_rate'],':overtime_amount'=>$calculated['overtime_amount'],':status'=>$calculated['status'],':attendance_type'=>$calculated['attendance_type'],':attendance_day_value'=>$calculated['attendance_day_value'],':notes'=>$notes?:null];
        try {
            if($id>0){
                $sameReviewInputs = (int)$existingAttendance['employee_id'] === $employeeId
                    && $existingAttendance['attendance_date'] === $date
                    && ($existingAttendance['check_in'] ?? null) === $calculated['check_in']
                    && ($existingAttendance['check_out'] ?? null) === $calculated['check_out']
                    && ($existingAttendance['status'] ?? null) === $calculated['status'];
                $params[':reviewed_at'] = $sameReviewInputs ? ($existingAttendance['reviewed_at'] ?? null) : null;
                $params[':reviewed_by'] = $sameReviewInputs ? ($existingAttendance['reviewed_by'] ?? null) : null;
                $params[':review_note'] = $sameReviewInputs ? ($existingAttendance['review_note'] ?? null) : null;
                $params[':id']=$id;$stmt=$pdo->prepare("UPDATE attendances SET employee_id=:employee_id,attendance_date=:attendance_date,morning_in=:morning_in,morning_out=:morning_out,afternoon_in=:afternoon_in,afternoon_out=:afternoon_out,overtime_in=:overtime_in,overtime_out=:overtime_out,check_in=:check_in,check_out=:check_out,late_minutes=:late_minutes,early_leave_minutes=:early_leave_minutes,work_minutes=:work_minutes,overtime_minutes=:overtime_minutes,overtime_method=:overtime_method,overtime_rate=:overtime_rate,overtime_amount=:overtime_amount,status=:status,attendance_type=:attendance_type,attendance_day_value=:attendance_day_value,notes=:notes,source='manual_edit',reviewed_at=:reviewed_at,reviewed_by=:reviewed_by,review_note=:review_note,updated_at=NOW() WHERE id=:id");$stmt->execute($params);$verb='diperbarui';$logAction='UPDATE';
            } else {
                $stmt=$pdo->prepare("INSERT INTO attendances (employee_id,attendance_date,morning_in,morning_out,afternoon_in,afternoon_out,overtime_in,overtime_out,check_in,check_out,late_minutes,early_leave_minutes,work_minutes,overtime_minutes,overtime_method,overtime_rate,overtime_amount,status,attendance_type,attendance_day_value,notes,source) VALUES (:employee_id,:attendance_date,:morning_in,:morning_out,:afternoon_in,:afternoon_out,:overtime_in,:overtime_out,:check_in,:check_out,:late_minutes,:early_leave_minutes,:work_minutes,:overtime_minutes,:overtime_method,:overtime_rate,:overtime_amount,:status,:attendance_type,:attendance_day_value,:notes,'manual')");$stmt->execute($params);$id=(int)$pdo->lastInsertId();$verb='ditambahkan';$logAction='CREATE';
            }
            $stalePayrolls = payroll_mark_attendance_changed($pdo, $employeeId, $date, 'Data absensi berubah; payroll perlu dihitung ulang.');
            if ($existingAttendance && ((int)$existingAttendance['employee_id'] !== $employeeId || $existingAttendance['attendance_date'] !== $date)) {
                $stalePayrolls += payroll_mark_attendance_changed($pdo, (int)$existingAttendance['employee_id'], $existingAttendance['attendance_date'], 'Data absensi dipindahkan; payroll perlu dihitung ulang.');
            }
            log_activity($pdo,'Absensi',$logAction,'Absensi '.$employeeName.' tanggal '.$date.' '.$verb,$id,'attendances');
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
        $_SESSION['attendance_success']='Data absensi berhasil '.$verb.'.'.($stalePayrolls > 0 ? ' Payroll Draft terkait harus dihitung ulang.' : '');
        $returnFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['return_from'] ?? '') ? $_POST['return_from'] : $date;
        $returnTo = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['return_to'] ?? '') ? $_POST['return_to'] : $date;
        if ($returnFrom > $returnTo) [$returnFrom, $returnTo] = [$returnTo, $returnFrom];
        $returnParams = [
            'from' => $returnFrom,
            'to' => $returnTo,
            'q' => mb_substr(trim((string)($_POST['return_q'] ?? '')), 0, 100),
        ];
        if (in_array(($_POST['return_review'] ?? ''), ['pending', 'incomplete'], true)) $returnParams['review'] = 'pending';
        redirect('pages/attendances/index.php?'.http_build_query($returnParams).'#attendance-'.$id);
    } catch(Throwable $e){if ($pdo->inTransaction()) $pdo->rollBack(); $error=$e->getMessage();}
}

$employees=$pdo->query("SELECT id,employee_code,full_name,department FROM employees WHERE employment_status='active' ORDER BY full_name")->fetchAll();
$reviewCondition = "
    (((check_in IS NULL) <> (check_out IS NULL))
       OR (
            check_in IS NOT NULL
        AND check_out IS NOT NULL
        AND attendance_type = 'full_day_irregular'
        AND TIMESTAMPDIFF(MINUTE, TIMESTAMP(attendance_date, check_in), TIMESTAMP(attendance_date, check_out)) < 360
       ))";
$reviewSummary = $pdo->query("
    SELECT
        SUM(reviewed_at IS NULL) AS pending,
        SUM(reviewed_at IS NOT NULL) AS confirmed,
        MIN(CASE WHEN reviewed_at IS NULL THEN attendance_date END) AS first_date,
        MAX(CASE WHEN reviewed_at IS NULL THEN attendance_date END) AS last_date
    FROM attendances
    WHERE {$reviewCondition}
")->fetch(PDO::FETCH_ASSOC) ?: ['pending'=>0, 'confirmed'=>0, 'first_date'=>null, 'last_date'=>null];

function format_time_attendance($time)
{
    return !empty($time) ? date('H:i', strtotime($time)) : '-';
}

function format_minutes_attendance($minutes)
{
    $minutes = (int) $minutes;

    if ($minutes <= 0) {
        return '-';
    }

    $hours = floor($minutes / 60);
    $mins = $minutes % 60;

    if ($hours > 0) {
        return $hours . ' jam ' . $mins . ' menit';
    }

    return $mins . ' menit';
}

$attendanceSearchSql = '';
$attendanceParams = [':filter_from' => $filter_from, ':filter_to' => $filter_to];
if ($search !== '') {
    $attendanceSearchSql = " AND (e.full_name LIKE :search_name OR e.employee_code LIKE :search_code OR e.fingerprint_id LIKE :search_fingerprint OR e.department LIKE :search_department)";
    $searchTerm = '%'.$search.'%';
    $attendanceParams += [':search_name'=>$searchTerm, ':search_code'=>$searchTerm, ':search_fingerprint'=>$searchTerm, ':search_department'=>$searchTerm];
}
if ($reviewOnly) {
    $attendanceSearchSql .= " AND (
        ((a.check_in IS NULL) <> (a.check_out IS NULL))
        OR (
            a.check_in IS NOT NULL
            AND a.check_out IS NOT NULL
            AND a.attendance_type = 'full_day_irregular'
            AND TIMESTAMPDIFF(MINUTE, TIMESTAMP(a.attendance_date, a.check_in), TIMESTAMP(a.attendance_date, a.check_out)) < 360
        )
    ) AND a.reviewed_at IS NULL";
}

$stmt = $pdo->prepare("
    SELECT 
        a.*,
        e.full_name,
        e.employee_code,
        e.fingerprint_id,
        e.position,
        e.department,
        reviewer.full_name AS reviewed_by_name
    FROM attendances a
    JOIN employees e ON a.employee_id = e.id
    LEFT JOIN users reviewer ON reviewer.id = a.reviewed_by
    WHERE a.attendance_date BETWEEN :filter_from AND :filter_to
    {$attendanceSearchSql}
    ORDER BY a.attendance_date DESC, e.full_name ASC
");

$stmt->execute($attendanceParams);

$attendances = $stmt->fetchAll(PDO::FETCH_ASSOC);

$totalPresent = 0.0;
$totalLate = 0;
$totalAbsent = 0;
$totalEarlyLeave = 0;
$totalLeave = 0;
$totalHalfDays = 0;
$totalIncompleteScans = 0;
$totalPendingOvertime = 0;

foreach ($attendances as $att) {
    if (attendance_overtime_is_pending($att)) $totalPendingOvertime++;
    $dayClass = attendance_day_classification($att['check_in'] ?? null, $att['check_out'] ?? null, $att['status'] ?? null);
    $totalPresent += (float)$dayClass['value'];

    if (in_array($dayClass['type'], ['half_day_morning', 'half_day_afternoon'], true)) {
        $totalHalfDays++;
    }
    if (attendance_review_state($att) === 'pending') {
        $totalIncompleteScans++;
    }

    if ($att['status'] === 'absent') {
        $totalAbsent++;
    } elseif (in_array($att['status'], ['permission','sick'], true)) {
        $totalLeave++;
    }

    if ((int) $att['late_minutes'] > 0 || $att['status'] === 'late') {
        $totalLate++;
    }

    if ((int) $att['early_leave_minutes'] > 0) {
        $totalEarlyLeave++;
    }
}

require_once __DIR__ . '/../../includes/header.php';
require_once __DIR__ . '/../../includes/sidebar.php';
?>

<main class="main-content">

    <div class="page-header d-flex justify-content-between align-items-center flex-wrap gap-3">
        <div>
            <h1 class="fw-bold mb-1">Data Absensi</h1>
            <p class="text-muted mb-0">Kelola hasil impor dan absensi manual setiap karyawan.</p>
        </div>

        <div class="d-flex gap-2 flex-wrap"><button class="btn btn-outline-success" data-bs-toggle="modal" data-bs-target="#attendanceModal" onclick="newAttendance()"><i class="bi bi-plus-lg me-1"></i> Tambah Absensi</button><a href="<?= base_url('pages/attendances/import.php'); ?>" class="btn btn-nukari">
            <i class="bi bi-upload me-1"></i> Import Absensi
        </a></div>
    </div>

    <?php if($success): ?><div class="alert alert-success"><?= htmlspecialchars($success); ?></div><?php endif; ?>
    <?php if($error): ?><div class="alert alert-danger"><?= htmlspecialchars($error); ?></div><?php endif; ?>
    <?php if ((int)$reviewSummary['pending'] > 0): ?>
        <div class="alert alert-danger d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div><i class="bi bi-exclamation-octagon me-1"></i><strong><?= (int)$reviewSummary['pending']; ?> absensi belum direview</strong> karena scan tidak lengkap atau durasi jam tidak baku terlalu pendek.<?php if ((int)$reviewSummary['confirmed'] > 0): ?> <span class="text-muted"><?= (int)$reviewSummary['confirmed']; ?> data lain sudah dikonfirmasi.</span><?php endif; ?></div>
            <a class="btn btn-sm btn-outline-danger" href="<?= base_url('pages/attendances/index.php?from='.urlencode((string)$reviewSummary['first_date']).'&to='.urlencode((string)$reviewSummary['last_date']).'&review=pending'); ?>">Periksa sekarang</a>
        </div>
    <?php endif; ?>

    <div class="row g-4 mb-4">
        <div class="col-lg-2 col-md-4 col-6">
            <div class="stat-card border-green">
                <div class="stat-title">Hadir</div>
                <div class="stat-number"><?= attendance_day_number($totalPresent); ?></div>
                <div class="small text-muted"><?= $totalHalfDays; ?> data setengah hari</div>
            </div>
        </div>

        <div class="col-lg-2 col-md-4 col-6">
            <div class="stat-card border-orange">
                <div class="stat-title">Terlambat</div>
                <div class="stat-number"><?= $totalLate; ?></div>
            </div>
        </div>

        <div class="col-lg-2 col-md-4 col-6">
            <div class="stat-card border-red">
                <div class="stat-title">Pulang Awal</div>
                <div class="stat-number"><?= $totalEarlyLeave; ?></div>
            </div>
        </div>

        <div class="col-lg-2 col-md-4 col-6"><div class="stat-card border-red"><div class="stat-title">Alpha</div><div class="stat-number"><?= $totalAbsent; ?></div></div></div>
        <div class="col-lg-2 col-md-4 col-6"><div class="stat-card border-blue"><div class="stat-title">Izin / Sakit</div><div class="stat-number"><?= $totalLeave; ?></div></div></div>
        <div class="col-lg-2 col-md-4 col-12">
            <div class="stat-card border-blue">
                <div class="stat-title">Periode</div>
                <div class="stat-number" style="font-size:22px;">
                    <?= date('d M Y', strtotime($filter_from)); ?><?= $filter_from !== $filter_to ? ' – '.date('d M Y', strtotime($filter_to)) : ''; ?>
                </div>
            </div>
        </div>
    </div>

    <?php if ($totalIncompleteScans > 0): ?>
        <div class="alert alert-danger d-flex align-items-start gap-2">
            <i class="bi bi-exclamation-octagon mt-1"></i>
            <div><strong><?= $totalIncompleteScans; ?> absensi perlu diperiksa.</strong> Scan tunggal bernilai <strong>0 hari</strong>; pasangan scan jam tidak baku yang terlalu pendek tetap ditandai agar admin dapat memvalidasinya.</div>
        </div>
    <?php endif; ?>

    <div class="alert alert-warning"><i class="bi bi-exclamation-triangle me-1"></i> Koreksi absensi memengaruhi perhitungan payroll berikutnya. Payroll yang sudah dibuat atau dibayar perlu diperiksa kembali secara manual.</div>

    <div class="panel mb-4">
        <form method="GET" class="row g-3 align-items-end">
            <div class="col-lg-3 col-md-6">
                <label class="form-label fw-semibold">Dari Tanggal</label>
                <input type="date" name="from" class="form-control" value="<?= htmlspecialchars($filter_from); ?>" required>
            </div>

            <div class="col-lg-3 col-md-6">
                <label class="form-label fw-semibold">Sampai Tanggal</label>
                <input type="date" name="to" class="form-control" value="<?= htmlspecialchars($filter_to); ?>" required>
            </div>

            <div class="col-lg-4 col-md-8">
                <label class="form-label fw-semibold">Cari Karyawan</label>
                <input type="search" name="q" class="form-control" value="<?= htmlspecialchars($search); ?>" placeholder="Nama, kode, fingerprint, departemen">
                <div class="form-check mt-2"><input class="form-check-input" type="checkbox" name="review" value="pending" id="reviewIncomplete" <?= $reviewOnly ? 'checked' : ''; ?>><label class="form-check-label small" for="reviewIncomplete">Hanya absensi yang belum direview</label></div>
            </div>

            <div class="col-lg-2 col-md-4 d-grid">
                <button type="submit" class="btn btn-nukari">
                    <i class="bi bi-search me-1"></i> Tampilkan
                </button>
            </div>
        </form>
    </div>

    <div class="panel">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="text-muted small"><?= count($attendances); ?> data ditemukan<?= $search !== '' ? ' untuk pencarian “'.htmlspecialchars($search).'”' : ''; ?>.</div>
            <?php if ($attendances && has_role('super_admin', 'admin')): ?>
                <div class="d-flex gap-2 flex-wrap">
                    <button type="button" class="btn btn-outline-primary btn-sm" id="bulkOvertimeButton" data-bs-toggle="modal" data-bs-target="#bulkOvertimeModal" disabled>
                        <i class="bi bi-clock-history me-1"></i> Isi Nilai Lembur (<span id="bulkOvertimeCount">0</span>)
                    </button>
                    <?php if (!$reviewOnly): ?><button type="button" class="btn btn-outline-danger btn-sm" data-bs-toggle="modal" data-bs-target="#deleteFilteredModal">
                        <i class="bi bi-trash me-1"></i> Hapus Semua yang Ditampilkan
                    </button><?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($totalPendingOvertime > 0): ?>
            <div class="alert alert-warning"><strong><?= $totalPendingOvertime; ?> absensi memiliki lembur yang belum diisi.</strong> Centang tanggal untuk satu karyawan, lalu klik <strong>Isi Nilai Lembur</strong>. Lengkapi sebelum memproses payroll.</div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-hover align-middle">
                <thead>
                    <tr>
                        <?php if (has_role('super_admin', 'admin')): ?><th class="text-center">Pilih</th><?php endif; ?>
                        <th>No</th>
                        <th>Tanggal</th>
                        <th>Karyawan</th>
                        <th>Kode</th>
                        <th>Fingerprint</th>
                        <th>Datang</th>
                        <th>Pulang</th>
                        <th>Terlambat</th>
                        <th>Pulang Awal</th>
                        <th>Jam Kerja</th>
                        <th>Jam Lembur</th>
                        <th>Nilai Lembur</th>
                        <th>Status</th>
                        <th>Sumber</th><th>Aksi</th>
                    </tr>
                </thead>

                <tbody>
                    <?php if ($attendances): ?>
                        <?php $no = 1; ?>
                        <?php foreach ($attendances as $att): ?>
                            <?php
                                $dayClass = attendance_day_classification($att['check_in'] ?? null, $att['check_out'] ?? null, $att['status'] ?? null);
                                $reviewState = attendance_review_state($att);
                                $reviewReason = attendance_review_reason($att);
                            ?>
                            <tr id="attendance-<?= (int)$att['id']; ?>">
                                <?php if (has_role('super_admin', 'admin')): ?>
                                    <td class="text-center">
                                        <?php if ((int)($att['overtime_minutes'] ?? 0) > 0): ?>
                                            <input class="form-check-input overtime-checkbox" type="checkbox" value="<?= (int)$att['id']; ?>" data-employee-id="<?= (int)$att['employee_id']; ?>" data-employee-name="<?= htmlspecialchars($att['full_name'], ENT_QUOTES, 'UTF-8'); ?>" data-date="<?= htmlspecialchars($att['attendance_date']); ?>" data-minutes="<?= (int)$att['overtime_minutes']; ?>" aria-label="Pilih lembur <?= htmlspecialchars($att['full_name'].' '.$att['attendance_date'], ENT_QUOTES, 'UTF-8'); ?>">
                                        <?php else: ?>-<?php endif; ?>
                                    </td>
                                <?php endif; ?>
                                <td><?= $no++; ?></td>
                                <td class="text-nowrap"><?= date('d M Y', strtotime($att['attendance_date'])); ?></td>

                                <td>
                                    <div class="fw-semibold"><?= htmlspecialchars($att['full_name']); ?></div>
                                    <small class="text-muted">
                                        <?= htmlspecialchars($att['position'] ?? '-'); ?>
                                        <?= !empty($att['department']) ? ' - ' . htmlspecialchars($att['department']) : ''; ?>
                                    </small>
                                </td>
                                <td><?= htmlspecialchars($att['employee_code'] ?? '-'); ?></td>

                                <td>
                                    <span class="badge rounded-pill badge-soft-blue">
                                        <?= htmlspecialchars($att['fingerprint_id'] ?? '-'); ?>
                                    </span>
                                </td>

                                <td><?= format_time_attendance($att['check_in']); ?></td>
                                <td><?= format_time_attendance($att['check_out']); ?></td>

                                <td>
                                    <?php if ((int) $att['late_minutes'] > 0): ?>
                                        <span class="badge rounded-pill badge-soft-orange">
                                            <?= format_minutes_attendance($att['late_minutes']); ?>
                                        </span>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if ((int) $att['early_leave_minutes'] > 0): ?>
                                        <span class="badge rounded-pill badge-soft-red">
                                            <?= format_minutes_attendance($att['early_leave_minutes']); ?>
                                        </span>
                                    <?php else: ?>
                                        -
                                    <?php endif; ?>
                                </td>

                                <td><?= format_minutes_attendance($att['work_minutes']); ?></td>
                                <td><?= format_minutes_attendance($att['overtime_minutes'] ?? 0); ?></td>
                                <td><?php if (attendance_overtime_is_pending($att)): ?><span class="badge bg-warning text-dark">Belum diisi</span><?php else: ?><div class="fw-semibold"><?= rupiah($att['overtime_amount'] ?? 0); ?></div><?php if (($att['overtime_method'] ?? '') !== 'pending'): ?><small class="text-muted"><?= htmlspecialchars(attendance_overtime_method_label($att['overtime_method'] ?? 'hourly')); ?><?= in_array($att['overtime_method'] ?? '', ['hourly', 'manual_hourly'], true) ? ' · '.rupiah($att['overtime_rate'] ?? 0).'/jam' : ''; ?></small><?php endif; ?><?php endif; ?></td>

                                <td>
                                    <?php if ($reviewState === 'pending'): ?>
                                        <span class="badge rounded-pill badge-soft-red">Perlu Diperiksa</span>
                                    <?php elseif ($reviewState === 'confirmed'): ?>
                                        <span class="badge rounded-pill badge-soft-green">Sudah Dikonfirmasi</span>
                                    <?php elseif ($att['status'] === 'late'): ?>
                                        <span class="badge rounded-pill badge-soft-orange">Terlambat</span>
                                    <?php elseif ($att['status'] === 'absent'): ?>
                                        <span class="badge rounded-pill badge-soft-red">Alpha</span>
                                    <?php elseif ($att['status'] === 'permission'): ?>
                                        <span class="badge rounded-pill badge-soft-blue">Izin</span>
                                    <?php elseif ($att['status'] === 'sick'): ?>
                                        <span class="badge rounded-pill badge-soft-blue">Sakit</span>
                                    <?php else: ?>
                                        <span class="badge rounded-pill badge-soft-green">Hadir</span>
                                    <?php endif; ?>
                                    <div><small class="<?= $reviewState === 'pending' ? 'text-danger fw-semibold' : 'text-muted'; ?>"><?= htmlspecialchars($dayClass['label']); ?> · <?= attendance_day_number($dayClass['value']); ?> hari</small></div>
                                    <?php if ($reviewState === 'confirmed'): ?><div><small class="text-success"><?= htmlspecialchars($att['reviewed_by_name'] ?: 'Pengguna'); ?> · <?= date('d M Y H:i', strtotime($att['reviewed_at'])); ?> · <?= htmlspecialchars($att['review_note'] ?? ''); ?></small></div><?php endif; ?>
                                </td>
                                <td><span class="badge bg-light text-dark"><?= htmlspecialchars($att['source'] ?: 'manual'); ?></span></td>
                                <td><div class="d-flex gap-1 flex-wrap">
                                    <?php if ($reviewState === 'pending' && has_permission('operations.manage')): ?><button type="button" class="btn btn-sm btn-outline-success" title="Konfirmasi hasil review" data-id="<?= (int)$att['id']; ?>" data-name="<?= htmlspecialchars($att['full_name'], ENT_QUOTES, 'UTF-8'); ?>" data-date="<?= htmlspecialchars($att['attendance_date'], ENT_QUOTES, 'UTF-8'); ?>" data-reason="<?= htmlspecialchars((string)$reviewReason, ENT_QUOTES, 'UTF-8'); ?>" onclick="confirmAttendanceReview(this)" data-bs-toggle="modal" data-bs-target="#attendanceReviewModal"><i class="bi bi-check2-circle"></i></button><?php endif; ?>
                                    <?php if ($reviewState === 'confirmed' && has_permission('operations.manage')): ?><form method="post" onsubmit="return confirm('Buka kembali review absensi ini?')"><?= csrf_field(); ?><input type="hidden" name="action" value="reopen_review"><input type="hidden" name="id" value="<?= (int)$att['id']; ?>"><input type="hidden" name="return_from" value="<?= htmlspecialchars($filter_from); ?>"><input type="hidden" name="return_to" value="<?= htmlspecialchars($filter_to); ?>"><input type="hidden" name="return_q" value="<?= htmlspecialchars($search); ?>"><input type="hidden" name="return_review" value="<?= $reviewOnly ? 'pending' : ''; ?>"><button class="btn btn-sm btn-outline-warning" title="Buka kembali review"><i class="bi bi-arrow-counterclockwise"></i></button></form><?php endif; ?>
                                    <button type="button" class="btn btn-sm btn-outline-primary" data-record="<?= htmlspecialchars(json_encode($att),ENT_QUOTES,'UTF-8'); ?>" onclick="editAttendance(this)" data-bs-toggle="modal" data-bs-target="#attendanceModal"><i class="bi bi-pencil"></i></button><form method="post" onsubmit="return confirm('Hapus absensi <?= htmlspecialchars($att['full_name'],ENT_QUOTES,'UTF-8'); ?>?')"><?= csrf_field(); ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$att['id']; ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash"></i></button></form>
                                </div></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="<?= has_role('super_admin', 'admin') ? 16 : 15; ?>" class="text-center text-muted py-4">
                                Belum ada data absensi pada rentang tanggal ini.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</main>

<?php if ($attendances && has_role('super_admin', 'admin')): ?>
<div class="modal fade" id="deleteFilteredModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><form method="post"><div class="modal-header"><h5 class="modal-title fw-bold">Hapus Absensi yang Ditampilkan</h5><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><?= csrf_field(); ?><input type="hidden" name="action" value="delete_filtered"><input type="hidden" name="from" value="<?= htmlspecialchars($filter_from); ?>"><input type="hidden" name="to" value="<?= htmlspecialchars($filter_to); ?>"><input type="hidden" name="q" value="<?= htmlspecialchars($search); ?>"><div class="alert alert-warning">Tindakan ini akan menghapus <strong><?= count($attendances); ?> data</strong> pada hasil yang sedang ditampilkan. Payroll Draft terkait akan ditandai perlu Recalculate; payroll Paid/Locked tetap membatalkan penghapusan.</div><label class="form-label fw-semibold">Ketik HAPUS untuk konfirmasi</label><input class="form-control" name="confirmation" required pattern="HAPUS" autocomplete="off"></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button><button class="btn btn-danger"><i class="bi bi-trash me-1"></i>Hapus <?= count($attendances); ?> Data</button></div></form></div></div></div>

<div class="modal fade" id="bulkOvertimeModal" tabindex="-1">
<div class="modal-dialog modal-lg"><div class="modal-content"><form method="post" id="bulkOvertimeForm">
    <div class="modal-header"><div><h5 class="modal-title fw-bold">Isi Nilai Lembur</h5><small class="text-muted">Isi tarif atau nominal setelah absensi diimpor.</small></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div>
    <div class="modal-body">
        <?= csrf_field(); ?><input type="hidden" name="action" value="bulk_overtime_save"><div id="bulkOvertimeIds"></div>
        <div class="border rounded p-3 bg-light mb-3"><div class="fw-semibold" id="bulkOvertimeEmployee">-</div><div class="small text-muted mt-1" id="bulkOvertimeDates">-</div></div>
        <div class="row g-3">
            <div class="col-md-6"><label class="form-label fw-semibold" for="bulkOvertimeMethod">Metode Lembur</label><select class="form-select" name="overtime_method" id="bulkOvertimeMethod"><option value="manual_hourly">Tarif per jam</option><option value="fixed">Nominal total per tanggal</option><option value="hourly">Rumus upah bulanan</option></select></div>
            <div class="col-md-6" id="bulkRateField"><label class="form-label fw-semibold" for="bulkOvertimeRate">Tarif per Jam (Rp)</label><input class="form-control currency-input" name="overtime_rate" id="bulkOvertimeRate" placeholder="Contoh: 18.000" inputmode="numeric" required></div>
            <div class="col-md-6" id="bulkAmountField" hidden><label class="form-label fw-semibold" for="bulkOvertimeAmount">Nominal Total per Tanggal (Rp)</label><input class="form-control currency-input" name="overtime_amount" id="bulkOvertimeAmount" placeholder="Contoh: 36.000" inputmode="numeric" disabled><small class="text-muted">Nominal yang sama diterapkan pada setiap tanggal terpilih. Isi 0 hanya jika lembur memang tidak dibayar.</small></div>
        </div>
        <div class="row g-3 mt-1"><div class="col-md-6"><div class="stat-card border-blue h-100"><div class="stat-title">Tanggal Dipilih</div><div class="stat-number" id="bulkSummaryDays">0</div></div></div><div class="col-md-6"><div class="stat-card border-orange h-100"><div class="stat-title">Jam Dibayar</div><div class="stat-number" id="bulkSummaryHours">0</div></div></div></div>
        <div class="alert alert-info mt-3 mb-0" id="bulkOvertimeHelp">Nilai lembur = tarif per jam × jam dibayar. Contoh: 2 jam × Rp18.000 = Rp36.000.</div>
        <div class="small text-muted mt-2">Pembulatan jam mengikuti aturan yang sudah ada: sisa 40 menit atau lebih dibulatkan naik, di bawah 40 menit dibulatkan turun.</div>
        <div class="alert alert-warning mt-2 mb-0"><small>Nilai pada tanggal terpilih akan diperbarui. Payroll Draft terkait perlu dihitung ulang; payroll dibayar atau dikunci tetap tidak dapat diubah.</small></div>
    </div>
    <div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button><button class="btn btn-nukari"><i class="bi bi-check-lg me-1"></i>Simpan Nilai Lembur</button></div>
</form></div></div></div>
<?php endif; ?>

<div class="modal fade" id="attendanceModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-scrollable"><div class="modal-content"><form method="post" id="attendanceForm"><?= csrf_field(); ?><div class="modal-header"><div><h5 class="modal-title fw-bold" id="attendanceTitle">Tambah Absensi</h5><small class="text-muted">Hari penuh bernilai 1; setengah hari pagi/siang bernilai 0,5. Lembur tidak mengubah nilai hari.</small></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><input type="hidden" name="action" value="save"><input type="hidden" name="id" id="attendanceId"><input type="hidden" name="return_from" value="<?= htmlspecialchars($filter_from); ?>"><input type="hidden" name="return_to" value="<?= htmlspecialchars($filter_to); ?>"><input type="hidden" name="return_q" value="<?= htmlspecialchars($search); ?>"><input type="hidden" name="return_review" value="<?= $reviewOnly ? 'pending' : ''; ?>"><div class="row g-3">
<div class="col-md-7"><label class="form-label fw-semibold">Karyawan</label><select class="form-select" name="employee_id" id="attendanceEmployee" required><option value="">Pilih karyawan</option><?php foreach($employees as $employee): ?><option value="<?= (int)$employee['id']; ?>"><?= htmlspecialchars($employee['full_name'].' · '.($employee['employee_code']?:'-').' · '.($employee['department']?:'-')); ?></option><?php endforeach; ?></select></div><div class="col-md-5"><label class="form-label fw-semibold">Tanggal</label><input class="form-control" type="date" name="attendance_date" id="attendanceDate" required></div>
<div class="col-6"><label class="form-label fw-semibold">Jam Datang</label><input class="form-control" type="time" name="check_in" id="check_in"></div><div class="col-6"><label class="form-label fw-semibold">Jam Pulang</label><input class="form-control" type="time" name="check_out" id="check_out"></div>
<div class="col-md-4"><label class="form-label fw-semibold" for="overtime_method">Metode Lembur</label><select class="form-select" name="overtime_method" id="overtime_method"><option value="pending">Belum diisi — isi nanti</option><option value="manual_hourly">Tarif per jam</option><option value="fixed">Nominal total</option><option value="hourly">Rumus upah bulanan / tarif lama</option></select></div>
<div class="col-md-4" id="attendanceRateField" hidden><label class="form-label fw-semibold" for="overtime_rate">Tarif per Jam (Rp)</label><input class="form-control currency-input" name="overtime_rate" id="overtime_rate" value="0" disabled></div>
<div class="col-md-4" id="attendanceAmountField" hidden><label class="form-label fw-semibold" for="overtime_amount">Nominal Total (Rp)</label><input class="form-control currency-input" name="overtime_amount" id="overtime_amount" value="0" disabled><small class="text-muted">Isi 0 hanya jika lembur memang tidak dibayar.</small></div>
<div class="col-12 small text-muted" id="attendanceOvertimeHelp"></div>
<div class="col-md-5"><label class="form-label fw-semibold">Status</label><select class="form-select" name="status" id="attendanceStatus"><option value="present">Hadir (keterlambatan dihitung otomatis)</option><option value="permission">Izin</option><option value="sick">Sakit</option><option value="absent">Alpha</option></select></div><div class="col-md-7"><label class="form-label fw-semibold">Catatan</label><input class="form-control" name="notes" id="attendanceNotes" maxlength="500"></div></div><div class="alert alert-info mt-3 mb-0"><small>Tarif/metode tersimpan pada absensi ini sehingga perubahan tarif berikutnya tidak mengubah histori. Mengedit hasil fingerprint akan mengubah sumber menjadi <strong>manual_edit</strong>.</small></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button><button class="btn btn-nukari"><i class="bi bi-save me-1"></i>Simpan Absensi</button></div></form></div></div></div>

<div class="modal fade" id="attendanceReviewModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content"><form method="post"><div class="modal-header"><div><h5 class="modal-title fw-bold">Konfirmasi Review Absensi</h5><small class="text-muted" id="attendanceReviewIdentity">-</small></div><button type="button" class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><?= csrf_field(); ?><input type="hidden" name="action" value="confirm_review"><input type="hidden" name="id" id="attendanceReviewId"><input type="hidden" name="return_from" value="<?= htmlspecialchars($filter_from); ?>"><input type="hidden" name="return_to" value="<?= htmlspecialchars($filter_to); ?>"><input type="hidden" name="return_q" value="<?= htmlspecialchars($search); ?>"><input type="hidden" name="return_review" value="<?= $reviewOnly ? 'pending' : ''; ?>"><div class="alert alert-warning"><strong>Alasan ditandai:</strong> <span id="attendanceReviewReason">-</span><br><small>Konfirmasi hanya menandai bahwa data sudah diperiksa; jam dan nilai kehadiran tidak diubah.</small></div><label class="form-label fw-semibold">Hasil pemeriksaan</label><textarea class="form-control" name="review_note" id="attendanceReviewNote" rows="3" minlength="5" maxlength="500" required placeholder="Contoh: Jam dikonfirmasi dari catatan supervisor; tetap dihitung sesuai data."></textarea></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Batal</button><button class="btn btn-success"><i class="bi bi-check2-circle me-1"></i>Konfirmasi Sudah Direview</button></div></form></div></div></div>
<script>
const attendanceFields=['check_in','check_out'];
function timeShort(v){return v&&v!=='00:00:00'?String(v).slice(0,5):''}
function newAttendance(){document.getElementById('attendanceForm').reset();document.getElementById('attendanceId').value='';document.getElementById('attendanceDate').value=<?= json_encode($filter_to); ?>;document.getElementById('attendanceTitle').textContent='Tambah Absensi';document.getElementById('attendanceEmployee').disabled=false;updateAttendanceOvertimeFields()}
function editAttendance(button){const r=JSON.parse(button.dataset.record);document.getElementById('attendanceForm').reset();document.getElementById('attendanceTitle').textContent='Edit Absensi · '+r.full_name;document.getElementById('attendanceId').value=r.id;document.getElementById('attendanceEmployee').value=r.employee_id;document.getElementById('attendanceEmployee').disabled=false;document.getElementById('attendanceDate').value=r.attendance_date;attendanceFields.forEach(f=>document.getElementById(f).value=timeShort(r[f]));document.getElementById('overtime_method').value=r.overtime_method||'hourly';document.getElementById('overtime_rate').value=Math.round(Number(r.overtime_rate||0));document.getElementById('overtime_amount').value=Math.round(Number(r.overtime_amount||0));document.getElementById('attendanceStatus').value=['permission','sick','absent'].includes(r.status)?r.status:'present';document.getElementById('attendanceNotes').value=r.notes||'';updateAttendanceOvertimeFields()}
function confirmAttendanceReview(button){document.getElementById('attendanceReviewId').value=button.dataset.id;document.getElementById('attendanceReviewIdentity').textContent=button.dataset.name+' · '+button.dataset.date;document.getElementById('attendanceReviewReason').textContent=button.dataset.reason;document.getElementById('attendanceReviewNote').value=''}
function updateAttendanceOvertimeFields(){
    const method=document.getElementById('overtime_method').value;
    const legacy=method==='hourly'&&(!overtimeEffectiveDate||document.getElementById('attendanceDate').value<overtimeEffectiveDate);
    const rateEnabled=method==='manual_hourly'||legacy;
    document.getElementById('attendanceRateField').hidden=!rateEnabled;
    document.getElementById('overtime_rate').disabled=!rateEnabled;
    document.getElementById('overtime_rate').required=rateEnabled;
    document.getElementById('attendanceAmountField').hidden=method!=='fixed';
    document.getElementById('overtime_amount').disabled=method!=='fixed';
    document.getElementById('overtime_amount').required=method==='fixed';
    document.getElementById('attendanceOvertimeHelp').textContent={
        pending:'Absensi tetap disimpan. Nilai lembur perlu diisi sebelum payroll diproses.',
        manual_hourly:'Tarif × jam dibayar, tanpa pengali. Sisa 40 menit atau lebih dibulatkan naik; di bawah 40 menit dibulatkan turun.',
        fixed:'Nominal total lembur untuk tanggal ini.',
        hourly:legacy?'Tarif lama per jam untuk tanggal sebelum rumus bulanan berlaku.':'Tarif otomatis dari upah bulanan acuan ÷ 173, lalu pengali 1,5× / 2×.'
    }[method];
}
const overtimeEffectiveDate=<?= json_encode(attendance_overtime_formula_effective_date($pdo)); ?>;
document.getElementById('overtime_method').addEventListener('change',updateAttendanceOvertimeFields);
document.getElementById('attendanceDate').addEventListener('change',updateAttendanceOvertimeFields);
updateAttendanceOvertimeFields();
function updateBulkOvertimeFields(){
    const method=document.getElementById('bulkOvertimeMethod').value;
    document.getElementById('bulkRateField').hidden=method!=='manual_hourly';
    document.getElementById('bulkOvertimeRate').disabled=method!=='manual_hourly';
    document.getElementById('bulkOvertimeRate').required=method==='manual_hourly';
    document.getElementById('bulkAmountField').hidden=method!=='fixed';
    document.getElementById('bulkOvertimeAmount').disabled=method!=='fixed';
    document.getElementById('bulkOvertimeAmount').required=method==='fixed';
    document.getElementById('bulkOvertimeHelp').textContent={
        manual_hourly:'Nilai lembur = tarif per jam × jam dibayar. Contoh: 2 jam × Rp18.000 = Rp36.000.',
        fixed:'Nominal yang Anda isi diterapkan pada setiap tanggal terpilih, bukan dibagi ke semua tanggal.',
        hourly:'Gunakan upah bulanan acuan ÷ 173 dan pengali 1,5× / 2×. Hanya berlaku pada/setelah tanggal efektif rumus bulanan.'
    }[method];
}
document.getElementById('bulkOvertimeMethod')?.addEventListener('change',updateBulkOvertimeFields);
if(document.getElementById('bulkOvertimeMethod')) updateBulkOvertimeFields();
const overtimeCheckboxes=Array.from(document.querySelectorAll('.overtime-checkbox'));
const bulkOvertimeButton=document.getElementById('bulkOvertimeButton');
function selectedOvertimeRows(){return overtimeCheckboxes.filter(checkbox=>checkbox.checked)}
function payableOvertimeHours(minutes){const whole=Math.floor(minutes/60);return whole+(minutes%60>=40?1:0)}
function updateBulkOvertimeSummary(){
    const selected=selectedOvertimeRows();
    const countElement=document.getElementById('bulkOvertimeCount');
    if(countElement) countElement.textContent=selected.length;
    if(bulkOvertimeButton) bulkOvertimeButton.disabled=selected.length===0;
    const hours=selected.reduce((total,checkbox)=>total+payableOvertimeHours(Number(checkbox.dataset.minutes||0)),0);
    const days=document.getElementById('bulkSummaryDays');
    const hoursElement=document.getElementById('bulkSummaryHours');
    if(days) days.textContent=selected.length;
    if(hoursElement) hoursElement.textContent=hours+' jam';
}
overtimeCheckboxes.forEach(checkbox=>checkbox.addEventListener('change',function(){
    if(this.checked){
        const selectedEmployee=selectedOvertimeRows().find(item=>item!==this)?.dataset.employeeId;
        if(selectedEmployee&&selectedEmployee!==this.dataset.employeeId){
            this.checked=false;
            window.alert('Pilih tanggal lembur dari satu karyawan yang sama.');
        }
    }
    updateBulkOvertimeSummary();
}));
document.getElementById('bulkOvertimeModal')?.addEventListener('show.bs.modal',function(event){
    const selected=selectedOvertimeRows();
    if(!selected.length){event.preventDefault();return}
    document.getElementById('bulkOvertimeEmployee').textContent=selected[0].dataset.employeeName;
    document.getElementById('bulkOvertimeDates').textContent=selected.map(checkbox=>checkbox.dataset.date).join(', ');
    document.getElementById('bulkOvertimeIds').innerHTML=selected.map(checkbox=>'<input type="hidden" name="attendance_ids[]" value="'+checkbox.value+'">').join('');
    updateBulkOvertimeSummary();
});
document.getElementById('bulkOvertimeForm')?.addEventListener('submit',function(event){
    const selected=selectedOvertimeRows();
    if(!selected.length){event.preventDefault();window.alert('Pilih minimal satu tanggal lembur.');return}
    if(!window.confirm('Simpan nilai lembur untuk '+selected.length+' tanggal terpilih? Nilai sebelumnya akan diperbarui.')) event.preventDefault();
});
</script>

<?php require_once __DIR__ . '/../../includes/footer.php'; ?>
