<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Restablece tu contraseña</title>
</head>
<body style="margin:0;padding:24px;background:#f1f5f9;font-family:Arial,Helvetica,sans-serif;color:#0f172a;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:480px;background:#ffffff;border-radius:12px;padding:32px;">
                    <tr>
                        <td>
                            <h1 style="margin:0 0 16px;font-size:20px;">Hola, {{ $name }}</h1>
                            <p style="margin:0 0 16px;font-size:15px;line-height:1.5;">
                                Recibimos una solicitud para restablecer la contraseña de tu cuenta.
                                Pulsa el botón para crear una nueva:
                            </p>
                            <p style="margin:24px 0;text-align:center;">
                                <a href="{{ $url }}"
                                   style="display:inline-block;background:#10b981;color:#052e24;font-weight:bold;text-decoration:none;padding:12px 24px;border-radius:10px;">
                                    Crear nueva contraseña
                                </a>
                            </p>
                            <p style="margin:0 0 12px;font-size:13px;line-height:1.5;color:#475569;">
                                Este enlace vence en {{ $minutes }} minutos y solo se puede usar una vez.
                            </p>
                            <p style="margin:0 0 12px;font-size:13px;line-height:1.5;color:#475569;">
                                Si tú no lo pediste, ignora este correo: tu contraseña no cambiará.
                            </p>
                            <p style="margin:16px 0 0;font-size:12px;line-height:1.5;color:#94a3b8;word-break:break-all;">
                                Si el botón no funciona, copia este enlace en tu navegador:<br>{{ $url }}
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>