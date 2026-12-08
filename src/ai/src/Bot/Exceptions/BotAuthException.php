<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Exceptions;

/**
 * 认证被拒绝（凭证错误）。此类错误不应触发重连。
 */
class BotAuthException extends BotException
{
}
