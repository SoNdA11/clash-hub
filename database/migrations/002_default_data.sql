-- Default strategy categories (open list: users can add more) and group settings.
INSERT INTO strategies (name, color) VALUES
  ('Engage', '#e0533d'), ('Team Fight', '#c8aa6e'), ('Poke', '#4fb3d9'),
  ('Pick Off', '#a36ee0'), ('Split Push', '#5fbf6a'), ('Protect the Carry', '#e0b84f'),
  ('Wombo Combo', '#e07ab8');

INSERT INTO settings (name, value) VALUES
  ('group_name', 'Clash Hub'),
  ('members_can_edit_all_compositions', '1'),
  ('members_can_edit_priorities', '1'),
  ('ddragon_version', '');
