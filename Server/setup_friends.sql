-- ============================================================================
-- SQL Setup: Tabelle 'user' & Tabelle 'friends'
-- Host: 10.35.47.64
-- Datenbank: k476178_zerofyle
-- ============================================================================

CREATE TABLE IF NOT EXISTS `user` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `username` VARCHAR(64) NOT NULL UNIQUE,
    `password` VARCHAR(255) NOT NULL,
    `email` VARCHAR(120) NOT NULL UNIQUE,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `friends` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `user_email` VARCHAR(120) NOT NULL,
    `friend_email` VARCHAR(120) NOT NULL,
    `friend_username` VARCHAR(64) NOT NULL,
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_pair` (`user_email`, `friend_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Benutzer einfügen
INSERT INTO `user` (`username`, `password`, `email`)
VALUES 
    ('admin', '123456', 'admin@zerofyle.de')
ON DUPLICATE KEY UPDATE `email` = VALUES(`email`);
