<?php

declare(strict_types=1);

namespace LarmiasTest\Constants\Enum;

use Larmias\Constants\Annotation\Dict;
use Larmias\Constants\Annotation\Text;
use Larmias\Constants\Traits\EnumConstantsTrait;

enum UserStatusEnum: int
{
    use EnumConstantsTrait;

    #[Text('启用')]
    #[Dict([
        'key' => 'enabled',
    ])]
    case STATUS_ENABLED = 1;

    #[Text('禁用')]
    case STATUS_DISABLED = 0;
}