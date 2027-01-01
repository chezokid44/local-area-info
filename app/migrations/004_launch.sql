-- Messages from the contact page, and what the daily tidy-up needs
CREATE TABLE messages (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(190) NOT NULL,
    topic ENUM('general','decision','safety','privacy','listing') NOT NULL,
    body VARCHAR(3000) NOT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    KEY ix_messages_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE posts ADD COLUMN hidden_at DATETIME NULL;

ALTER TABLE photos ADD COLUMN hidden_at DATETIME NULL;

INSERT INTO settings (name, value) VALUES ('operator_name', ''), ('last_tidy', '2000-01-01 00:00:00');
