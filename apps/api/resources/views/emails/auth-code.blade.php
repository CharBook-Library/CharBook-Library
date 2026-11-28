@php
    $logoPath = resource_path('images/email/charbook-mark.png');
    $logo = isset($message) && is_file($logoPath) ? $message->embed($logoPath) : null;
    $sans = "Inter, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";
    $serif = "'Playfair Display', Georgia, 'Times New Roman', serif";
    $mono = "'SFMono-Regular', Consolas, 'Liberation Mono', Menlo, monospace";
@endphp
<!DOCTYPE html>
<html lang="es" xmlns="http://www.w3.org/1999/xhtml">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="x-apple-disable-message-reformatting">
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<title>{{ $heading }} · CharBook</title>
<style>
body,table,td,a{-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%}
table,td{mso-table-lspace:0pt;mso-table-rspace:0pt}
img{-ms-interpolation-mode:bicubic;border:0;outline:none;text-decoration:none}
body{margin:0!important;padding:0!important;width:100%!important}
@media only screen and (max-width:620px){
.cb-container{width:100%!important}
.cb-pad{padding-left:24px!important;padding-right:24px!important}
.cb-h1{font-size:24px!important}
.cb-code{font-size:30px!important;letter-spacing:7px!important}
.cb-code-box{padding:16px 16px 16px 23px!important}
}
@media (prefers-color-scheme:dark){
.cb-bg{background:#070B12!important}
.cb-card{background:#0E141D!important}
.cb-text{color:#EDEAE3!important}
.cb-muted{color:#9AA3AE!important}
.cb-eyebrow{color:#E3AD4B!important}
.cb-code-box{background:#151C27!important;border-color:#5C4A22!important}
.cb-code{color:#F7F5F1!important}
.cb-note{background:#121923!important}
.cb-footer{color:#8D96A1!important}
.cb-footer-strong{color:#D7D3CB!important}
.cb-link{color:#E3AD4B!important}
}
[data-ogsb] .cb-bg{background:#070B12!important}
[data-ogsb] .cb-card{background:#0E141D!important}
[data-ogsb] .cb-code-box{background:#151C27!important}
[data-ogsb] .cb-note{background:#121923!important}
[data-ogsc] .cb-text{color:#EDEAE3!important}
[data-ogsc] .cb-muted{color:#9AA3AE!important}
[data-ogsc] .cb-code{color:#F7F5F1!important}
</style>
</head>
<body class="cb-bg" style="margin:0;padding:0;background-color:#F4F0E8;">
<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">{{ $preheader }}@for ($i = 0; $i < 40; $i++)&#847;&zwnj;&nbsp;@endfor</div>
<table role="presentation" class="cb-bg" width="100%" cellpadding="0" cellspacing="0" border="0" bgcolor="#F4F0E8" style="background-color:#F4F0E8;">
<tr>
<td align="center" style="padding:32px 12px 24px;">
<!--[if mso]><table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0"><tr><td><![endif]-->
<table role="presentation" class="cb-container" width="600" cellpadding="0" cellspacing="0" border="0" style="width:600px;max-width:600px;">
<tr>
<td class="cb-pad" bgcolor="#0B111A" style="background-color:#0B111A;border-radius:16px 16px 0 0;padding:22px 48px;">
<a href="{{ $homeUrl }}" target="_blank" style="text-decoration:none;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0">
<tr>
@if ($logo)
<td style="vertical-align:middle;padding-right:12px;"><img src="{{ $logo }}" width="40" height="40" alt="CharBook" style="display:block;width:40px;height:40px;border:0;"></td>
@endif
<td style="vertical-align:middle;">
<div style="font-family:{!! $serif !!};font-size:21px;line-height:22px;font-weight:700;color:#F7F5F1;">CharBook</div>
<div style="font-family:{!! $sans !!};font-size:10px;line-height:12px;font-weight:600;letter-spacing:3px;text-transform:uppercase;color:#E3AD4B;padding-top:4px;">Library</div>
</td>
</tr>
</table>
</a>
</td>
</tr>
<tr>
<td bgcolor="#E3AD4B" style="background-color:#E3AD4B;background-image:linear-gradient(90deg,#E3AD4B,#FBBF24);height:3px;line-height:3px;font-size:3px;">&nbsp;</td>
</tr>
<tr>
<td class="cb-card cb-pad" bgcolor="#FFFFFF" style="background-color:#FFFFFF;border-radius:0 0 16px 16px;padding:40px 48px 36px;">
<p class="cb-eyebrow" style="margin:0 0 10px;font-family:{!! $sans !!};font-size:11px;line-height:16px;font-weight:700;letter-spacing:2px;text-transform:uppercase;color:#946410;">{{ $eyebrow }}</p>
<h1 class="cb-h1 cb-text" style="margin:0 0 20px;font-family:{!! $serif !!};font-size:28px;line-height:34px;font-weight:700;color:#0B121A;">{{ $heading }}</h1>
<p class="cb-text" style="margin:0 0 12px;font-family:{!! $sans !!};font-size:16px;line-height:26px;color:#1F2733;">Hola{{ filled($name ?? null) ? ', '.$name : '' }}:</p>
<p class="cb-text" style="margin:0;font-family:{!! $sans !!};font-size:16px;line-height:26px;color:#1F2733;">{{ $intro }}</p>
@if (!empty($details))
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" class="cb-code-box" bgcolor="#FBF6EC" style="margin-top:24px;background-color:#FBF6EC;border:1px solid #EAD7AE;border-radius:14px;">
@foreach ($details as $detail)
<tr>
<td class="cb-muted" style="padding:12px 18px 0;font-family:{!! $sans !!};font-size:13px;line-height:20px;color:#5B646F;">{{ $detail[0] }}</td>
<td class="cb-text" align="right" style="padding:12px 18px 0;font-family:{!! $sans !!};font-size:15px;line-height:20px;font-weight:700;color:#0B121A;">{{ $detail[1] }}</td>
</tr>
@endforeach
<tr><td colspan="2" style="height:12px;line-height:12px;font-size:12px;">&nbsp;</td></tr>
</table>
@endif
@if (!empty($code))
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
<td align="center" style="padding:28px 0 10px;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0">
<tr>
<td class="cb-code-box" bgcolor="#FBF6EC" style="background-color:#FBF6EC;border:1px solid #EAD7AE;border-radius:14px;padding:18px 20px 18px 30px;">
<span class="cb-code" style="font-family:{!! $mono !!};font-size:36px;line-height:40px;font-weight:700;letter-spacing:10px;color:#0B121A;">{{ $code }}</span>
</td>
</tr>
</table>
</td>
</tr>
<tr>
<td align="center" class="cb-muted" style="font-family:{!! $sans !!};font-size:13px;line-height:20px;color:#5B646F;">{{ $expiry }}</td>
</tr>
</table>
@endif
@if ($actionUrl && $actionText)
<table role="presentation" cellpadding="0" cellspacing="0" border="0" align="center" style="margin:28px auto 0;">
<tr>
<td align="center" bgcolor="#E3AD4B" style="background-color:#E3AD4B;border-radius:10px;">
<a href="{{ $actionUrl }}" target="_blank" style="display:inline-block;padding:13px 28px;font-family:{!! $sans !!};font-size:15px;line-height:18px;font-weight:700;color:#0B121A;text-decoration:none;border-radius:10px;">{{ $actionText }}</a>
</td>
</tr>
</table>
@if ($actionHint)
<p class="cb-muted" style="margin:12px 0 0;text-align:center;font-family:{!! $sans !!};font-size:13px;line-height:20px;color:#5B646F;">{{ $actionHint }}</p>
@endif
@endif
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top:32px;">
<tr>
<td class="cb-note cb-muted" bgcolor="#F7F4EE" style="background-color:#F7F4EE;border-left:3px solid #E3AD4B;border-radius:8px;padding:14px 18px;font-family:{!! $sans !!};font-size:13px;line-height:21px;color:#4A525E;">{{ $note }}</td>
</tr>
</table>
<p class="cb-text" style="margin:28px 0 0;font-family:{!! $sans !!};font-size:15px;line-height:24px;color:#1F2733;">— El equipo de <span style="font-family:{!! $serif !!};font-weight:700;">CharBook</span></p>
</td>
</tr>
<tr>
<td align="center" class="cb-footer" style="padding:24px 24px 0;font-family:{!! $sans !!};font-size:12px;line-height:19px;color:#5F6773;">
<p style="margin:0 0 4px;"><span class="cb-footer-strong" style="font-family:{!! $serif !!};font-weight:700;color:#2E3540;">CharBook Library</span> · Tu biblioteca de historias</p>
@if (! empty($replyable))
<p style="margin:0 0 4px;">Puedes responder a este correo.</p>
@else
<p style="margin:0 0 4px;">Este es un correo automático, por favor no lo respondas.</p>
@endif
<p style="margin:0 0 4px;"><a class="cb-link" href="{{ $termsUrl }}" target="_blank" style="color:#946410;text-decoration:underline;">Términos</a> &nbsp;·&nbsp; <a class="cb-link" href="{{ $privacyUrl }}" target="_blank" style="color:#946410;text-decoration:underline;">Privacidad</a></p>
<p style="margin:0;">© {{ $year }} CharBook Library</p>
</td>
</tr>
</table>
<!--[if mso]></td></tr></table><![endif]-->
</td>
</tr>
</table>
</body>
</html>
