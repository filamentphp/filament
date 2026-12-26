<?php

namespace App\Filament;

use App\Models\Organization;
use Filament\Context;
use Filament\Schemas\Components\Component;

/** Gives the browser the data sources its views read, never their schemas. */
class ProjectViews extends Component
{
    public function getType(): string
    {
        return 'project-views';
    }

    public function getProps(Context $context): array
    {
        $tenant = $context->request->route('tenant');

        return [
            'projects' => route('filament.workspace.data.projects', ['tenant' => $tenant instanceof Organization ? $tenant->slug : $tenant], absolute: false),
            'countries' => route('filament.data.countries', absolute: false),
        ];
    }
}
