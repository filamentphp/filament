<?php

namespace App\Filament;

use App\Models\Post;
use App\Models\User;
use Filament\Context;
use Filament\Forms\Components\Form;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\RichEditor\MentionProvider;
use Filament\Forms\Components\RichEditor\RichContent;
use Filament\Forms\Components\RichEditor\ToolbarButtonGroup;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Page;
use Filament\Persistence\ModelPersistence;
use Filament\Schema;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Upload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;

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
                $user = $request->user();

                if (! $user instanceof User) {
                    abort(403);
                }

                $userId = Auth::id();
                $continuation = 'post_editor.' . $userId;
                $selected = $request->session()->get($continuation);
                $directory = "post-images/{$userId}";
                $content = RichContent::make()->customTextColors()->customBlocks(['Editorial' => [QuoteBlock::class]])
                    ->mergeTags(['author' => static fn (): string => $user->name, 'year' => static fn (): string => now()->format('Y')])
                    ->mergeTagLabels(['author' => 'Author name', 'year' => 'Current year'])
                    ->mentions([MentionProvider::make('@')->items(['ada' => 'Ada Brooks', 'lin' => 'Lin Chen', 'sam' => 'Sam Rivera'])])
                    ->upload(
                        Upload::make('post-images')
                            ->disk('local')
                            ->directory($directory)
                            ->maxSize(2048)
                            ->resolveExistingUsing(static fn (string $reference): ?string => preg_match('/\A[a-f0-9]{64}\.(jpg|png)\z/', $reference) ? "{$directory}/{$reference}" : null)
                            ->previewUrlUsing(static fn (string $file): string => URL::temporarySignedRoute('storage.local', now()->addMinutes(5), ['path' => $file], absolute: false)),
                    );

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
                                ->saveUploadedFileAttachmentUsing(static fn (Context $context, string $reference): string => basename($context->upload()->store($reference)))
                                ->resizableImages()
                                ->searchableCustomBlocks()
                                ->placeholder('Write your post…')
                                ->stickyToolbar()
                                ->toolbarButtons([
                                    [ToolbarButtonGroup::make('Paragraph style', ['paragraph', 'h2', 'h3', 'h4'])->textualButtons()],
                                    ['bold', 'italic', 'underline', 'textColor', 'link'],
                                    ['alignStart', 'alignCenter', 'alignEnd'],
                                    ['blockquote', 'bulletList', 'orderedList'],
                                    ['details', 'grid', 'table', 'attachFiles', 'customBlocks', 'mergeTags'],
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
