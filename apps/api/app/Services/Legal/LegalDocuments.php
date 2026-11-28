<?php

namespace App\Services\Legal;

use App\Models\LegalDocument;
use App\Services\Alerts\AlertCenter;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class LegalDocuments
{
    public function isType(string $type): bool
    {
        return in_array($type, LegalDocument::TYPES, true);
    }

    public function currentVersion(string $type): ?string
    {
        $version = config("legal.current.{$type}");

        return is_string($version) && $version !== '' ? $version : null;
    }

    public function current(string $type): ?LegalDocument
    {
        $version = $this->currentVersion($type);

        return $version === null ? null : $this->find($type, $version);
    }

    public function currentMeta(string $type): ?array
    {
        $version = $this->currentVersion($type);
        if ($version === null) {
            return null;
        }

        return Cache::remember("legal.meta.{$type}.{$version}", 300, function () use ($type) {
            $document = $this->current($type);

            return $document ? $this->meta($document) : null;
        });
    }

    public function find(string $type, string $version): ?LegalDocument
    {
        if (! $this->isType($type)) {
            return null;
        }

        $document = LegalDocument::where('type', $type)->where('version', $version)->first();
        if ($document) {
            $this->warnIfSourceChanged($document);

            return $document;
        }

        if ($version !== $this->currentVersion($type)) {
            return null;
        }

        $failureKey = "legal.publish_failed.{$type}.{$version}";
        if (Cache::has($failureKey)) {
            return null;
        }

        try {
            return $this->publish($type, $version);
        } catch (RuntimeException $e) {
            Cache::put($failureKey, true, 60);
            Log::channel('security')->critical('[legal] No se pudo publicar el documento vigente.', [
                'type' => $type,
                'version' => $version,
                'error' => $e->getMessage(),
            ]);

            try {
                app(AlertCenter::class)->record(
                    'legal.document_unpublished.'.$type,
                    'critical',
                    'legal',
                    'Un documento legal vigente no se pudo publicar',
                    $e->getMessage(),
                    'Mientras no se publique, nadie puede registrarse ni aceptar ese documento. Completa los datos en el .env de la API y recarga.',
                    'legal',
                    ['type' => $type, 'version' => $version],
                );
            } catch (\Throwable) {
                return null;
            }

            return null;
        }
    }

    public function versions(string $type): Collection
    {
        if (! $this->isType($type)) {
            return collect();
        }

        $this->current($type);

        return LegalDocument::where('type', $type)
            ->orderByDesc('published_at')
            ->get(['id', 'type', 'version', 'title', 'summary', 'content_sha256', 'requires_acceptance', 'published_at']);
    }

    public function meta(LegalDocument $document): array
    {
        return [
            'id' => (int) $document->id,
            'type' => $document->type,
            'version' => $document->version,
            'title' => $document->title,
            'sha256' => $document->content_sha256,
            'requires_acceptance' => (bool) $document->requires_acceptance,
            'published_at' => $document->published_at?->toIso8601String(),
        ];
    }

    public function present(LegalDocument $document): array
    {
        return $this->meta($document) + [
            'summary' => $document->summary,
            'content' => $document->decodedContent(),
            'is_current' => $document->version === $this->currentVersion($document->type),
        ];
    }

    private function publish(string $type, string $version): LegalDocument
    {
        $source = $this->readSource($type, $version);

        if ($this->ownerDataRequired() && str_contains($source['content'], 'dato pendiente de publicar')) {
            throw new RuntimeException('Faltan datos del responsable para publicar el documento: '.implode(', ', $this->missingOwnerData()).'.');
        }

        try {
            return LegalDocument::create([
                'type' => $type,
                'version' => $version,
                'title' => $source['title'],
                'summary' => $source['summary'],
                'content' => $source['content'],
                'content_sha256' => hash('sha256', $source['content']),
                'requires_acceptance' => $source['requires_acceptance'],
                'published_at' => now(),
            ]);
        } catch (QueryException) {
            $existing = LegalDocument::where('type', $type)->where('version', $version)->first();
            if ($existing) {
                return $existing;
            }

            throw new RuntimeException('No se pudo guardar el documento legal.');
        }
    }

    private function warnIfSourceChanged(LegalDocument $document): void
    {
        if ($document->version !== $this->currentVersion($document->type)) {
            return;
        }

        $key = "legal.source_checked.{$document->type}.{$document->version}";
        if (Cache::has($key)) {
            return;
        }
        Cache::put($key, true, 3600);

        try {
            $source = $this->readSource($document->type, $document->version);
        } catch (RuntimeException) {
            return;
        }

        if (! hash_equals($document->content_sha256, hash('sha256', $source['content']))) {
            Log::channel('security')->critical('[legal] El archivo de una versión publicada cambió. Se sigue usando el texto guardado; publica el cambio como una versión nueva.', [
                'type' => $document->type,
                'version' => $document->version,
            ]);
        }
    }

    public function ownerDataRequired(): bool
    {
        $flag = config('legal.require_owner_data');
        if ($flag === null || $flag === '') {
            return ! app()->environment(['local', 'testing']);
        }

        return filter_var($flag, FILTER_VALIDATE_BOOL);
    }

    public function missingOwnerData(): array
    {
        $missing = [];
        foreach (['name' => 'nombre o razón social', 'address' => 'domicilio', 'phone' => 'teléfono'] as $key => $label) {
            if (! filled(config("legal.owner.{$key}"))) {
                $missing[] = $label;
            }
        }

        return $missing;
    }

    private function ownerFieldsFilled(array $fields): bool
    {
        foreach ($fields as $field) {
            $key = is_string($field) ? preg_replace('/^owner_/', '', $field) : null;
            if (! is_string($key) || ! filled(config("legal.owner.{$key}"))) {
                return false;
            }
        }

        return true;
    }

    private function fillOwnerData(string $json): string
    {
        $pending = 'dato pendiente de publicar';
        $values = [];
        foreach (['name', 'address', 'phone', 'email', 'privacy_email'] as $key) {
            $value = trim((string) config("legal.owner.{$key}"));
            $values['{{owner_'.$key.'}}'] = $value !== '' ? $value : "({$pending})";
        }

        $escaped = [];
        foreach ($values as $token => $value) {
            $escaped[$token] = substr(json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 1, -1);
        }

        return strtr($json, $escaped);
    }

    private function readSource(string $type, string $version): array
    {
        if (! preg_match('/^[0-9A-Za-z._-]{1,32}$/', $version)) {
            throw new RuntimeException('Versión de documento inválida.');
        }

        $path = rtrim((string) config('legal.path'), '/\\').DIRECTORY_SEPARATOR.$type.DIRECTORY_SEPARATOR.$version.'.json';
        if (! is_file($path)) {
            throw new RuntimeException("No existe el archivo del documento {$type} {$version}.");
        }

        $data = json_decode($this->fillOwnerData((string) file_get_contents($path)), true);
        if (! is_array($data)
            || ! is_string($data['title'] ?? null)
            || ! is_string($data['intro'] ?? null)
            || ! is_array($data['sections'] ?? null)
            || $data['sections'] === []) {
            throw new RuntimeException("El documento {$type} {$version} no tiene el formato esperado.");
        }

        $sections = [];
        foreach ($data['sections'] as $section) {
            if (! is_array($section) || ! is_string($section['id'] ?? null) || ! is_string($section['title'] ?? null) || ! is_array($section['blocks'] ?? null)) {
                throw new RuntimeException("Una sección del documento {$type} {$version} no tiene el formato esperado.");
            }

            $blocks = [];
            foreach ($section['blocks'] as $block) {
                $kind = is_array($block) ? ($block['type'] ?? null) : null;
                if (is_array($block) && is_array($block['requires'] ?? null) && ! $this->ownerFieldsFilled($block['requires'])) {
                    continue;
                }
                if ($kind === 'p' && is_string($block['text'] ?? null)) {
                    $blocks[] = ['type' => 'p', 'text' => $block['text']];
                } elseif ($kind === 'ul' && is_array($block['items'] ?? null) && $block['items'] !== []) {
                    $blocks[] = ['type' => 'ul', 'items' => array_values(array_map('strval', $block['items']))];
                } else {
                    throw new RuntimeException("Un bloque del documento {$type} {$version} no tiene el formato esperado.");
                }
            }

            $sections[] = ['id' => $section['id'], 'title' => $section['title'], 'blocks' => $blocks];
        }

        return [
            'title' => $data['title'],
            'summary' => is_string($data['summary'] ?? null) ? $data['summary'] : null,
            'requires_acceptance' => (bool) ($data['requires_acceptance'] ?? false),
            'content' => json_encode(
                ['title' => $data['title'], 'intro' => $data['intro'], 'sections' => $sections],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
            ),
        ];
    }
}
