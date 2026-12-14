-- Clash Hub initial schema (MariaDB 10.6+ / MySQL 8+)
-- All timestamps are stored in UTC (the app sets time_zone = '+00:00').
-- Every collaboratively edited table has a `version` column used for optimistic locking.

CREATE TABLE champions (
    id              INT UNSIGNED NOT NULL PRIMARY KEY,          -- Riot numeric key
    ddragon_id      VARCHAR(40)  NOT NULL UNIQUE,               -- e.g. "MonkeyKing"
    name            VARCHAR(60)  NOT NULL,
    title           VARCHAR(120) NOT NULL DEFAULT '',
    tags            VARCHAR(120) NOT NULL DEFAULT '',           -- comma separated (Fighter,Tank)
    image           VARCHAR(80)  NOT NULL,                      -- e.g. "MonkeyKing.png"
    ddragon_version VARCHAR(20)  NOT NULL,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_champions_name (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE users (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username           VARCHAR(32)  NOT NULL UNIQUE,
    display_name       VARCHAR(40)  NOT NULL,
    password_hash      VARCHAR(255) NOT NULL,
    role               ENUM('admin','strategist','member') NOT NULL DEFAULT 'member',
    primary_lane       ENUM('top','jungle','mid','adc','support') NULL,
    secondary_lane     ENUM('top','jungle','mid','adc','support') NULL,
    avatar_champion_id INT UNSIGNED NULL,
    is_active          TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at      DATETIME     NULL,
    version            INT UNSIGNED NOT NULL DEFAULT 1,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_users_avatar FOREIGN KEY (avatar_champion_id) REFERENCES champions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE invites (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    token_hash  CHAR(64)     NOT NULL UNIQUE,                   -- sha256 of the token; raw token shown once
    role        ENUM('admin','strategist','member') NOT NULL DEFAULT 'member',
    note        VARCHAR(80)  NOT NULL DEFAULT '',
    created_by  INT UNSIGNED NOT NULL,
    expires_at  DATETIME     NOT NULL,
    used_by     INT UNSIGNED NULL,
    used_at     DATETIME     NULL,
    revoked_at  DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_invites_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_invites_user    FOREIGN KEY (used_by)    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE password_resets (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    token_hash  CHAR(64)     NOT NULL UNIQUE,
    created_by  INT UNSIGNED NOT NULL,
    expires_at  DATETIME     NOT NULL,
    used_at     DATETIME     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_resets_user    FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_resets_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE login_attempts (
    id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username   VARCHAR(64) NOT NULL,
    ip         VARCHAR(45) NOT NULL,
    success    TINYINT(1)  NOT NULL DEFAULT 0,
    created_at DATETIME    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_attempts_user (username, created_at),
    INDEX idx_attempts_ip (ip, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE settings (
    name       VARCHAR(64)  NOT NULL PRIMARY KEY,
    value      TEXT         NOT NULL,
    updated_by INT UNSIGNED NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_settings_user FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A player is whoever plays in a lineup. It is either linked to a user account
-- or a guest created by a strategist/admin (user_id IS NULL).
CREATE TABLE players (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id        INT UNSIGNED NULL UNIQUE,
    name           VARCHAR(40)  NOT NULL,
    primary_lane   ENUM('top','jungle','mid','adc','support') NULL,
    secondary_lane ENUM('top','jungle','mid','adc','support') NULL,
    notes          VARCHAR(500) NOT NULL DEFAULT '',
    is_active      TINYINT(1)   NOT NULL DEFAULT 1,
    version        INT UNSIGNED NOT NULL DEFAULT 1,
    created_by     INT UNSIGNED NULL,
    updated_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_players_user    FOREIGN KEY (user_id)    REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_players_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_players_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE champion_pool_entries (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    player_id   INT UNSIGNED NOT NULL,
    champion_id INT UNSIGNED NOT NULL,
    lane        ENUM('top','jungle','mid','adc','support') NOT NULL,
    mastery     TINYINT UNSIGNED NOT NULL DEFAULT 3,            -- 1..5 confidence
    priority    SMALLINT UNSIGNED NOT NULL DEFAULT 0,           -- lower = picked first
    notes       VARCHAR(500) NOT NULL DEFAULT '',
    version     INT UNSIGNED NOT NULL DEFAULT 1,
    created_by  INT UNSIGNED NULL,
    updated_by  INT UNSIGNED NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_pool (player_id, champion_id, lane),
    CONSTRAINT fk_pool_player   FOREIGN KEY (player_id)   REFERENCES players(id)   ON DELETE CASCADE,
    CONSTRAINT fk_pool_champion FOREIGN KEY (champion_id) REFERENCES champions(id) ON DELETE CASCADE,
    CONSTRAINT fk_pool_creator  FOREIGN KEY (created_by)  REFERENCES users(id)     ON DELETE SET NULL,
    CONSTRAINT fk_pool_updater  FOREIGN KEY (updated_by)  REFERENCES users(id)     ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE strategies (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(40)  NOT NULL UNIQUE,
    color      CHAR(7)      NOT NULL DEFAULT '#c8aa6e',
    created_by INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_strategies_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE compositions (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(80)  NOT NULL,
    description    TEXT         NOT NULL,
    game_plan      TEXT         NOT NULL,                       -- main strategy, free text
    strengths      TEXT         NOT NULL,
    weaknesses     TEXT         NOT NULL,
    win_conditions TEXT         NOT NULL,
    notes          TEXT         NOT NULL,
    parent_id      INT UNSIGNED NULL,                           -- duplicated from
    archived_at    DATETIME     NULL,
    version        INT UNSIGNED NOT NULL DEFAULT 1,
    created_by     INT UNSIGNED NULL,
    updated_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_comps_parent  FOREIGN KEY (parent_id)  REFERENCES compositions(id) ON DELETE SET NULL,
    CONSTRAINT fk_comps_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_comps_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE composition_strategies (
    composition_id INT UNSIGNED NOT NULL,
    strategy_id    INT UNSIGNED NOT NULL,
    PRIMARY KEY (composition_id, strategy_id),
    CONSTRAINT fk_cs_comp     FOREIGN KEY (composition_id) REFERENCES compositions(id) ON DELETE CASCADE,
    CONSTRAINT fk_cs_strategy FOREIGN KEY (strategy_id)    REFERENCES strategies(id)   ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE composition_slots (
    composition_id INT UNSIGNED NOT NULL,
    lane           ENUM('top','jungle','mid','adc','support') NOT NULL,
    champion_id    INT UNSIGNED NULL,
    player_id      INT UNSIGNED NULL,
    notes          VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (composition_id, lane),
    CONSTRAINT fk_cslot_comp     FOREIGN KEY (composition_id) REFERENCES compositions(id) ON DELETE CASCADE,
    CONSTRAINT fk_cslot_champion FOREIGN KEY (champion_id)    REFERENCES champions(id)    ON DELETE SET NULL,
    CONSTRAINT fk_cslot_player   FOREIGN KEY (player_id)      REFERENCES players(id)      ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE favorites (
    user_id        INT UNSIGNED NOT NULL,
    composition_id INT UNSIGNED NOT NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, composition_id),
    CONSTRAINT fk_fav_user FOREIGN KEY (user_id)        REFERENCES users(id)        ON DELETE CASCADE,
    CONSTRAINT fk_fav_comp FOREIGN KEY (composition_id) REFERENCES compositions(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE clash_events (
    id         INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name       VARCHAR(80)  NOT NULL,
    starts_on  DATE         NULL,
    notes      TEXT         NOT NULL,
    version    INT UNSIGNED NOT NULL DEFAULT 1,
    created_by INT UNSIGNED NULL,
    updated_by INT UNSIGNED NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_events_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_events_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE clash_matches (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    clash_event_id INT UNSIGNED NOT NULL,
    label          VARCHAR(80)  NOT NULL,                       -- e.g. "Round 1"
    opponent       VARCHAR(80)  NOT NULL DEFAULT '',
    notes          TEXT         NOT NULL,
    sort_order     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    version        INT UNSIGNED NOT NULL DEFAULT 1,
    created_by     INT UNSIGNED NULL,
    updated_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_matches_event   FOREIGN KEY (clash_event_id) REFERENCES clash_events(id) ON DELETE CASCADE,
    CONSTRAINT fk_matches_creator FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_matches_updater FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lineups (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name           VARCHAR(80)  NOT NULL,
    notes          TEXT         NOT NULL,
    composition_id INT UNSIGNED NULL,
    clash_event_id INT UNSIGNED NULL,
    parent_id      INT UNSIGNED NULL,
    archived_at    DATETIME     NULL,
    version        INT UNSIGNED NOT NULL DEFAULT 1,
    created_by     INT UNSIGNED NULL,
    updated_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_lineups_comp    FOREIGN KEY (composition_id) REFERENCES compositions(id) ON DELETE SET NULL,
    CONSTRAINT fk_lineups_event   FOREIGN KEY (clash_event_id) REFERENCES clash_events(id) ON DELETE SET NULL,
    CONSTRAINT fk_lineups_parent  FOREIGN KEY (parent_id)      REFERENCES lineups(id)      ON DELETE SET NULL,
    CONSTRAINT fk_lineups_creator FOREIGN KEY (created_by)     REFERENCES users(id)        ON DELETE SET NULL,
    CONSTRAINT fk_lineups_updater FOREIGN KEY (updated_by)     REFERENCES users(id)        ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE lineup_slots (
    lineup_id   INT UNSIGNED NOT NULL,
    lane        ENUM('top','jungle','mid','adc','support') NOT NULL,
    player_id   INT UNSIGNED NULL,
    champion_id INT UNSIGNED NULL,
    notes       VARCHAR(255) NOT NULL DEFAULT '',
    PRIMARY KEY (lineup_id, lane),
    CONSTRAINT fk_lslot_lineup   FOREIGN KEY (lineup_id)   REFERENCES lineups(id)   ON DELETE CASCADE,
    CONSTRAINT fk_lslot_player   FOREIGN KEY (player_id)   REFERENCES players(id)   ON DELETE SET NULL,
    CONSTRAINT fk_lslot_champion FOREIGN KEY (champion_id) REFERENCES champions(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- clash_match_id NULL = group-wide priority; otherwise specific to one Clash match.
CREATE TABLE draft_priorities (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    clash_match_id INT UNSIGNED NULL,
    champion_id    INT UNSIGNED NOT NULL,
    kind           ENUM('ban','pick','situational','avoid') NOT NULL,
    lane           ENUM('top','jungle','mid','adc','support') NULL,
    tier           TINYINT UNSIGNED NOT NULL DEFAULT 2,         -- 1 = must, 2 = high, 3 = consider
    sort_order     SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    reason         VARCHAR(500) NOT NULL DEFAULT '',
    version        INT UNSIGNED NOT NULL DEFAULT 1,
    created_by     INT UNSIGNED NULL,
    updated_by     INT UNSIGNED NULL,
    created_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_draft_scope (clash_match_id, kind),
    CONSTRAINT fk_draft_match    FOREIGN KEY (clash_match_id) REFERENCES clash_matches(id) ON DELETE CASCADE,
    CONSTRAINT fk_draft_champion FOREIGN KEY (champion_id)    REFERENCES champions(id)     ON DELETE CASCADE,
    CONSTRAINT fk_draft_creator  FOREIGN KEY (created_by)     REFERENCES users(id)         ON DELETE SET NULL,
    CONSTRAINT fk_draft_updater  FOREIGN KEY (updated_by)     REFERENCES users(id)         ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Audit trail + source of truth for client catch-up after missed realtime events.
CREATE TABLE activity_log (
    id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id    INT UNSIGNED NULL,
    entity_type VARCHAR(32)  NOT NULL,
    entity_id   INT UNSIGNED NULL,
    action      VARCHAR(16)  NOT NULL,                          -- created | updated | deleted
    summary     VARCHAR(255) NOT NULL DEFAULT '',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_activity_entity (entity_type, entity_id),
    CONSTRAINT fk_activity_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
