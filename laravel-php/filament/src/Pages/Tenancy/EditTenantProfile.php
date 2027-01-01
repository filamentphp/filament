<?php

namespace Filament\Pages\Tenancy;

use Filament\Actions\Action;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Notifications\Notification;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Illuminate\Database\Eloquent\Model;

class EditTenantProfile extends TenantFormPage
{
    public function getSlug(): string
    {
        return $this->slug ?? 'profile';
    }

    public function getLabel(): string
    {
        return $this->label ?? Localization::get('filament-panels::pages/tenancy/edit-tenant-profile.label');
    }

    public function getSubmitActionLabel(): string
    {
        return Localization::get('filament-panels::pages/tenancy/edit-tenant-profile.form.actions.save.label');
    }

    protected function getNameFormComponent(): TextInput
    {
        return parent::getNameFormComponent()->label(static fn (): string => Localization::get('filament-panels::pages/tenancy/edit-tenant-profile.form.name.label'));
    }

    public function isSimple(): bool
    {
        return false;
    }

    public function getRedirectUrl(): ?string
    {
        $redirect = parent::getRedirectUrl();

        if ($redirect !== null || $this->tenant === null) {
            return $redirect;
        }

        $query = request()->server->getString('QUERY_STRING');

        return $this->panel->getTenantProfileUrl(['tenant' => $this->tenant]) . ($query === '' ? '' : '?' . $query);
    }

    final public function getTenant(): Model
    {
        $tenant = request()->attributes->get('filament.tenant');

        return $tenant instanceof Model ? $tenant : abort(404);
    }

    public function configureContent(Schema $schema): Schema
    {
        if ($this->content !== []) {
            return $schema;
        }

        return $schema->components([
            Section::make()->schema([$this->getFormContentComponent()]),
        ]);
    }

    public function getFormContentComponent(): Form
    {
        $persistence = ModelPersistence::make()
            ->authorizeUsing(fn (Operation $operation, Model $subject): bool => in_array($operation, [Operation::Read, Operation::Update], true) && $subject->is($this->getTenant()))
            ->afterSave(static fn (): Notification => Notification::make()->title(Localization::get('filament-panels::pages/tenancy/edit-tenant-profile.notifications.saved.title'))->success()->send());

        return parent::getFormContentComponent()
            ->subject($this->getTenant(...))
            ->persistence($this->configurePersistence($persistence)
                ->withBeforeCommit(function (Model $subject): void {
                    $this->tenant = $subject;
                }))
            ->submitAction(static fn (Action $action): Action => $action->keyBindings(['mod+s']));
    }
}
