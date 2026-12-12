-- ─────────────────────────────────────────────────────────────────────────────
-- Mystic Level (former God Mayhem) — database migration
-- Run ONCE on EVERY world database (roadpvpo76_s1 … s6) before players can
-- earn Mystic XP. Safe to read; nothing is deleted. The web page and the admin
-- page also create these automatically the first time they are opened — if you
-- already opened the Mystic page on a world, skip that world (ALTER would fail
-- with "Duplicate column", which is harmless).
-- ─────────────────────────────────────────────────────────────────────────────

ALTER TABLE `god_mayhem`
  ADD COLUMN `mystic_exp`   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN `mystic_level` INT UNSIGNED    NOT NULL DEFAULT 0,
  ADD COLUMN `reset_count`  INT UNSIGNED    NOT NULL DEFAULT 0,
  ADD KEY `idx_mystic_level` (`mystic_level`);

CREATE TABLE IF NOT EXISTS `mystic_log` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `player_id`  INT UNSIGNED    NOT NULL,
  `action`     VARCHAR(16)     NOT NULL,
  `detail`     VARCHAR(500)    NOT NULL DEFAULT '',
  `points`     INT             NOT NULL DEFAULT 0,
  `mush`       INT             NOT NULL DEFAULT 0,
  `actor_id`   INT UNSIGNED    NOT NULL DEFAULT 0,
  `created_at` BIGINT          NOT NULL DEFAULT 0,
  KEY `idx_player` (`player_id`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional (you said nobody needs a refund because you are still on localhost):
-- start everyone fresh under the new points system.
-- DELETE FROM `god_mayhem_upgrades`;
-- UPDATE `god_mayhem` SET `spent_points` = 0;
