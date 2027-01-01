<?php

use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\HtmlString;

it('sends ordered mention items and merge tag labels, not replacements or provider code', function (): void {
    $people = MentionProvider::make(char: '@')
        ->items(static fn (): array => [8 => 'Ali', 0 => 'Ada', '00' => 'Salma'])
        ->extraAttributes(static fn (): array => [
            'data-provider' => 'people', 'aria-label' => 'User', 'data-id' => 'forged',
            'onclick' => 'alert(1)', 'style' => 'display:none', 'data-x onfocus' => 'alert(2)',
        ])
        ->noItemsMessage('No users')->noSearchResultsMessage('No matches')
        ->searchPrompt('Find someone')->searchingMessage('Looking…')
        ->url(static fn (string $id, string $label): string => "/users/{$id}");
    $content = RichContent::make()->mentions([$people])->mergeTags(['name' => 'Private value', '0' => 'Zero'])->mergeTagLabels(['name' => 'Customer']);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('format')->default('email'),
            RichEditor::make('body')->richContent($content)->mentions([])->mentions(null)->mergeTags([])->mergeTags(null)
                ->activePanel('mergeTags')->stickyPanels(),
            RichEditor::make('local')->richContent($content)
                ->mergeTags(static fn (Get $get): array => ['today', 'subject' => $get('format')])
                ->noMergeTagSearchResultsMessage(static fn (RichEditor $component): HtmlString => new HtmlString("<b>No {$component->getName()} tags</b>"))
                ->mentions([MentionProvider::make('#')->items(['bug' => 'Bug'])]),
            RichEditor::make('disabled')->mentions([])->mergeTags([])->richContent($content),
        ]),
    ])])->register();

    app()->setLocale('ar');
    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.mentions', [[
            'triggerCharacter' => '@',
            'items' => [['id' => '8', 'label' => 'Ali'], ['id' => '0', 'label' => 'Ada'], ['id' => '00', 'label' => 'Salma']],
            'isSearchable' => false, 'extraAttributes' => ['data-provider' => 'people', 'aria-label' => 'User'],
            'noOptionsMessage' => 'No users', 'noSearchResultsMessage' => 'No matches', 'searchPrompt' => 'Find someone', 'searchingMessage' => 'Looking…',
        ]])
        ->assertJsonPath('props.page.schema.0.schema.1.props.mergeTags', [['id' => 'name', 'label' => 'Customer'], ['id' => '0', 'label' => '0']])
        ->assertJsonPath('props.page.schema.0.schema.1.props.toolbarButtons.4', ['table', 'mergeTags'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.activePanel', 'mergeTags')
        ->assertJsonPath('props.page.schema.0.schema.1.props.stickyPanels', true)
        ->assertJsonPath('props.page.schema.0.schema.1.props.noMergeTagSearchResultsMessage', 'لا توجد حقول دمج تتطابق مع بحثك.')
        ->assertJsonPath('props.page.schema.0.schema.2.props.mergeTags', [['id' => 'today', 'label' => 'today'], ['id' => 'subject', 'label' => 'email']])
        ->assertJsonPath('props.page.schema.0.schema.2.props.noMergeTagSearchResultsMessage', ['html' => '<b>No local tags</b>', 'plain' => 'No local tags'])
        ->assertJsonCount(1, 'props.page.schema.0.schema.2.props.mentions')
        ->assertJsonPath('props.page.schema.0.schema.2.props.mentions.0.triggerCharacter', '#')
        ->assertJsonPath('props.page.schema.0.schema.2.props.mentions.0.searchPrompt', 'ابدأ بالكتابة للبحث')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.props.mentions')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.props.mergeTags')
        ->assertJsonMissingPath('props.page.schema.0.schema.3.props.activePanel')
        ->assertJsonPath('props.page.schema.0.schema.3.props.toolbarButtons.4', ['table'])
        ->assertDontSee('Private value')->assertDontSee('/users/')->assertDontSee('alert(');

    $this->postJson('/admin/dashboard', [
        'component' => 'post.disabled', 'method' => 'getMentionSearchResultsForJs', 'arguments' => ['triggerCharacter' => '@', 'search' => 'Ali'],
    ])->assertNotFound();
    expect($people->getSearchResults('aLI'))->toBe([8 => 'Ali'])
        ->and($people->getLabels(['00']))->toBe(['00' => 'Salma'])
        ->and($people->getUrl('8', 'Ali'))->toBe('/users/8');
});

it('rechecks current providers for exact triggers and batches only requested IDs as strings', function (): void {
    $reads = [];
    $people = MentionProvider::make('@@')
        ->getSearchResultsUsing(static fn (string $search): array => [22 => "{$search} Smith", 1 => "{$search} Adams"])
        ->getLabelsUsing(static function (array $ids) use (&$reads): array {
            $reads[] = $ids;

            return [0 => 'Zero', '00' => 'Double zero', 22 => 'Other user'];
        });
    $content = RichContent::make()->mentions([$people, MentionProvider::make('#')->items(['Issue'])]);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('mode')->default('public'),
            RichEditor::make('body')->richContent($content)->mentions(static fn (Get $get): ?array => $get('mode') === 'public' ? null : []),
        ]),
    ])])->register();

    $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.1.props.mentions.0.isSearchable', true)
        ->assertJsonPath('props.page.schema.0.schema.1.props.mentions.0.items', []);
    $request = ['component' => 'post.body', 'state' => ['mode' => 'public', 'body' => null]];
    $search = ['method' => 'getMentionSearchResultsForJs', 'arguments' => ['triggerCharacter' => '@@', 'search' => 'Ada']];
    $this->postJson('/admin/dashboard', $request + $search)->assertOk()->assertExactJson(['result' => [
        ['id' => '22', 'label' => 'Ada Smith'], ['id' => '1', 'label' => 'Ada Adams'],
    ]]);
    $this->postJson('/admin/dashboard', $request + ['method' => $search['method'], 'arguments' => ['triggerCharacter' => '@', 'search' => 'Ada']])
        ->assertOk()->assertExactJson(['result' => []]);
    $labels = ['method' => 'getMentionLabelsForJs', 'arguments' => ['mentions' => [
        ['triggerCharacter' => '@@', 'id' => '00'], ['triggerCharacter' => '@@', 'id' => '0'],
        ['triggerCharacter' => '@@', 'id' => '00'], ['triggerCharacter' => '@', 'id' => '22'], ['triggerCharacter' => '#', 'id' => '0'],
    ]]];
    $response = $this->postJson('/admin/dashboard', $request + $labels)->assertOk()->assertExactJson(['result' => [
        '@@' => ['00' => 'Double zero', 0 => 'Zero'], '#' => [0 => 'Issue'],
    ]]);
    expect(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->result->{'#'})->toBeObject();

    $request['state']['mode'] = 'restricted';
    $this->postJson('/admin/dashboard', $request + $search)->assertOk()->assertExactJson(['result' => []]);
    $response = $this->postJson('/admin/dashboard', $request + $labels)->assertOk();
    expect(json_decode($response->getContent(), flags: JSON_THROW_ON_ERROR)->result)->toEqual((object) [])->and($reads)->toBe([['00', '0']]);
});

it('does not authorize a mention from a previous search or label read', function (): void {
    $allowed = true;
    $people = MentionProvider::make('@')->getSearchResultsUsing(static fn (): array => [1 => 'Ada'])
        ->getLabelsUsing(static function (array $ids) use (&$allowed): array {
            return $allowed ? [1 => 'Ada'] : [];
        });
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([RichEditor::make('body')->mentions([$people])])->submitUsing(static fn (): null => null),
    ])])->register();

    $request = ['component' => 'post.body', 'state' => ['body' => null]];
    $this->postJson('/admin/dashboard', $request + ['method' => 'getMentionSearchResultsForJs', 'arguments' => ['triggerCharacter' => '@', 'search' => 'Ada']])
        ->assertOk()->assertJsonPath('result.0.id', '1');
    $mentions = array_map(static fn (int $id): array => ['triggerCharacter' => '@', 'id' => (string) $id], range(1, 100));
    $this->postJson('/admin/dashboard', $request + ['method' => 'getMentionLabelsForJs', 'arguments' => ['mentions' => $mentions]])
        ->assertOk()->assertJsonPath('result.@.1', 'Ada');

    $allowed = false;
    $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
        ['type' => 'mention', 'attrs' => ['id' => '1', 'char' => '@', 'label' => 'Ada']],
    ]]]];
    $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit', 'state' => ['body' => ['document' => json_encode($document)]],
    ])->assertOk()->assertJsonPath('errors.body', "You can't add this mention.")->assertJsonMissingPath('submitted');
});

it('rejects malformed or oversized reads before invoking provider callbacks', function (): void {
    $provider = MentionProvider::make('@')->items(static fn (): never => throw new LogicException('Unexpected read'));
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([RichEditor::make('body')->mentions([$provider])]),
    ])])->register();
    $request = ['component' => 'post.body', 'state' => ['body' => null]];

    foreach ([['search' => 'A'], ['triggerCharacter' => 0, 'search' => 'A'], ['triggerCharacter' => '@', 'search' => []]] as $arguments) {
        $this->postJson('/admin/dashboard', $request + ['method' => 'getMentionSearchResultsForJs', 'arguments' => $arguments])->assertUnprocessable();
    }

    $pair = ['triggerCharacter' => '@', 'id' => '1'];

    foreach (['bad', $pair, [$pair, 2], [['triggerCharacter' => '@', 'id' => 1]], [['triggerCharacter' => [], 'id' => '1']], array_fill(0, 101, $pair)] as $mentions) {
        $this->postJson('/admin/dashboard', $request + ['method' => 'getMentionLabelsForJs', 'arguments' => ['mentions' => $mentions]])->assertUnprocessable();
    }
});

it('rejects duplicate triggers on a dynamically resolved field', function (): void {
    RichEditor::make('body')->mentions(static fn (): array => [MentionProvider::make('@'), MentionProvider::make('@')])
        ->getMentionProviders(app(Context::class));
})->throws(LogicException::class, 'unique, non-empty trigger');

it('reserves `{{` only while the merge tag picker is enabled', function (): void {
    $content = RichContent::make()->mergeTags(['name' => 'Ada']);
    $editor = RichEditor::make('body')->richContent($content)->mentions([MentionProvider::make('{{')]);
    $editor->mergeTags([])->validate();

    expect(fn () => $editor->mergeTags(null)->validate())->toThrow(LogicException::class, '{{')
        ->and(fn (): array => $editor->mergeTags(static fn (): array => ['name'])->getProps(app(Context::class)))
        ->toThrow(LogicException::class, '{{');
});

it('allows moving and removing unavailable mentions but rejects new IDs, triggers and extra copies', function (bool $json): void {
    $archived = ['type' => 'mention', 'attrs' => ['id' => '01', 'char' => '@']];
    $body = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$archived]]]];
    $provider = MentionProvider::make('@')->items([1 => 'Ada']);
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([
            TextInput::make('mode'),
            RichEditor::make('body')->json($json)->default($body)
                ->mentions(static fn (Get $get): array => $get('mode') === 'restricted' ? [] : [$provider])
                ->validationMessages(['mention' => 'Select an available person.']),
        ])->submitUsing(static fn (): null => null),
    ])])->register();

    $submit = fn (array $nodes, string $mode = 'public') => $this->postJson('/admin/dashboard', [
        'component' => 'post', 'method' => 'submit', 'state' => ['mode' => $mode, 'body' => ['document' => json_encode([
            'type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $nodes]],
        ])]],
    ])->assertOk();
    $available = ['type' => 'mention', 'attrs' => ['id' => '1', 'char' => '@']];
    $submit([$available, $archived])->assertJsonStructure(['submitted']);
    $submit([$archived], 'restricted')->assertJsonStructure(['submitted']);
    $submit([])->assertJsonStructure(['submitted']);
    $submit([$archived, $archived])->assertJsonPath('errors.body', 'Select an available person.')->assertJsonMissingPath('submitted');
    $submit([$available], 'restricted')->assertJsonStructure(['errors' => ['body']]);
    $submit([['type' => 'mention', 'attrs' => ['id' => '1', 'char' => '@@', 'label' => 'Ada']]])->assertJsonStructure(['errors' => ['body']]);
    $submit([['type' => 'mention', 'attrs' => ['id' => '2', 'char' => '@', 'label' => 'Ada']]])->assertJsonStructure(['errors' => ['body']]);
})->with([false, true]);

it('checks submitted IDs in batches without resolving merge values or counting display labels', function (): void {
    $batches = [];
    $saved = null;
    $provider = MentionProvider::make('@')->getLabelsUsing(static function (array $ids) use (&$batches): array {
        $batches[] = $ids;

        return array_fill_keys($ids, 'A long display name');
    })->url(static fn (): never => throw new LogicException('Unexpected link'));
    $content = RichContent::make()->json()->mentions([$provider])->mergeTags(['name' => static fn (): never => throw new LogicException('Unexpected replacement')]);
    $nodes = [['type' => 'mergeTag', 'attrs' => ['id' => 'name']]];
    $ids = array_map(strval(...), range(0, 100));

    foreach ([...$ids, '0'] as $id) {
        $nodes[] = ['type' => 'mention', 'attrs' => ['id' => $id, 'char' => '@']];
    }

    $document = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => $nodes]]];
    Panel::make('admin')->pages([Page::make('dashboard')->content([
        Form::make('post')->schema([RichEditor::make('body')->richContent($content)->default($document)->maxLength(400)])
            ->submitUsing(static function (array $data) use (&$saved): void {
                $saved = $data['body'];
            }),
    ])])->register();

    $state = $this->get('/admin/dashboard', ['X-Inertia' => 'true'])->assertOk()->json('props.page.schema.0.props.state');
    expect(json_decode($state['body']['document'], true))->toBe($document)->and($batches)->toBe([]);
    $forged = $document;
    $forged['content'][0]['content'][0]['content'] = [['type' => 'text', 'text' => 'Forged']];
    $forged['content'][0]['content'][1]['attrs'] += ['href' => '/forged', 'label' => 'Forged', 'extra' => ['data-focus' => 'forged']];
    $state['body']['document'] = json_encode($forged);
    $this->postJson('/admin/dashboard', ['component' => 'post', 'method' => 'submit', 'state' => $state])->assertOk()->assertJsonStructure(['submitted']);
    expect($saved)->toBe($document)->and($batches)->toBe(array_chunk($ids, 100));
});
