<?php

namespace Acme\Billing;

use Acme\Billing\Forms\AmountInput;
use Acme\Billing\Models\Invoice;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Heroicon;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Arr;

class InvoiceResource extends Resource
{
    protected ?string $model = Invoice::class;

    public function configureForm(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('customer')->required()->maxLength(255),
            AmountInput::make('amount')->required()->currency(static fn (): string => BillingPlugin::get()->getCurrency()),
        ]);
    }

    public function configureTable(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('customer')->sortable(),
            TextColumn::make('amount')->formatStateUsing(static fn (int $state): string => number_format($state / 100, 2)),
            TextColumn::make('currency'),
        ])->defaultSort('customer');
    }

    public function getActions(): array
    {
        return [
            CreateAction::make()
                ->icon(Heroicon::Plus)
                ->createAnother(false)
                ->mutateDataUsing(static function (array $data): array {
                    [$units, $cents] = explode('.', Arr::string($data, 'amount') . '.');

                    return [
                        ...$data,
                        'amount' => ((int) $units * 100) + (int) str_pad($cents, 2, '0'),
                        'currency' => BillingPlugin::get()->getCurrency(),
                    ];
                })
                ->successRedirectUrl(fn (): string => $this->getUrl(isAbsolute: false)),
        ];
    }

    public function getPages(): array
    {
        return [
            'index' => ListRecords::route('/')->headerActions([$this->getAction('create')]),
        ];
    }
}
