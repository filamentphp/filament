<?php

declare(strict_types=1);

namespace Filament\Forms\Components\RichEditor\TipTapExtensions;

use Tiptap\Core\Mark;

class SmallExtension extends Mark
{
    /** @var string */
    public static $name = 'small';

    /** @return list<array{tag: string}> */
    public function parseHTML(): array
    {
        return [['tag' => 'small']];
    }

    /** @return array<mixed> */
    public function renderHTML(mixed $mark): array
    {
        return ['small', 0];
    }
}
