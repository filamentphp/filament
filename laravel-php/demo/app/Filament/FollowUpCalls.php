<?php

namespace App\Filament;

use App\Models\Organization;
use App\Models\Project;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Context;
use Filament\Schemas\Components\InboxItem;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;

class FollowUpCalls
{
    /** @return iterable<InboxItem> */
    public static function items(Context $context, #[CurrentUser] User $user, #[RouteParameter] Organization $tenant): iterable
    {
        $projects = $context->newQuery(Project::class)->where('owner', (string) $user->id);
        $projects->whereIn('follow_up', ['sales', 'owner', 'unassigned'])->orderBy('id');

        foreach ($projects->get() as $project) {
            $item = InboxItem::make("call-{$project->id}")->title("Follow up on {$project->name}");

            if ($project->follow_up === 'sales') {
                $item->assignedToGroup('sales', 'Sales', $user->is_admin);
            } elseif ($project->follow_up === 'owner') {
                $item->assignedTo((string) $user->id, $user->name, true);
            }

            $change = static fn (string $name, string $next): Action => Action::make($name)
                ->link()
                ->authorize($user->is_admin)
                ->action(static function () use ($projects, $project, $next): void {
                    $changed = (clone $projects)->whereKey($project)->where('follow_up', $project->follow_up)->update(['follow_up' => $next]);
                    abort_unless($changed === 1, 409);
                })
                ->successRedirectUrl(route('filament.workspace.pages.inbox', ['tenant' => $tenant->slug]));

            yield $item->actions([
                Action::make('open')->link()->url(route('filament.workspace.pages.projects', ['tenant' => $tenant->slug, 'project' => $project->id])),
                $project->follow_up === 'owner'
                    ? $change('assignToSales', 'sales')->color('gray')
                    : $change('assignToMe', 'owner')->color('gray'),
                $change('complete', 'completed'),
                $change('withdraw', 'withdrawn')->color('danger')->requiresConfirmation(),
            ]);
        }
    }
}
