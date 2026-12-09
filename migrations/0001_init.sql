-- Базовые таблицы DigestBot (SQLite).
-- Время хранится в unix-миллисекундах, UTC. JSON-поля — TEXT.
-- Внешние ключи включены на уровне соединения (PRAGMA foreign_keys = ON).

CREATE TABLE users (
    id              TEXT PRIMARY KEY,
    username        TEXT NOT NULL UNIQUE,
    password_hash   TEXT NOT NULL,
    role            TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('admin', 'user')),
    is_active       INTEGER NOT NULL DEFAULT 1,
    failed_attempts INTEGER NOT NULL DEFAULT 0,
    locked_until    INTEGER,
    last_login_at   INTEGER,
    created_at      INTEGER NOT NULL,
    updated_at      INTEGER NOT NULL
);

CREATE TABLE credentials (
    id          TEXT PRIMARY KEY,
    type        TEXT NOT NULL CHECK (type IN ('gigachat', 'telegram', 'notify')),
    name        TEXT NOT NULL,
    payload_enc BLOB NOT NULL,
    created_at  INTEGER NOT NULL,
    updated_at  INTEGER NOT NULL
);

CREATE TABLE bots (
    id                      TEXT PRIMARY KEY,
    slug                    TEXT NOT NULL UNIQUE,
    name                    TEXT NOT NULL,
    description             TEXT NOT NULL DEFAULT '',
    enabled                 INTEGER NOT NULL DEFAULT 1,
    timezone                TEXT NOT NULL DEFAULT 'UTC',

    gigachat_credential_id  TEXT REFERENCES credentials (id),
    gigachat_model          TEXT NOT NULL DEFAULT 'GigaChat',
    gigachat_temperature    REAL NOT NULL DEFAULT 0.3,
    gigachat_max_tokens     INTEGER NOT NULL DEFAULT 2000,
    system_prompt           TEXT NOT NULL DEFAULT '',
    prompt_template         TEXT NOT NULL DEFAULT '',

    catalog_path            TEXT NOT NULL DEFAULT '',
    catalog_recursive       INTEGER NOT NULL DEFAULT 0,
    catalog_include_glob    TEXT NOT NULL DEFAULT '*.txt',
    catalog_exclude_glob    TEXT NOT NULL DEFAULT '',
    catalog_max_files       INTEGER NOT NULL DEFAULT 20,
    catalog_max_total_bytes INTEGER NOT NULL DEFAULT 10485760,
    catalog_max_chars       INTEGER NOT NULL DEFAULT 60000,
    catalog_sort            TEXT NOT NULL DEFAULT 'mtime' CHECK (catalog_sort IN ('name', 'mtime')),
    catalog_new_files_only  INTEGER NOT NULL DEFAULT 0,

    answer_dir              TEXT NOT NULL DEFAULT '',
    answer_timezone         TEXT NOT NULL DEFAULT 'UTC',
    save_meta               INTEGER NOT NULL DEFAULT 0,

    telegram_credential_id  TEXT REFERENCES credentials (id),
    telegram_chat_id        TEXT NOT NULL DEFAULT '',
    telegram_thread_id      INTEGER,
    telegram_parse_mode     TEXT NOT NULL DEFAULT 'HTML' CHECK (telegram_parse_mode IN ('HTML', 'MarkdownV2')),
    telegram_send_mode      TEXT NOT NULL DEFAULT 'auto' CHECK (telegram_send_mode IN ('text', 'document', 'auto')),

    schedule_mode           TEXT NOT NULL DEFAULT 'manual' CHECK (schedule_mode IN ('cron', 'interval', 'manual')),
    cron_expr               TEXT,
    interval_seconds        INTEGER,
    overlap_policy          TEXT NOT NULL DEFAULT 'skip' CHECK (overlap_policy IN ('skip', 'queue')),
    missed_policy           TEXT NOT NULL DEFAULT 'run_once' CHECK (missed_policy IN ('run_once', 'skip')),
    missed_grace_minutes    INTEGER NOT NULL DEFAULT 60,

    next_run_at             INTEGER,
    last_run_at             INTEGER,
    deleted_at              INTEGER,
    created_at              INTEGER NOT NULL,
    updated_at              INTEGER NOT NULL
);

CREATE INDEX idx_bots_next_run ON bots (next_run_at) WHERE enabled = 1 AND deleted_at IS NULL;

CREATE TABLE runs (
    id                    TEXT PRIMARY KEY,
    bot_id                TEXT NOT NULL REFERENCES bots (id),
    trigger               TEXT NOT NULL CHECK (trigger IN ('schedule', 'manual', 'retry')),
    status                TEXT NOT NULL CHECK (status IN ('queued', 'running', 'success', 'skipped', 'failed', 'canceled', 'timeout')),
    dry_run               INTEGER NOT NULL DEFAULT 0,
    scheduled_at          INTEGER,
    started_at            INTEGER,
    finished_at           INTEGER,
    duration_ms           INTEGER,
    attempt               INTEGER NOT NULL DEFAULT 1,
    files_json            TEXT,
    prompt_rendered       TEXT,
    prompt_hash           TEXT,
    answer_text           TEXT,
    answer_path           TEXT,
    telegram_sent         INTEGER NOT NULL DEFAULT 0,
    telegram_message_ids  TEXT,
    tokens_prompt         INTEGER,
    tokens_completion     INTEGER,
    error_stage           TEXT,
    error_code            TEXT,
    error_message         TEXT,
    created_at            INTEGER NOT NULL
);

CREATE INDEX idx_runs_bot_started ON runs (bot_id, started_at DESC);
CREATE INDEX idx_runs_status ON runs (status);

CREATE TABLE run_files (
    run_id           TEXT NOT NULL REFERENCES runs (id) ON DELETE CASCADE,
    rel_path         TEXT NOT NULL,
    size_bytes       INTEGER NOT NULL DEFAULT 0,
    sha256           TEXT,
    included         INTEGER NOT NULL DEFAULT 1,
    exclusion_reason TEXT,
    chars            INTEGER,
    PRIMARY KEY (run_id, rel_path)
);

CREATE TABLE audit_log (
    id         TEXT PRIMARY KEY,
    user_id    TEXT REFERENCES users (id),
    action     TEXT NOT NULL,
    entity     TEXT,
    entity_id  TEXT,
    payload    TEXT,
    ip         TEXT,
    created_at INTEGER NOT NULL
);

CREATE INDEX idx_audit_created ON audit_log (created_at DESC);

CREATE TABLE app_settings (
    key        TEXT PRIMARY KEY,
    value      TEXT NOT NULL,
    updated_at INTEGER NOT NULL
);
