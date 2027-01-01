<?php

it('shows the private office photo through a temporary URL and the missing branch photo as the default image', function (): void {
    $page = json_decode(json_encode($this->get('/admin/images')->assertOk()->viewData('page')), associative: true);
    $schema = $page['props']['page']['schema'][0]['schema'];
    $headquarters = $schema[0]['props']['items'][0]['src'];

    expect($headquarters)->toContain('/demo-images/offices/london.svg?expires=')
        ->and($schema[1]['props']['items'][0]['src'])->toStartWith('data:image/svg+xml,');

    $this->get($headquarters)->assertOk()->assertHeader('Content-Type', 'image/svg+xml');
    $this->get('/demo-images/offices/london.svg')->assertForbidden();
});
