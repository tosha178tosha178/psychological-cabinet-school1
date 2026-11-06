-- PsySpace: базовые классные папки на 2026–2027 учебный год.
-- Идемпотентная миграция: существующие классы не дублируются.
-- Добавляет 1А–4Б и сохраняет полный перечень 1–11 классов.
-- Запустить один раз в базе u3674659_psyspace через phpMyAdmin.

INSERT INTO classes (name, academic_year, is_active)
SELECT requested.name, '2026-2027', 1
FROM (
  SELECT '1А' AS name UNION ALL
  SELECT '1Б' UNION ALL
  SELECT '2А' UNION ALL
  SELECT '2Б' UNION ALL
  SELECT '3А' UNION ALL
  SELECT '3Б' UNION ALL
  SELECT '4А' UNION ALL
  SELECT '4Б' UNION ALL
  SELECT '5А' UNION ALL
  SELECT '5Б' UNION ALL
  SELECT '6А' UNION ALL
  SELECT '6Б' UNION ALL
  SELECT '7А' UNION ALL
  SELECT '7Б' UNION ALL
  SELECT '8А' UNION ALL
  SELECT '8Б' UNION ALL
  SELECT '9А' UNION ALL
  SELECT '9Б' UNION ALL
  SELECT '10' UNION ALL
  SELECT '11'
) AS requested
WHERE NOT EXISTS (
  SELECT 1
  FROM classes existing
  WHERE existing.name = requested.name
    AND existing.academic_year = '2026-2027'
);
