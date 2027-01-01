CREATE TABLE news (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    summary VARCHAR(300) NOT NULL,
    body TEXT NOT NULL,
    village ENUM('both','cheslyn_hay','great_wyrley') NOT NULL DEFAULT 'both',
    -- NULL while it is a draft
    published_at DATETIME NULL,
    author_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY ix_news_published (published_at),
    CONSTRAINT fk_news_author FOREIGN KEY (author_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE events (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(120) NOT NULL,
    description TEXT NOT NULL,
    venue VARCHAR(190) NOT NULL,
    village ENUM('both','cheslyn_hay','great_wyrley') NOT NULL DEFAULT 'both',
    -- Times here are UK local time, not UTC, so a 7pm club stays at 7pm when the clocks change
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    repeats ENUM('no','weekly','fortnightly','monthly') NOT NULL DEFAULT 'no',
    repeat_until DATE NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY ix_events_when (status, starts_at),
    KEY ix_events_user (user_id),
    CONSTRAINT fk_events_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE businesses (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    category VARCHAR(40) NOT NULL,
    description TEXT NOT NULL,
    address VARCHAR(190) NOT NULL DEFAULT '',
    town VARCHAR(40) NOT NULL,
    postcode VARCHAR(8) NOT NULL,
    miles DECIMAL(5,1) NOT NULL,
    phone VARCHAR(30) NOT NULL DEFAULT '',
    email VARCHAR(190) NOT NULL DEFAULT '',
    website VARCHAR(190) NOT NULL DEFAULT '',
    hours VARCHAR(500) NOT NULL DEFAULT '',
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    -- NULL means nobody has claimed it yet
    owner_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    KEY ix_businesses_list (status, category, town),
    KEY ix_businesses_owner (owner_id),
    CONSTRAINT fk_businesses_owner FOREIGN KEY (owner_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE business_claims (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    business_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    proof VARCHAR(1000) NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL,
    KEY ix_claims_status (status),
    CONSTRAINT fk_claims_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE CASCADE,
    CONSTRAINT fk_claims_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What a listing said before each edit, so staff can undo it
CREATE TABLE business_changes (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    business_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    before_json TEXT NOT NULL,
    created_at DATETIME NOT NULL,
    KEY ix_changes_business (business_id),
    CONSTRAINT fk_changes_business FOREIGN KEY (business_id) REFERENCES businesses (id) ON DELETE CASCADE,
    CONSTRAINT fk_changes_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE postcodes (
    postcode VARCHAR(8) NOT NULL PRIMARY KEY,
    latitude DECIMAL(9,6) NOT NULL,
    longitude DECIMAL(9,6) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE blocked_words (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    word VARCHAR(50) NOT NULL,
    -- 1 also blocks the word inside a longer one; 0 only matches it as a whole word
    inside TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uq_blocked_word (word)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (name, value) VALUES ('radius_miles', '10');

-- A starting list. Staff can add and remove words in the admin area.
INSERT INTO blocked_words (word, inside) VALUES
    ('fuck', 1), ('shit', 1), ('cunt', 0), ('cunts', 0), ('wank', 1), ('bollock', 1), ('bastard', 1), ('bitch', 1),
    ('twat', 0), ('twats', 0), ('prick', 0), ('pricks', 0), ('piss', 0), ('pissed', 0), ('arse', 0), ('arsehole', 1),
    ('asshole', 1), ('dickhead', 1), ('knobhead', 1), ('bellend', 1), ('tosser', 1), ('slag', 0), ('slut', 0), ('sluts', 0),
    ('whore', 1), ('motherfuck', 1), ('nigger', 1), ('nigga', 1), ('paki', 0), ('pakis', 0), ('chink', 0), ('chinky', 0),
    ('coon', 0), ('coons', 0), ('spastic', 0), ('retard', 0), ('retards', 0), ('faggot', 1), ('poof', 0), ('tranny', 0),
    ('trannies', 0), ('pikey', 0), ('pikeys', 0), ('gyppo', 0), ('kike', 0), ('rapist', 0), ('paedo', 0), ('porn', 1);
