<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Redirigiendo a Webpay…</title>
    <style>body{font-family:system-ui,sans-serif;display:flex;min-height:100vh;align-items:center;justify-content:center;color:#444;background:#fafafa}button{padding:10px 20px;font-size:15px;border-radius:8px;border:0;background:#c8102e;color:#fff;cursor:pointer}</style>
</head>
<body>
    <form id="webpay" method="POST" action="{{ $url }}" style="text-align:center">
        <input type="hidden" name="token_ws" value="{{ $token }}">
        <p>Te estamos llevando a Webpay para completar el pago…</p>
        <noscript><button type="submit">Continuar a Webpay</button></noscript>
    </form>
    <script>document.getElementById('webpay').submit();</script>
</body>
</html>
