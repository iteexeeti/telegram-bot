CREATE TABLE IF NOT EXISTS `users` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `telegram_id` bigint(20) NOT NULL,
  `first_name` varchar(255) DEFAULT NULL,
  `username` varchar(255) DEFAULT NULL,
  `balance` decimal(20,8) DEFAULT 0.00000000,
  `referral_code` varchar(10) NOT NULL,
  `referrer_id` bigint(20) DEFAULT NULL,
  `joined_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  `last_spin` timestamp NULL DEFAULT NULL,
  `win_streak` int(11) DEFAULT 0,
  `is_banned` tinyint(1) DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `telegram_id` (`telegram_id`),
  UNIQUE KEY `referral_code` (`referral_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `games` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `player1_id` bigint(20) NOT NULL,
  `player2_id` bigint(20) DEFAULT NULL,
  `stake` decimal(20,8) NOT NULL,
  `p1_move` enum('rock','paper','scissors') DEFAULT NULL,
  `p2_move` enum('rock','paper','scissors') DEFAULT NULL,
  `winner_id` bigint(20) DEFAULT NULL,
  `status` enum('waiting','active','finished','cancelled') DEFAULT 'waiting',
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `transactions` (
  `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` bigint(20) NOT NULL,
  `type` enum('deposit','withdraw','game_win','game_fee','referral','bonus','spin_reward','adjustment') NOT NULL,
  `amount` decimal(20,8) NOT NULL,
  `status` enum('pending','approved','rejected','completed') DEFAULT 'completed',
  `tx_hash` varchar(255) DEFAULT NULL,
  `details` text DEFAULT NULL,
  `created_at` timestamp DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `stats` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `total_fees_collected` decimal(20,8) DEFAULT 0.00000000,
  `insurance_fund` decimal(20,8) DEFAULT 0.00000000,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `stats` (`id`, `total_fees_collected`, `insurance_fund`) SELECT 1, 0, 0 WHERE NOT EXISTS (SELECT * FROM `stats`);