<?php

/*
|--------------------------------------------------------------------------
| Centro de alertas administrativas
|--------------------------------------------------------------------------
| La persistencia en base (panel interno / historial) es SIEMPRE el canal
| primario. Los canales externos son opcionales y extensibles.
*/

return [

    // Canales EXTERNOS adicionales (además del panel interno). Vacío por
    // diseño: para añadir correo/Slack/Discord/Telegram/webhook, crea una
    // clase que implemente App\Contracts\AlertChannel y lístala aquí. No hay
    // que tocar AlertCenter.
    //
    //   'channels' => [ \App\Services\Alerts\Channels\SlackChannel::class ],
    'channels' => array_filter(explode(',', (string) env('ALERT_CHANNELS', ''))),

    'security' => [
        // Nº de logins fallidos (ventana deslizante) que dispara la alerta.
        'failed_login_threshold' => env('ALERT_FAILED_LOGIN_THRESHOLD', 20),
        'failed_login_window_minutes' => env('ALERT_FAILED_LOGIN_WINDOW', 10),
    ],

    'retention' => [
        // Las alertas RESUELTAS se conservan como historial este tiempo y
        // luego se podan (charbook:alerts-sync --prune o el scheduler).
        'resolved_days' => env('ALERT_RESOLVED_RETENTION_DAYS', 90),
    ],
];
