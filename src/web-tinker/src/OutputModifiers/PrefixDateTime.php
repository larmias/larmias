<?php

declare(strict_types=1);

namespace Larmias\WebTinker\OutputModifiers;

class PrefixDateTime implements OutputModifier
{
    public function modify(string $output = ''): string
    {
        return '<span class="text-dimmed">' . date('Y-m-d H:i:s') . '</span><br>' . $output;
    }
}