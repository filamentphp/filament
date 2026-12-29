<?php

namespace App\Actions;

use App\Models\Project;
use Illuminate\Support\Facades\Validator;

class RenameProject
{
    /** @param array{name: string} $data */
    public function __invoke(Project $project, array $data): void
    {
        abort_unless($project->organization_id === null && $project->owner === session('project-owner'), 403);
        Validator::make($data, ['name' => ['required', 'string', 'max:100']])->validate();

        $project->name = $data['name'];
        $project->saveOrFail();
    }
}
