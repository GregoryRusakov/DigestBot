-- Как и модель, температура принадлежит подключению. Для прежних подключений
-- берём значение последнего изменённого включённого бота, затем выключенного.
ALTER TABLE credentials ADD COLUMN gigachat_temperature REAL;

UPDATE credentials
SET gigachat_temperature = COALESCE(
    (SELECT b.gigachat_temperature FROM bots b
     WHERE b.gigachat_credential_id = credentials.id AND b.deleted_at IS NULL
     ORDER BY b.enabled DESC, b.updated_at DESC, b.id ASC
     LIMIT 1),
    0.3
)
WHERE type = 'gigachat';
