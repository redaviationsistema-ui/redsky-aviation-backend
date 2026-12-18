<?php

$charterPrivateDriver = env('CHARTER_PRIVATE_STORAGE_DRIVER', env('APP_ENV') === 'production' ? 's3' : 'local');
if (! in_array($charterPrivateDriver, ['local', 's3'], true)) {
    throw new \InvalidArgumentException('CHARTER_PRIVATE_STORAGE_DRIVER must be local or s3.');
}
if (env('APP_ENV') === 'production' && $charterPrivateDriver !== 's3') {
    throw new \LogicException('Charter private documents require durable object storage in production.');
}
if (env('APP_ENV') === 'production' && $charterPrivateDriver === 's3') {
    foreach (['CHARTER_PRIVATE_S3_BUCKET', 'CHARTER_PRIVATE_S3_ACCESS_KEY_ID', 'CHARTER_PRIVATE_S3_SECRET_ACCESS_KEY'] as $required) {
        if (trim((string) env($required)) === '') throw new \LogicException($required.' must be configured for production private Charter storage.');
    }
}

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
            'serve' => true,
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
        'charter_private' => $charterPrivateDriver === 's3'
            ? [
                'driver' => 's3',
                'key' => env('CHARTER_PRIVATE_S3_ACCESS_KEY_ID'),
                'secret' => env('CHARTER_PRIVATE_S3_SECRET_ACCESS_KEY'),
                'region' => env('CHARTER_PRIVATE_S3_REGION', 'us-east-1'),
                'bucket' => env('CHARTER_PRIVATE_S3_BUCKET'),
                'url' => null,
                'endpoint' => env('CHARTER_PRIVATE_S3_ENDPOINT'),
                'use_path_style_endpoint' => env('CHARTER_PRIVATE_S3_USE_PATH_STYLE_ENDPOINT', false),
                'visibility' => 'private',
                'throw' => true,
                'report' => true,
            ]
            : [
                'driver' => 'local',
                'root' => storage_path('app/charter-private'),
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
