# Reporte HU-36 — Suite de regresión con Selenium

**Sprint 7 · Semana 3 · Responsable:** Emiliano

## Objetivo

Ejecutar una suite de regresión automatizada con Selenium sobre los flujos críticos de
CharBook Library, en modo headless e integrada al pipeline de integración continua.

## Herramientas

- Selenium WebDriver 4.51 (Node.js) con Google Chrome en modo headless
- Runner nativo de Node (`node:test`), con salida en consola y reporte JUnit
- Ubicación de la suite: `e2e/selenium/`

## Cobertura (18 pruebas en 3 suites)

| Suite | Flujo verificado |
|---|---|
| Navegación pública | Inicio con encabezado y accesos |
| | Catálogo con libros del acervo |
| | Búsqueda que filtra resultados |
| | Búsqueda sin coincidencias (estado vacío) |
| | Del catálogo a la ficha de un libro |
| | Ficha con autor, sinopsis y botón de lectura |
| | De la ficha al lector del libro |
| | Términos y Política de Privacidad |
| | Libro inexistente (página de no encontrado) |
| Cuentas de usuario | Registro de un lector nuevo |
| | Cierre de sesión desde el menú de usuario |
| | Rechazo de contraseña incorrecta |
| | Inicio de sesión |
| | Sesión conservada al recargar |
| | Biblioteca protegida para visitantes |
| | Recuperación de contraseña (envío de código) |
| Biblioteca del lector | Guardar en favoritos y verlo en Mi biblioteca |
| | Marcar un libro como «Quiero leer» |

Cada prueba que falla guarda una captura de pantalla en `e2e/selenium/reports/capturas/`.

## Integración continua

El job `e2e-selenium` de `.github/workflows/ci.yml` corre en cada push y pull request a
`develop` y `main`:

1. Prepara la API con SQLite y los seeders del proyecto.
2. Levanta la API (`php artisan serve`) y la web compilada (`next build` + `next start`).
3. Ejecuta la suite con Chrome headless.
4. Publica el artefacto `reporte-selenium` con `junit.xml`, capturas y logs de la API y la web.

En el entorno de pruebas la API usa `CACHE_STORE=array`. Todas las pruebas salen de la misma
IP y el límite de 60 peticiones por minuto por IP de la API cortaría la corrida a la mitad
(ver observación 1).

## Cómo correrla en local

Con la API en `http://127.0.0.1:8000` y la web en `http://127.0.0.1:3000`:

```bash
cd e2e/selenium
npm ci
npm test
```

Variables opcionales: `E2E_BASE_URL` (otra URL de la web) y `E2E_HEADLESS=0` (ver el navegador).

## Resultados (28/11/2026)

- Entorno: copia de `develop` con SQLite sembrado, Chrome headless.
- Dos corridas consecutivas: **18 de 18 pruebas aprobadas** en cada una, alrededor de 1 minuto por corrida.
- **Sin incidencias bloqueantes ni errores de regresión.**

## Observaciones

1. **Límite de peticiones y falso «Libro no encontrado».** La API permite 60 peticiones por
   minuto por IP a visitantes. Las páginas que la web genera en su servidor consultan la API
   desde una sola IP, y la ficha del libro convierte cualquier error en «Libro no encontrado».
   Con tráfico real, al pasar ese límite la ficha de un libro que sí existe aparece como no
   encontrada. La versión nueva del proyecto (rama `actualizacion-charbook-web`) ya lo
   atiende con la llave compartida `API_SSR_KEY`.
2. **Lectura de EPUB depende de gutenberg.org.** En la corrida, gutenberg.org respondió 503
   y el lector mostró su aviso controlado («No se pudo cargar el libro» con regreso a la
   ficha). La prueba acepta ese aviso y lo deja anotado en el reporte; la carga del contenido
   del libro de punta a punta queda sin verificar mientras la fuente externa no responda.
