# Narración IA (Text-to-Speech) — Arquitectura preparada

Estado: **PREPARADA, NO ACTIVA.** El código deja enchufada una arquitectura
desacoplada y fail-closed. **No se ha conectado ningún proveedor real** porque
faltan decisiones de producto, costos y derechos (ver §Decisiones pendientes).
La narración nativa del dispositivo (gratis) y el resaltado sincronizado **no se
tocaron**.

## Qué YA existe (no se duplicó)
- Narración **nativa** web: `SpeechSynthesis` + `onboundary` para resaltado en
  `apps/web/components/reader/{epub-reader,premium-reader}.tsx`. Gratis. Intacta.
- Entitlements de IA ya definidos en `App\Services\Entitlements`: `ai_audiobooks`,
  `ai_voices`, `book_summaries`, `chapter_summaries` = `premium_plus` (los tres
  primeros en `COMING_SOON`). El gating Premium NO se reimplementa.
- Placeholder de UI: `AiAudiobookButton` (Premium Plus, "Próximamente"), guarda
  la voz preferida vía `PlusController::setVoice` (preferencia, sin generar).
- Móvil: **sin narración de ningún tipo** (ni nativa) — gap de producto, fuera de fase.

## Qué se preparó en esta fase (scaffolding seguro, sin costo)
- `App\Contracts\TtsProvider` — interfaz de proveedor desacoplada.
- `App\Services\Tts\{TtsRequest,TtsResult,TtsException,NullTtsProvider,AiNarration}`.
- `NullTtsProvider` (default, fail-closed: lanza `TtsException`).
- `AiNarration::operational()` — false salvo proveedor real enlazado **Y** `TTS_ENABLED`.
- `config/tts.php` — proveedor, cuotas, límites, presupuesto/circuit breaker, dedup.
- Binding en `AppServiceProvider` (resuelve el proveedor por config; hoy Null).

## Estrategias — comparación
| Criterio | A. Tiempo real | B. Pregenerado | Híbrido (recomendado) |
|---|---|---|---|
| Costo/usuario | Alto (paga cada play) | Bajo (1 vez por fragmento, reutilizado) | Bajo–medio |
| Latencia primer play | Alta (síntesis en vivo) | Nula si ya existe | Baja tras primer lector |
| Almacenamiento | Nulo | Alto (audio de todo el catálogo) | Medio (solo lo pedido) |
| Reutilización | Ninguna | Total | Alta |
| Offline | No | Sí (descargable) | Sí (lo generado) |
| Escalabilidad | Cara y frágil (picos = costo) | Barata en lectura | Buena |
| Dedup por hash | No aplica | Sí | Sí |
| Copyright (texto→proveedor) | Envía cada vez | Envía una vez | Envía una vez |

**Recomendación: híbrido = pregenerado bajo demanda con dedup por hash.** El
primer lector de un capítulo dispara un job que genera y **almacena**; los
siguientes reutilizan el mismo audio (mismo hash de texto+voz+idioma+formato).
Nada se pregenera masivamente (control de storage y costo). El audio se sirve por
URL firmada con soporte de HTTP Range para streaming/reanudación.

## Modelo de datos (DISEÑO — migración NO creada; depende de aprobar la estrategia)
- `ai_audio_assets`: `content_hash` (único, dedup), `provider`, `voice`,
  `language`, `format`, `storage_path`, `bytes`, `duration_ms`, `characters`,
  `status` (pending/processing/completed/failed), `book_id?`, `chapter_id?`,
  `content_version`, timestamps. **El audio va a storage de objetos, NUNCA blob en BD.**
- `ai_audio_marks` (o JSON en el asset): speech marks (sentence/paragraph id,
  start_ms, end_ms) para resaltado. Si el proveedor no da timestamps → estimación
  proporcional por longitud (NO se promete sincronización perfecta).
- `ai_narration_jobs`: estado, intentos, `user_id`, `asset_id`, idempotencia por
  `content_hash` (dos solicitudes iguales no generan/cobran dos veces).
- `ai_usage`: consumo por usuario/mes (caracteres, costo estimado, cache hit/miss)
  para cuota y presupuesto. Sin texto del libro.

## Jobs y colas (diseño)
Generación en cola (nunca en la petición HTTP). Estados pending→processing→
completed/failed/cancelled; reintentos con backoff; timeout corto; **idempotencia
por `content_hash`** (bloqueo de duplicados); prioridad para Premium; límite de
concurrencia por usuario y global (config `tts.limits`). Recuperación tras fallo:
el asset queda `failed` y se puede regenerar; el consumo no se cobra si falló.

## Control de costos (implementado como config, activable tras decisión)
- Cuota mensual por plan (`tts.quotas.monthly_chars`; free/premium = 0).
- Tope por capítulo y por request (`max_chars_per_chapter`, `max_chars_per_request`).
- Rate limit y concurrencia (`tts.limits`).
- Presupuesto por usuario/mes y global/día (`tts.budget`) → **circuit breaker**:
  al superar el gasto o tras N fallos del proveedor, se deja de generar.
- **Deduplicación por hash** = la mayor palanca de ahorro (audio reutilizado).
- Claves y precios solo en backend (`config/tts.php`), nunca al cliente.

## Seguridad y privacidad
- Autorización: generar/oír audio de un libro exige el mismo acceso que leerlo
  (libros privados, capítulos Premium) — se reutiliza la capa de acceso existente.
- Audio en disco **privado**, servido por **URL firmada** con expiración; HTTP Range.
- Sin SSRF/path traversal: el proveedor es fijo (backend), los ids se validan.
- TTS ≠ LLM: la narración es TTS puro (no hay prompt injection). Resúmenes IA
  (LLM) son OTRA feature, también placeholder; enviar texto de libros a un LLM
  externo requiere política explícita de privacidad y derechos.
- Observabilidad sin texto del libro: proveedor, voz, idioma, caracteres,
  duración, costo estimado, estado, error saneado, user/book/chapter, request_id,
  cache hit/miss (canal de logs `integrations`/`payments` según corresponda).

## Compatibilidad
- API/web/móvil: sin cambios de contrato (todo aditivo e inerte). El placeholder
  y `setVoice` siguen igual. La narración nativa web intacta.

## Decisiones pendientes (producto / costos / legal) — BLOQUEAN conectar proveedor
1. **Proveedor y precio** (OpenAI ~US$0.015/1k car. vs ElevenLabs ~US$0.30/1k, etc.).
2. **Cuota por plan** y **presupuesto** (¿cuántos caracteres/minutos incluye Plus?).
3. **Estrategia** definitiva (se recomienda híbrido/pregenerado) → fija el esquema.
4. **Derechos**: enviar texto de obras (propias y de creadores) a un proveedor
   externo requiere consentimiento/licencia y aviso de privacidad.
5. **Reembolsos/créditos** si el proveedor falla; **caducidad** del audio; acceso
   al audio ya generado **tras expirar Premium**.
6. **Regeneración** al cambiar el contenido del capítulo (versión del contenido).

Hasta resolver 1–6, `AiNarration::operational()` permanece **false** (fail-closed).
