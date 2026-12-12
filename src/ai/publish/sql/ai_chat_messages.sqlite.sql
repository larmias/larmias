-- larmias/ai 会话存储表（SQLite）
--
-- 说明：
--   agent     会话按 Agent 隔离，同一个 thread_id 在不同 Agent 下互不可见

CREATE TABLE IF NOT EXISTS ai_chat_messages
(
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    agent      TEXT    NOT NULL DEFAULT '',
    thread_id  TEXT    NOT NULL,
    message_id TEXT    NOT NULL,
    role       TEXT    NOT NULL,
    payload    TEXT    NOT NULL,
    archived   INTEGER NOT NULL DEFAULT 0,
    created_at INTEGER NOT NULL
);

CREATE UNIQUE INDEX IF NOT EXISTS uk_thread_message ON ai_chat_messages (agent, thread_id, message_id);
CREATE INDEX IF NOT EXISTS idx_thread_archived ON ai_chat_messages (agent, thread_id, archived, id);
