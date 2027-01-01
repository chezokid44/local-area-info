CREATE TABLE forum_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(60) NOT NULL,
    description VARCHAR(200) NOT NULL DEFAULT '',
    position INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE topics (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    category_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    title VARCHAR(120) NOT NULL,
    pinned TINYINT(1) NOT NULL DEFAULT 0,
    locked TINYINT(1) NOT NULL DEFAULT 0,
    hidden TINYINT(1) NOT NULL DEFAULT 0,
    replies INT UNSIGNED NOT NULL DEFAULT 0,
    last_post_at DATETIME NOT NULL,
    created_at DATETIME NOT NULL,
    KEY ix_topics_list (hidden, category_id, pinned, last_post_at),
    CONSTRAINT fk_topics_category FOREIGN KEY (category_id) REFERENCES forum_categories (id),
    CONSTRAINT fk_topics_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The first post in a topic is what the topic says; the rest are replies
CREATE TABLE posts (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    topic_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    body TEXT NOT NULL,
    hidden TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    edited_at DATETIME NULL,
    KEY ix_posts_topic (topic_id, id),
    KEY ix_posts_user (user_id),
    CONSTRAINT fk_posts_topic FOREIGN KEY (topic_id) REFERENCES topics (id) ON DELETE CASCADE,
    CONSTRAINT fk_posts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE photos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('gallery','news') NOT NULL DEFAULT 'gallery',
    user_id INT UNSIGNED NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(1000) NOT NULL DEFAULT '',
    village ENUM('both','cheslyn_hay','great_wyrley') NOT NULL DEFAULT 'both',
    year SMALLINT UNSIGNED NULL,
    -- Name of the files in app/storage/photos, without the ending
    file CHAR(32) NOT NULL,
    width SMALLINT UNSIGNED NOT NULL,
    height SMALLINT UNSIGNED NOT NULL,
    status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    created_at DATETIME NOT NULL,
    KEY ix_photos_list (kind, status, id),
    KEY ix_photos_user (user_id),
    CONSTRAINT fk_photos_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE news ADD COLUMN photo_id INT UNSIGNED NULL,
    ADD CONSTRAINT fk_news_photo FOREIGN KEY (photo_id) REFERENCES photos (id) ON DELETE SET NULL;

CREATE TABLE reports (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    type ENUM('post','photo','event','business') NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    -- NULL when the person was not logged in
    user_id INT UNSIGNED NULL,
    reason VARCHAR(500) NOT NULL,
    status ENUM('open','closed') NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL,
    KEY ix_reports_open (status, type, item_id),
    CONSTRAINT fk_reports_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO forum_categories (name, description, position) VALUES
    ('Village chat', 'Anything and everything about Cheslyn Hay and Great Wyrley.', 1),
    ('Questions and recommendations', 'Ask for a good plumber, a dog walker or the bin day.', 2),
    ('Lost and found', 'Pets, keys and anything else that has gone missing or turned up.', 3),
    ('For sale and wanted', 'Buy, sell, swap or give away.', 4),
    ('Local history and memories', 'The pits, the schools, the shops and the people.', 5);
