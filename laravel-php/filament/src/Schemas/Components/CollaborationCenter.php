<?php

namespace Filament\Schemas\Components;

use Filament\Collaboration\DiscussionDirectory;
use Filament\Context;
use Filament\Schemas\Method;

class CollaborationCenter extends Component
{
    protected const bool CAN_CONTAIN_CHILDREN = false;

    public static function make(): static
    {
        return app(static::class);
    }

    public function getKey(): string
    {
        return parent::getKey() ?? 'collaborationCenter';
    }

    public function getType(): string
    {
        return 'collaboration-center';
    }

    public function getProps(Context $context): array
    {
        return DiscussionDirectory::page($context, 'joined', 1);
    }

    public function getMethods(): array
    {
        $methods = parent::getMethods();
        $methods['getDiscussions'] = Method::make(static function (Context $context, array $arguments): array {
            $tab = $arguments['tab'] ?? null;
            $page = $arguments['page'] ?? null;

            if (! in_array($tab, ['joined', 'following', 'unread', 'mentions'], true) || ! is_int($page) || $page < 1 || $page > 1000000) {
                abort(422);
            }

            return DiscussionDirectory::page($context, $tab, $page);
        });

        return $methods;
    }
}
