<?php

declare(strict_types=1);

namespace Filament\Tests\Fixtures\Enums;

use Illuminate\Contracts\Support\Htmlable;

enum HtmlableEnum: string implements Htmlable
{
    case Draft = 'draft';

    public function toHtml(): string
    {
        return '<strong>Draft</strong>';
    }
}
