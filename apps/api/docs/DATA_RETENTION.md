# Política de retención de datos — CharBook

> **Estado: PROPUESTA. No se ejecuta automáticamente.** La limpieza de
> auditoría y métricas es hoy **manual** desde el panel de administración. No
> hay ningún cron/scheduler que borre datos por antigüedad. Esta política debe
> ser **aprobada legal y operativamente** antes de automatizar cualquier purga.

Los valores viven como código en [`config/retention.php`](../config/retention.php).

## Categorías y retención propuesta

| Categoría | Retención | Purga automática | Justificación |
|---|---|---|---|
| Auditoría administrativa | 365 días | ❌ manual | Evidencia de gobernanza; útil para investigar incidentes |
| Eventos de seguridad (login admin, cambios de permisos, purgas) | 730 días | ❌ manual | Trazabilidad de seguridad; mayor retención |
| Métricas de rendimiento detalladas (por request) | 7 días | ✅ TTL de cache | Solo operativas; expiran solas |
| Métricas agregadas por día (cuando existan tablas de resumen) | 730 días | — | Tendencias históricas, volumen pequeño |
| Registros temporales (jobs, tokens de un uso) | 7 días | — | Sin valor tras expirar |
| Datos financieros (facturas, pagos) | **Sin purga** | ❌ nunca | Obligación legal de conservación (años) |
| Datos legales (consentimientos, DMCA) | **Sin purga** | ❌ nunca | Requisito legal |

## Reglas de oro

1. **Nunca** purgar automáticamente datos financieros, legales o de seguridad
   sin una política aprobada y una decisión explícita.
2. Toda purga (manual o futura automática) queda **auditada**: el propio evento
   de borrado se registra con quién, cuándo y por qué (ver `audit.purge_old`,
   `audit.delete_all`, `audit.delete_selected`).
3. **Exportar antes de purgar**: el panel permite exportar (CSV/JSON) el
   registro filtrado antes de eliminarlo, para conservar evidencia offline.
4. El vaciado total de auditoría exige rol super_admin, confirmación escrita
   (`ELIMINAR_AUDITORIA`), motivo obligatorio y reautenticación con contraseña.

## Cuando se apruebe automatizar

Un futuro comando `retention:apply` (no implementado) podría leer
`config/retention.php` y purgar solo las categorías con retención finita y
`purga automática` habilitada, siempre re-auditando. Debe ejecutarse en un job
en cola, con dry-run previo y alerta del volumen afectado. **No crear este
comando hasta que la política esté firmada.**
