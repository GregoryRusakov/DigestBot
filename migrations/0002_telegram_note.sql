-- Примечание к Telegram-каналу бота: свободный текст для людей, никуда не уходит.
ALTER TABLE bots ADD COLUMN telegram_note TEXT NOT NULL DEFAULT '';
