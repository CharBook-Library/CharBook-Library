<?php

namespace App\Contracts;

/**
 * Verificador de la Server-Side Verification (SSV) de anuncios recompensados.
 *
 * Los anuncios recompensados (AdMob SSV / Ad Manager) llaman a un callback
 * servidor-a-servidor cuando el usuario TERMINA de ver el anuncio. Ese callback
 * viene FIRMADO criptográficamente por el proveedor (ECDSA con claves públicas
 * publicadas). Sin verificar esa firma, cualquiera puede llamar al callback con
 * un nonce válido y cobrar la recompensa SIN ver el anuncio → monedas gratis.
 *
 * Abstracción desacoplada: AdMob, Ad Manager o cualquier red publicitaria futura
 * implementan esta interfaz. El resto del sistema (AdRewardService, wallets, caps)
 * NO conoce al proveedor concreto — solo pregunta "¿esta confirmación es real?".
 *
 * Estado actual: solo existe NullAdSsvVerifier (fail-closed). Conectar una red de
 * anuncios real requiere decisiones de producto/proveedor aún pendientes. Igual
 * filosofía que las passkeys y el TTS: una variable de entorno por sí sola NO
 * reactiva un flujo con valor económico sin verificación probada.
 */
interface AdSsvVerifier
{
    /** Identificador estable del verificador (para auditoría y métricas). */
    public function provider(): string;

    /**
     * ¿Está el verificador realmente operativo (proveedor real enlazado)?
     * Mientras devuelva false, ninguna confirmación de SSV debe acreditar monedas
     * en producción (fail-closed).
     */
    public function operational(): bool;

    /**
     * Verifica la firma del proveedor sobre el callback SSV.
     *
     * @param  array<string, mixed>  $query  Parámetros del callback tal cual llegaron
     *                                        (incluye signature, key_id y el resto).
     * @return bool true SOLO si la firma es válida y auténtica del proveedor.
     */
    public function verify(array $query): bool;
}
