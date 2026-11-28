<?php

namespace App\Services\Ads;

use App\Contracts\AdSsvVerifier;

/**
 * Verificador SSV por defecto: NUNCA da por válida una confirmación (fail-closed).
 *
 * Mientras no se conecte una red de anuncios real (AdMob/Ad Manager) con su
 * verificación de firma probada, ninguna llamada al callback SSV debe poder
 * acreditar monedas en producción. Este verificador deja la arquitectura
 * enchufada pero inerte: `verify()` siempre devuelve false y `operational()`
 * es false, de modo que AdRewardService rechaza la confirmación.
 *
 * Igual filosofía que NullTtsProvider y las passkeys deshabilitadas: el flujo
 * con valor económico permanece cerrado hasta que exista una implementación real.
 */
class NullAdSsvVerifier implements AdSsvVerifier
{
    public function provider(): string
    {
        return 'null';
    }

    public function operational(): bool
    {
        return false;
    }

    public function verify(array $query): bool
    {
        return false;
    }
}
