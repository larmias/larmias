DROP TABLE IF EXISTS `t_user`;
CREATE TABLE t_user
(
    id          INTEGER PRIMARY KEY AUTOINCREMENT,
    username    TEXT    NOT NULL DEFAULT '',
    password    TEXT    NOT NULL DEFAULT '',
    balance     REAL    NOT NULL DEFAULT 0,
    integral    INTEGER NOT NULL DEFAULT 0,
    status      INTEGER NOT NULL DEFAULT 1,
    info        TEXT,
    deleted     INTEGER NOT NULL DEFAULT 0,
    update_time TEXT,
    create_time TEXT    NOT NULL DEFAULT (datetime('now'))
);