-- Флаг «Распаковывать zip-файлы» в настройках каталога бота.
ALTER TABLE bots ADD COLUMN catalog_zip INTEGER NOT NULL DEFAULT 0;
