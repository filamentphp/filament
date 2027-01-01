<?php

use Filament\Actions\DeleteBulkAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Tables\TestCase;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can render `DeleteBulkAction`', function (): void {
    livewire(PostsTable::class)
        ->assertActionExists(TestAction::make(DeleteBulkAction::class)->table()->bulk());
});

it('can mount `DeleteBulkAction` confirmation modal', function (): void {
    $posts = Post::factory()->count(3)->create();

    livewire(PostsTable::class)
        ->selectTableRecords($posts)
        ->mountAction(TestAction::make(DeleteBulkAction::class)->table()->bulk())
        ->assertActionMounted(TestAction::make(DeleteBulkAction::class)->table()->bulk());
});

it('can delete selected records using `DeleteBulkAction`', function (): void {
    $posts = Post::factory()->count(5)->create();

    livewire(PostsTable::class)
        ->callTableBulkAction(DeleteBulkAction::class, $posts);

    foreach ($posts as $post) {
        assertSoftDeleted($post);
    }
});

it('can show success notification after deleting records', function (): void {
    $posts = Post::factory()->count(3)->create();

    livewire(PostsTable::class)
        ->callTableBulkAction(DeleteBulkAction::class, $posts)
        ->assertNotified();
});

it('removes records from table after bulk deletion', function (): void {
    $posts = Post::factory()->count(3)->create();

    livewire(PostsTable::class)
        ->assertCanSeeTableRecords($posts)
        ->callTableBulkAction(DeleteBulkAction::class, $posts)
        ->assertCanNotSeeTableRecords($posts);
});

it('only deletes selected records', function (): void {
    $selectedPosts = Post::factory()->count(2)->create();
    $unselectedPosts = Post::factory()->count(2)->create();

    livewire(PostsTable::class)
        ->callTableBulkAction(DeleteBulkAction::class, $selectedPosts);

    foreach ($selectedPosts as $post) {
        assertSoftDeleted($post);
    }

    foreach ($unselectedPosts as $post) {
        expect($post->refresh()->deleted_at)->toBeNull();
    }
});

it('deletes the other records in a database transaction when a query fails for one of them', function (): void {
    [$firstPost, $failingPost, $lastPost] = Post::factory()->count(3)->create()->all();
    Exceptions::fake();

    // PostgreSQL aborts the transaction when a query fails.
    Post::deleting(static fn (Post $post): bool => (! $post->is($failingPost)) || DB::table('posts')->insert(['id' => $post->getKey()]));

    DeleteBulkAction::configureUsing(
        static fn (DeleteBulkAction $action): DeleteBulkAction => $action->databaseTransaction(),
        during: static fn () => livewire(PostsTable::class)
            ->callTableBulkAction(DeleteBulkAction::class, [$firstPost, $failingPost, $lastPost])
            ->assertNotified('Deleted 2 of 3'),
    );

    expect(Post::pluck('id')->all())->toBe([$failingPost->getKey()]);

    Exceptions::assertReportedCount(1);
});

it('stops and rolls back when the database transaction is lost while deleting a record', function (): void {
    [$firstPost, $failingPost, $lastPost] = Post::factory()->count(3)->create()->all();

    Post::deleting(static fn (Post $post) => throw_if($post->is($failingPost), new DeadlockException('The transaction was aborted.')));

    DeleteBulkAction::configureUsing(
        static fn (DeleteBulkAction $action): DeleteBulkAction => $action->databaseTransaction(),
        during: static fn () => expect(
            static fn () => livewire(PostsTable::class)
                ->callTableBulkAction(DeleteBulkAction::class, [$firstPost, $failingPost, $lastPost]),
        )->toThrow(DeadlockException::class),
    );

    expect(Post::count())->toBe(3);
});

it('returns `delete` from `getDefaultName()`', function (): void {
    expect(DeleteBulkAction::getDefaultName())->toBe('delete');
});
