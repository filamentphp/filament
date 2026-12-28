<?php

namespace App\Filament;

use App\Models\Post;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class Posts extends Page
{
    public function getTitle(): string
    {
        return 'Post editor';
    }

    public function configureContent(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Your post')->schema(static function (Request $request): array {
                $userId = Auth::id();
                $continuation = 'post_editor.' . $userId;
                $selected = $request->session()->get($continuation);
                $content = RichContent::make()->customTextColors();

                return [
                    Form::make('post')
                        ->subject($selected === null ? Post::class : static fn (): Post => Post::query()->where('user_id', $userId)->whereKey($selected)->firstOrFail())
                        ->persistence(ModelPersistence::make()
                            ->value('user_id', $userId)
                            ->authorizeUsing(static fn (?Post $subject): bool => $subject === null || $subject->user_id === $userId)
                            ->afterSave(static fn (Post $subject) => $request->session()->put($continuation, $subject->id)))
                        ->submitActionLabel('Save post')
                        ->schema([
                            TextInput::make('headline')->attribute('title')->required()->maxLength(255),
                            RichEditor::make('body')
                                ->richContent($content)
                                ->placeholder('Write your post…')
                                ->stickyToolbar()
                                ->toolbarButtons([
                                    [ToolbarButtonGroup::make('Paragraph style', ['paragraph', 'h2', 'h3', 'h4'])->textualButtons()],
                                    ['bold', 'italic', 'underline', 'textColor', 'link'],
                                    ['alignStart', 'alignCenter', 'alignEnd'],
                                    ['blockquote', 'bulletList', 'orderedList'],
                                    ['details', 'grid', 'table'],
                                    ['undo', 'redo'],
                                ]),
                            Text::make(static fn (?Post $subject): string => $subject === null ? 'No post has been created yet.' : 'Editing post ' . $subject->id),
                            Repeater::make('notes')
                                ->relationship()
                                ->orderColumn('position')
                                ->schema([TextInput::make('body')->label('Note')->required()]),
                            TextEntry::make('savedBody')
                                ->label('Saved post')
                                ->state(static fn (?Post $subject): ?string => $subject?->body)
                                ->richContent($content),
                        ]),
                ];
            }),
        ]);
    }
}
