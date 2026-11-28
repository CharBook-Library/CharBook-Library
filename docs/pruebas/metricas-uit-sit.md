# Reporte de Métricas - Pruebas UIT y SIT

## Pruebas UIT (Interfaz de Usuario)
- **Objetivo:** Validar la accesibilidad y responsividad en móviles, tablets y escritorio.
- **Criterios cumplidos:** Contraste AA, sin solapamiento de tipografías, lectura responsiva de PDFs y audiolibros.
- **Resultado:** Aceptación de usuario firmada y validada.

## Pruebas SIT (Integración de Sistemas)
- **Objetivo:** Validar la sincronización entre el frontend, backend y base de datos.
- **Escenarios probados:**
  - Sincronización del catálogo web con PostgreSQL.
  - Pasarela de pagos (Stripe Sandbox) y asignación de licencias.
  - Rollback ante transacciones rechazadas.
- **Resultado:** Tiempos de respuesta menores a 1.5s, sin inconsistencias en JSON, rollbacks exitosos.