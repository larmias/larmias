-- larmias/ai 会话存储表（SQLite）

CREATE TABLE IF NOT EXISTS ai_chat_messages
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    thread_id  TEXT    NOT NULL,
    message_id TEXT    NOT NULL,
    role       TEXT    NOT NULL,
    payload    TEXT    NOT NULL,
    archived   INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS uk_thread_message ON ai_chat_messages (thread_id, message_id);
CREATE INDEX IF NOT EXISTS idx_thread_archived ON ai_chat_messages (thread_id, archived, id);
