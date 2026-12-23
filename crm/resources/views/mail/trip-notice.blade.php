<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light">
    <title>Aviso sobre tu salida</title>
</head>
<body style="margin:0;padding:0;background:#F6F3EE;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F6F3EE;">
    <tr>
        <td align="center" style="padding:24px 12px;">
            <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;">
                @include('mail.partials.brand-header')
                <tr>
                    <td style="background:#FFFFFF;border-radius:12px;padding:32px 28px;font-size:16px;line-height:1.6;color:#3A3631;">
                        <h1 style="font-size:22px;line-height:1.3;margin:0 0 16px;color:#1F2A1C;">Aviso sobre tu salida {{ $notice->activity_name }}</h1>
                        <p style="margin:0 0 16px;">Hola {{ $name }}:</p>
                        <p style="margin:0 0 16px;font-size:18px;color:#1F2A1C;">{!! nl2br(e($notice->message)) !!}</p>
                        <p style="margin:0;">Equipo Colombia Birdfair</p>
                    </td>
                </tr>
            </table>
        </td>
    </tr>
</table>
</body>
</html>
