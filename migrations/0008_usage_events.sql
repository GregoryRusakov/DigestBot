-- Отдельный учёт запросов и доставленных сообщений, независимый от журнала действий.
CREATE TABLE usage_events (
    id         INTEGER PRIMARY KEY,
    type       TEXT NOT NULL CHECK (type IN ('gigachat_request', 'telegram_message')),
    created_at INTEGER NOT NULL
);

CREATE INDEX idx_usage_events_created ON usage_events (created_at, type);
