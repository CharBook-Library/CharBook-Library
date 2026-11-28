<?php

namespace App\Contracts;

use App\Models\AdminAlert;

/**
 * Canal de entrega de alertas administrativas.
 *
 * El centro de alertas SIEMPRE persiste en la base (panel interno / historial).
 * Los canales son el punto de extensión para EMPUJAR además a destinos externos
 * (correo, Slack, Discord, Telegram, webhook). Hoy no hay ninguno habilitado:
 * para agregar uno basta crear una clase que implemente esta interfaz y
 * añadirla a config('alerts.channels') — sin modificar AlertCenter.
 *
 * Contrato: deliver() debe ser best-effort y NUNCA lanzar (un canal caído no
 * puede impedir que la alerta se registre ni que otros canales entreguen).
 */
interface AlertChannel
{
    /** Entrega una alerta recién abierta (o escalada) a un destino externo. */
    public function deliver(AdminAlert $alert): void;
}
