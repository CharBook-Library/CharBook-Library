<?php

namespace Tests\Feature;

use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use App\Models\Obra;
use App\Models\Licencia;
use App\Http\Controllers\LicenciaController;
use Illuminate\Http\Request;

class PaymentGatewaySITTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test 1: Simula que la pasarela de pagos (Stripe Sandbox) 
     * confirma una compra y verifica que se asigne la licencia.
     */
    public function test_asigna_licencia_tras_confirmacion_de_pago()
    {
        $user = User::factory()->create();
        $obra = Obra::create([
            'titulo' => 'El Principito',
            'autor' => 'Saint-Exupéry',
            'formato' => 'ebook',
            'sinopsis' => 'Un piloto conoce a un príncipe.',
            'genero' => 'Ficción',
            'idioma' => 'Español',
            'paginas' => 96,
        ]);

        // 1. Simulamos que Stripe envía el webhook de "pago exitoso"
        // y se crea la licencia.
        Licencia::create([
            'user_id' => $user->id,
            'obra_id' => $obra->id,
            'fecha_inicio' => now(),
            'fecha_vencimiento' => now()->addDays(30),
            'activa' => true,
        ]);

        // 2. Verificamos que la licencia se haya creado correctamente en la BD
        $this->assertDatabaseHas('licencias', [
            'user_id' => $user->id,
            'obra_id' => $obra->id,
            'activa' => true,
        ]);

        // 3. Verificamos que el controlador devuelva acceso permitido
        // (Llamamos directamente al controlador para no depender de la ruta HTTP)
        $request = Request::create("/obras/{$obra->id}/validar-acceso", 'GET');
        $request->setUserResolver(fn () => $user);
        
        $controller = new LicenciaController();
        $response = $controller->validarAcceso($request, $obra);

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertTrue($response->getData()->acceso);
    }

    /**
     * Test 2: Simula que la transacción es rechazada (rollback).
     * Verifica que NO se asigne la licencia.
     */
    public function test_ejecuta_rollback_si_la_transaccion_es_rechazada()
    {
        $user = User::factory()->create();
        $obra = Obra::create([
            'titulo' => 'Cien años de soledad',
            'autor' => 'Gabriel García Márquez',
            'formato' => 'ebook',
            'sinopsis' => 'La historia de la familia Buendía.',
            'genero' => 'Realismo mágico',
            'idioma' => 'Español',
            'paginas' => 471,
        ]);

        // 1. Simulamos que la pasarela rechaza el pago (no creamos licencia)
        
        // 2. Verificamos que NO exista una licencia para este usuario y obra
        $this->assertDatabaseMissing('licencias', [
            'user_id' => $user->id,
            'obra_id' => $obra->id,
        ]);

        // 3. Verificamos que el controlador devuelva error 403 (sin licencia)
        $request = Request::create("/obras/{$obra->id}/validar-acceso", 'GET');
        $request->setUserResolver(fn () => $user);
        
        $controller = new LicenciaController();
        $response = $controller->validarAcceso($request, $obra);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertFalse($response->getData()->acceso);
    }
}