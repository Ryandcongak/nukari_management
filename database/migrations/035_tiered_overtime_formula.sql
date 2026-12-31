-- Rumus lembur hari kerja biasa berlaku prospektif mulai tanggal efektif.
-- Nilai lembur historis tetap tersimpan sebagai snapshot pada attendances.

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='employees' AND COLUMN_NAME='overtime_monthly_wage'),
    'SELECT 1',
    'ALTER TABLE employees ADD COLUMN overtime_monthly_wage DECIMAL(15,2) NULL AFTER salary_amount'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payroll_settings' AND COLUMN_NAME='overtime_formula_effective_date'),
    'SELECT 1',
    'ALTER TABLE payroll_settings ADD COLUMN overtime_formula_effective_date DATE NULL AFTER default_overtime_fixed_amount'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

UPDATE payroll_settings
SET overtime_formula_effective_date = '2026-11-25'
WHERE overtime_formula_effective_date IS NULL;
