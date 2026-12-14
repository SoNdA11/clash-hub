-- Opponent Riot IDs per Clash match (JSON array of up to 5 "GameName#TAG" strings)
-- and the server region used to build op.gg / u.gg / dpm.lol links.
ALTER TABLE clash_matches ADD COLUMN opponent_players VARCHAR(600) NOT NULL DEFAULT '[]' AFTER opponent;

INSERT INTO settings (name, value) VALUES ('scout_region', 'br');
