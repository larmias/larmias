<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot;

use function in_array;

/**
 * 企业微信智能机器人长连接协议常量。
 *
 * 上下行统一使用 { cmd, headers: { req_id }, body } 的 JSON 帧，
 * 认证 / 心跳 / 回复回执只返回 { headers: { req_id }, errcode, errmsg }。
 */
final class Protocol
{
    /** 长连接地址（私有部署企业以管理端展示为准） */
    public const WS_URL = 'wss://openws.work.weixin.qq.com';

    /** 订阅认证 */
    public const CMD_SUBSCRIBE = 'aibot_subscribe';

    /** 心跳 */
    public const CMD_PING = 'ping';

    /** 回复消息 */
    public const CMD_RESPOND_MSG = 'aibot_respond_msg';

    /** 回复欢迎语 */
    public const CMD_RESPOND_WELCOME = 'aibot_respond_welcome_msg';

    /** 更新模板卡片 */
    public const CMD_RESPOND_UPDATE = 'aibot_respond_update_msg';

    /** 主动推送消息 */
    public const CMD_SEND_MSG = 'aibot_send_msg';

    /** 上传临时素材：初始化 */
    public const CMD_UPLOAD_INIT = 'aibot_upload_media_init';

    /** 上传临时素材：分片 */
    public const CMD_UPLOAD_CHUNK = 'aibot_upload_media_chunk';

    /** 上传临时素材：完成 */
    public const CMD_UPLOAD_FINISH = 'aibot_upload_media_finish';

    /** 消息回调 */
    public const CMD_MSG_CALLBACK = 'aibot_msg_callback';

    /** 事件回调 */
    public const CMD_EVENT_CALLBACK = 'aibot_event_callback';

    /** 文本消息 */
    public const MSG_TEXT = 'text';

    /** 图片消息 */
    public const MSG_IMAGE = 'image';

    /** 图文混排消息 */
    public const MSG_MIXED = 'mixed';

    /** 语音消息 */
    public const MSG_VOICE = 'voice';

    /** 文件消息 */
    public const MSG_FILE = 'file';

    /** 视频消息 */
    public const MSG_VIDEO = 'video';

    /** 事件消息 */
    public const MSG_EVENT = 'event';

    /** 流式回复 */
    public const REPLY_STREAM = 'stream';

    /** 流式回复 + 模板卡片 */
    public const REPLY_STREAM_CARD = 'stream_with_template_card';

    /** 模板卡片 */
    public const REPLY_TEMPLATE_CARD = 'template_card';

    /** markdown 消息（主动推送） */
    public const REPLY_MARKDOWN = 'markdown';

    /** 进入会话事件 */
    public const EVENT_ENTER_CHAT = 'enter_chat';

    /** 模板卡片按钮点击事件 */
    public const EVENT_TEMPLATE_CARD = 'template_card_event';

    /** 用户反馈事件 */
    public const EVENT_FEEDBACK = 'feedback_event';

    /** 连接被新连接踢下线的断开事件 */
    public const EVENT_DISCONNECTED = 'disconnected_event';

    /** 流式内容上限（字节） */
    public const MAX_STREAM_BYTES = 20480;

    /** 单个上传分片大小（Base64 编码前） */
    public const CHUNK_SIZE = 524288;

    /** 单次上传最大分片数 */
    public const MAX_CHUNKS = 100;

    /** 单个 req_id 的回复队列上限 */
    public const MAX_REPLY_QUEUE = 500;

    /** 单聊会话类型 */
    public const CHAT_SINGLE = 'single';

    /** 群聊会话类型 */
    public const CHAT_GROUP = 'group';

    /** 支持的消息类型 */
    public const MESSAGE_TYPES = [
        self::MSG_TEXT,
        self::MSG_IMAGE,
        self::MSG_MIXED,
        self::MSG_VOICE,
        self::MSG_FILE,
        self::MSG_VIDEO,
    ];

    /** 支持的临时素材类型 */
    public const MEDIA_TYPES = [
        self::MSG_FILE,
        self::MSG_IMAGE,
        self::MSG_VOICE,
        self::MSG_VIDEO,
    ];

    public static function isMediaType(string $type): bool
    {
        return in_array($type, self::MEDIA_TYPES, true);
    }
}
