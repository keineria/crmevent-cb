=== EVR CRM Bridge ===
Contributors: evr
Tags: woocommerce, crm, api, inscripciones
Requires at least: 6.0
Tested up to: 6.9
Requires PHP: 7.4
Stable tag: 1.4.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Conecta EVR Event Registration con el CRM 360 mediante una API REST protegida con clave.

== Description ==

Complemento para sitios que usan WooCommerce y el plugin EVR Event Registration. Expone una API REST protegida con clave para que el CRM 360 descargue las actividades, los pedidos, los participantes y sus inscripciones.

* Las rutas de lectura no modifican nada (compatible con HPOS).
* Cuando un pedido pasa a la papelera, se restaura o se borra, el CRM se entera en la siguiente sincronización.
* Las rutas de escritura usan los servicios de EVR (cupos, transacciones e historial), firmadas por el usuario elegido en Ajustes › CRM 360. Sin ese usuario, el CRM solo puede leer.
* Todas las rutas requieren la clave de API.

Rutas disponibles (prefijo `/wp-json/evr-crm/v1`):

* `GET /ping` — comprueba la conexión.
* `GET /activities` — lista de actividades, incluidas las archivadas.
* `GET /orders` — pedidos con participantes y actividades, paginados por cursor (`after_updated`, `after_order`, `created_after`, `limit`). La lista `deleted` trae los pedidos que se borraron en WooCommerce.
* `POST /orders/lookup` — estado actual de hasta 100 pedidos (`{"ids": [...]}`); `missing` trae los que ya no existen.
* `POST /participants/{id}` — nombre, correo, WhatsApp, camiseta, alimentación, alergias y entidad.
* `POST /assignments/{id}/replace` y `/cancel` — cambiar o retirar una actividad, como "Editar" en Inscritos.
* `GET /desk/activities`, `POST /desk/preview` y `/desk/register` — un registro nuevo, como "Nuevo Registro".

La clave se envía en la cabecera `Authorization: Bearer <clave>` o en `X-CRM-Key: <clave>` (algunos servidores Apache o LiteSpeed eliminan la cabecera Authorization).

== Installation ==

1. En WordPress, ve a Plugins › Añadir nuevo › Subir plugin y selecciona el archivo `evr-crm-bridge.zip`.
2. Pulsa "Instalar ahora" y luego "Activar". Al activarlo se genera automáticamente una clave de API.
3. Ve a Ajustes › CRM 360.
4. Copia la "URL de la API" y la "Clave de API".
5. En el CRM, abre Configuración › Plugin de inscripciones, pega la URL y la clave, y guarda.

== Frequently Asked Questions ==

= ¿Qué pasa si regenero la clave? =

La clave anterior deja de funcionar de inmediato. Pega la nueva clave en el CRM para que siga sincronizando.

= El CRM responde "no autorizado" aunque la clave es correcta =

Es probable que el servidor elimine la cabecera Authorization. El CRM puede enviar la clave en la cabecera `X-CRM-Key`.

== Changelog ==

= 1.4.0 =
* "Agregar actividades" desde el check-in del CRM vuelve a funcionar con EVR 0.2.83 o superior: la mesa confirma en el CRM que la persona autorizó el tratamiento de sus datos y el puente se lo pasa al plugin.

= 1.3.0 =
* `/orders` y `/orders/lookup` traen los datos para la contabilidad del CRM: pasarela de pago y su título, ID de la transacción y otras referencias del pago (Wompi, PayU…), dirección y código postal de facturación, campos extra del checkout (documento, NIT…), reembolsos e impuestos. Nunca se envían claves, tokens ni datos de tarjetas.

= 1.2.0 =
* Los pedidos que se mandan a la papelera, se restauran o se borran en WooCommerce llegan al CRM.
* Ruta `POST /orders/lookup` para que el CRM revise los pedidos que ya tiene.

= 1.1.0 =
* Rutas de escritura para la mesa de registro del CRM y elección del usuario que firma los cambios.
* El nombre de la regla de descuento de cada actividad viaja en `/orders`.

= 1.0.0 =
* Versión inicial: rutas /ping, /activities y /orders, página Ajustes › CRM 360.
