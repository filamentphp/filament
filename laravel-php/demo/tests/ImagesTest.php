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

it('shows project leads and contributors in the projects table through temporary URLs', function (): void {
    $page = json_decode(json_encode($this->get('/admin/tables')->assertOk()->viewData('page')), associative: true);
    $table = $page['props']['page']['schema'][1]['props'];
    $cells = array_column($table['records'][0]['cells'], 'props');
    $columns = array_column($table['columns'], 'name');
    $lead = $cells[array_search('lead', $columns, true)];
    $contributors = $cells[array_search('contributors', $columns, true)];

    expect($lead['items'][0])->toMatchArray(['alt' => 'Ada Brooks', 'tooltip' => 'Ada Brooks'])
        ->and($lead['items'][0]['src'])->toContain('/demo-images/team/ada.svg?expires=')
        ->and(array_column($contributors['items'], 'alt'))->toBe(['Lin Chen', 'Sam Rivera', 'Noor Haddad'])
        ->and($contributors)->toMatchArray(['circular' => true, 'stacked' => true, 'limitedRemainingCount' => 2, 'limitedRemainingTextTooltip' => 'Eli Kovacs, Mia Okafor']);

    $this->get($lead['items'][0]['src'])->assertOk();
});
