<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublishedLegalDocumentsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_current_documents_exist_and_have_the_anchors_the_apps_link_to(): void
    {
        $anchors = [
            'terms' => ['reembolsos', 'suscripciones', 'derechos-de-autor', 'cambios'],
            'privacy' => ['responsable', 'derechos', 'cookies', 'conservacion'],
            'cookies' => ['necesarias', 'medicion', 'control'],
        ];

        foreach ($anchors as $type => $ids) {
            $document = $this->getJson("/api/legal/{$type}")->assertOk()->json('data');

            $this->assertSame(config("legal.current.{$type}"), $document['version']);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $document['sha256']);
            $sectionIds = array_column($document['content']['sections'], 'id');
            foreach ($ids as $id) {
                $this->assertContains($id, $sectionIds, "Falta la sección {$id} en {$type}.");
            }
            $this->assertStringNotContainsString('{{', json_encode($document['content'], JSON_UNESCAPED_UNICODE));
        }
    }
}
