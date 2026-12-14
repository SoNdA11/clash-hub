-- Guest players (no account) can have a photo and a champion avatar too, set by strategists/admins.
-- Account players keep using the columns on users.
ALTER TABLE players
    ADD COLUMN avatar_champion_id INT UNSIGNED NULL AFTER notes,
    ADD COLUMN avatar_file CHAR(37) NULL AFTER avatar_champion_id,
    ADD CONSTRAINT fk_players_avatar FOREIGN KEY (avatar_champion_id) REFERENCES champions(id) ON DELETE SET NULL;
