ALTER TABLE bots ADD COLUMN owner_id TEXT REFERENCES users (id);

UPDATE bots
SET owner_id = (
    SELECT id FROM users WHERE role = 'admin' ORDER BY created_at, id LIMIT 1
)
WHERE owner_id IS NULL;
