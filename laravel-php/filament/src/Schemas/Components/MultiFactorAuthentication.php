<?php

namespace Filament\Schemas\Components;

use Filament\Auth\MultiFactor\Authentication;
use Filament\Context;
use Filament\Schemas\Method;

/** @internal */
class MultiFactorAuthentication extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public function __construct(
        protected string $mode,
    ) {}

    public static function make(string $mode = 'profile'): static
    {
        return app(static::class, ['mode' => $mode]);
    }

    public function getKey(): string
    {
        return parent::getKey() ?? 'multiFactorAuthentication';
    }

    public function getType(): string
    {
        return 'multi-factor-authentication';
    }

    public function getProps(Context $context): array
    {
        return Authentication::forRequest($context->request)->props($this->mode);
    }

    public function getMethods(): array
    {
        return [
            ...parent::getMethods(),
            'authenticate' => Method::write(fn (Context $context, array $arguments): object => (object) Authentication::forRequest($context->request)->authenticate($this->mode, $arguments)),
        ];
    }
}
