{!! $eyebrow !!} — CharBook Library

Hola{!! filled($name ?? null) ? ', '.$name : '' !!}:

{!! $intro !!}

@foreach ($details ?? [] as $detail)
{!! $detail[0] !!}: {!! $detail[1] !!}
@endforeach
@if (!empty($code))
Tu código: {!! $code !!}
{!! $expiry !!}
@endif
@if ($actionUrl && $actionText)

{!! $actionText !!}: {!! $actionUrl !!}
@if ($actionHint)
{!! $actionHint !!}
@endif
@endif

{!! $note !!}

— El equipo de CharBook

CharBook Library · Tu biblioteca de historias
@if (! empty($replyable))
Puedes responder a este correo.
@else
Este es un correo automático, por favor no lo respondas.
@endif
Términos: {!! $termsUrl !!}
Privacidad: {!! $privacyUrl !!}
