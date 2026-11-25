<?php

if (!function_exists('payroll_freshness_column_exists')) {
    function payroll_freshness_column_exists(PDO $pdo, string $column): bool
    {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND COLUMN_NAME=:column");
        $stmt->execute([':column' => $column]);
        return (bool)$stmt->fetchColumn();
    }
}

if (!function_exists('payroll_ensure_freshness_schema')) {
    function payroll_ensure_freshness_schema(PDO $pdo): void
    {
        $columns = [
            'needs_recalculation' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER is_locked",
            'recalculation_reason' => "VARCHAR(255) NULL AFTER needs_recalculation",
            'attendance_changed_at' => "DATETIME NULL AFTER recalculation_reason",
            'last_recalculated_at' => "DATETIME NULL AFTER attendance_changed_at",
        ];

        foreach ($columns as $column => $definition) {
            if (!payroll_freshness_column_exists($pdo, $column)) {
                $pdo->exec("ALTER TABLE payrolls ADD COLUMN {$column} {$definition}");
            }
        }

        $indexStmt = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payrolls' AND INDEX_NAME='idx_payroll_needs_recalculation'");
        if (!(bool)$indexStmt->fetchColumn()) {
            $pdo->exec("ALTER TABLE payrolls ADD KEY idx_payroll_needs_recalculation (status, is_locked, needs_recalculation)");
        }
    }
}

if (!function_exists('payroll_assert_attendance_editable')) {
    function payroll_assert_attendance_editable(PDO $pdo, int $employeeId, string $date, string $action = 'diubah'): void
    {
        $stmt = $pdo->prepare("
            SELECT id, status, is_locked
            FROM payrolls
            WHERE employee_id = :employee_id
              AND :attendance_date BETWEEN period_start AND period_end
            FOR UPDATE
        ");
        $stmt->execute([
            ':employee_id' => $employeeId,
            ':attendance_date' => $date,
        ]);

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payroll) {
            if (($payroll['status'] ?? '') === 'paid' || !empty($payroll['is_locked'])) {
                throw new RuntimeException('Absensi ' . $date . ' tidak dapat ' . $action . ' karena payroll sudah dibayar atau dikunci. Unlock payroll terlebih dahulu.');
            }
        }
    }
}

if (!function_exists('payroll_assert_attendance_range_editable')) {
    function payroll_assert_attendance_range_editable(PDO $pdo, array $employeeIds, string $from, string $to, string $action = 'diubah'): void
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$employeeIds) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $stmt = $pdo->prepare("
            SELECT id, status, is_locked
            FROM payrolls
            WHERE employee_id IN ({$placeholders})
              AND period_start <= ?
              AND period_end >= ?
            FOR UPDATE
        ");
        $stmt->execute(array_merge($employeeIds, [$to, $from]));

        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $payroll) {
            if (($payroll['status'] ?? '') === 'paid' || !empty($payroll['is_locked'])) {
                throw new RuntimeException('Absensi periode ' . $from . ' s.d. ' . $to . ' tidak dapat ' . $action . ' karena payroll sudah dibayar atau dikunci. Unlock payroll terlebih dahulu.');
            }
        }
    }
}

if (!function_exists('payroll_mark_attendance_changed')) {
    function payroll_mark_attendance_changed(PDO $pdo, int $employeeId, string $date, string $reason): int
    {
        $reason = mb_substr(trim($reason), 0, 255);
        $stmt = $pdo->prepare("
            UPDATE payrolls
            SET needs_recalculation = 1,
                recalculation_reason = :reason,
                attendance_changed_at = NOW(),
                updated_at = NOW()
            WHERE employee_id = :employee_id
              AND :attendance_date BETWEEN period_start AND period_end
              AND status = 'draft'
              AND COALESCE(is_locked, 0) = 0
        ");
        $stmt->execute([
            ':reason' => $reason !== '' ? $reason : 'Data absensi berubah setelah payroll dibuat.',
            ':employee_id' => $employeeId,
            ':attendance_date' => $date,
        ]);
        return $stmt->rowCount();
    }
}

if (!function_exists('payroll_mark_attendance_range_changed')) {
    function payroll_mark_attendance_range_changed(PDO $pdo, array $employeeIds, string $from, string $to, string $reason): int
    {
        $employeeIds = array_values(array_unique(array_filter(array_map('intval', $employeeIds))));
        if (!$employeeIds) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $stmt = $pdo->prepare("
            UPDATE payrolls
            SET needs_recalculation = 1,
                recalculation_reason = ?,
                attendance_changed_at = NOW(),
                updated_at = NOW()
            WHERE employee_id IN ({$placeholders})
              AND period_start <= ?
              AND period_end >= ?
              AND status = 'draft'
              AND COALESCE(is_locked, 0) = 0
        ");
        $stmt->execute(array_merge([
            mb_substr(trim($reason), 0, 255),
        ], $employeeIds, [$to, $from]));
        return $stmt->rowCount();
    }
}

if (!function_exists('payroll_clear_recalculation_flag')) {
    function payroll_clear_recalculation_flag(PDO $pdo, int $payrollId): void
    {
        $stmt = $pdo->prepare("
            UPDATE payrolls
            SET needs_recalculation = 0,
                recalculation_reason = NULL,
                attendance_changed_at = NULL,
                last_recalculated_at = NOW()
            WHERE id = :id
              AND status = 'draft'
              AND COALESCE(is_locked, 0) = 0
        ");
        $stmt->execute([':id' => $payrollId]);
    }
}
