-- PsySpace: разрешить в одном фронтальном комплексе ссылки на разные типы сессий.
-- method_session_id может ссылаться на sociometry_sessions или method_test_sessions;
-- уникальность должна учитывать method_key, поскольку ID таблиц независимы.
ALTER TABLE front_test_methods
  DROP INDEX uq_front_test_method_session,
  ADD UNIQUE KEY uq_front_test_method_reference (method_key, method_session_id);
