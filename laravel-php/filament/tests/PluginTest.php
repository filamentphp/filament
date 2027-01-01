<?php

use Filament\Contracts\Plugin;
use Filament\Models\Contracts\HasTenants;
use Filament\Page;
use Filament\Panel;
use Filament\Resources\Attribute;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Text;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\GenericUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;

class ReportsPlugin implements Plugin
{
    public static int $boots = 0;

    protected string $currency = 'USD';

    public static function make(): static
    {
        return app(static::class);
    }

    public static function get(): static
    {
        /** @var static */
        return filament(app(static::class)->getId());
    }

    public function getId(): string
    {
        return 'reports';
    }

    public function currency(string $currency): static
    {
        $this->currency = $currency;

        return $this;
    }

    public function getCurrency(): string
    {
        return $this->currency;
    }

    public function register(Panel $panel): void
    {
        $panel->pages([
            Page::make('revenue')->content([Text::make(static fn (): string => 'Revenue in ' . ReportsPlugin::get()->getCurrency())]),
        ]);
    }

    public function boot(Panel $panel): void
    {
        static::$boots++;
    }
}

class PluginInvoice extends Model
{
    protected $table = 'invoices';
}

class PluginTeam extends Model
{
    protected $table = 'teams';
}

class PluginMember extends User implements HasTenants
{
    public function getTenants(Panel $panel): array
    {
        return PluginTeam::all()->all();
    }

    public function canAccessTenant(Model $tenant): bool
    {
        return true;
    }
}

beforeEach(fn (): int => ReportsPlugin::$boots = 0);

it("keeps the panel's own pages, whether they are registered before or after a plugin", function (): void {
    Panel::make('admin')
        ->resources([Resource::make(PluginInvoice::class)->slug('invoices')
            ->table(Table::make()->columns([TextColumn::make('number')]))
            ->pages(['index' => ListRecords::route('/')])])
        ->pages([Page::make('settings')])
        ->plugin(ReportsPlugin::make())
        ->register();
    Panel::make('staff')->plugin(ReportsPlugin::make())->pages([Page::make('settings')])->register();
    Panel::make('guest')->plugin(ReportsPlugin::make())->register();

    $this->get('/admin/settings', ['X-Inertia' => 'true'])->assertJsonPath('props.panel.navigation.0.items.*.url', ['/admin/settings', '/admin/revenue', '/admin/invoices']);
    $this->get('/staff/settings', ['X-Inertia' => 'true'])->assertJsonPath('props.panel.navigation.0.items.*.url', ['/staff/settings', '/staff/revenue']);
    $this->get('/guest/dashboard', ['X-Inertia' => 'true'])->assertJsonPath('props.panel.navigation.0.items.*.url', ['/guest/dashboard', '/guest/revenue']);
});

it("reads each panel's own plugin settings from its requests", function (): void {
    Panel::make('admin')->plugin(ReportsPlugin::make()->currency('GBP'))->register();
    Panel::make('staff')->plugin(ReportsPlugin::make())->register();
    Panel::make('guest')->register();

    $this->get('/admin/revenue', ['X-Inertia' => 'true'])->assertJsonPath('props.page.schema.0.props.content', 'Revenue in GBP');
    $this->get('/staff/revenue', ['X-Inertia' => 'true'])->assertJsonPath('props.page.schema.0.props.content', 'Revenue in USD');
    $this->get('/guest/revenue')->assertNotFound();

    expect(app('filament.panels.admin')->hasPlugin('reports'))->toBeTrue()
        ->and(app('filament.panels.guest')->hasPlugin('reports'))->toBeFalse()
        ->and(filament()->hasPlugin('reports'))->toBeFalse()
        ->and(static fn () => filament('reports'))->toThrow(LogicException::class, 'Plugin [reports] needs a panel request.')
        ->and(static fn () => app('filament.panels.guest')->getPlugin('reports'))->toThrow(LogicException::class, 'Plugin [reports] is not registered for panel [guest].');
});

it('boots a plugin only on requests to its panels', function (): void {
    Panel::make('admin')->plugin(ReportsPlugin::make())->register();
    Panel::make('guest')->register();

    $this->get('/guest/dashboard', ['X-Inertia' => 'true'])->assertOk();
    expect(ReportsPlugin::$boots)->toBe(0);

    $this->get('/admin/revenue', ['X-Inertia' => 'true'])->assertOk();
    expect(ReportsPlugin::$boots)->toBe(1);
});

it('rejects a second plugin with the same ID on one panel', function (): void {
    expect(static fn (): Panel => Panel::make('admin')->plugins([ReportsPlugin::make(), ReportsPlugin::make()]))
        ->toThrow(LogicException::class, 'Panel [admin] already has the plugin [reports].');
});

it('boots plugins and reads their settings on resource API requests', function (): void {
    DB::statement('create table invoices (id integer primary key, number text, currency text)');
    DB::table('invoices')->insert([['id' => 1, 'number' => 'INV-1', 'currency' => 'GBP'], ['id' => 2, 'number' => 'INV-2', 'currency' => 'USD']]);
    Panel::make('admin')->openApi()->plugin(ReportsPlugin::make()->currency('GBP'))->resources([
        Resource::make(PluginInvoice::class)->slug('invoices')
            ->modifyQueryUsing(static fn (Builder $query) => $query->where('currency', ReportsPlugin::get()->getCurrency()))
            ->attributes([Attribute::make('number')])
            ->api(),
    ])->register();
    $this->actingAs(new GenericUser(['id' => 1]));

    $this->get('/api/admin/invoices')->assertOk()->assertJsonPath('data.*.attributes.number', ['INV-1']);
    expect(ReportsPlugin::$boots)->toBe(1);
});

it('serves plugin pages and settings under each tenant of a tenant panel', function (): void {
    DB::statement('create table teams (id integer primary key, slug text)');
    DB::table('teams')->insert([['id' => 1, 'slug' => 'north'], ['id' => 2, 'slug' => 'south']]);
    $member = new PluginMember;
    $member->id = 1;
    $this->actingAs($member);
    Panel::make('app')->tenant(PluginTeam::class, 'slug')->plugin(ReportsPlugin::make()->currency('EUR'))->register();

    $this->get('/app/north/revenue', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.page.schema.0.props.content', 'Revenue in EUR');
    $this->get('/app/south/revenue', ['X-Inertia' => 'true'])->assertOk()->assertJsonPath('props.panel.navigation.0.items.*.url', ['/app/south/dashboard', '/app/south/revenue']);
    expect(ReportsPlugin::$boots)->toBe(2);
});
