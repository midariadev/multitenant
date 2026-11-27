# Multitenant para Laravel

Paquete extraído de OperaHQ para aislar datos por empresa y gestionar equipos, planes, suscripciones y cobros. Cada empresa es un `Business` con clave ULID. El tenant activo se guarda en `users.current_business_id` y los datos propios de cada empresa usan `business_id`.

## Instalación

Requiere PHP 8.3 o superior, Laravel 13.17 o superior dentro de la serie 13, PostgreSQL o SQLite, y una tabla `users` con clave primaria entera. El paquete conserva el modelo de usuario de la aplicación. Por defecto usa `App\Models\User` y el guard `web`.

Desde la aplicación anfitriona, registra la carpeta del paquete como repositorio local. Ajusta la ruta a tu estructura:

```bash
composer config repositories.multitenant path /ruta/a/multitenant
composer require midariadev/multitenant:@dev
php artisan vendor:publish --tag=multitenant-config
php artisan migrate
php artisan db:seed --class='Midariadev\Multitenant\Database\Seeders\PlanSeeder'
```

Agrega `Midariadev\Multitenant\Concerns\HasBusinesses` al modelo de usuario. Si usas otro modelo o guard, cambia `config/multitenant.php`. Composer descubre automáticamente el proveedor de servicios.

## Empresas y datos aislados

Crea una empresa desde el flujo de onboarding de la aplicación:

```php
use Midariadev\Multitenant\Actions\Businesses\CreateBusiness;
use Midariadev\Multitenant\Models\Business;

$business = app(CreateBusiness::class)->handle(
    $user,
    'Mi empresa',
    Business::DEFAULT_TIMEZONE,
);
```

La acción crea la empresa, la membresía de propietario y la suscripción de prueba de 14 días en una sola transacción. Se mantiene el flujo de OperaHQ de una empresa activa por usuario. Las acciones `InviteBusinessMember`, `AcceptBusinessInvitation`, `UpdateBusinessMemberRole` y `RemoveBusinessMember` gestionan el equipo. Desde tus controladores, limita la administración del equipo a propietarios y administradores de la empresa activa. Obtén miembros e invitaciones mediante las relaciones de esa empresa. Las invitaciones enviadas por correo se consultan con `GET /multitenant/invitations/{token}` y se aceptan con `POST` en la misma URL. La cuenta debe iniciar sesión con el correo invitado.

Para aislar un modelo de la aplicación, agrega una clave foránea ULID `business_id` que apunte a `businesses` y usa `Midariadev\Multitenant\Concerns\BelongsToBusiness`. El trait filtra consultas por la membresía activa, asigna la empresa al crear y rechaza cambios de empresa en instancias. Sin una membresía activa, las consultas quedan vacías. Para procesos de plataforma en CLI o cola, aplica un filtro explícito por `business_id` al quitar `BusinessScope` con `withoutGlobalScope`. En operaciones masivas de Eloquent, conserva el filtro y evita modificar `business_id`, ya que esas operaciones omiten eventos del modelo.

Protege rutas de empresa con `auth` y `multitenant.business`. Añade `multitenant.subscribed` a las rutas que necesiten una suscripción vigente para escribir. Las lecturas siguen disponibles tras el vencimiento. Puedes configurar `onboarding_route` para redirigir solicitudes web sin membresía activa.

## Planes, suscripciones y pagos

El catálogo inicial contiene `starter`, `professional` y `business`. Configura precios, moneda, cupos y prestaciones en `config/multitenant-billing.php`. Puedes definir prestaciones propias y consultarlas con `$plan->includes('mi_prestacion')`. El seeder agrega planes y prestaciones faltantes. Para revisar y aplicar cambios en planes existentes, usa `php artisan billing:sync-plans` y consulta su opción de escritura con `--help`.

Las rutas de facturación requieren sesión y rol de propietario o administrador de la empresa activa:

| Método | Ruta | Resultado |
| --- | --- | --- |
| GET | `/multitenant/subscription` | Suscripción, plan y prestaciones |
| POST | `/multitenant/subscription/checkout` | URL del checkout |
| GET | `/multitenant/subscription/payments` | Historial paginado. Admite el filtro `status` |
| GET | `/multitenant/subscription/payments/{payment}` | Detalle y retorno del proveedor |

Las rutas POST usan la protección CSRF del grupo `web`. El checkout crea un pago por período. Los webhooks y la conciliación confirman el pago y aplican la cobertura una sola vez.

Configura `BILLING_DRIVER` (`wompi` o `polar`), las credenciales del proveedor y `BILLING_TAX_REGIME` con la configuración tributaria de tu aplicación. El checkout requiere un régimen válido y `BILLING_TAX_VERSION`. Para Polar, asigna un producto de pago único por código de plan, incluido `POLAR_PRODUCT_BUSINESS` si usas ese plan. Configura el webhook en `/multitenant/billing/webhooks/wompi` o `/multitenant/billing/webhooks/polar`. Activa `schedule_billing` para registrar conciliación, alertas y vencimientos en el scheduler de Laravel. Usa un caché compartido compatible con bloqueos si ejecutas el scheduler en varios servidores.

La integración entrega rutas JSON y acciones Laravel. La aplicación anfitriona aporta sus pantallas de autenticación, onboarding y equipo. El catálogo conserva las prestaciones y cuotas comerciales del catálogo original. Los módulos de trabajo, el consumo de IA y la reconstrucción del historial antiguo de OperaHQ son específicos del producto.
