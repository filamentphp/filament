<?php

namespace Filament;

use Filament\Contracts\Plugin;
use LogicException;

class FilamentManager
{
    public function getCurrentPanel(): ?Panel
    {
        $id = request()->route('filamentPanel');

        return is_string($id) ? Panel::fromRequest(request()) : null;
    }

    public function getPlugin(string $id): Plugin
    {
        $panel = $this->getCurrentPanel() ?? throw new LogicException("Plugin [{$id}] needs a panel request.");

        return $panel->getPlugin($id);
    }

    public function hasPlugin(string $id): bool
    {
        return $this->getCurrentPanel()?->hasPlugin($id) ?? false;
    }
}
