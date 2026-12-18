# Despliegue en Namecheap / cPanel

Destino exclusivo: `erp.mobacreativa.com`. La aplicación ya funciona con HTTPS y acceso privado.

Instalación actual: el repositorio está clonado con cPanel > Git Version Control en `/home/mobaewow/moba-erp`, que es también la carpeta de la web (DocumentRoot del subdominio: `/home/mobaewow/moba-erp/public`). `.git`, `tests` y `.github` quedan fuera de `public/` y no son accesibles desde la web. `config/local.php`, `config/invoice-reader.php`, `storage/` y `public/vendor/` están en `.gitignore`, así que las actualizaciones no los tocan. No editar en el servidor archivos versionados: si hay cambios locales, cPanel no podrá actualizar.

No cambiar la raíz de mobacreativa.com, sus DNS, correo ni configuración PHP global. No leer ni publicar credenciales. Las credenciales y los datos reales nunca se añaden al repositorio.

## Actualizaciones

1. Los cambios entran en `main` solo mediante pull request con la CI en verde.
2. Si el pull request incluye migraciones (`database/0XX_*.sql`), antes de fusionarlo exportar la base `mobaewow_erp` con phpMyAdmin e importar las migraciones nuevas en orden. Deben ser aditivas e idempotentes. No volver a importar `schema.sql` sobre una base existente.
3. Al fusionar, el workflow `Deploy` (`.github/workflows/deploy.yml`) se ejecuta cuando la CI de `main` pasa: pide a cPanel Update from Remote, que en esta instalación ya actualiza la web, y comprueba que responde. También se puede lanzar a mano desde Actions > Deploy > Run workflow, o hacer Update from Remote en cPanel > Git Version Control > Manage > Pull or Deploy.
4. Comprobar login, clientes existentes, `/?view=erp`, catálogo, cálculo, guardado y PDF. Las pruebas destructivas se ejecutan solo en CI con datos ficticios.
5. Para volver a una versión anterior, revertir el pull request en GitHub y dejar que se despliegue. Las migraciones aditivas permiten volver al código anterior sin borrar datos nuevos.

## Configuración del despliegue automático

1. En cPanel > Manage API Tokens, crear un token llamado `github-deploy`, sin caducidad o con una fecha anotada para renovarlo. El token da acceso completo a la cuenta de cPanel: no compartirlo ni pegarlo en el chat.
2. En GitHub > Settings > Environments, crear el entorno `production` y, en Deployment branches, limitarlo a `main`.
3. En ese entorno, añadir los secretos `CPANEL_HOST` (servidor de cPanel, sin `https://` ni puerto), `CPANEL_USER` (usuario de cPanel) y `CPANEL_TOKEN` (el token), y la variable `CPANEL_REPO_ROOT` con la ruta que muestra cPanel > Git Version Control (`/home/mobaewow/moba-erp`).
4. Lanzar Actions > Deploy > Run workflow y comprobar que termina en verde.

Si falla con un error de conexión al puerto 2083, el hosting puede estar bloqueando las IP de GitHub. En ese caso, consultar con soporte de Namecheap o actualizar a mano desde cPanel.

## Instalación desde cero

Solo para una instalación nueva en otra cuenta.

1. En cPanel > Git Version Control, clonar `https://github.com/mobacreativa/moba-erp`. Si se clona en la carpeta de la web (por ejemplo `moba-erp`), basta con Update from Remote. Si se clona en una carpeta separada (por ejemplo `repositories/moba-erp`), Deploy HEAD Commit usa `.cpanel.yml` para copiar a `~/moba-erp` solo `app`, `bin`, `database`, `public`, `config/local.example.php` y `.htaccess`; ese despliegue copia y sobrescribe, pero no borra archivos eliminados.
2. En Domains crear `erp.mobacreativa.com` con raíz `moba-erp/public`, sin compartir la raíz de la web principal. Mantener los registros DNS de la web y del correo.
3. Activar el certificado SSL del subdominio. La aplicación exige HTTPS en producción.
4. Seleccionar PHP 8.3 o posterior con PDO MySQL. Desactivar `display_errors` y mantener logs fuera de la raíz pública.
5. Crear base de datos y usuario dedicado con acceso solo a esa base. Importar `database/schema.sql` una sola vez en la base vacía y después las migraciones `database/0XX_*.sql` en orden.
6. Copiar `config/local.example.php` a `config/local.php` y completarlo. Mantener `secure_cookie` en `true` y permisos 600 si el hosting lo admite.
7. Generar el hash de administrador con `php bin/password.php` desde Terminal de cPanel. Introducir la contraseña allí, no en GitHub ni en el chat.
8. Verificar HTTPS, login incorrecto/correcto, cierre de sesión, alta y edición de un cliente de prueba, y que `/config/local.php`, `/database/schema.sql` y `/.git/config` no son accesibles.
9. Configurar y comprobar restauración de copias de seguridad antes de introducir datos reales.

## Pedidos de Shopify

Cada pedido nuevo de la tienda (evento «Creación de pedido») crea una orden de trabajo con Fuente «Web (Shopify)»: productos con variante y SKU, cantidades, personalizaciones, nota del cliente y dirección de envío, sin precios. El cliente se vincula por email o se crea en Clientes. Un mismo pedido nunca crea dos órdenes. Los cambios o cancelaciones posteriores en Shopify no se sincronizan: se gestionan en la orden.

1. En el ERP, Configuración general > Usuarios: elegir o crear el usuario que recibirá los pedidos (rol Producción o Administrador, activo). El administrador principal de `config/local.php` no puede ser responsable de órdenes.
2. En Shopify, Configuración > Notificaciones > Webhooks > Crear webhook: evento «Creación de pedido», formato JSON, URL `https://erp.mobacreativa.com/?webhook=shopify` y la versión de API más reciente. Copiar la clave con la que Shopify firma los webhooks (aparece en esa misma página).
3. En cPanel > Administrador de archivos, editar `moba-erp/config/local.php` y añadir antes del `];` final, sin compartir la clave en GitHub ni en el chat:

   ```php
   'shopify' => [
       'webhook_secret' => 'CLAVE_DE_FIRMA_DE_SHOPIFY',
       'assignee_username' => 'usuario_del_paso_1',
       'shop_domain' => '',
   ],
   ```

4. En Shopify, pulsar «Enviar notificación de prueba» junto al webhook. Debe aparecer en Flujo de trabajo una orden «Shopify #…» de prueba; después eliminarla con «Eliminar orden».

Si la clave no coincide, el ERP rechaza el aviso (401). Si falta la configuración o el usuario no es válido, responde con error y Shopify reintenta el envío durante unas horas; el motivo queda en el log de errores de PHP.

## Pedidos de Pedidos Pitos

Cada pedido confirmado en la web Pedidos Pitos (Railway) crea al momento una orden de trabajo con Fuente «Web (Pedidos Pitos)»: productos con referencia, cantidades, observaciones, datos del cliente y dirección de envío, sin precios. El número de pedido es el de la web (p. ej. `2026-00123`). El cliente se vincula por CIF/NIF o email, o se crea en Clientes. Un mismo pedido nunca crea dos órdenes. Las anulaciones posteriores en la web no se sincronizan: se gestionan en la orden.

La web envía el pedido a `https://erp.mobacreativa.com/?webhook=pedidos`, firmado con HMAC-SHA256 y marca de tiempo (cabeceras `X-Moba-Timestamp` y `X-Moba-Signature`; se rechazan avisos de más de 15 minutos). Si el ERP no responde, el pedido se guarda igualmente en la web, que lo marca como «ERP: error» y permite reenviarlo desde el detalle del pedido.

1. En el ERP, Configuración general > Usuarios: elegir o crear el usuario que recibirá los pedidos (rol Producción o Administrador, activo).
2. Generar una clave aleatoria en la Terminal de cPanel con `openssl rand -hex 32`.
3. En cPanel > Administrador de archivos, editar `moba-erp/config/local.php` y añadir antes del `];` final, sin compartir la clave en GitHub ni en el chat:

   ```php
   'pedidos' => [
       'webhook_secret' => 'LA_CLAVE_GENERADA',
       'assignee_username' => 'usuario_del_paso_1',
   ],
   ```

4. En Railway, en el servicio web de Pedidos Pitos > Variables, añadir `ERP_WEBHOOK_URL=https://erp.mobacreativa.com/?webhook=pedidos` y `ERP_WEBHOOK_SECRET` con la misma clave. Railway vuelve a desplegar la web.
5. Hacer un pedido de prueba en la web: debe aparecer en Flujo de trabajo una orden «Pedidos Pitos …»; después anular el pedido en la web y eliminar la orden con «Eliminar orden».

Si la clave no coincide o el reloj de un servidor va muy desfasado, el ERP rechaza el aviso (401). Si falta la configuración o el usuario no es válido, responde con error y el motivo queda en el log de errores de PHP.

## Avisos por correo

Cuando alguien asigna (o reasigna) desde el ERP una orden de trabajo o una tarea general a otro usuario, este recibe un correo desde `noreply@mobacreativa.com` con el título, la fecha de entrega estimada, los productos (sin precios ni datos del cliente) y el enlace al ERP. No se envía si uno se asigna algo a sí mismo ni para las órdenes que crea Shopify. Si el envío falla, la orden o tarea se guarda igualmente y el motivo queda en el log de PHP.

1. Antes de usarlo, exportar la base de datos con phpMyAdmin e importar `database/004_user_email.sql` (añade la columna `email` a los usuarios; se puede importar más de una vez). Hasta entonces el ERP funciona igual, pero no deja guardar correos.
2. En Configuración general > Usuarios, añadir el correo electrónico de cada usuario.
3. Opcional, en `config/local.php`: `'admin_email' => 'correo@mobacreativa.com',` para que el administrador principal también reciba avisos de tareas; y `'mail' => ['enabled' => false],` para desactivar todos los envíos.

Los correos salen con `mail()` del hosting, que firma con el SPF y DKIM del dominio en cPanel. Si alguno llega a spam, revisar en cPanel > Email Deliverability que mobacreativa.com aparece como válido.

## Sincronización con Roly

Una tarea programada de cPanel ejecuta cada día `tools/roly_sync.php` en el servidor: inicia sesión en la API de Roly (`clientsws.gorfactory.es:2096`, puerto abierto por Namecheap para esta cuenta), descarga catálogo y tarifa de Roly y Stamina y el stock del almacén de Murcia (2010), y lo envía al ERP en bloques firmados (`/?webhook=roly`, HMAC con marca de tiempo). El script nunca imprime precios, artículos ni credenciales, solo totales, y no permite dos ejecuciones a la vez.

- Un producto por modelo, con proveedor «Roly (Gorfactory)», marca Roly o Stamina, colores, tallas e imagen. Si ya existía un producto con la misma referencia, se enlaza.
- La sincronización solo gestiona coste, colores, tallas, imagen, marca, proveedor y si está activo. Nombre, márgenes, PVP, técnicas y notas son del usuario.
- Coste del producto: el precio más habitual entre sus variantes. En los presupuestos con reparto por color y talla se usa el precio exacto de cada variante (salvo coste manual).
- Precio, stock, próxima entrada e imagen de cada variante se guardan en `supplier_items`, sin crear versiones.
- Las imágenes se muestran directamente desde `static.gorfactory.es` (permitido en la CSP); no ocupan espacio en el hosting.
- Los modelos que desaparecen de Roly se desactivan solo si la sincronización llegó completa; si vuelven, se reactivan. Un producto desactivado a mano no se reactiva.
- Estado: Configuración general > Sincronización Roly.

Puesta en marcha:

1. Exportar la base de datos e importar `database/005_supplier_items.sql` con phpMyAdmin (se puede importar más de una vez).
2. Generar una clave aleatoria en la Terminal de cPanel con `openssl rand -hex 32`.
3. Añadir a `config/local.php`, dentro del array:

   ```php
   'roly' => [
       'username' => 'USUARIO_EXTRANET_ROLY',
       'password' => 'CONTRASEÑA_EXTRANET_ROLY',
       'sync_secret' => 'LA_CLAVE_GENERADA',
   ],
   ```

4. Probar en la Terminal de cPanel: `cd ~/moba-erp && php tools/roly_sync.php`. Debe terminar con «Sincronización completada.» La primera vez puede tardar varios minutos.
5. En cPanel > Cron Jobs, añadir una tarea diaria (por ejemplo a las 05:23):
   `cd ~/moba-erp && php tools/roly_sync.php >> ~/roly-sync.log 2>&1`
   (si `php` no es PHP 8.3 en la tarea programada, usar la ruta que indique cPanel, p. ej. `/usr/local/bin/php`).

El registro `~/roly-sync.log` queda fuera de la web y solo contiene totales y errores.

## Sincronización con JHK

`tools/jhk_sync.php` usa la API JSON de JHK (`www.jhktshirt.com/app/es/api/<token>/…`, puerto 443): recorre las categorías (unos 230 modelos), descarga de cada modelo tallas, colores, tu precio, stock del almacén de Madrid (5) y unidades en camino, y lo guarda directamente en la base de datos del ERP (se ejecuta en el propio servidor, sin webhook). Mismas reglas que Roly: un producto por modelo con proveedor «JHK», enlace con productos existentes por referencia, solo gestiona coste, colores, tallas, imagen y activo, coste exacto por color y talla en presupuestos, y retirada solo si la ejecución fue completa. Si algún modelo falla al descargarse, se actualiza el resto y no se retira nada. Los modelos sin variantes en el almacén no se importan.

Puesta en marcha:

1. Si aún no está, importar `database/005_supplier_items.sql`.
2. En el área de cliente de JHK, «Api token»: pulsar «Update token» para generar uno nuevo y copiarlo.
3. Añadir a `config/local.php`, dentro del array: `'jhk' => ['token' => 'EL_TOKEN'],`.
4. Probar en la Terminal de cPanel: `cd ~/moba-erp && php tools/jhk_sync.php` (la primera vez unos 8 minutos: incluye las miniaturas).
5. Tarea de cPanel diaria (por ejemplo a las 05:41): `cd ~/moba-erp && php tools/jhk_sync.php >> ~/jhk-sync.log 2>&1`.

## Miniaturas de proveedor

Las fotos de los proveedores pesan cientos de KB. El ERP las muestra mediante `/?thumb=1&w=96|400&u=…` (solo con sesión iniciada y solo para los orígenes de `SupplierSync::SUPPLIERS`), que genera con GD una miniatura JPEG y la guarda en `storage/thumbs` (fuera de la web). Las sincronizaciones preparan las que falten de cada modelo. Si GD no está disponible, se redirige a la imagen original.

## Punto de venta (POS)

Menú «POS»: venta rápida con botones (imagen, nombre y precio), cantidades, cobro con tarjeta o efectivo (importe entregado y cambio) y ticket térmico (factura simplificada numerada T<año>-00001, con IVA desglosado). Los productos del POS son propios (no los del catálogo) y no llevan stock. Pueden vender administración y comercial; solo administración configura productos y ticket. El precio y el total los calcula siempre el servidor.

1. Exportar la base de datos e importar `database/006_pos.sql` (se puede importar más de una vez).
2. Completar Configuración general > Datos de empresa (nombre, NIF, dirección y teléfono): es la cabecera del ticket.
3. POS > Productos y ticket: añadir los productos (precio con IVA incluido, tipo de IVA, orden e imagen) y elegir el ancho del papel (80 o 58 mm) y el pie del ticket. «Imprimir ticket de prueba» para comprobar la impresora.
4. En el diálogo de impresión del navegador, la primera vez: elegir la impresora de tickets, márgenes «Ninguno» y desactivar «Encabezados y pies de página». Para imprimir sin diálogo en un equipo dedicado, abrir Chrome con `--kiosk-printing` (usa la impresora predeterminada).

Las imágenes de los productos del POS se guardan reducidas en `storage/pos-images` (fuera de la web): incluir `storage/` en las copias de seguridad.
