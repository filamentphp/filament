<?php

declare(strict_types=1);

namespace Filament;

/** The edge of the screen a slide-over opens from, in the reading direction. */
enum SlideOverPosition: string
{
    case Start = 'start';
    case End = 'end';
}
