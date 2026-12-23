<?php

namespace App\Filament;

use App\Models\ProjectTemplate;
use App\Models\User;
use Filament\Context;
use Filament\Schemas\Contracts\TimelineSource;
use Filament\Schemas\TimelinePage;

class TemplateActivity implements TimelineSource
{
    public function getKey(): string
    {
        return 'creation';
    }

    public function getType(): string
    {
        return 'text';
    }

    public function getMethods(): array
    {
        return [];
    }

    public function getPage(Context $context, ?string $cursor, ?string $focus): ?TimelinePage
    {
        $template = $context->getSubject();
        $user = $context->request->user();

        if (! $template instanceof ProjectTemplate || ! $user instanceof User || ! $user->hasVerifiedEmail() || ! $template->created_at) {
            return null;
        }

        return new TimelinePage([[
            'id' => 'created',
            'occurredAt' => $template->created_at->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'data' => ['text' => 'Project template created.'],
        ]]);
    }
}
