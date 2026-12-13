<?php

use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\Testing\TestAction;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tests\Fixtures\Livewire\PostsTable;
use Filament\Tests\Fixtures\Models\Post;
use Filament\Tests\Tables\TestCase;

use function Filament\Tests\livewire;
use function Pest\Laravel\assertModelExists;
use function Pest\Laravel\assertModelMissing;
use function Pest\Laravel\assertNotSoftDeleted;
use function Pest\Laravel\assertSoftDeleted;

uses(TestCase::class);

it('can filter records by trashed status', function (): void {
    $posts = Post::factory()->count(5)->create();
    $trashedPosts = Post::factory()->count(5)->trashed()->create();

    livewire(PostsTable::class)
        ->assertCanSeeTableRecords($posts)
        ->assertCanNotSeeTableRecords($trashedPosts)
        ->filterTable(TrashedFilter::class, true)
        ->assertCanSeeTableRecords($posts)
        ->assertCanSeeTableRecords($trashedPosts)
        ->filterTable(TrashedFilter::class, false)
        ->assertCanNotSeeTableRecords($posts)
        ->assertCanSeeTableRecords($trashedPosts)
        ->filterTable(TrashedFilter::class, null)
        ->assertCanSeeTableRecords($posts)
        ->assertCanNotSeeTableRecords($trashedPosts);
});

it('can delete records that are not already deleted', function (): void {
    $post = Post::factory()->create();
    $trashedPost = Post::factory()->trashed()->create();

    assertModelExists($post);
    assertNotSoftDeleted($post);

    assertModelExists($trashedPost);
    assertSoftDeleted($trashedPost);

    livewire(PostsTable::class)
        ->callTableAction(DeleteAction::class, $post)
        ->filterTable(TrashedFilter::class, true)
        ->assertActionHidden(TestAction::make(DeleteAction::class)->table($trashedPost))
        ->mountTableAction(DeleteAction::class, $trashedPost)
        ->assertActionNotMounted(TestAction::make(DeleteAction::class)->table());

    assertSoftDeleted($post);

    assertModelExists($trashedPost);
    assertSoftDeleted($trashedPost);
});

it('can force delete records that are already deleted', function (): void {
    $post = Post::factory()->create();
    $trashedPost = Post::factory()->trashed()->create();

    assertModelExists($post);
    assertNotSoftDeleted($post);

    assertModelExists($trashedPost);
    assertSoftDeleted($trashedPost);

    livewire(PostsTable::class)
        ->assertActionHidden(TestAction::make(ForceDeleteAction::class)->table($post))
        ->mountTableAction(ForceDeleteAction::class, $post)
        ->assertActionNotMounted(TestAction::make(ForceDeleteAction::class)->table())
        ->filterTable(TrashedFilter::class, true)
        ->callTableAction(ForceDeleteAction::class, $trashedPost);

    assertModelExists($post);
    assertNotSoftDeleted($post);

    assertModelMissing($trashedPost);
});

it('can restore records that are already deleted', function (): void {
    $post = Post::factory()->create();
    $trashedPost = Post::factory()->trashed()->create();

    assertModelExists($post);
    assertNotSoftDeleted($post);

    assertModelExists($trashedPost);
    assertSoftDeleted($trashedPost);

    livewire(PostsTable::class)
        ->assertActionHidden(TestAction::make(RestoreAction::class)->table($post))
        ->mountTableAction(RestoreAction::class, $post)
        ->assertActionNotMounted(TestAction::make(RestoreAction::class)->table())
        ->filterTable(TrashedFilter::class, true)
        ->callTableAction(RestoreAction::class, $trashedPost);

    assertModelExists($post);
    assertNotSoftDeleted($post);

    assertModelExists($trashedPost);
    assertNotSoftDeleted($trashedPost);
});

it('can access record for action after record no longer matches `TrashedFilter`', function (): void {
    $post = Post::factory()->create();

    livewire(PostsTable::class)
        ->filterTable(TrashedFilter::class, null)
        ->assertCanSeeTableRecords([$post])
        ->tap(fn () => $post->delete())
        ->callAction(TestAction::make(RestoreAction::class)->table($post));

    assertNotSoftDeleted($post);
});

it('has default name `trashed`', function (): void {
    expect(TrashedFilter::getDefaultName())->toBe('trashed');
});

it('has translated labels', function (): void {
    $filter = TrashedFilter::make('trashed');

    expect($filter->getTrueLabel())->toBeString()->not->toBeEmpty();
    expect($filter->getFalseLabel())->toBeString()->not->toBeEmpty();
    expect($filter->getLabel())->toBeString()->not->toBeEmpty();
});

it('uses the status label configured on a cloned filter', function (): void {
    $table = livewire(PostsTable::class)->filterTable(TrashedFilter::class, false)->instance()->getTable();
    $filter = clone $table->getFilter('trashed');

    expect($filter->falseLabel('Deleted posts')->getIndicators()[0]->getLabel())->toBe('Deleted posts');
});

it('cannot access record for action after record no longer matches non-excluded filter', function (): void {
    $post = Post::factory()->create(['is_published' => true]);

    livewire(PostsTable::class)
        ->filterTable('is_published')
        ->assertCanSeeTableRecords([$post])
        ->tap(fn () => $post->update(['is_published' => false]));

    livewire(PostsTable::class)
        ->filterTable('is_published')
        ->mountTableAction(DeleteAction::class, $post)
        ->assertActionNotMounted(TestAction::make(DeleteAction::class)->table());
});
