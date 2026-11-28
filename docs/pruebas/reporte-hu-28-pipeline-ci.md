# Reporte HU-28 — Pipeline CI con pruebas UIT

**Sprint 5 · Semana 1 · Responsable:** Emiliano

## Objetivo

Configurar un pipeline de GitHub Actions que ejecute las pruebas unitarias y las de interfaz
(UIT) en cada commit y en cada pull request, y que impida fusionar cambios con pruebas fallidas.

## Cuándo corre

Archivo: `.github/workflows/ci.yml`

| Evento | Ramas |
|---|---|
| `push` (cada commit) | Todas |
| `pull_request` | Hacia `develop` y `main` |
| `workflow_dispatch` | Manual, desde la pestaña Actions |

## Jobs

| Job | Qué hace |
|---|---|
| API tests (Laravel) | Pruebas unitarias y de integración de la API con PHPUnit (`php artisan test`) |
| Web checks & tests (Next.js) | Revisión de tipos (`tsc`) y pruebas unitarias de la web con el runner de Node (`node --test`) |
| E2E + UIT (Selenium headless) | Levanta la API y la web y corre en Chrome headless la regresión (HU-36) y las pruebas UIT (HU-31) |
| CI requerido | Espera a los tres anteriores y falla si alguno falló o se canceló |

Las pruebas unitarias de la web usan el runner nativo de Node (`node:test`), que en este
proyecto cumple el papel de Jest.

## Bloqueo de fusiones

El job **CI requerido** es la verificación única que decide si un pull request se puede
fusionar. Para que GitHub bloquee la fusión, un administrador del repositorio activa una vez
la regla:

1. **Settings → Branches → Add branch ruleset** (o *Add rule*).
2. Ramas: `develop` y `main`.
3. Activar **Require status checks to pass** y elegir **CI requerido**.
4. Guardar.

Con la regla activa, si fallan las pruebas de interfaz (o cualquier otra), el botón de
fusionar queda bloqueado hasta corregirlas.

## Evidencia

- Cada corrida aparece en la pestaña **Actions** del repositorio, con el resultado de cada job.
- El job E2E + UIT publica el artefacto `reporte-selenium` con `junit.xml`, capturas de las
  pruebas que fallen y los logs de la API y la web.
