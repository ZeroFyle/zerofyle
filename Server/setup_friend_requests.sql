-- ============================================================================
-- SQL Setup: Tabelle 'friend_requests' (Freundschaftsanfragen mit Bestätigung)
-- Host: 10.35.47.64
-- Datenbank: k476178_zerofyle
-- ============================================================================

CREATE TABLE IF NOT EXISTS `friend_requests` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `sender_email` VARCHAR(120) NOT NULL,
    `sender_username` VARCHAR(64) NOT NULL,
    `receiver_email` VARCHAR(120) NOT NULL,
    `receiver_username` VARCHAR(64) NOT NULL,
    `status` VARCHAR(20) DEFAULT 'pending', -- 'pending', 'accepted', 'rejected'
    `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `unique_pair` (`sender_email`, `receiver_email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
