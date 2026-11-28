# Reporte HU-31 — Pruebas UIT de interfaz

**Sprint 6 · Semana 2 · Responsable:** Emiliano

## Objetivo

Validar que la interfaz de CharBook Library sea accesible y responsiva en pantallas móviles,
tabletas y monitores de escritorio, mediante pruebas UIT automatizadas.

## Herramientas

- Selenium WebDriver 4.51 con Google Chrome en modo headless
- Emulación de tamaño de pantalla por Chrome DevTools (`Emulation.setDeviceMetricsOverride`)
- axe-core 4.14, regla `color-contrast` (WCAG 2 nivel AA: 4.5:1 en texto normal y 3:1 en texto grande)
- Archivos: `e2e/selenium/uit.mjs` y `e2e/selenium/tests/04-uit-interfaz.test.mjs`
- Corren dentro del job `e2e-selenium` del CI, junto con la suite de regresión de la HU-36

## Pantallas y páginas evaluadas

| Pantalla | Tamaño |
|---|---|
| Móvil | 375 × 812 |
| Tableta | 768 × 1024 |
| Tableta horizontal | 1024 × 768 |
| Escritorio | 1440 × 900 |

Páginas: inicio, catálogo, ficha del libro, iniciar sesión y registro.

## Qué se verifica

1. **Navegación y acceso a la cuenta:** en cada pantalla hay un solo menú visible hacia el
   catálogo y el acceso a «Iniciar sesión» queda dentro de la pantalla.
2. **Sin desborde horizontal:** ninguna página es más ancha que la pantalla.
3. **Sin solapamiento tipográfico:** compara la parte visible de cada línea de texto contra las
   demás. No cuenta el texto oculto para lectores de pantalla, el recortado a propósito (títulos
   limitados a dos líneas) ni los elementos fijos (encabezado, barra inferior y avisos).
4. **Contraste AA de botones y controles:** botones, enlaces y campos de formulario, en móvil y
   en escritorio.

## Resultados (28/11/2026, copia de `develop`)

**34 pruebas UIT: 22 aprobadas y 12 fallidas.**

| Pantalla | Navegación y cuenta | Páginas sin desborde | Textos encimados | Resultado |
|---|---|---|---|---|
| Móvil 375 × 812 | ✔ | 5 de 5 | 0 | Aprobado |
| Tableta 768 × 1024 | ✖ | 0 de 5 | 0 | Falla |
| Tableta horizontal 1024 × 768 | ✖ | 0 de 5 | 0 | Falla |
| Escritorio 1440 × 900 | ✔ | 5 de 5 | 0 | Aprobado |

**Contraste AA:** 10 de 10 pruebas aprobadas. Se midieron 346 controles (134 en móvil y 212 en
escritorio) y **ninguno falla** el nivel AA. Otros 250 quedaron sin decidir por axe-core (texto
sobre portadas, fondos con degradado o tarjetas a medio salir de un carrusel); no se cuentan como
aprobados.

## Estado de los criterios de aceptación

| Criterio | Estado |
|---|---|
| Pruebas UIT ejecutadas en móviles, tabletas y escritorio | Cumplido: 4 tamaños de pantalla |
| Botones y controles con contraste AA | Cumplido: 0 fallas en 346 controles medidos |
| Sin solapamiento de elementos tipográficos | Cumplido: 0 casos en los 4 tamaños |
| Interfaz responsiva en tabletas | **No cumplido: incidencia abierta UIT-01** |

## Incidencia abierta UIT-01 — Encabezado desbordado en tabletas

- **Severidad:** alta. En tableta el botón «Iniciar sesión» queda fuera de la pantalla y la
  página se desplaza de lado.
- **Evidencia:** a 768 px el encabezado mide 1049 px; a 1024 px mide 1157 px. Pasa en las 5
  páginas evaluadas. Las capturas quedan en el artefacto `reporte-selenium` del CI.
- **Causa:** el encabezado cambia a su versión de escritorio desde 768 px (clases `md:` de
  Tailwind), pero esa versión necesita cerca de 1160 px. Desde 768 px también se oculta la
  barra de navegación inferior de móvil.
- **Corrección propuesta (no aplicada):** usar el encabezado compacto y la barra inferior hasta
  1280 px, cambiando `md:` por `xl:` en `components/site-header.tsx`,
  `components/bottom-nav.tsx` y `app/layout.tsx`. Se probó en una copia aparte y con ese cambio
  pasan las 52 pruebas de la suite.

Mientras UIT-01 siga abierta, el job `e2e-selenium` del CI marcará estas 12 pruebas en rojo.
