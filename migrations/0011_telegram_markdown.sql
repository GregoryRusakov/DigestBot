ALTER TABLE bots ADD COLUMN telegram_markdown_input INTEGER NOT NULL DEFAULT 0 CHECK (telegram_markdown_input IN (0, 1));
