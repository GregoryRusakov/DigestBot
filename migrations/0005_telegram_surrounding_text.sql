-- Дополнительный текст до и после ответа при отправке в Telegram.
ALTER TABLE bots ADD COLUMN telegram_text_before TEXT NOT NULL DEFAULT '';
ALTER TABLE bots ADD COLUMN telegram_text_after TEXT NOT NULL DEFAULT '';
