ALTER TABLE psyspace_store_demo_tests
  ADD COLUMN connections_open TINYINT(1) NOT NULL DEFAULT 1 AFTER status,
  ADD COLUMN connected_at DATETIME NULL AFTER connections_open;
