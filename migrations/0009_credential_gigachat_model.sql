-- Модель принадлежит подключению. При нескольких ботах выбираем модель
-- последнего изменённого включённого бота, затем выключенного.
ALTER TABLE credentials ADD COLUMN gigachat_model TEXT;

UPDATE credentials
SET gigachat_model = COALESCE(
    (SELECT b.gigachat_model FROM bots b
     WHERE b.gigachat_credential_id = credentials.id
       AND b.deleted_at IS NULL AND trim(b.gigachat_model) <> ''
     ORDER BY b.enabled DESC, b.updated_at DESC, b.id ASC
     LIMIT 1),
    'GigaChat'
)
WHERE type = 'gigachat';
