<?php

use Filament\Context;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Get;
use Filament\Page;
use Filament\Panel;
use Illuminate\Support\HtmlString;

class TagsInputTestTopics extends TagsInput
{
    public function getSuggestions(Context $context): array
    {
        return ['laravel', 'filament'];
    }

    public function submitValue(Context $context, mixed $value): mixed
    {
        return array_map(strtoupper(...), parent::submitValue($context, $value));
    }
}

it('resolves `TagsInput` settings from collections, callbacks and views', function (): void {
    Panel::make('admin')->pages([Page::make('posts')->content([
        Form::make('post')->fillUsing(static fn (): array => ['topics' => 'php;laravel', 'keywords' => 'a,b', 'sizes' => [12, 'large', 1.5, null, true], 'labels' => collect(['x' => 'bug', 'y' => '', 'z' => 'docs'])->filter(), 'keyed' => ['a' => 'news']])->schema([
            TagsInput::make('topics')->separator(';')->suggestions(static fn (Get $get): array => $get('keywords') === [] ? ['php', 'go'] : ['none']),
            TagsInput::make('keywords')->separator()->separator(null)->suggestions(collect(['x' => 'news', 'y' => 'guides']))
                ->loadingPlaceholder(new HtmlString('<span>Loading tags…</span>')),
            TagsInput::make('sizes'),
            TagsInput::make('labels'),
            TagsInput::make('keyed'),
        ]),
    ])])->register();

    $this->get('/admin/posts', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.props.state', ['topics' => ['php', 'laravel'], 'keywords' => [], 'sizes' => ['12', 'large', '1.5'], 'labels' => ['bug', 'docs'], 'keyed' => []])
        ->assertJsonPath('props.page.schema.0.schema.0.props.suggestions', ['php', 'go'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.suggestions', ['news', 'guides'])
        ->assertJsonPath('props.page.schema.0.schema.1.props.loadingPlaceholder', '<span>Loading tags…</span>');
});

it('lets a `TagsInput` subclass supply its own suggestions and saved value', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('posts')->content([
        Form::make('post')->schema([
            TagsInputTestTopics::make('topics')->suggestions(['ignored'])->trim(),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->get('/admin/posts', ['X-Inertia' => 'true'])->assertOk()
        ->assertJsonPath('props.page.schema.0.schema.0.type', 'tags-input')
        ->assertJsonPath('props.page.schema.0.schema.0.props.suggestions', ['laravel', 'filament']);

    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => [' php ', 'go']]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['topics' => ['PHP', 'GO']]);
});

it('shows every failing tag rule with `showAllValidationMessages()`', function (): void {
    Panel::make('admin')->pages([Page::make('posts')->content([
        Form::make('post')->schema([
            TagsInput::make('topics')->rule('max:1')->nestedRecursiveRules('min:3|alpha')->showAllValidationMessages(),
        ]),
    ])])->register();

    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => ['a1', 'ok']]])
        ->assertOk()
        ->assertJsonPath('errors.topics', [
            'The topics field must not have more than 1 items.',
            'The topics field must be at least 3 characters.',
            'The topics field must only contain letters.',
        ]);
});

it('replaces tag messages with `*` keys in `validationMessages()`, and leaves out tags that clean to nothing', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('posts')->content([
        Form::make('post')->schema([
            TagsInput::make('topics')->rule('max:2')->nestedRecursiveRules(['max:5'])->stripCharacters('#')->trim()
                ->validationMessages(['max' => 'Two topics at most.', '*.max' => 'Each topic is short.']),
            TagsInput::make('labels')->nestedRecursiveRules(['max:5'])->validationMessages(['max' => 'Too many labels.']),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => ['laravel'], 'labels' => ['laravel']]])
        ->assertOk()
        ->assertJsonPath('errors.topics', 'Each topic is short.')
        ->assertJsonPath('errors.labels', 'The labels field must not be greater than 5 characters.');
    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => ['a', 'b', 'c'], 'labels' => []]])
        ->assertOk()->assertJsonPath('errors.topics', 'Two topics at most.');
    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => [' # ', 'php', 'go'], 'labels' => []]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['topics' => ['php', 'go'], 'labels' => []]);
});

it('leaves out an excluded `TagsInput` before its tag rules run', function (): void {
    $submitted = null;
    Panel::make('admin')->pages([Page::make('posts')->content([
        Form::make('post')->schema([
            TagsInput::make('topics')->rules(['exclude_if:draft,true'])->nestedRecursiveRules(['min:3']),
            Checkbox::make('draft'),
        ])->submitUsing(function (array $data) use (&$submitted): void {
            $submitted = $data;
        }),
    ])])->register();

    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => ['a'], 'draft' => true]])
        ->assertOk()->assertJsonMissingPath('errors');
    expect($submitted)->toBe(['draft' => true]);
    $this->postJson('/admin/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['topics' => ['a'], 'draft' => false]])
        ->assertOk()->assertJsonPath('errors.topics', 'The topics field must be at least 3 characters.');
});
