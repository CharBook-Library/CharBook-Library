<?php

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        /*
        |------------------------------------------------------------------
        | Canales por dominio (rotación diaria + redacción de secretos)
        |------------------------------------------------------------------
        | Cada canal público es un STACK: escribe en su archivo de dominio Y
        | en el canal por defecto. Así el panel de Salud (que lee laravel.log)
        | no pierde visibilidad, y a la vez un incidente de pagos/seguridad
        | se puede seguir en un archivo limpio. Retenciones distintas:
        | seguridad y pagos se conservan más que la actividad general.
        */

        // Autenticación y eventos de seguridad (logins, 2FA, OAuth, abuso).
        'security' => [
            'driver' => 'stack',
            'channels' => ['single', 'security_file'],
            'ignore_exceptions' => false,
        ],
        'security_file' => [
            'driver' => 'daily',
            'path' => storage_path('logs/security.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_SECURITY_DAYS', 90),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        // Pagos y monetización (Stripe, wallets, ledger, webhooks).
        'payments' => [
            'driver' => 'stack',
            'channels' => ['single', 'payments_file'],
            'ignore_exceptions' => false,
        ],
        'payments_file' => [
            'driver' => 'daily',
            'path' => storage_path('logs/payments.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_PAYMENTS_DAYS', 90),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        // Workers, scheduler y trabajos en segundo plano (backups, imports).
        'workers' => [
            'driver' => 'stack',
            'channels' => ['single', 'workers_file'],
            'ignore_exceptions' => false,
        ],
        'workers_file' => [
            'driver' => 'daily',
            'path' => storage_path('logs/workers.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_WORKERS_DAYS', 30),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        // Integraciones externas (Google Books, OpenLibrary, Meilisearch…).
        'integrations' => [
            'driver' => 'stack',
            'channels' => ['single', 'integrations_file'],
            'ignore_exceptions' => false,
        ],
        'integrations_file' => [
            'driver' => 'daily',
            'path' => storage_path('logs/integrations.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_INTEGRATIONS_DAYS', 14),
            'replace_placeholders' => true,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        /*
        |------------------------------------------------------------------
        | Producción: logs estructurados JSON (una línea por evento)
        |------------------------------------------------------------------
        | Para centralización futura (Loki/ELK/CloudWatch) sin rehacer nada:
        | en producción usar LOG_STACK=structured (o añadirlo al stack).
        | Cada línea incluye contexto (request_id, user…) ya redactado.
        */
        'structured' => [
            'driver' => 'daily',
            'path' => storage_path('logs/structured.log'),
            'level' => env('LOG_LEVEL', 'info'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
            'formatter' => Monolog\Formatter\JsonFormatter::class,
            'tap' => [App\Logging\RedactSecrets::class],
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', env('APP_NAME', 'Laravel')),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

];
