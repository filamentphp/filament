<?php

namespace Filament\Pages\Tenancy;

use Closure;
use Filament\Auth\ModelAuthorization;
use Filament\Auth\Pages\AuthFormPage;
use Filament\Context;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Filament\Persistence\ModelPersistence;
use Filament\Schemas\Components\SimpleHeader;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use LogicException;

abstract class TenantFormPage extends AuthFormPage
{
    protected ?string $label = null;

    protected ?Closure $authorizeUsing = null;

    protected string | Closure | null $redirectUrl = null;

    protected ?Model $tenant = null;

    public function __construct(?Panel $panel = null, ?string $slug = null)
    {
        parent::__construct($panel);
        $this->slug = $slug;
    }

    public function label(?string $label): static
    {
        $this->label = $label;

        return $this;
    }

    abstract public function getLabel(): string;

    public function getHeaderComponent(): SimpleHeader
    {
        return parent::getHeaderComponent()->logo(false);
    }

    public function getTitle(): string
    {
        return filled($this->title) ? $this->title : $this->getLabel();
    }

    /** @return class-string<Model> */
    final public function getModel(): string
    {
        return $this->panel->getTenantModel() ?? throw new LogicException('Tenant pages require a tenant model.');
    }

    public function authorizeUsing(?Closure $callback): static
    {
        $this->authorizeUsing = $callback;

        return $this;
    }

    final public function getViewAuthorizationResponse(): Response
    {
        $user = Context::currentUser();

        if (! $user instanceof HasTenants) {
            return Response::denyAsNotFound();
        }

        $access = $this->getAccessAuthorizationResponse();

        if ($access->denied()) {
            return $access;
        }

        $tenant = $this instanceof EditTenantProfile ? $this->getTenant() : null;

        return ModelAuthorization::inspect(
            $tenant === null ? 'create' : 'update',
            $tenant ?? $this->getModel(),
            $this->authorizeUsing === null ? null : fn (): mixed => app(Context::class)->evaluate($this->authorizeUsing, parameters: ['user' => $user, 'tenant' => $tenant]),
        );
    }

    final public function canView(): bool
    {
        return $this->getViewAuthorizationResponse()->allowed();
    }

    public function redirectUrl(string | Closure | null $url): static
    {
        $this->redirectUrl = $url;

        return $this;
    }

    public function getRedirectUrl(): ?string
    {
        $url = app(Context::class)->evaluate($this->redirectUrl, parameters: ['tenant' => $this->tenant]);

        return is_string($url) && filled($url) ? $url : null;
    }

    public function configurePersistence(ModelPersistence $persistence): ModelPersistence
    {
        return $persistence;
    }

    protected function getDefaultFormComponents(): array
    {
        return [$this->getNameFormComponent()];
    }
}
