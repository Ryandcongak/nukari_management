<?php
// Exercise the actual POST handler with connection-local fixtures only.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
error_reporting(E_ALL);
ini_set('display_errors', '1');
require __DIR__ . '/../config/database.php';
require __DIR__ . '/../pages/attendances/helpers.php';
require __DIR__ . '/../includes/attendance_import_helper.php';
$pdo->exec("CREATE TEMPORARY TABLE employees (id INT PRIMARY KEY, full_name VARCHAR(100), employee_code VARCHAR(30), fingerprint_id VARCHAR(30), position VARCHAR(50), department VARCHAR(50), employment_status VARCHAR(20), salary_type VARCHAR(20), salary_amount DECIMAL(15,2), overtime_monthly_wage DECIMAL(15,2))");
$pdo->exec("INSERT INTO employees VALUES (1,'Karyawan Contoh','TEST-01','1','Staff','Workshop','active','daily',130000,NULL)");
// Copy the schema, never the business rows, into a connection-local table.
$ddl = $pdo->query('SHOW CREATE TABLE attendances')->fetch(PDO::FETCH_NUM)[1];
$ddl = preg_replace('/CREATE TABLE `attendances`/', 'CREATE TEMPORARY TABLE `attendances`', $ddl, 1);
$ddl = preg_replace('/^\s*CONSTRAINT [^\n]*\n/m', '', $ddl);
$ddl = preg_replace('/,\s*\)/', ')' , $ddl);
$pdo->exec($ddl);
$pdo->exec("CREATE TEMPORARY TABLE payrolls (id INT PRIMARY KEY,employee_id INT,period_start DATE,period_end DATE,status VARCHAR(20),is_locked INT,needs_recalculation INT,recalculation_reason TEXT,attendance_changed_at DATETIME,updated_at DATETIME)");
$i=$u=$s=0; $conflicts=[];
save_simple_import($pdo,1,'2026-12-24',['08:00:00','19:30:00'],attendance_import_defaults($pdo),$i,$u,$s,$conflicts);

foreach (['users','activity_logs'] as $fixtureTable) {
    $ddl = $pdo->query('SHOW CREATE TABLE ' . $fixtureTable)->fetch(PDO::FETCH_NUM)[1];
    $ddl = preg_replace('/^CREATE TABLE/', 'CREATE TEMPORARY TABLE', $ddl, 1);
    $ddl = preg_replace('/^\s*CONSTRAINT [^\n]*\n/m', '', $ddl);
    $ddl = preg_replace('/,\s*\)/', ')', $ddl);
    $pdo->exec($ddl);
}
$pdo->exec("INSERT INTO payrolls (id,employee_id,period_start,period_end,status,is_locked,needs_recalculation) VALUES (1,1,'2026-12-16','2027-01-15','draft',0,0)");
$scenario=$argv[1] ?? 'manual';
$attendanceId=(int)$pdo->query('SELECT id FROM attendances LIMIT 1')->fetchColumn();
session_start();
$_SESSION=['user_id'=>0,'role'=>'admin','name'=>'Test','csrf_token'=>'local-test-token'];
$_GET=['from'=>'2026-12-24','to'=>'2026-12-24'];
$_POST=['action'=>'bulk_overtime_save','csrf_token'=>'local-test-token','attendance_ids'=>[$attendanceId],'overtime_method'=>'manual_hourly','overtime_rate'=>'18.000'];
$expectedMethod='manual_hourly'; $expectedAmount=36000.0;
if ($scenario==='fixed') { $_POST['overtime_method']='fixed'; $_POST['overtime_amount']='42.000'; $expectedMethod='fixed'; $expectedAmount=42000.0; }
if ($scenario==='missing') { $_POST['overtime_rate']='0'; $expectedMethod='pending'; $expectedAmount=0.0; }
if ($scenario==='locked') { $pdo->exec("UPDATE payrolls SET is_locked=1"); $expectedMethod='pending'; $expectedAmount=0.0; }
if ($scenario==='edit') { $_POST=['action'=>'save','csrf_token'=>'local-test-token','id'=>$attendanceId,'employee_id'=>1,'attendance_date'=>'2026-12-24','check_in'=>'08:00','check_out'=>'19:30','overtime_method'=>'manual_hourly','overtime_rate'=>'18.000']; }
$_SERVER['REQUEST_METHOD']='POST';
$_SERVER['HTTP_HOST']='localhost:8888';
$_SERVER['SERVER_PORT']='8888';
$_SERVER['SCRIPT_NAME']='/nukari_management/pages/attendances/index.php';
$_SERVER['SCRIPT_FILENAME']=dirname(__DIR__).'/pages/attendances/index.php';
ob_start();
register_shutdown_function(static function () use ($pdo,$scenario,$expectedMethod,$expectedAmount): void {
    $output=ob_get_contents();
    while(ob_get_level()) ob_end_clean();
    $row=$pdo->query('SELECT * FROM attendances LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    if ($row['overtime_method']!==$expectedMethod || (float)$row['overtime_amount']!==$expectedAmount || str_contains((string)$output,'Fatal error:')) {
        fwrite(STDERR,'FAIL actual attendance POST: '.$scenario.'; method='.$row['overtime_method'].'; amount='.$row['overtime_amount']."\n");
        exit(1);
    }
    if (in_array($scenario,['manual','fixed','edit'],true) && (int)$pdo->query('SELECT needs_recalculation FROM payrolls WHERE id=1')->fetchColumn()!==1) {
        fwrite(STDERR,"FAIL draft payroll not invalidated\n"); exit(1);
    }
    echo 'Actual attendance POST passed: '.$scenario." (temporary tables only)\n";
});
require __DIR__ . '/../pages/attendances/index.php';
