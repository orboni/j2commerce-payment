-- 1.0.2: when an order was paid (or its payment left the chain), so the cron reads it back for two days.
ALTER TABLE `#__orboni_j2commerce` ADD COLUMN `settled_at` int NOT NULL DEFAULT 0, ADD KEY `idx_settled` (`settled_at`);
-- Orders 1.0.1 saw paid in the last two weeks are read back for two days from the update.
UPDATE `#__orboni_j2commerce` SET `settled_at` = UNIX_TIMESTAMP() WHERE `open` = 0 AND `data` LIKE '%"paid_session":"cs\_%' AND `created_at` > UNIX_TIMESTAMP() - 1209600;
