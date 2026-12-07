-- larmias/ai 会话存储表（MySQL）
--
-- 说明：
--   payload   存放 Message::jsonSerialize() 的 JSON，结构由 neuron 维护
--   message_id 用于追加幂等，重复写入会被唯一键拦下
--   id        即消息顺序，无需额外序号

CREATE TABLE IF NOT EXISTS `ai_chat_messages`
(
    `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `thread_id`  VARCHAR(191) COLLATE utf8mb4_bin NOT NULL COMMENT '线程标识',
    `message_id` VARCHAR(64) COLLATE utf8mb4_bin NOT NULL COMMENT '消息 ID，用于幂等',
    `role`       VARCHAR(32)     NOT NULL COMMENT '消息角色',
    `payload`    MEDIUMTEXT      NOT NULL COMMENT '消息 JSON',
    `archived`   TINYINT(1)      NOT NULL DEFAULT 0 COMMENT '是否已归档',
    `created_at` INT UNSIGNED    NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_thread_message` (`thread_id`, `message_id`),
    KEY `idx_thread_archived` (`thread_id`, `archived`, `id`)
) ENGINE = InnoDB
  DEFAULT CHARSET = utf8mb4
  COLLATE = utf8mb4_general_ci;
