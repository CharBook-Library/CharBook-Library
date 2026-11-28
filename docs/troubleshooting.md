# Guía de Solución de Problemas (Troubleshooting)

## Error: "Class not found" o "Route not defined"
**Causa:** El código ha cambiado pero no se ha actualizado el autoload o las rutas no están registradas.
**Solución:** Ejecutar `composer dump-autoload` y verificar que las rutas estén en `routes/web.php` o `routes/api.php`.

## Error: "SQLSTATE[08006] Connection refused"
**Causa:** La base de datos no está corriendo o las credenciales en `.env` son incorrectas.
**Solución:** Verificar que el servicio de PostgreSQL esté activo y que `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` y `DB_PASSWORD` sean correctos.

## Error 500 en la interfaz
**Causa:** Error interno del servidor. Puede ser un problema de permisos o un error de PHP.
**Solución:** Revisar los logs en `storage/logs/laravel.log` para identificar la línea exacta del error.

## Las pruebas fallan con 404 en las rutas
**Causa:** Las ramas de funcionalidades aún no se han mergeado a `develop` o faltan rutas en `routes/web.php`.
**Solución:** Hacer merge de las ramas pendientes o verificar que las rutas estén registradas.