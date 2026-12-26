<?php

$charterPrivateDriver = env('CHARTER_PRIVATE_STORAGE_DRIVER', env('APP_ENV') === 'production' ? 's3' : 'local');

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    // INE and biometric captures must be read from the same private disk used to write them.
    'identity_disk' => env('IDENTITY_FILESYSTEM_DISK', 'private'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'private' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION', env('AWS_REGION', 'us-east-1')),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'throw' => true,
            'report' => true,
        ],

        // Charter contracts and evidence must never use the public disk. Local
        // development is isolated; production defaults to durable private S3.
        'charter_private' => [
            // Resolve and validate the backing store only when this disk is used.
            // This keeps unrelated Artisan commands from requiring document storage.
            'driver' => 'charter_private',
            'storage_driver' => $charterPrivateDriver,
            'root' => storage_path('app/charter-private'),
            'key' => env('CHARTER_PRIVATE_S3_ACCESS_KEY_ID'),
            'secret' => env('CHARTER_PRIVATE_S3_SECRET_ACCESS_KEY'),
            'region' => env('CHARTER_PRIVATE_S3_REGION', 'us-east-1'),
            'bucket' => env('CHARTER_PRIVATE_S3_BUCKET'),
            'url' => null,
            'endpoint' => env('CHARTER_PRIVATE_S3_ENDPOINT'),
            'use_path_style_endpoint' => env('CHARTER_PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', false),
            'visibility' => 'private',
            'serve' => false,
            'throw' => true,
            'report' => true,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
