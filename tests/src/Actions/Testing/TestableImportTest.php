<?php

use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\ImportColumn;
use Filament\Actions\Imports\Importer;
use Filament\Actions\Imports\Models\Import;
use Filament\Actions\Testing\TestableImport;
use Filament\Tests\Fixtures\Models\User;
use Filament\Tests\TestCase;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\AssertionFailedError;

uses(TestCase::class);

it('imports a row with identity mapping through casting, validation and save hooks', function (): void {
    $record = UserRowTestImporter::test()->import([
        'name' => '  Ada Lovelace  ',
        'email' => 'ada@example.com',
    ])->assertImported()->getRecord();

    expect($record)->toBeInstanceOf(User::class)
        ->exists->toBeTrue();

    $this->assertDatabaseHas('users', [
        'id' => $record->getKey(),
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'password' => 'set-by-before-save',
    ]);
    $this->assertDatabaseCount('imports', 0);
});

it('updates a record using explicit headers without filling or validating an omitted column', function (): void {
    $user = User::factory()->create(['name' => 'Original name']);

    $record = UserRowTestImporter::test(columnMap: [
        'email' => 'Email address',
    ], options: ['updateExisting' => true])->import([
        'Email address' => $user->email,
        'name' => '',
    ])->assertImported()->getRecord();

    expect($record->is($user))->toBeTrue();
    $this->assertDatabaseCount('users', 1);
    $this->assertDatabaseHas('users', ['id' => $user->getKey(), 'name' => 'Original name']);
});

it('keeps an explicit empty column map instead of applying identity mapping', function (): void {
    UserRowTestImporter::test(columnMap: [])->import([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
    ])->assertHasErrors(['name' => 'required']);

    $this->assertDatabaseCount('users', 0);
});

it('captures validation errors from the importer without saving a record', function (): void {
    $importer = UserRowTestImporter::test();
    $importer->import(['name' => '', 'email' => 'x'])->assertHasErrors(['name', 'email']);

    $importer->import([
        'name' => 'Ada Lovelace',
        'email' => 'not-an-email',
    ])->assertHasErrors(['email' => 'email'])
        ->assertHasNoErrors(['name'])
        ->assertHasNoErrors(['email' => 'min']);

    expect($importer->getRecord())->toBeInstanceOf(User::class)
        ->exists->toBeFalse();

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('failed_import_rows', 0);
});

it('asserts validation field and rule subsets without rejecting additional errors', function (): void {
    UserRowTestImporter::test()->import([
        'name' => '',
        'email' => 'x',
    ])->assertHasErrors()
        ->assertHasErrors(['name', 'email'])
        ->assertHasErrors(['name' => 'required'])
        ->assertHasErrors(['email' => ['email', 'min:6']])
        ->assertHasNoErrors(['missing'])
        ->assertHasNoErrors(['email' => 'required']);
});

it('rejects incorrect validation assertions with useful diagnostics', function (string $method, array $keys, string $message): void {
    $importer = UserRowTestImporter::test()->import([
        'name' => 'Ada Lovelace',
        'email' => 'x',
    ]);

    expect(fn () => $importer->{$method}($keys))->toThrow(AssertionFailedError::class, $message);
})->with([
    'wrong rule on invalid field' => ['assertHasErrors', ['email' => 'required'], 'no matching failed rule'],
    'valid field' => ['assertHasErrors', ['name'], 'missing error: name'],
    'missing field' => ['assertHasErrors', ['missing' => 'required'], 'no matching failed rule'],
    'partially matching rules' => ['assertHasErrors', ['email' => ['email', 'required']], 'no matching failed rule'],
    'global no errors' => ['assertHasNoErrors', [], 'Component has errors:'],
    'field no errors' => ['assertHasNoErrors', ['email'], 'Component has error: email'],
    'rule no errors' => ['assertHasNoErrors', ['email' => 'min:6'], 'Component has [min] errors'],
]);

it('clears captured validation errors and failed rules when reused for successful or skipped rows', function (array $data): void {
    $importer = UserRowTestImporter::test();
    $importer->import(['name' => '', 'email' => 'x'])->assertHasErrors(['name', 'email']);

    expect($importer->import($data))->toBe($importer);
    $importer->assertHasNoErrors()->assertHasNoErrors(['email' => 'min']);
    expect($importer->failedRules())->toBe([]);
    expect(fn () => $importer->assertHasErrors())->toThrow(AssertionFailedError::class, 'Component has no errors.');
})->with([
    'success' => [['name' => 'Ada Lovelace', 'email' => 'ada@example.com']],
    'skipped' => [['skip' => true]],
]);

it('captures a `ValidationException` raised in a lifecycle hook', function (): void {
    $exception = ValidationException::withMessages(['custom' => 'Rejected by the hook.']);

    $importer = UserRowTestImporter::test(options: ['exception' => $exception])
        ->import(['name' => 'Ada Lovelace', 'email' => 'ada@example.com'])
        ->assertHasErrors(['custom'])
        ->assertHasErrors(['custom' => 'Rejected by the hook.']);

    expect($importer->failedRules())->toBe([]);

    $this->assertDatabaseCount('users', 0);
});

it('captures deliberate row failures before resolution and in hooks, including empty messages', function (string $stage, string $message): void {
    $importer = UserRowTestImporter::test()->import([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        $stage => new RowImportFailedException($message),
    ])->assertHasNoErrors();

    expect($importer->assertHasRowFailure())->toBe($importer);
    expect($importer->assertHasRowFailure($message))->toBe($importer);
    expect(fn () => $importer->assertHasNoRowFailure())->toThrow(AssertionFailedError::class, "Importer has a row failure: [{$message}].");

    if ($stage === 'resolutionException') {
        expect($importer->getRecord())->toBeNull();
    } else {
        expect($importer->getRecord()->exists)->toBeFalse();
    }

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('failed_import_rows', 0);
})->with([
    'before resolution' => ['resolutionException', 'No matching user.'],
    'before save hook' => ['exception', 'Cannot import this row.'],
    'empty message' => ['exception', ''],
]);

it('rejects non-exact row failure messages', function (string $message): void {
    $importer = UserRowTestImporter::test()->import([
        'resolutionException' => new RowImportFailedException('No matching user.'),
    ]);

    expect(fn (): TestableImport => $importer->assertHasRowFailure($message))
        ->toThrow(AssertionFailedError::class, 'Importer row failure message does not match.');
})->with(['Wrong message.', 'matching user', '']);

it('keeps row failures separate from validation and replaces both states on reuse', function (): void {
    $importer = UserRowTestImporter::test();

    $importer->import(['resolutionException' => new RowImportFailedException('No matching user.')])
        ->assertHasRowFailure()->assertHasNoErrors();

    $importer->import(['name' => '', 'email' => 'x'])->assertHasErrors(['name', 'email']);
    expect($importer->assertHasNoRowFailure())->toBe($importer);
    expect(fn (): TestableImport => $importer->assertHasRowFailure())->toThrow(AssertionFailedError::class, 'Importer has no row failure.');

    $importer->import(['resolutionException' => new RowImportFailedException('Another row failure.')])
        ->assertHasRowFailure('Another row failure.')->assertHasNoErrors();
    expect($importer->failedRules())->toBe([]);
});

it('clears row failures for successful and skipped rows', function (array $data): void {
    $importer = UserRowTestImporter::test();
    $importer->import(['resolutionException' => new RowImportFailedException('No matching user.')])->assertHasRowFailure();

    $importer->import($data)->assertHasNoRowFailure()->assertHasNoErrors();
    expect(fn (): TestableImport => $importer->assertHasRowFailure(''))->toThrow(AssertionFailedError::class, 'Importer has no row failure.');
})->with([
    'success' => [['name' => 'Ada Lovelace', 'email' => 'ada@example.com']],
    'skipped' => [['skip' => true]],
]);

it('does not roll back records when a row failure occurs after saving', function (): void {
    $record = UserRowTestImporter::test()->import([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
        'afterSaveException' => new RowImportFailedException('Failure after saving.'),
    ])->assertHasRowFailure('Failure after saving.')->assertHasNoErrors()->getRecord();

    $this->assertDatabaseHas('users', ['id' => $record->getKey(), 'email' => 'ada@example.com']);
});

it('propagates unexpected exceptions unchanged and clears prior captured failures', function (array $previousRow): void {
    $exception = new RuntimeException('Unexpected failure.');
    $importer = UserRowTestImporter::test();
    $importer->import($previousRow);

    try {
        $importer->import(['name' => 'Ada Lovelace', 'email' => 'ada@example.com', 'exception' => $exception]);
        $this->fail('Expected the importer exception.');
    } catch (Throwable $caughtException) {
        expect($caughtException)->toBe($exception);
    }

    $importer->assertHasNoErrors()->assertHasNoRowFailure();
    expect($importer->failedRules())->toBe([]);

    $this->assertDatabaseCount('users', 0);
})->with([
    'validation failure' => [['name' => '', 'email' => 'x']],
    'row failure' => [['resolutionException' => new RowImportFailedException('No matching user.')]],
]);

it('returns `null` from `getRecord()` for a skipped row without retaining the previous record', function (): void {
    $importer = UserRowTestImporter::test();

    expect(fn (): TestableImport => $importer->assertImported())->toThrow(AssertionFailedError::class, 'has not completed without an exception')
        ->and(fn (): TestableImport => $importer->assertSkipped())->toThrow(AssertionFailedError::class, 'has not completed without an exception');

    $importer->import(['name' => 'Ada Lovelace', 'email' => 'ada@example.com']);
    expect($importer->assertImported())->toBe($importer)
        ->and($importer->getRecord())->toBeInstanceOf(User::class)
        ->and(fn (): TestableImport => $importer->assertSkipped())->toThrow(AssertionFailedError::class, 'but it was imported');

    $importer->import(['skip' => true]);
    expect($importer->assertSkipped())->toBe($importer)
        ->and($importer->getRecord())->toBeNull()
        ->and(fn (): TestableImport => $importer->assertImported())->toThrow(AssertionFailedError::class, 'but it was skipped');

    $exception = new RuntimeException('Failure before resolution.');

    try {
        $importer->import(['resolutionException' => $exception]);
        $this->fail('Expected the importer exception.');
    } catch (RuntimeException $caughtException) {
        expect($caughtException)->toBe($exception);
    }

    expect(fn (): TestableImport => $importer->assertImported())->toThrow(AssertionFailedError::class)
        ->and(fn (): TestableImport => $importer->assertSkipped())->toThrow(AssertionFailedError::class);

    $this->assertDatabaseCount('users', 1);
});

it('rejects both completed outcome assertions after exceptions and recovers on reuse', function (string $stage, Closure $makeException, string $message): void {
    $importer = UserRowTestImporter::test(options: ['updateExisting' => true]);
    $data = ['name' => 'Ada Lovelace', 'email' => 'ada@example.com'];
    $importer->import($data)->assertImported();
    $exception = $makeException();

    try {
        $importer->import([...$data, $stage => $exception]);

        if ((! $exception instanceof ValidationException) && (! $exception instanceof RowImportFailedException)) {
            $this->fail('Expected the importer exception.');
        }
    } catch (Throwable $caughtException) {
        expect($caughtException)->toBe($exception)
            ->not->toBeInstanceOf(ValidationException::class)
            ->not->toBeInstanceOf(RowImportFailedException::class);
    }

    expect(fn (): TestableImport => $importer->assertImported())->toThrow(AssertionFailedError::class, $message)
        ->and(fn (): TestableImport => $importer->assertSkipped())->toThrow(AssertionFailedError::class, $message);

    if ($stage === 'afterSaveException') {
        expect($importer->getRecord()->exists)->toBeTrue();
    }

    $importer->import(['skip' => true])->assertSkipped();
    $importer->import($data)->assertImported();
})->with([
    'validation before resolution' => ['resolutionException', static fn () => ValidationException::withMessages(['custom' => 'Rejected.']), 'Component has errors: "custom"'],
    'deliberate failure before resolution' => ['resolutionException', static fn (): RowImportFailedException => new RowImportFailedException('Rejected.'), 'Importer has a row failure: [Rejected.].'],
    'validation after save' => ['afterSaveException', static fn () => ValidationException::withMessages(['custom' => 'Rejected.']), 'Component has errors: "custom"'],
    'empty validation after save' => ['afterSaveException', static fn () => ValidationException::withMessages([]), 'has not completed without an exception'],
    'deliberate failure after save' => ['afterSaveException', static fn (): RowImportFailedException => new RowImportFailedException(''), 'Importer has a row failure: [].'],
    'unexpected exception after save' => ['afterSaveException', static fn (): RuntimeException => new RuntimeException('Unexpected failure.'), 'has not completed without an exception'],
    'unexpected error after save' => ['afterSaveException', static fn (): TypeError => new TypeError('Unexpected error.'), 'has not completed without an exception'],
]);

it('asserts an imported outcome without requiring custom `saveRecord()` implementations to persist the record', function (): void {
    $record = UserRowTestImporter::test(options: ['skipSaving' => true])->import([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
    ])->assertImported()->getRecord();

    expect($record)->toBeInstanceOf(User::class)->exists->toBeFalse();
    $this->assertDatabaseCount('users', 0);
});

it('resolves the importer and `TestableImport` through the container with named arguments to `test()` without changing authentication', function (): void {
    $authenticatedUser = User::factory()->create();
    $importUser = User::factory()->create();
    $this->actingAs($authenticatedUser);
    $import = app(Import::class);
    $import->setRelation('user', $importUser);
    $resolvedImporter = null;
    $resolvedTestableImport = null;

    app()->bind(UserRowTestImporter::class, function ($application, array $parameters) use (&$resolvedImporter): UserRowTestImporter {
        return $resolvedImporter = new UserRowTestImporter(...$parameters);
    });

    app()->bind(TestableImport::class, function ($application, array $parameters) use (&$resolvedTestableImport): TestableImport {
        return $resolvedTestableImport = new TestableImport(...$parameters);
    });

    $testableImport = UserRowTestImporter::test(
        columnMap: ['name' => 'Full name', 'email' => 'Email address'],
        options: ['updateExisting' => true],
        import: $import,
    )->import(['Full name' => 'Updated name', 'Email address' => $importUser->email])->assertImported();

    expect($testableImport)->toBeInstanceOf(TestableImport::class)->toBe($resolvedTestableImport)
        ->and($resolvedImporter->getImport())->toBe($import)
        ->and($import->importer)->toBe(UserRowTestImporter::class)
        ->and($import->getColumnMap())->toBe(['name' => 'Full name', 'email' => 'Email address'])
        ->and($import->getOptions())->toBe(['updateExisting' => true])
        ->and($resolvedImporter->getOptions())->toBe(['updateExisting' => true])
        ->and($resolvedImporter->getImport()->user)->toBe($importUser)
        ->and($resolvedImporter->authenticatedUserBeforeSave)->toBe($authenticatedUser)
        ->and(auth()->user())->toBe($authenticatedUser);

    $this->assertDatabaseHas('users', ['id' => $importUser->getKey(), 'name' => 'Updated name']);
});

it('does not associate the authenticated user with the default import context', function (): void {
    $authenticatedUser = User::factory()->create();
    $this->actingAs($authenticatedUser);
    $resolvedImporter = null;

    app()->bind(UserRowTestImporter::class, function ($application, array $parameters) use (&$resolvedImporter): UserRowTestImporter {
        return $resolvedImporter = new UserRowTestImporter(...$parameters);
    });

    UserRowTestImporter::test()->import([
        'name' => 'Ada Lovelace',
        'email' => 'ada@example.com',
    ]);

    expect($resolvedImporter->getImport()->exists)->toBeFalse()
        ->and($resolvedImporter->getImport()->user_id)->toBeNull()
        ->and($resolvedImporter->getImport()->user)->toBeNull()
        ->and($resolvedImporter->authenticatedUserBeforeSave)->toBe($authenticatedUser)
        ->and(auth()->user())->toBe($authenticatedUser);
});

class UserRowTestImporter extends Importer
{
    public ?Authenticatable $authenticatedUserBeforeSave = null;

    /**
     * @return array<ImportColumn>
     */
    public static function getColumns(): array
    {
        return [
            ImportColumn::make('name')
                ->requiredMappingForNewRecordsOnly()
                ->castStateUsing(static fn (?string $state): string => trim($state ?? ''))
                ->rules(['required']),
            ImportColumn::make('email')->rules(['required', 'email', 'min:6']),
        ];
    }

    public function resolveRecord(): ?Model
    {
        if (isset($this->data['resolutionException'])) {
            throw $this->data['resolutionException'];
        }

        if ($this->data['skip'] ?? false) {
            return null;
        }

        if ($this->options['updateExisting'] ?? false) {
            return User::firstOrNew(['email' => $this->data['email']]);
        }

        return app(User::class);
    }

    protected function beforeSave(): void
    {
        $this->authenticatedUserBeforeSave = auth()->user();

        if (isset($this->data['exception'])) {
            throw $this->data['exception'];
        }

        if (isset($this->options['exception'])) {
            throw $this->options['exception'];
        }

        $this->record->password = 'set-by-before-save';
    }

    public function saveRecord(): void
    {
        if ($this->options['skipSaving'] ?? false) {
            return;
        }

        parent::saveRecord();
    }

    protected function afterSave(): void
    {
        if (isset($this->data['afterSaveException'])) {
            throw $this->data['afterSaveException'];
        }
    }

    public static function getCompletedNotificationBody(Import $import): string
    {
        return 'Import completed';
    }
}
