<?php

/*
|--------------------------------------------------------------------------
| Dashboard ejecutivo
|--------------------------------------------------------------------------
| El resumen se cachea unos segundos para soportar varios administradores
| con auto-refresh sin recalcular las agregaciones por petición.
*/

return [
    'summary_cache_seconds' => env('DASHBOARD_SUMMARY_CACHE', 60),
];
