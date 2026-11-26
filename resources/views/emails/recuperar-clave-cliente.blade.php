<div style="font-family: Arial, sans-serif; color: #333; line-height: 1.5;">
    <p>Hola {{ $name }},</p>
    <p>Recibimos una solicitud para cambiar la contraseña de tu cuenta en GYC Confecciones.</p>
    <p><a href="{{ $url }}" style="display:inline-block;padding:12px 20px;background:#7c3aed;color:#fff;text-decoration:none;border-radius:8px;">Crear una contraseña nueva</a></p>
    <p>El enlace sirve una sola vez y vence en {{ $minutes }} minutos.</p>
    <p style="font-size:12px;color:#777;">Si no fuiste tú, ignora este correo: tu contraseña sigue igual.<br>{{ $url }}</p>
</div>
