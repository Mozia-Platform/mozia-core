<?php

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

test('s3 disk can be resolved when configured for object storage', function () {
    config()->set('filesystems.default', 's3');
    config()->set('filesystems.disks.s3.bucket', 'mozia-staging');
    config()->set('filesystems.disks.s3.key', 'minioadmin');
    config()->set('filesystems.disks.s3.secret', 'minioadmin');
    config()->set('filesystems.disks.s3.region', 'us-east-1');
    config()->set('filesystems.disks.s3.endpoint', 'http://minio:9000');
    config()->set('filesystems.disks.s3.use_path_style_endpoint', true);

    expect(Storage::disk('s3'))->toBeInstanceOf(FilesystemAdapter::class);
});
