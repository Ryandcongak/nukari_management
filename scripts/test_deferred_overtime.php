<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/attendance_import_helper.php';

function check_overtime(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejects_overtime(callable $operation, string $message): void
{
    try {
        $operation();
    } catch (RuntimeException | InvalidArgumentException $e) {
        return;
    }
    throw new RuntimeException($message);
}

$input = ['attendance_date'=>'2026-12-01', 'check_in'=>'08:00', 'check_out'=>'19:30'];
$pending = attendance_simple_calculate($input + ['overtime_method'=>'pending', 'overtime_rate'=>18000, 'overtime_amount'=>99999]);
check_overtime($pending['attendance_day_value'] === 1.0 && $pending['overtime_minutes'] === 120, 'Deferred import must retain attendance and overtime duration.');
check_overtime($pending['overtime_amount'] === 0.0 && $pending['overtime_rate'] === 0.0 && attendance_overtime_is_pending($pending), 'Pending values must not masquerade as calculated overtime.');
rejects_overtime(fn() => attendance_assert_overtime_complete($pending + ['attendance_date'=>'2026-12-01'], 'Test'), 'Payroll must reject pending overtime.');
foreach (['legacy', 'tiered'] as $formula) {
    $manual = attendance_simple_calculate($input + ['overtime_method'=>'manual_hourly', 'overtime_rate'=>18000, 'overtime_formula'=>$formula]);
    check_overtime($manual['overtime_amount'] === 36000.0, 'Manual rate must remain 18,000 × 2 even after monthly formula effective date.');
    attendance_assert_overtime_complete($manual, 'Test');
}
$fixed = attendance_simple_calculate($input + ['overtime_method'=>'fixed', 'overtime_amount'=>42000]);
check_overtime($fixed['overtime_amount'] === 42000.0, 'Fixed total must not be multiplied by hours.');
$explicitZero = attendance_simple_calculate($input + ['overtime_method'=>'fixed', 'overtime_amount'=>0]);
attendance_assert_overtime_complete($explicitZero, 'Test');
$noOvertime = attendance_simple_calculate(['check_in'=>'08:00', 'check_out'=>'17:00', 'overtime_method'=>'pending']);
attendance_assert_overtime_complete($noOvertime, 'Test');
rejects_overtime(fn() => attendance_simple_calculate($input + ['overtime_method'=>'manual_hourly', 'overtime_rate'=>0]), 'Missing manual rate must be rejected.');
rejects_overtime(fn() => attendance_simple_calculate($input + ['overtime_method'=>'unknown']), 'Unknown methods must not silently become hourly.');
rejects_overtime(fn() => attendance_simple_calculate($input + ['overtime_method'=>'hourly', 'overtime_formula'=>'tiered']), 'Monthly method must still validate its wage.');
foreach (['18000', '18.000', '18000.00', '18.000,00'] as $money) {
    check_overtime(attendance_overtime_money($money) === 18000.0, 'Money format not parsed correctly: ' . $money);
}
foreach (['-18000', 'abc', '1e999'] as $money) {
    rejects_overtime(fn() => attendance_overtime_money($money), 'Invalid money accepted.');
}
foreach ([39=>0, 40=>18000, 99=>18000, 100=>36000] as $minutes=>$amount) {
    check_overtime(attendance_overtime_amount_for_minutes($minutes, 'manual_hourly', 18000, 0) === (float)$amount, 'Existing rounding rules changed.');
}
echo "Deferred overtime calculation tests passed.\n";

if (!in_array('--db', $argv ?? [], true)) exit(0);
require_once __DIR__ . '/../config/database.php';

// Connection-local temporary tables shadow production tables. No business rows
// are read or changed; all fixtures disappear when this connection closes.
$pdo->exec("CREATE TEMPORARY TABLE employees (id INT PRIMARY KEY, full_name VARCHAR(100), salary_type VARCHAR(20), salary_amount DECIMAL(15,2), overtime_monthly_wage DECIMAL(15,2))");
$pdo->exec("CREATE TEMPORARY TABLE attendances (
    id INT AUTO_INCREMENT PRIMARY KEY, employee_id INT NOT NULL, attendance_date DATE NOT NULL,
    morning_in TIME, morning_out TIME, afternoon_in TIME, afternoon_out TIME, overtime_in TIME, overtime_out TIME,
    check_in TIME, check_out TIME, late_minutes INT, early_leave_minutes INT, work_minutes INT,
    overtime_minutes INT, overtime_method VARCHAR(20), overtime_rate DECIMAL(15,2), overtime_amount DECIMAL(15,2),
    raw_scan_times TEXT, status VARCHAR(20), attendance_type VARCHAR(30), attendance_day_value DECIMAL(3,1),
    notes TEXT, source VARCHAR(30), reviewed_at DATETIME, reviewed_by INT, review_note TEXT, updated_at DATETIME,
    UNIQUE KEY employee_date (employee_id,attendance_date)
)");
$pdo->exec("CREATE TEMPORARY TABLE payrolls (id INT PRIMARY KEY, employee_id INT, period_start DATE, period_end DATE, status VARCHAR(20), is_locked INT DEFAULT 0, needs_recalculation INT DEFAULT 0, recalculation_reason VARCHAR(255), attendance_changed_at DATETIME, last_recalculated_at DATETIME, updated_at DATETIME)");
$pdo->exec("CREATE TEMPORARY TABLE payroll_settings (id INT PRIMARY KEY, overtime_formula_effective_date DATE)");
$pdo->exec("INSERT INTO employees VALUES (1,'Deferred overtime test','daily',130000,NULL)");
$pdo->exec("INSERT INTO payroll_settings VALUES (1,'2026-10-16')");
$pdo->exec("INSERT INTO payrolls (id,employee_id,period_start,period_end,status) VALUES (1,1,'2026-11-16','2026-12-15','draft')");

$imported = $updated = $skipped = 0;
$conflicts = [];
$defaults = attendance_import_defaults($pdo);
$read = static fn(string $date): array => $pdo->query("SELECT * FROM attendances WHERE attendance_date=" . $pdo->quote($date))->fetch(PDO::FETCH_ASSOC);
$import = static function (string $date, array $scans) use ($pdo, $defaults, &$imported, &$updated, &$skipped, &$conflicts): void {
    save_simple_import($pdo, 1, $date, $scans, $defaults, $imported, $updated, $skipped, $conflicts);
};
try {
    $pdo->beginTransaction();
    $import('2026-12-01', ['19:30:00','08:00:00']);
    $import('2026-12-02', ['08:00:00','18:30:00']);
    $import('2026-12-03', ['08:00:00','17:00:00']);
    check_overtime($imported === 3 && attendance_overtime_is_pending($read('2026-12-01')), 'Import without a monthly wage failed.');
    check_overtime((int)$read('2026-12-01')['overtime_minutes'] === 120, 'Imported duration lost.');
    check_overtime((int)$pdo->query('SELECT needs_recalculation FROM payrolls WHERE id=1')->fetchColumn() === 1, 'Import must invalidate draft payroll.');
    rejects_overtime(fn() => attendance_assert_period_overtime_complete($pdo, 1, '2026-11-16', '2026-12-15', 'Test'), 'Payment must reject pending values.');

    $import('2026-12-01', ['08:00:00','19:30:00']);
    check_overtime($updated === 1 && (int)$pdo->query('SELECT COUNT(*) FROM attendances')->fetchColumn() === 3, 'Reimport must update without duplication.');
    $policy = attendance_apply_employee_overtime_policy($pdo, 1, '2026-12-01', ['overtime_method'=>'manual_hourly','overtime_rate'=>18000]);
    $amount = attendance_overtime_amount_for_minutes(120, $policy['overtime_method'], $policy['overtime_rate'], 0, $policy['overtime_formula']);
    check_overtime($amount === 36000.0, 'Manual entry must work without employee wage.');
    $pdo->exec("UPDATE attendances SET overtime_method='manual_hourly',overtime_rate=18000,overtime_amount=36000 WHERE attendance_date='2026-12-01'");
    $pdo->exec("UPDATE attendances SET overtime_method='fixed',overtime_amount=25000 WHERE attendance_date='2026-12-02'");
    attendance_assert_period_overtime_complete($pdo, 1, '2026-11-16', '2026-12-15', 'Test');
    $import('2026-12-01', ['08:00:00','20:30:00']);
    check_overtime($read('2026-12-01')['overtime_method'] === 'manual_hourly' && (float)$read('2026-12-01')['overtime_amount'] === 54000.0, 'Reimport must preserve manually selected rate and method.');
    $import('2026-12-02', ['08:00:00','19:30:00']);
    check_overtime((float)$read('2026-12-02')['overtime_amount'] === 25000.0, 'Reimport must preserve fixed total.');

    $pdo->exec("UPDATE attendances SET overtime_method='hourly',overtime_rate=18000,overtime_amount=63000 WHERE attendance_date='2026-12-02'");
    $import('2026-12-02', ['08:00:00','19:30:00']);
    check_overtime((float)$read('2026-12-02')['overtime_amount'] === 63000.0, 'Reimport must retain an existing monthly-formula rate snapshot even without current wage.');
    $pdo->exec("UPDATE attendances SET overtime_rate=0 WHERE attendance_date='2026-12-02'");
    $import('2026-12-02', ['08:00:00','19:30:00']);
    check_overtime(attendance_overtime_is_pending($read('2026-12-02')), 'Reimport with missing monthly wage must defer calculation instead of failing.');

    $pdo->exec("UPDATE attendances SET source='manual_edit' WHERE attendance_date='2026-12-01'");
    $before = $read('2026-12-01');
    $import('2026-12-01', ['08:00:00','21:30:00']);
    check_overtime($skipped === 1 && $read('2026-12-01') === $before, 'Manual corrections must survive reimport.');
    $pdo->exec("UPDATE payrolls SET status='paid',is_locked=1 WHERE id=1");
    rejects_overtime(fn() => $import('2026-12-02', ['08:00:00','20:30:00']), 'Paid payroll must block import.');
    rejects_overtime(fn() => payroll_assert_attendance_range_editable($pdo, [1], '2026-12-01', '2026-12-02'), 'Paid payroll must block bulk overtime changes.');
    $pdo->exec("UPDATE payrolls SET status='draft' WHERE id=1");
    rejects_overtime(fn() => $import('2026-12-02', ['08:00:00','20:30:00']), 'Locked draft payroll must block import.');
    $pdo->rollBack();
    check_overtime((int)$pdo->query('SELECT COUNT(*) FROM attendances')->fetchColumn() === 0, 'Rollback must leave no attendance fixtures.');
} finally {
    if ($pdo->inTransaction()) $pdo->rollBack();
}
echo "Deferred overtime database tests passed (import, reimport, manual rate, fixed total, payroll guards, rollback; temporary tables only).\n";
