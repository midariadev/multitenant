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

## Autenticación, registro y sesión

En OperaHQ, Fortify crea la cuenta e inicia sesión. La verificación de correo precede al onboarding, que crea la firma y su suscripción inicial. El middleware de membresía comprueba el acceso en cada solicitud protegida y elimina el puntero a la firma cuando la membresía deja de estar activa.

En la aplicación anfitriona, conserva tu autenticación y registro con Fortify, un starter kit u otro flujo Laravel. Registra al usuario con su correo normalizado y deja `current_business_id` en `null` hasta que cree una empresa o acepte una invitación. Si el modelo implementa `MustVerifyEmail`, las rutas de onboarding y facturación del paquete requieren el correo verificado. La aplicación debe ofrecer su ruta `verification.notice`. Para un invitado sin cuenta, el flujo de la aplicación debe permitirle registrarse con el correo invitado y regresar al enlace para aceptarlo con sesión iniciada.

Envía el formulario de alta de empresa a `POST /multitenant/onboarding` con `name` y, opcionalmente, `timezone`. La ruta devuelve la empresa y el estado HTTP 201. Configura `onboarding_route` con el nombre de la ruta **GET** de tu formulario. En las peticiones web sin membresía activa, el middleware redirige a ese formulario. Las peticiones JSON reciben 403 y el usuario mantiene su sesión. Monta el formulario de onboarding fuera del grupo que exige una membresía.

En las rutas privadas de tu aplicación, usa `web`, `multitenant.account.active`, `auth:web`, `verified` y `multitenant.business`. Sustituye `web` en `auth:web` si configuraste otro guard. El middleware de empresa utiliza el usuario de ese guard y comprueba en base de datos su membresía activa para `current_business_id`. Aplica el mismo grupo al endpoint de autorización de canales privados si usas broadcasting. Añade `multitenant.subscribed` cuando una ruta deba exigir una suscripción vigente para escribir. Las lecturas siguen disponibles tras el vencimiento.

Si tu aplicación permite desactivar cuentas, guarda un valor en `deactivated_at` o implementa `isBusinessAccountActive()` en tu modelo según tu propia regla. Usa esa misma comprobación al validar credenciales en el inicio de sesión para que una cuenta inactiva reciba el mismo error que unas credenciales incorrectas. `multitenant.account.active` cierra las sesiones abiertas de cuentas inactivas en la siguiente solicitud y responde con 401 para JSON o redirige al login de la aplicación. Para extender la revocación a todas tus rutas web, agrega `Midariadev\Multitenant\Http\Middleware\EnsureAccountIsActive` al grupo `web` en `bootstrap/app.php`. Puedes usar el middleware de sesión de Laravel (`auth.session`) en las rutas autenticadas si tu aplicación también invalida sesiones tras cambios de contraseña.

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

## Pruebas con Pest

Para ejecutar la suite del paquete, instala sus dependencias de desarrollo con `composer install` desde esta carpeta y ejecuta `composer test`. La suite usa Pest 5 y requiere PHP 8.4 o superior. Las pruebas de integración usan SQLite en memoria y requieren la extensión `pdo_sqlite`.

En una aplicación que ya usa Pest y el plugin Laravel, incorpora el trait `InteractsWithMultitenant` a tus pruebas feature. Si el proyecto todavía no usa Pest, agrega `pestphp/pest` y `pestphp/pest-plugin-laravel` a sus dependencias de desarrollo e inicializa Pest. Las dependencias de desarrollo del paquete solo se instalan al trabajar en el propio paquete.

En `tests/Pest.php`, registra el trait junto al caso base y `RefreshDatabase` para la carpeta correspondiente:

```php
use Illuminate\Foundation\Testing\RefreshDatabase;
use Midariadev\Multitenant\Testing\InteractsWithMultitenant;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class, InteractsWithMultitenant::class)
    ->in('Feature');
```

Ejemplo en `tests/Feature/CheckoutTest.php` con el modelo de usuario de la aplicación:

```php
use App\Models\User;

test('an owner can open a subscription checkout', function () {
    $owner = User::factory()->create();
    $business = $this->createBusinessFor($owner);
    $billing = $this->fakeMultitenantBilling();

    $this->actingAsBusinessMember($owner)
        ->postJson(route('multitenant.subscription.checkout'))
        ->assertOk()
        ->assertJsonStructure(['checkout_url']);

    $billing->assertCheckoutCreatedTimes(1);
    expect($business->subscription->payments()->count())->toBe(1);
});
```

`createBusinessFor` siembra el catálogo configurado y abre la prueba con la acción de producción. `actingAsBusinessMember` valida la membresía activa y usa el guard configurado. `fakeMultitenantBilling` instala un proveedor simulado y una configuración tributaria de prueba. El fake permite configurar respuestas, errores y webhooks, y verificar llamadas. Para probar una configuración tributaria específica con el proveedor simulado, ajusta la configuración después de llamar al helper.
