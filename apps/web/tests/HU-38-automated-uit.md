# HU-38 — UIT automatizada del lector

**Fecha:** 2026-11-27

**Estado:** Parcial; no constituye aceptación final de HU-38.

## Alcance y límites

Se probaron las interfaces actuales de PDF y lectura por voz del navegador usando
un API temporal con un PDF sintético de dos páginas y texto de prueba. No se usaron
cuentas, archivos ni datos de lectores reales.

La reproducción de voz se verificó con una implementación simulada de
`speechSynthesis`: confirma las llamadas y los estados de la interfaz, no el sonido
ni una voz real del dispositivo. El botón «Audiolibro IA» continúa siendo un
placeholder «próximamente». No se proporcionó evidencia de sesiones con
participantes del piloto ni un formulario de aceptación firmado; esos criterios
siguen pendientes y no se marcan como cumplidos.

## Resultados automatizados

| Prueba | Resultado |
|---|---|
| PDF, modo continuo, anchos de 320, 360, 390, 768, 1024 y 1440 px | Pasa; aparecen los canvas y no hay desbordamiento horizontal |
| PDF, modo doble página, los mismos anchos | Pasa; ambas páginas caben, incluso a 320 px |
| PDF en orientaciones 320×568, 844×390 y 1280×720 | Pasa; no hay desbordamiento horizontal |
| Voz del navegador en capítulo de texto, viewport 320 px | Pasa con API simulada: `speak` recibe el texto y `es-ES`; pausa, reanuda y detiene |
| Botón de voz sobre PDF | No pasa: no llama a `speechSynthesis.speak`; el PDF se dibuja en canvas y no hay texto para leer |
| `npm test` en `apps/web` | Pasa: 16 pruebas |
| `tsc --noEmit` en `apps/web` | Pasa |
| ESLint | No pasa: 118 errores y 50 advertencias en el repo; el alcance del lector reporta 10 errores y 7 advertencias en `premium-reader.tsx` |

## Evidencia visual

Las siguientes capturas se generaron el **2026-11-28**, al reproducir la prueba con
el PDF sintético de dos páginas y un viewport de **1280×900**. No son capturas de las
sesiones originales ni de participantes del piloto.

Las imágenes muestran directamente cada canvas renderizado por PDF.js, no la interfaz
completa del lector. En modo doble página, cada página se adjunta por separado; no se
compusieron en una imagen conjunta.

### Modo continuo

Página 1:

![Canvas de la página 1 del PDF sintético en modo continuo](./evidence/HU-38/hu-38-pdf-continuo-pagina-1.png)

Página 2:

![Canvas de la página 2 del PDF sintético en modo continuo](./evidence/HU-38/hu-38-pdf-continuo-pagina-2.png)

### Modo doble página

Página 1:

![Canvas de la página 1 del PDF sintético en modo doble página](./evidence/HU-38/hu-38-pdf-doble-pagina-pagina-1.png)

Página 2:

![Canvas de la página 2 del PDF sintético en modo doble página](./evidence/HU-38/hu-38-pdf-doble-pagina-pagina-2.png)

## Audit Health Score

| Dimensión | Score | Hallazgo principal |
|---|---:|---|
| Accesibilidad | 2/4 | El PDF no expone texto accesible; el botón Índice se contrae a 16 px |
| Performance | 3/4 | PDF.js se carga bajo demanda, con virtualización y caché |
| Responsive | 2/4 | El PDF cabe; la barra superior comprime controles en móvil |
| Theming | 3/4 | Hay temas claros y oscuros; el lector usa algunos colores locales explícitos |
| Anti-patterns | 4/4 | Controles y jerarquía orientados a lectura, sin patrones visuales genéricos dominantes |
| **Total** | **14/20** | **Good** |

El puntaje describe la implementación examinada, no la aprobación de la historia.

## Hallazgos

### [P0] Falta evidencia del piloto y de aceptación firmada

- **Ubicación:** evidencia de HU-38 no proporcionada.
- **Categoría:** UIT / aceptación.
- **Impacto:** no se puede afirmar que las pruebas fueron completadas con participantes
  asignados ni validar una firma en nombre de otra persona.
- **Recomendación:** completar las sesiones con códigos anónimos de participantes y
  adjuntar el formulario firmado por una persona autorizada. Mantener HU-38 pendiente
  hasta entonces.
- **Comando sugerido:** ninguno; requiere actividad y autorización humanas.

### [P1] El contenido PDF no está disponible para voz ni lectores de pantalla

- **Ubicación:** [`pdf-reader.tsx`](../components/reader/pdf-reader.tsx#L479),
  [`premium-reader.tsx`](../components/reader/premium-reader.tsx#L282).
- **Categoría:** Accesibilidad / funcionalidad.
- **Impacto:** las páginas se pintan en `<canvas>` sin una capa textual accesible.
  Además, «Escuchar (audiolibro)» permanece disponible, pero no lee el PDF porque
  recibe texto vacío. Se observó que pulsarlo no genera una llamada de voz.
- **Estándar:** WCAG 1.1.1, contenido no textual.
- **Recomendación:** proporcionar una capa de texto accesible y texto extraído para
  voz, o no ofrecer el control de voz para archivos que no pueda leer.
- **Comando sugerido:** `/impeccable harden`.

### [P1] El control «Índice» queda por debajo del tamaño mínimo AA en móvil

- **Ubicación:** [`premium-reader.tsx`](../components/reader/premium-reader.tsx#L386).
- **Categoría:** Accesibilidad / Responsive.
- **Impacto:** a 320 px, la prueba midió el objetivo del botón en **16×36 px** por
  contracción del toolbar. El ancho queda por debajo de los 24 px de WCAG 2.5.8 y
  dificulta abrir la tabla de contenido con el tacto.
- **Recomendación:** evitar que el botón se encoja y reorganizar o agrupar controles
  para anchos estrechos.
- **Comando sugerido:** `/impeccable adapt`.

### [P2] El toolbar oculta el control que conserva el foco

- **Ubicación:** [`premium-reader.tsx`](../components/reader/premium-reader.tsx#L189).
- **Categoría:** Accesibilidad.
- **Impacto:** después de 2.6 s sin actividad, el toolbar se desplaza fuera de pantalla
  aunque «Índice» conserve el foco. El usuario de teclado puede perder de vista su
  posición.
- **Estándar:** WCAG 2.4.7, foco visible.
- **Recomendación:** mantener el toolbar visible mientras un descendiente tenga foco.
- **Comando sugerido:** `/impeccable adapt`.

### [P2] La mayoría de los objetivos táctiles del toolbar mide 36×36 px

- **Ubicación:** [`premium-reader.tsx`](../components/reader/premium-reader.tsx#L378),
  [`ai-audiobook-button.tsx`](../components/reader/ai-audiobook-button.tsx#L46).
- **Categoría:** Responsive.
- **Impacto:** los controles medidos superan el mínimo AA de 24 px, pero quedan por
  debajo de 44 px, tamaño más cómodo para uso táctil; el problema se agrava cuando
  varios iconos se concentran en una sola barra.
- **Recomendación:** ampliar los objetivos táctiles o priorizar acciones y mover las
  secundarias a un panel accesible.
- **Comando sugerido:** `/impeccable adapt`.

## Patrones y aspectos positivos

- La compresión de controles en la barra superior es el problema responsive dominante;
  el cuerpo del PDF sí se adapta correctamente.
- El lector usa carga diferida de PDF.js, virtualización en modo continuo, caché
  acotada y medición responsiva del contenedor.
- Los controles principales tienen nombres accesibles; los estados de voz de texto
  se actualizaron correctamente durante la prueba.
- No se identificaron patrones visuales genéricos relevantes en la superficie probada.

## Acciones recomendadas

1. **[P0]** Completar sesiones reales del piloto y obtener la aceptación firmada.
   No marcar la HU como aceptada antes de recibir esa evidencia.
2. **[P1]** `/impeccable harden`: resolver accesibilidad de PDF y evitar presentar voz
   funcional cuando el documento no tiene texto legible.
3. **[P1]** `/impeccable adapt`: conservar el tamaño del botón Índice y el foco durante
   el auto-ocultamiento del toolbar.
4. **[P2]** `/impeccable adapt`: mejorar los objetivos táctiles restantes.
5. **`/impeccable polish`**: repetir la pasada final después de aplicar correcciones.
