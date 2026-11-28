# HU-29 - Reporte de Seguridad PHP

**Fecha:** 04/11/2026 - 06/11/2026
**Responsable:** Angel Flores Casimiro
**Sprint:** Sprint 5 - Semana 1
**Epica:** Despliegue y Seguridad PHP
**Entregable:** Entorno PHP parcheado y seguro

---

## 1. Version de PHP

| Aspecto | Valor |
|---|---|
| Version en ejecucion | PHP 8.2.12 |
| Requerimiento en composer.json | php: ^8.2 |
| Compatibilidad | Compatible |

Verificacion:

    php -v
    PHP 8.2.12 (cli)

    Select-String '"php"' composer.json
    composer.json:9: "php": "^8.2"

---

## 2. Auditoria de dependencias

    composer audit
    No security vulnerability advisories found.

Resultado: 0 CVEs detectados.

    composer validate --strict
    ./composer.json is valid

Resultado: composer.json y composer.lock sincronizados.

---

## 3. Actualizaciones aplicadas

| Paquete | Version anterior | Version nueva | Tipo |
|---|---|---|---|
| carbonphp/carbon-doctrine-types | 3.2.0 | 3.2.1 | Patch |

Archivos modificados:
- composer.lock

---

## 4. Pruebas de regresion

    php artisan test
    Tests: 1 passed, 13 failed

### Desglose de fallos

| Test | Fallos | Causa |
|---|---|---|
| ExampleTest | PASS | Ok |
| LicenciaTest | 5 | Rutas no registradas (404) |
| ObraTest | 8 | Rutas no registradas (404) |

### Causa raiz

Los fallos NO son por la actualizacion de PHP. Se deben a que las ramas
feature/catalogo-obras (PR #2) y feature/hu-08-control-licencias (PR #3)
no se han mergeado a develop. Faltan las rutas /obras y /licencias.

Es deuda tecnica del equipo, no del cambio de esta HU.

---

## 5. Checklist de cumplimiento

- [x] PHP en version parcheada (8.2.12)
- [x] composer audit sin vulnerabilidades
- [x] Pruebas de regresion ejecutadas y documentadas
- [x] Compatibilidad verificada

---

## 6. Archivos modificados

- composer.lock
- docs/security/HU-29-reporte.md

---

## 7. Recomendaciones al equipo

1. Mergear PR #2 y PR #3 a develop para que pasen los tests.
2. Integrar este reporte al pipeline CI de la HU-28.
3. Revisar periodicamente con composer audit.