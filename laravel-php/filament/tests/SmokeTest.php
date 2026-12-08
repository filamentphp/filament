<?php

it('boots the package in Laravel and returns an Inertia response', function (): void {
    $this->get('/filament-smoke', ['X-Inertia' => 'true'])
        ->assertOk()
        ->assertHeader('X-Inertia', 'true')
        ->assertJsonPath('component', 'Smoke')
        ->assertJsonPath('props.ready', true);
});
