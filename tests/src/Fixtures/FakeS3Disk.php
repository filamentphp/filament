<?php

namespace Filament\Tests\Fixtures;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use LogicException;

class FakeS3Disk
{
    public static function make(): FilesystemAdapter
    {
        $objects = [];
        $contentTypes = [];

        return Storage::build([
            'driver' => 's3',
            'key' => 'test-key',
            'secret' => 'test-secret',
            'region' => 'us-east-1',
            'bucket' => 'test-bucket',
            'throw' => true,
            'handler' => static function (CommandInterface $command) use (&$objects, &$contentTypes): PromiseInterface {
                $key = $command['Key'];

                switch ($command->getName()) {
                    case 'PutObject':
                        $objects[$key] = (string) $command['Body'];
                        $contentTypes[$key] = $command['ContentType'] ?? 'application/octet-stream';

                        return Create::promiseFor(new Result);

                    case 'CopyObject':
                        $source = explode('/', ltrim(rawurldecode($command['CopySource']), '/'), 2)[1];
                        $objects[$key] = $objects[$source];
                        $contentTypes[$key] = (($command['MetadataDirective'] ?? 'COPY') === 'REPLACE')
                            ? ($command['ContentType'] ?? 'application/octet-stream')
                            : $contentTypes[$source];

                        return Create::promiseFor(new Result);

                    case 'DeleteObject':
                        unset($objects[$key], $contentTypes[$key]);

                        return Create::promiseFor(new Result);

                    case 'GetObjectAcl':
                        return Create::promiseFor(new Result(['Grants' => []]));

                    case 'ListObjectsV2':
                        $contents = [];

                        foreach ($objects as $path => $contentsOfFile) {
                            if (str_starts_with($path, $command['Prefix'])) {
                                $contents[] = ['Key' => $path, 'Size' => strlen($contentsOfFile), 'LastModified' => now()];
                            }
                        }

                        return Create::promiseFor(new Result($contents !== [] ? ['Contents' => $contents, 'IsTruncated' => false] : ['IsTruncated' => false]));

                    case 'HeadObject':
                    case 'GetObject':
                        if (! array_key_exists($key, $objects)) {
                            return Create::rejectionFor(new S3Exception('Not found', $command, ['code' => 'NoSuchKey', 'response' => new Response(404)]));
                        }

                        return Create::promiseFor(new Result([
                            'Body' => Utils::streamFor($objects[$key]),
                            'ContentLength' => strlen($objects[$key]),
                            'ContentType' => $contentTypes[$key],
                            'LastModified' => now(),
                        ]));
                }

                throw new LogicException('Unsupported S3 command: ' . $command->getName());
            },
        ]);
    }
}
