-- Hide paid packages from the customer's profile without deleting payment records.
CREATE TABLE IF NOT EXISTS `psyspace_rk_package_hidden` (
    `order_id` BIGINT UNSIGNED NOT NULL,
    `hidden_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`order_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
