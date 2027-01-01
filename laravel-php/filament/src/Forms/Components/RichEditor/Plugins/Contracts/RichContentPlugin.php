<?php

declare(strict_types=1);

namespace Filament\Forms\Components\RichEditor\Plugins\Contracts;

use Filament\Forms\Components\RichEditor\RichEditorTool;
use Filament\Schemas\Components\Modal;
use Tiptap\Core\Extension;

interface RichContentPlugin
{
    /** @return list<Extension> */
    public function getTipTapPhpExtensions(): array;

    /** @return list<string> Names registered in the browser. */
    public function getTipTapJsExtensions(): array;

    /** @return list<RichEditorTool> */
    public function getEditorTools(): array;

    /** @return array<string, Modal> */
    public function getEditorActions(): array;
}
