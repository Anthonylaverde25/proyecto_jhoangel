@component('mail::message')
# Invitación a {{ $companyName }}

{{ $invitedBy }} te invitó a usar el sistema ganadero de **{{ $companyName }}** con el rol **{{ $roleName }}**.

**Vence:** {{ $expiresAt }}

@component('mail::button', ['url' => $acceptUrl])
Aceptar la invitación
@endcomponent

Al aceptar elegís tu propia clave; nadie del establecimiento la conoce. Si ya tenés cuenta con este correo, se suma esta empresa a tu acceso.

Si no esperabas este correo, ignoralo: sin abrir el enlace, el acceso nunca se activa.

Gracias,<br>
{{ $companyName }}

@component('mail::subcopy')
Si el botón no funciona, copiá y pegá esta dirección en tu navegador:
[{{ $acceptUrl }}]({{ $acceptUrl }})
@endcomponent
@endcomponent
