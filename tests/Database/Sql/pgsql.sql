DROP TABLE IF EXISTS t_user;
CREATE TABLE t_user
(
    id          serial PRIMARY KEY,
    username    varchar(50)  NOT NULL DEFAULT '',
    password    char(32)     NOT NULL DEFAULT '',
    balance     numeric(20,3) NOT NULL DEFAULT 0,
    integral    integer      NOT NULL DEFAULT 0,
    status      smallint     NOT NULL DEFAULT 1,
    info        jsonb,
    deleted     boolean      NOT NULL DEFAULT false,
    update_time timestamp without time zone,
    create_time timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

DROP TABLE IF EXISTS t_user_info;
CREATE TABLE t_user_info
(
    id          serial PRIMARY KEY,
    user_id     integer      NOT NULL DEFAULT 0,
    age         smallint     NOT NULL DEFAULT 0,
    address     varchar(255) NOT NULL DEFAULT '',
    deleted     boolean      NOT NULL DEFAULT false,
    update_time timestamp without time zone,
    create_time timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

DROP TABLE IF EXISTS t_user_message;
CREATE TABLE t_user_message
(
    id          serial PRIMARY KEY,
    user_id     integer      NOT NULL DEFAULT 0,
    content     varchar(255) NOT NULL DEFAULT '',
    update_time timestamp without time zone,
    create_time timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

DROP TABLE IF EXISTS t_role;
CREATE TABLE t_role
(
    id          serial PRIMARY KEY,
    name        varchar(50) NOT NULL DEFAULT '',
    update_time timestamp without time zone,
    create_time timestamp without time zone NOT NULL DEFAULT CURRENT_TIMESTAMP
);

DROP TABLE IF EXISTS t_user_role;
CREATE TABLE t_user_role
(
    id      serial PRIMARY KEY,
    user_id integer NOT NULL DEFAULT 0,
    role_id integer NOT NULL DEFAULT 0
);

INSERT INTO t_role (id, name, update_time, create_time) VALUES (1, '超级管理员', NULL, '2023-07-25 16:43:20');
INSERT INTO t_role (id, name, update_time, create_time) VALUES (2, '普通管理员', NULL, '2023-07-25 16:43:23');
INSERT INTO t_role (id, name, update_time, create_time) VALUES (3, '游客', NULL, '2023-07-25 16:43:28');

-- 显式写入主键不会推进 PostgreSQL 的序列：同步序列，否则之后再插入角色会主键冲突
SELECT setval(pg_get_serial_sequence('t_role', 'id'), (SELECT MAX(id) FROM t_role));
