-- Terapkan rumus lembur bertingkat mulai periode payroll 16 Oktober 2026.
-- Snapshot nominal absensi diperbarui secara terpisah dan terkontrol.
UPDATE payroll_settings
SET overtime_formula_effective_date = '2026-10-16';

-- Record yang sudah memiliki snapshot tarif dapat dikonversi tanpa menebak
-- upah karyawan. Record tanpa tarif tetap 0 sampai upah acuannya dilengkapi.
UPDATE attendances a
SET a.overtime_amount = ROUND(
        CASE
            WHEN (
                FLOOR(a.overtime_minutes / 60)
                + CASE WHEN MOD(a.overtime_minutes, 60) >= 40 THEN 1 ELSE 0 END
            ) <= 0 THEN 0
            ELSE (a.overtime_rate * 1.5)
                + GREATEST(
                    (
                        FLOOR(a.overtime_minutes / 60)
                        + CASE WHEN MOD(a.overtime_minutes, 60) >= 40 THEN 1 ELSE 0 END
                    ) - 1,
                    0
                ) * a.overtime_rate * 2
        END,
        2
    ),
    a.updated_at = NOW()
WHERE a.attendance_date >= '2026-10-16'
  AND a.overtime_method = 'hourly'
  AND a.overtime_rate > 0
  AND NOT EXISTS (
      SELECT 1
      FROM payrolls p
      WHERE p.employee_id = a.employee_id
        AND a.attendance_date BETWEEN p.period_start AND p.period_end
        AND (p.status = 'paid' OR p.is_locked = 1)
  );

UPDATE payrolls p
SET p.needs_recalculation = 1,
    p.recalculation_reason = 'Rumus lembur 1,5x/2x berlaku mulai 16 Oktober 2026.',
    p.attendance_changed_at = NOW()
WHERE p.status = 'draft'
  AND p.is_locked = 0
  AND EXISTS (
      SELECT 1
      FROM attendances a
      WHERE a.employee_id = p.employee_id
        AND a.attendance_date BETWEEN p.period_start AND p.period_end
        AND a.attendance_date >= '2026-10-16'
        AND a.overtime_method = 'hourly'
        AND a.overtime_rate > 0
  );
