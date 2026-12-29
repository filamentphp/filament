<?php

namespace Filament\Pages\Tenancy;

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TextInput;
use Filament\Localization;
use Filament\Models\Contracts\HasTenants;
use Filament\Persistence\ModelPersistence;
use Filament\Persistence\Operation;
use Filament\Schema;
use Filament\Schemas\Components\SimpleHeader;
use Illuminate\Database\Eloquent\Model;

class RegisterTenant extends TenantFormPage
{
    public function getSlug(): string
    {
        return $this->slug ?? 'new';
    }

    public function getLabel(): string
    {
        return $this->label ?? Localization::get('filament-panels::pages/tenancy/register-tenant.label');
    }

    public function getSubmitActionLabel(): string
    {
        return Localization::get('filament-panels::pages/tenancy/register-tenant.form.actions.register.label');
    }

    protected function getNameFormComponent(): TextInput
    {
        return parent::getNameFormComponent()->label(static fn (): string => Localization::get('filament-panels::pages/tenancy/register-tenant.form.name.label'));
    }

    public function getHeaderComponent(): SimpleHeader
    {
        return parent::getHeaderComponent()->logo(null);
    }

    protected function getDefaultSubheadingSchema(): Schema
    {
        return Schema::make();
    }

    public function getFormContentComponent(): Form
    {
        $persistence = ModelPersistence::make()
            ->authorizeUsing(static fn (Operation $operation): bool => $operation === Operation::Create)
            ->createUsing(function (Model $subject, array $data): Model {
                $this->tenant = $subject;

                return $this->handleRegistration($data);
            });

        return parent::getFormContentComponent()
            ->subject($this->getModel())
            ->persistence($this->configurePersistence($persistence)
                ->withBeforeCommit(function (Model $subject): void {
                    $user = Context::currentUser();
                    abort_unless($user instanceof HasTenants && $user->canAccessTenant($subject), 403);
                    $this->tenant = $subject;
                }));
    }

    /** @param array<array-key, mixed> $data */
    protected function handleRegistration(array $data): Model
    {
        $tenant = $this->tenant ?? abort(404);
        abort_unless($tenant->save(), 403);

        return $tenant;
    }

    public function getRedirectUrl(): ?string
    {
        return parent::getRedirectUrl() ?? ($this->tenant === null ? null : $this->panel->getTenantUrl($this->tenant));
    }
}
