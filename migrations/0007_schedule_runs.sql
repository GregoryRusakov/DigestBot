-- Один запуск на бота и время расписания, даже если cron запущен повторно.
CREATE TABLE schedule_claims (
    bot_id TEXT NOT NULL REFERENCES bots (id),
    scheduled_at INTEGER NOT NULL,
    PRIMARY KEY (bot_id, scheduled_at)
);
