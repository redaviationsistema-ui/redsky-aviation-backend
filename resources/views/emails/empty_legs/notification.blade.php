<!doctype html>
<html lang="{{ str_starts_with(app()->getLocale(), 'es') ? 'es-MX' : 'en' }}">
<body style="margin:0;background:#f4f6f8;font-family:Arial,sans-serif;color:#10243c">
    <main style="max-width:620px;margin:32px auto;padding:28px;background:#fff;border-top:4px solid #b99a5b">
        <p style="font-size:12px;letter-spacing:2px;color:#8a713f">SKY GROUP · EMPTY LEGS</p>
        <h1 style="font-size:22px">{{ $title }}</h1>
        <p style="line-height:1.6">{{ $message }}</p>
        <p style="font-size:13px;color:#64748b">{{ str_starts_with(app()->getLocale(), 'es') ? 'Inicia sesión para consultar los detalles autorizados de tu operación.' : 'Sign in to review the authorized details of your operation.' }}</p>
    </main>
</body>
</html>
