-- Универсальный конструктор авторских и стандартизированных методик PsySpace.
-- Выполнить один раз в базе u3674659_psyspace через phpMyAdmin.

CREATE TABLE IF NOT EXISTS method_catalog_folders (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 parent_id BIGINT UNSIGNED DEFAULT NULL,
 group_key ENUM('author','standardized') NOT NULL,
 title VARCHAR(120) NOT NULL,
 sort_order INT NOT NULL DEFAULT 0,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 KEY idx_method_folder_parent (parent_id, sort_order, title),
 KEY idx_method_folder_group (group_key),
 CONSTRAINT fk_method_folder_parent FOREIGN KEY (parent_id) REFERENCES method_catalog_folders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS custom_method_definitions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 method_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 folder_id BIGINT UNSIGNED NOT NULL,
 title VARCHAR(150) NOT NULL,
 description TEXT NOT NULL,
 age VARCHAR(80) NOT NULL DEFAULT 'По возрасту',
 definition_json JSON NOT NULL,
 is_visible TINYINT(1) NOT NULL DEFAULT 1,
 created_by BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 PRIMARY KEY (id),
 UNIQUE KEY uq_custom_method_key (method_key),
 KEY idx_custom_method_folder (folder_id, is_visible),
 CONSTRAINT fk_custom_method_folder FOREIGN KEY (folder_id) REFERENCES method_catalog_folders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
