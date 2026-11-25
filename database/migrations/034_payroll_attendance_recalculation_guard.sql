-- Tandai snapshot payroll Draft yang kedaluwarsa setelah absensi berubah.
-- Idempotent karena helper aplikasi dapat membuat kolom saat runtime.

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND COLUMN_NAME='needs_recalculation'),
    'SELECT 1',
    'ALTER TABLE payrolls ADD COLUMN needs_recalculation TINYINT(1) NOT NULL DEFAULT 0 AFTER is_locked'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND COLUMN_NAME='recalculation_reason'),
    'SELECT 1',
    'ALTER TABLE payrolls ADD COLUMN recalculation_reason VARCHAR(255) NULL AFTER needs_recalculation'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND COLUMN_NAME='attendance_changed_at'),
    'SELECT 1',
    'ALTER TABLE payrolls ADD COLUMN attendance_changed_at DATETIME NULL AFTER recalculation_reason'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND COLUMN_NAME='last_recalculated_at'),
    'SELECT 1',
    'ALTER TABLE payrolls ADD COLUMN last_recalculated_at DATETIME NULL AFTER attendance_changed_at'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

SET @nukari_sql = IF(
    EXISTS(SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND INDEX_NAME='idx_payroll_needs_recalculation'),
    'SELECT 1',
    'ALTER TABLE payrolls ADD KEY idx_payroll_needs_recalculation (status, is_locked, needs_recalculation)'
);
PREPARE nukari_stmt FROM @nukari_sql;
EXECUTE nukari_stmt;
DEALLOCATE PREPARE nukari_stmt;

UPDATE payrolls
SET last_recalculated_at = COALESCE(updated_at, created_at)
WHERE last_recalculated_at IS NULL;
