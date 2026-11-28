<?php

/*
|--------------------------------------------------------------------------
| Política de retención de datos — CharBook
|--------------------------------------------------------------------------
|
| PROPUESTA, NO AUTOMÁTICA. Este archivo documenta como código la política de
| retención por categoría. NINGÚN proceso lo ejecuta todavía: la limpieza de
| auditoría y métricas es MANUAL (panel admin) hasta que la política sea
| aprobada legal y operativamente. Ver docs/DATA_RETENTION.md.
|
| Cuando se apruebe, un comando `retention:apply` (aún no implementado) podría
| leer estos valores; hasta entonces son solo referencia y defaults sugeridos.
|
| Días por categoría. Cuanto más sensible/legal, mayor la retención.
*/

return [

    // Registro de auditoría administrativa: acciones de staff sobre el sistema.
    // Retención media-alta: evidencia de gobernanza y seguridad.
    'audit_logs_days' => env('RETENTION_AUDIT_DAYS', 365),

    // Eventos de seguridad (logins admin, cambios de permisos, purgas):
    // retención alta por requisitos de trazabilidad.
    'security_events_days' => env('RETENTION_SECURITY_DAYS', 730),

    // Métricas de rendimiento detalladas (por request): retención corta,
    // solo operativas. Ya expiran solas por TTL de cache (~15 días).
    'metrics_detailed_days' => env('RETENTION_METRICS_DETAILED_DAYS', 7),

    // Métricas agregadas por día (cuando existan tablas de resumen):
    'metrics_daily_days' => env('RETENTION_METRICS_DAILY_DAYS', 730),

    // Registros temporales (jobs completados, tokens de un solo uso, etc.):
    'ephemeral_days' => env('RETENTION_EPHEMERAL_DAYS', 7),

    // Datos financieros/legales (facturas, pagos): NO se purgan automáticamente.
    // La ley suele exigir años de conservación; cualquier borrado debe ser
    // una decisión legal explícita, nunca un cron.
    'financial_days' => null, // null = sin purga automática (conservar)
    'legal_days' => null,     // null = sin purga automática (conservar)
];
