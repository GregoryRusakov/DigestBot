-- Для общего подключения сохраняем наибольший лимит среди привязанных ботов.
ALTER TABLE credentials ADD COLUMN gigachat_max_tokens INTEGER NOT NULL DEFAULT 20000;

UPDATE credentials
SET gigachat_max_tokens = COALESCE(
    (SELECT MAX(b.gigachat_max_tokens) FROM bots b
     WHERE b.gigachat_credential_id = credentials.id
       AND b.deleted_at IS NULL AND b.gigachat_max_tokens > 0),
    20000
)
WHERE type = 'gigachat';
