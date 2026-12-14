<?php

use App\Filament\FileUploads;
use Aws\MockHandler;
use Aws\Result;
use Filament\Panel;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

it('serves temporary photos with their detected type and restores saved photos only in the uploading session', function (string $name, string $mimeType): void {
    Storage::fake('local', config('filesystems.disks.local'));
    $upload = $this->post('/admin/file-uploads', [
        'component' => 'profile.gallery',
        'file' => UploadedFile::fake()->image($name, 40, 30),
    ], ['X-Filament-Upload' => 'upload', 'Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=files'])->assertCreated();
    $session = config('session.cookie');
    $this->withCredentials()->withCookie($session, $upload->getCookie($session)->getValue());
    $this->get($upload->json('previewUrl'))->assertOk()->assertHeader('Content-Type', $mimeType);

    $saved = $this->postJson('/admin/file-uploads', [
        'component' => 'profile', 'method' => 'submit',
        'state' => ['avatar' => null, 'gallery' => [['reference' => $upload->json('reference'), 'name' => $name]]],
    ])->assertOk()->assertJsonMissingPath('errors');

    $reference = $saved->json('submitted.state.gallery.0.reference');
    expect($reference)->not->toBe($upload->json('reference'));
    $this->get('/admin/file-uploads')->assertOk()->assertSee($name);
    $metadata = ['component' => 'profile.gallery', 'reference' => $reference];
    $this->postJson('/admin/file-uploads', $metadata, ['X-Filament-Upload' => 'metadata'])->assertOk()->assertJsonStructure(['previewUrl']);

    $this->app['session']->invalidate();
    $this->postJson('/admin/file-uploads', $metadata, ['X-Filament-Upload' => 'metadata'])->assertNotFound();
})->with([['coast.png', 'image/png'], ['coast.jpg', 'image/jpeg'], ['coast.webp', 'image/webp']]);

it('keeps private PDF attachments separate from photos and signs both links for five minutes', function (): void {
    $this->freezeTime();
    $disk = Storage::fake('local', config('filesystems.disks.local'));
    $url = '/admin/file-uploads';
    $pdf = str_pad("%PDF-1.7\n", 1048576) . '%%EOF';
    $session = config('session.cookie');
    $page = $this->get('/admin/file-uploads')->assertOk();
    $this->withCredentials()->withCookie($session, $page->getCookie($session)->getValue());
    $temporary = $this->post($url, [
        'component' => 'documents.documents',
        'file' => UploadedFile::fake()->createWithContent('resume.pdf', $pdf),
    ], ['X-Filament-Upload' => 'upload', 'Content-Type' => 'multipart/form-data; boundary=files'])->assertCreated();
    $this->get($temporary->json('previewUrl'))->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertStreamedContent($pdf);
    $saved = $this->postJson('/admin/file-uploads', [
        'component' => 'documents', 'method' => 'submit',
        'state' => ['documents' => [['reference' => $temporary->json('reference'), 'name' => 'resume.pdf']]],
    ])->assertOk()->assertJsonMissingPath('errors');

    $reference = $saved->json('submitted.state.documents.0.reference');
    expect($reference)->toEndWith('.pdf')
        ->and($disk->get('documents/' . $reference))->toBe($pdf)
        ->and($disk->getVisibility('documents/' . $reference))->toBe('private');
    $this->get('/admin/file-uploads')->assertOk()->assertSee('resume.pdf');
    $lookup = fn (string $component = 'documents.documents') => $this->postJson($url, ['component' => $component, 'reference' => $reference], ['X-Filament-Upload' => 'metadata']);
    $lookup('profile.gallery')->assertNotFound();
    $metadata = $lookup()->assertOk();

    foreach (['previewUrl', 'downloadUrl'] as $link) {
        $this->get($metadata->json($link))->assertOk()->assertStreamedContent($pdf);
    }

    $this->travel(301)->seconds();
    $this->get($temporary->json('previewUrl'))->assertForbidden();
    $refreshed = $lookup()->assertOk();

    foreach (['previewUrl', 'downloadUrl'] as $link) {
        $this->get($metadata->json($link))->assertForbidden();
        $this->get($refreshed->json($link))->assertOk()->assertStreamedContent($pdf);
    }

    $this->app['session']->invalidate();
    $lookup()->assertNotFound();
});

it('uses absolute signed S3 links for temporary PDFs but keeps photos and permanent files local', function (): void {
    $disk = Storage::fake('local', config('filesystems.disks.local'));
    $chunkBytes = 5 * 1024 * 1024;
    $pdf = str_pad("%PDF-1.7\n", $chunkBytes) . '%%EOF';
    config([
        'filesystems.demo_s3' => true,
        'filesystems.disks.s3' => [
            'driver' => 's3', 'bucket' => 'documents', 'region' => 'us-east-1',
            'endpoint' => 'https://storage.example', 'use_path_style_endpoint' => true,
            'key' => 'test', 'secret' => 'test', 'stream_reads' => true,
            'handler' => new MockHandler([
                new Result(['UploadId' => 'example']),
                new Result(['Parts' => [
                    ['PartNumber' => 1, 'Size' => $chunkBytes, 'ETag' => '"first"'],
                    ['PartNumber' => 2, 'Size' => 5, 'ETag' => '"second"'],
                ]]),
                new Result,
                new Result(['Body' => Utils::streamFor($pdf), 'LastModified' => now()]),
                new Result(['Body' => Utils::streamFor($pdf)]),
                new Result(['Body' => Utils::streamFor($pdf)]),
            ]),
        ],
    ]);
    $page = FileUploads::make();
    expect($page->photos->isDirect())->toBeFalse()->and($page->photos->getChunkBytes())->toBeNull()
        ->and($page->documents->getMaxBytes())->toBe(8 * 1024 * 1024)
        ->and($page->documents->getChunkBytes())->toBe($chunkBytes);

    Panel::make('direct')->pages([$page])->register();
    $url = '/direct/file-uploads';
    $component = 'documents.documents';
    $session = config('session.cookie');
    $response = $this->get($url)->assertOk();
    $this->withCredentials()->withCookie($session, $response->getCookie($session)->getValue());
    $ticket = $this->postJson($url, ['component' => $component, 'size' => strlen($pdf)], ['X-Filament-Upload' => 'start'])->assertOk()->json('ticket');
    $file = $this->postJson($url, compact('component', 'ticket'), ['X-Filament-Upload' => 'complete'])->assertCreated()->json();

    foreach (['previewUrl', 'downloadUrl'] as $link) {
        expect($file[$link])->toStartWith('https://storage.example/documents/filament-uploads/')->toContain('X-Amz-Signature=');
    }

    $saved = $this->postJson($url, [
        'component' => 'documents', 'method' => 'submit',
        'state' => ['documents' => [['reference' => $file['reference'], 'name' => 'report.pdf']]],
    ])->assertOk()->assertJsonMissingPath('errors');
    $path = 'documents/' . $saved->json('submitted.state.documents.0.reference');
    expect($disk->get($path))->toBe($pdf)->and($disk->getVisibility($path))->toBe('private');
});
