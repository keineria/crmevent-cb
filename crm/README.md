# CRM 360 · Colombia Birdfair

CRM de la feria, alimentado por el plugin EVR de WordPress (fuente de verdad de compras, cupos y precios).

- **Stack:** Laravel 13 (PHP 8.3), Inertia v3, React 19 + TypeScript, Tailwind 4, MariaDB.
- **Roles:** Admin, Admin registro, Registro, Registro salidas, Analista, Marketing (`app/Support/Roles.php`).
- **Despliegue:** VPS Hostinger con AlmaLinux 9 y CyberPanel 3.0, en un subdominio. Ver [docs/deploy-cyberpanel.md](docs/deploy-cyberpanel.md).

## Desarrollo local

```bash
composer install
npm install
cp .env.example .env            # para local basta DB_CONNECTION=sqlite
php artisan key:generate
php artisan migrate --seed       # crea las tablas y los roles
php artisan crm:create-admin tu@correo.com "Tu nombre"
composer run dev                 # servidor, cola y Vite
```

## Comprobaciones

```bash
php artisan test
vendor/bin/pint --test
npm run types && npm run lint && npm run format:check && npm run build
```

## Módulos

| Módulo | Estado |
| --- | --- |
| Acceso, roles y usuario administrador | Listo |
| Configuración › Correo de envíos (transaccional y difusión, prueba antes de activar, SPF/DKIM/DMARC) | Listo |
| Contactos: lista con filtros, importador de Excel/CSV (asistentes e interesados) | Listo |
| Suscriptores del sitio web: formulario con doble confirmación (`POST /api/v1/subscribe`) | Listo |
| Baja de difusiones: enlace y cabeceras `List-Unsubscribe` en todo `BroadcastMailable` | Listo |
| Campañas, plantillas y públicos | Listo |
| EVR Bridge: sincronización con el plugin | Listo |
| Check-in, certificados, encuestas, portal, finanzas, contabilidad, reportes y stand comercial | Listo |
| Salidas: hoja del guía (PDF y celular sin internet), contacto de emergencia y avisos por WhatsApp o correo | Listo (WhatsApp requiere cuenta de Zoho CPaaS) |
| Portal de inscritos en español e inglés | Listo |
| Verificación en dos pasos y copias de seguridad | Listo |

Las variables `MAIL_*` del `.env` solo cubren correos del sistema (por ejemplo, recuperar contraseña). Los correos a participantes usan la cuenta configurada en **Configuración › Correo de envíos**, guardada cifrada con `APP_KEY`.

## Difusiones y consentimiento

- Toda difusión debe extender `App\Mail\BroadcastMailable` y enviarse con `App\Services\Mail\BroadcastSender`. El sender rechaza a quien no autorizó o se dio de baja; la clase añade el enlace de baja, el pie legal y las cabeceras de baja con un clic de Gmail y Outlook.
- Un contacto importado solo queda autorizado si se marca «Estas personas autorizaron recibir boletines» al importar. Quien se dio de baja nunca se reactiva por una importación.
- Los suscriptores del sitio quedan autorizados solo al confirmar desde el correo (doble confirmación, Ley 1581 de 2012).

## Verificación en dos pasos

Cada persona la activa en **Configuración › Contraseña y seguridad**. Si alguien pierde el celular y sus códigos de recuperación, un Admin la apaga en **Usuarios**. Si le pasa al único Admin, desde el servidor:

```bash
php artisan crm:disable-2fa correo@ejemplo.com
```

## Copias de seguridad

`php artisan crm:backup` corre cada noche a las 3:15 (hora de Colombia) y guarda en `storage/app/backups` un `crm-AAAA-MM-DD-HHMMSS.tar.gz` con la base de datos (`database.sql`) y los archivos subidos (`app/private` y `app/public`). Se conservan 14 días (`CRM_BACKUP_KEEP_DAYS`). Los administradores las ven y descargan en **Configuración › Copias de seguridad**, y reciben un correo si una falla.

La copia **no** incluye el `.env`. Guarda aparte la `APP_KEY`: sin ella no se pueden leer las contraseñas de correo, la clave del plugin ni la verificación en dos pasos, y dejan de servir los enlaces ya enviados a los inscritos.

Para restaurar, con el CRM ya instalado en `$CRM` y la `APP_KEY` anterior en su `.env`:

```bash
php artisan down
mkdir /root/restaurar && tar -xzf crm-AAAA-MM-DD-HHMMSS.tar.gz -C /root/restaurar
mariadb -u USUARIO -p BASE < /root/restaurar/database.sql     # reemplaza las tablas actuales
cp -a /root/restaurar/app/. $CRM/storage/app/
chown -R USUARIO_DEL_SITIO: $CRM/storage/app
php artisan migrate --force && php artisan optimize:clear && php artisan up
```
