<?php

namespace Filament\Agents\Concerns;

use Filament\Agents\Agent;

trait HasAgent
{
    protected Agent | false | null $agent = null;

    public function agent(Agent | false | null $agent): static
    {
        $this->agent = $agent;

        return $this;
    }

    public function getAgent(): Agent | false | null
    {
        return $this->agent;
    }
}
