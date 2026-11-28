<?php

$allowLegacySharedR2Credentials = env('APP_ENV', 'production') !== 'production';
$legacyR2AccessKey = $allowLegacySharedR2Credentials ? env('R2_ACCESS_KEY_ID') : null;
$legacyR2SecretKey = $allowLegacySharedR2Credentials ? env('R2_SECRET_ACCESS_KEY') : null;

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
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | Cloudflare R2 — Books (privado, URLs firmadas)
        |--------------------------------------------------------------------------
        | R2 es S3-compatible. La región siempre debe ser 'auto'.
        */
        'r2_books' => [
            'driver' => 's3',
            // Credenciales limitadas al bucket privado de libros. El fallback
            // compartido solo existe fuera de producción.
            'key' => env('R2_BOOKS_ACCESS_KEY_ID') ?: $legacyR2AccessKey,
            'secret' => env('R2_BOOKS_SECRET_ACCESS_KEY') ?: $legacyR2SecretKey,
            'region' => 'auto',
            'bucket' => env('R2_BOOKS_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'use_path_style_endpoint' => true,
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
        ],

        /*
        |--------------------------------------------------------------------------
        | Cloudflare R2 — Covers (público, CDN Cloudflare)
        |--------------------------------------------------------------------------
        */
        'r2_covers' => [
            'driver' => 's3',
            // Credenciales distintas, limitadas al bucket público de portadas.
            'key' => env('R2_COVERS_ACCESS_KEY_ID') ?: $legacyR2AccessKey,
            'secret' => env('R2_COVERS_SECRET_ACCESS_KEY') ?: $legacyR2SecretKey,
            'region' => 'auto',
            'bucket' => env('R2_COVERS_BUCKET'),
            'endpoint' => env('R2_ENDPOINT'),
            'url' => env('R2_COVERS_PUBLIC_URL'), // dominio HTTPS propio para producción
            'use_path_style_endpoint' => true,
            'visibility' => 'public',
            'throw' => true,
            'report' => false,
        ],

        // Bucket privado separado de los archivos de produccion. Nunca debe
        // compartir credenciales o acceso publico con portadas/libros.
        'backup' => [
            'driver' => 's3',
            'key' => env('BACKUP_S3_KEY'),
            'secret' => env('BACKUP_S3_SECRET'),
            'region' => env('BACKUP_S3_REGION', 'auto'),
            'bucket' => env('BACKUP_S3_BUCKET'),
            'endpoint' => env('BACKUP_S3_ENDPOINT'),
            'use_path_style_endpoint' => env('BACKUP_S3_PATH_STYLE', true),
            'visibility' => 'private',
            'throw' => true,
            'report' => false,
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
