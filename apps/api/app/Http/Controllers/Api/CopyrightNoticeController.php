<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Book;
use App\Models\CopyrightNotice;
use App\Notifications\CopyrightNoticeMessage;
use App\Services\Alerts\AlertCenter;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CopyrightNoticeController extends Controller
{
    private const MESSAGES = [
        'sworn_statement.accepted' => 'Confirma, bajo protesta de decir verdad, que la información es cierta.',
        'penalty_acknowledged.accepted' => 'Confirma que conoces la sanción por enviar información falsa.',
        'represented_name.required_if' => 'Escribe el nombre de la persona o empresa que representas.',
        'website.prohibited' => 'No se pudo enviar el formulario.',
    ];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'content_url' => ['required', 'url', 'max:500'],
            'work_description' => ['required', 'string', 'min:10', 'max:2000'],
            'facts' => ['required', 'string', 'min:30', 'max:5000'],
            'filer_name' => ['required', 'string', 'min:3', 'max:160'],
            'filer_capacity' => ['required', Rule::in(['holder', 'representative'])],
            'represented_name' => ['nullable', 'required_if:filer_capacity,representative', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:160'],
            'alt_email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['required', 'string', 'min:10', 'max:300'],
            'sworn_statement' => ['accepted'],
            'penalty_acknowledged' => ['accepted'],
            'website' => ['prohibited'],
        ], self::MESSAGES);

        $book = $this->bookFromUrl($data['content_url']);

        $notice = CopyrightNotice::create([
            'reference' => $this->newReference(),
            'status' => 'received',
            'content_url' => $data['content_url'],
            'book_id' => $book?->id,
            'content_owner_id' => $book?->creator_id,
            'work_description' => $data['work_description'],
            'facts' => $data['facts'],
            'filer_name' => $data['filer_name'],
            'filer_capacity' => $data['filer_capacity'],
            'represented_name' => $data['filer_capacity'] === 'representative' ? $data['represented_name'] : null,
            'email' => mb_strtolower($data['email']),
            'alt_email' => isset($data['alt_email']) ? mb_strtolower($data['alt_email']) : null,
            'phone' => $data['phone'] ?? null,
            'address' => $data['address'],
            'sworn_statement' => true,
            'penalty_acknowledged' => true,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        $this->safely(fn () => app(AlertCenter::class)->record(
            'legal.copyright_notice.'.$notice->reference,
            'high',
            'legal',
            'Nuevo aviso de derechos de autor',
            "Aviso {$notice->reference} sobre {$notice->content_url}. La ley pide atenderlo con rapidez.",
            'Revísalo en Admin → Derechos de autor y, si cumple los requisitos, retira el contenido.',
            'legal',
            ['reference' => $notice->reference],
        ));

        $this->safely(fn () => Notification::route('mail', $notice->email)->notify(new CopyrightNoticeMessage(
            "Recibimos tu aviso {$notice->reference}",
            'Recibimos tu aviso de derechos de autor',
            '',
            'Lo revisaremos con rapidez. Si cumple los requisitos de la ley, retiraremos o bloquearemos el contenido y avisaremos a quien lo publicó.',
            [
                ['Referencia', $notice->reference],
                ['Contenido', Str::limit($notice->content_url, 80)],
            ],
            'Guarda la referencia. Si quien publicó el contenido envía un contra-aviso, te mandaremos una copia por este medio.',
        )));

        return response()->json([
            'data' => ['reference' => $notice->reference],
            'message' => "Recibimos tu aviso. Tu referencia es {$notice->reference}.",
        ], 201);
    }

    public function counter(Request $request, string $reference): JsonResponse
    {
        $data = $request->validate([
            'filer_name' => ['required', 'string', 'min:3', 'max:160'],
            'filer_capacity' => ['required', Rule::in(['holder', 'representative'])],
            'represented_name' => ['nullable', 'required_if:filer_capacity,representative', 'string', 'max:160'],
            'email' => ['required', 'email', 'max:160'],
            'alt_email' => ['nullable', 'email', 'max:160'],
            'phone' => ['nullable', 'string', 'max:40'],
            'address' => ['required', 'string', 'min:10', 'max:300'],
            'basis' => ['required', Rule::in(['ownership', 'license', 'exception', 'public_domain'])],
            'justification' => ['required', 'string', 'min:30', 'max:5000'],
            'evidence_url' => ['nullable', 'url', 'max:500'],
            'sworn_statement' => ['accepted'],
            'penalty_acknowledged' => ['accepted'],
            'website' => ['prohibited'],
        ], self::MESSAGES);

        $notice = DB::transaction(function () use ($reference, $data, $request) {
            $notice = CopyrightNotice::query()->where('reference', strtoupper($reference))->lockForUpdate()->first();
            if (! $notice || $notice->status !== 'content_removed') {
                throw ValidationException::withMessages([
                    'reference' => ['Esa referencia no existe o el contenido no está retirado, así que no admite contra-aviso.'],
                ]);
            }
            if ($notice->counter_received_at !== null) {
                throw ValidationException::withMessages([
                    'reference' => ['Esta referencia ya recibió un contra-aviso. Si necesitas añadir algo, responde al correo que te enviamos.'],
                ]);
            }

            $notice->forceFill([
                'status' => 'counter_received',
                'counter_received_at' => now(),
                'counter_notice' => [
                    'filer_name' => $data['filer_name'],
                    'filer_capacity' => $data['filer_capacity'],
                    'represented_name' => $data['filer_capacity'] === 'representative' ? $data['represented_name'] : null,
                    'email' => mb_strtolower($data['email']),
                    'alt_email' => isset($data['alt_email']) ? mb_strtolower($data['alt_email']) : null,
                    'phone' => $data['phone'] ?? null,
                    'address' => $data['address'],
                    'basis' => $data['basis'],
                    'justification' => $data['justification'],
                    'evidence_url' => $data['evidence_url'] ?? null,
                    'sworn_statement' => true,
                    'penalty_acknowledged' => true,
                    'ip_address' => $request->ip(),
                    'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
                    'received_at' => now()->toIso8601String(),
                ],
            ])->save();

            return $notice;
        });

        $counter = $notice->counter_notice;
        $this->safely(fn () => Notification::route('mail', $notice->email)->notify(new CopyrightNoticeMessage(
            "Contra-aviso sobre tu aviso {$notice->reference}",
            'Recibimos un contra-aviso',
            $notice->filer_name,
            'Quien publicó el contenido que reportaste envió un contra-aviso. Te enviamos una copia. Si en 15 días hábiles no nos demuestras haber iniciado un procedimiento judicial, administrativo, una denuncia penal o un mecanismo alterno de solución, podremos restablecer el contenido.',
            [
                ['Referencia', $notice->reference],
                ['Nombre', $counter['filer_name']],
                ['Fundamento', $this->basisLabel($counter['basis'])],
                ['Justificación', Str::limit($counter['justification'], 600)],
                ['Contacto', $counter['email']],
            ],
            'Responde a este correo o escribe a '.config('legal.owner.email').' con la prueba del procedimiento iniciado para mantener el contenido retirado.',
        )));

        $this->safely(fn () => app(AlertCenter::class)->record(
            'legal.copyright_counter.'.$notice->reference,
            'high',
            'legal',
            'Contra-aviso de derechos de autor',
            "El aviso {$notice->reference} recibió un contra-aviso. Ya enviamos copia a quien lo presentó.",
            'Si en 15 días hábiles no prueba un procedimiento legal, restablece el contenido entre 10 y 15 días hábiles después del contra-aviso.',
            'legal',
            ['reference' => $notice->reference],
        ));

        return response()->json([
            'message' => 'Recibimos tu contra-aviso y enviamos una copia a quien presentó el aviso.',
        ], 201);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(CopyrightNotice::STATUSES)],
        ]);

        $query = CopyrightNotice::query()->with(['book:id,title,slug', 'contentOwner:id,name,email'])->orderByDesc('id');
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->paginate(20);

        AuditLogger::log($request, 'copyright.notices_view', 'copyright_notice', null, null, 'Consulta de avisos de derechos de autor');

        return response()->json([
            'data' => collect($page->items())->map(fn (CopyrightNotice $notice) => $this->present($notice))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
            'statuses' => collect(CopyrightNotice::STATUS_LABELS)->map(fn ($label, $value) => compact('value', 'label'))->values(),
        ]);
    }

    public function adminUpdate(Request $request, CopyrightNotice $notice): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['in_review', 'content_removed', 'rejected', 'restored', 'closed'])],
            'notes' => ['required', 'string', 'min:5', 'max:2000'],
        ]);

        $before = $notice->status;
        $notice->forceFill([
            'status' => $data['status'],
            'admin_notes' => trim(($notice->admin_notes ? $notice->admin_notes."\n" : '').now()->format('Y-m-d H:i').' · '.$data['notes']),
            'handled_by' => $request->user()->id,
            'content_removed_at' => $data['status'] === 'content_removed' ? ($notice->content_removed_at ?? now()) : $notice->content_removed_at,
            'resolved_at' => in_array($data['status'], ['rejected', 'restored', 'closed'], true) ? now() : null,
        ])->save();

        AuditLogger::log(
            $request,
            'copyright.notice_update',
            'copyright_notice',
            $notice->id,
            $notice->reference,
            $data['notes'],
            ['status' => $before],
            ['status' => $notice->status],
        );

        if ($data['status'] === 'content_removed' && $before !== 'content_removed' && $notice->counter_received_at === null && $notice->contentOwner?->email) {
            $owner = $notice->contentOwner;
            $this->safely(fn () => $owner->notify(new CopyrightNoticeMessage(
                "Retiramos contenido por un aviso de derechos de autor ({$notice->reference})",
                'Retiramos contenido tuyo',
                $owner->name,
                'Recibimos un aviso de derechos de autor sobre tu contenido y lo retiramos mientras se resuelve. Si crees que es un error, puedes enviar un contra-aviso con la referencia de abajo.',
                [
                    ['Referencia', $notice->reference],
                    ['Contenido', Str::limit($notice->content_url, 80)],
                    ['Motivo del aviso', Str::limit($notice->facts, 400)],
                ],
                'Las cuentas que infringen derechos de autor de forma reiterada se cierran.',
                'Enviar contra-aviso',
                '/derechos-de-autor?contra='.$notice->reference,
            )));
        }

        return response()->json(['data' => $this->present($notice->fresh(['book:id,title,slug', 'contentOwner:id,name,email']))]);
    }

    private function present(CopyrightNotice $notice): array
    {
        return [
            'id' => $notice->id,
            'reference' => $notice->reference,
            'status' => $notice->status,
            'status_label' => CopyrightNotice::STATUS_LABELS[$notice->status] ?? $notice->status,
            'content_url' => $notice->content_url,
            'book' => $notice->book ? ['id' => $notice->book->id, 'title' => $notice->book->title, 'slug' => $notice->book->slug] : null,
            'content_owner' => $notice->contentOwner ? ['id' => $notice->contentOwner->id, 'name' => $notice->contentOwner->name, 'email' => $notice->contentOwner->email] : null,
            'work_description' => $notice->work_description,
            'facts' => $notice->facts,
            'filer' => [
                'name' => $notice->filer_name,
                'capacity' => $notice->filer_capacity === 'representative' ? 'Representante' : 'Titular',
                'represented_name' => $notice->represented_name,
                'email' => $notice->email,
                'alt_email' => $notice->alt_email,
                'phone' => $notice->phone,
                'address' => $notice->address,
            ],
            'counter_notice' => $notice->counter_notice ? array_merge($notice->counter_notice, [
                'basis_label' => $this->basisLabel($notice->counter_notice['basis'] ?? ''),
            ]) : null,
            'created_at' => $notice->created_at?->toIso8601String(),
            'content_removed_at' => $notice->content_removed_at?->toIso8601String(),
            'counter_received_at' => $notice->counter_received_at?->toIso8601String(),
            'resolved_at' => $notice->resolved_at?->toIso8601String(),
            'admin_notes' => $notice->admin_notes,
        ];
    }

    private function bookFromUrl(string $url): ?Book
    {
        $frontend = parse_url((string) config('app.frontend_url'), PHP_URL_HOST);
        $host = parse_url($url, PHP_URL_HOST);
        if (! $frontend || ! $host || strcasecmp($frontend, $host) !== 0) {
            throw ValidationException::withMessages([
                'content_url' => ['Pega la dirección del contenido dentro de CharBook (por ejemplo, la página de la obra o del capítulo).'],
            ]);
        }

        $path = (string) parse_url($url, PHP_URL_PATH);
        if (preg_match('#^/(?:libro|leer)/([^/]+)#', $path, $match)) {
            return Book::query()->where('slug', urldecode($match[1]))->first(['id', 'creator_id']);
        }

        return null;
    }

    private function newReference(): string
    {
        do {
            $reference = 'DA-'.strtoupper(Str::random(10));
        } while (CopyrightNotice::where('reference', $reference)->exists());

        return $reference;
    }

    private function basisLabel(string $basis): string
    {
        return match ($basis) {
            'ownership' => 'Es titular de los derechos',
            'license' => 'Tiene licencia o autorización',
            'exception' => 'Uso permitido por una limitación o excepción legal',
            'public_domain' => 'La obra es de dominio público',
            default => $basis,
        };
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            Log::channel('security')->warning('[copyright] Falló una notificación de derechos de autor.', ['error' => $e::class]);
        }
    }
}
