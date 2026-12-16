<?php

use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseMigrations;

uses(DatabaseMigrations::class);

it('requires login to view or submit the post editor', function (): void {
    $this->get('/app/dashboard')->assertUnauthorized();
    $this->postJson('/app/posts', ['component' => 'post', 'method' => 'submit', 'state' => ['headline' => 'Draft']])->assertUnauthorized();
    $this->assertDatabaseCount('posts', 0);
});

it('continues editing the signed-in author’s post and ordered notes', function (): void {
    $this->seed();
    $user = User::where('email', 'test@example.com')->sole();
    $this->actingAs($user);
    $submit = ['component' => 'post', 'method' => 'submit'];
    $created = $this->postJson('/app/posts', [...$submit, 'state' => [
        'headline' => 'First post', 'user_id' => -1, 'notes' => ['new'], 'notes.new.body' => 'Review draft',
    ]])->assertOk()->assertJsonMissingPath('errors');
    $post = Post::where('title', 'First post')->sole();
    expect($post->user_id)->toBe($user->id);
    $note = $post->notes()->sole();

    $this->postJson('/app/posts', [...$submit, 'editBaseline' => $created->json('submitted.editBaseline'), 'state' => [
        'headline' => 'Updated post', 'notes' => ['new', 'saved'], 'notes.new.body' => 'Check title',
        'notes.saved._record' => $note->id, 'notes.saved.body' => 'Reviewed',
    ]])->assertOk()->assertJsonMissingPath('errors');
    $this->assertDatabaseCount('posts', 3);
    expect($post->notes()->orderBy('position')->pluck('body')->all())->toBe(['Check title', 'Reviewed']);

    $foreign = Post::where('user_id', '!=', $user->id)->sole();
    $this->withSession(['post_editor.' . $user->id => $foreign->id])->get('/app/posts')->assertNotFound();
});
