-- Optional uploaded profile photo (re-encoded WebP stored in storage/avatars, never in public/).
ALTER TABLE users ADD COLUMN avatar_file CHAR(37) NULL AFTER avatar_champion_id;
