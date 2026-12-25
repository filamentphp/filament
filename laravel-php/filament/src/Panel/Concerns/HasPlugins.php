<?php

namespace Filament\Panel\Concerns;

use Filament\Contracts\Plugin;
use Filament\Page;
use LogicException;

trait HasPlugins
{
    /** @var array<string, Plugin> */
    protected array $plugins = [];

    /**
     * The pages each plugin registered, which the panel's own `pages()` doesn't replace.
     *
     * @var array<string, list<Page>>
     */
    protected array $pluginPages = [];

    protected ?string $registeringPlugin = null;

    public function plugin(Plugin $plugin): static
    {
        $id = $plugin->getId();

        if (isset($this->plugins[$id])) {
            throw new LogicException("Panel [{$this->id}] already has the plugin [{$id}].");
        }

        $this->plugins[$id] = $plugin;
        $previous = $this->registeringPlugin;
        $this->registeringPlugin = $id;

        try {
            $plugin->register($this);
        } finally {
            $this->registeringPlugin = $previous;
        }

        return $this;
    }

    /** @param list<Plugin> $plugins */
    public function plugins(array $plugins): static
    {
        foreach ($plugins as $plugin) {
            $this->plugin($plugin);
        }

        return $this;
    }

    /** @return array<string, Plugin> */
    public function getPlugins(): array
    {
        return $this->plugins;
    }

    public function getPlugin(string $id): Plugin
    {
        return $this->plugins[$id] ?? throw new LogicException("Plugin [{$id}] is not registered for panel [{$this->id}].");
    }

    public function hasPlugin(string $id): bool
    {
        return isset($this->plugins[$id]);
    }

    /**
     * @internal Never call or override this method. It is not part of the public API and may change in minor and patch releases.
     */
    public function bootPlugins(): void
    {
        foreach ($this->plugins as $plugin) {
            $plugin->boot($this);
        }
    }
}
