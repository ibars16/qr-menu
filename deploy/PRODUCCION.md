# Montar producción: lista de pasos

Lo que queda por hacer el día de poner la app en el servidor. En orden: cada
paso cuenta con que los anteriores ya están hechos.

## 1. Imagen de producción

- Partir de `php:8.4-fpm` (no de `php:8.4-cli`, que es solo para desarrollo).
- Instalar las extensiones `pdo_pgsql`, **`intl`** (hoy no está en el
  `Dockerfile`) y `opcache`.
- Instalar `ffmpeg` (recortar los vídeos de los platos) y `poppler-utils`
  (cartas en PDF).
- `composer install --no-dev --optimize-autoloader`.
- Fijar la versión de composer (hoy el `Dockerfile` usa `composer:latest`).

## 2. Límites de subida

- Copiar `docker/php/uploads.ini` (64 MB por fichero, 66 MB por petición) y
  `docker/php/memory.ini` a la imagen.
- En nginx: `client_max_body_size 66m;`. Si no, nginx corta los vídeos antes
  de que lleguen a PHP.

### Caché del navegador y gzip para los estáticos

nginx sirve estos ficheros sin pasar por PHP, así que la caché se pone aquí,
no en la app. Pueden ser `immutable` (un año) porque su contenido nunca
cambia con el mismo nombre:

- `/assets/`: `asset-map:compile` pone un hash en cada nombre.
- `/vendor/`: cada librería va en una carpeta con su versión.
- `/fonts/*.woff2`: llevan un hash en el nombre.
- `/uploads/products/`, `/uploads/heroes/`, `/uploads/logos/`: cada subida
  (y "Volver a la original") recibe un nombre aleatorio nuevo; nunca se
  reescribe un fichero con el mismo nombre.

Los `/fonts/*.css` no llevan versión en el nombre: solo 1 día.
`/uploads/menu-imports/` son las fotos de cartas importadas, que no ve el
cliente: sin caché pública.

```nginx
gzip on;
gzip_comp_level 5;
gzip_min_length 1024;
gzip_types text/css application/javascript text/javascript application/json image/svg+xml;

location ~ ^/(assets|vendor)/ {
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
}

location ~ ^/fonts/.+\.woff2$ {
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
}

location ~ ^/fonts/.+\.css$ {
    add_header Cache-Control "public, max-age=86400";
    try_files $uri =404;
}

location ~ ^/uploads/(products|heroes|logos)/ {
    add_header Cache-Control "public, max-age=31536000, immutable";
    try_files $uri =404;
}

location ^~ /uploads/menu-imports/ {
    add_header Cache-Control "private, no-store";
    try_files $uri =404;
}
```

Comprobar tras desplegar: `curl -sI https://omnimenu.app/vendor/tabler-icons/3.31.0/tabler-icons.min.css`
debe traer `Cache-Control: public, max-age=31536000, immutable`, y con
`-H 'Accept-Encoding: gzip'`, `Content-Encoding: gzip`. Ojo: un `add_header`
dentro de un `location` anula los `add_header` del nivel `server` (p. ej.
cabeceras de seguridad): si hay alguno, repetirlo en estos bloques.

## 3. Volúmenes que no se pueden perder

- `public/uploads` (fotos, logos, vídeos).
- `var/ai_photo_originals`: la foto del dueño guardada aparte mientras el
  plato lleva su versión "Mejorar con IA". "Volver a la original" solo
  mira si el fichero existe (no hay columna en la BD): si esta carpeta no
  es un volumen, cada despliegue borra todos los originales sin avisar.
  Debe poder escribirla el usuario de php-fpm. Mejor en el mismo volumen
  (o disco) que `public/uploads`: las fotos se mueven entre las dos con
  `rename()`, que entre discos distintos pasa a ser copiar y borrar.
  `var/ai_photo_drafts` no hace falta: son borradores de un día.
- Los datos de Postgres.
- `var/log`.
- Las sesiones, si se guardan en disco (paso 6).

## 4. Configuración y secretos

- `APP_ENV=prod` y un `APP_SECRET` nuevo, que no sea el de desarrollo.
- Todas las variables de `.env.example` con sus valores de producción.
- `DEFAULT_URI=https://omnimenu.app`: la URL pública, con https y sin barra
  final. Es la dirección de los enlaces de los emails
  que salen del cron (`app:billing:send-notices`). Si está vacía o es
  localhost, ese comando no envía nada y lo apunta en `cron.log`.
- `MAILER_FROM_EMAIL=no-reply@omnimenu.app`, la misma cuenta con la que entra
  `MAILER_DSN`. El dominio `omnimenu.app` necesita SPF, DKIM y DMARC en el
  proveedor de correo, o los emails acaban en spam.
- `composer dump-env prod`, que genera `.env.local.php`. Así la importación
  de cartas en segundo plano lee la misma configuración que la web, aunque
  php-fpm borre las variables de entorno (`clear_env=yes`).

## 5. Proxies de confianza

Ya está en `config/packages/framework.yaml`; solo hay que dar valor a dos
variables (vacías en dev y test, donde no cambian nada):

- `TRUSTED_HOSTS` (siempre): expresiones regulares de los dominios válidos,
  separadas por comas. Ejemplo: `TRUSTED_HOSTS='^(www\.)?omnimenu\.app$'`.
  Una petición con otro `Host` recibe un 400.
- `TRUSTED_PROXIES`: depende de cómo llegue la petición a PHP.
  - **nginx → php-fpm por `fastcgi_pass`** (lo previsto en la sección 1), sin
    nada delante de nginx: PHP ya recibe la IP real en `REMOTE_ADDR` y el
    https en `HTTPS`, siempre que el bloque `location` incluya
    `include fastcgi_params;` (o `fastcgi.conf`). `TRUSTED_PROXIES` se queda
    **vacía**.
  - **nginx → `proxy_pass`** a un PHP que escucha por HTTP (FrankenPHP, otro
    contenedor): `TRUSTED_PROXIES=127.0.0.1` si están en la misma máquina, o
    `TRUSTED_PROXIES=PRIVATE_SUBNETS` si nginx va en otro contenedor de la
    misma red Docker. nginx tiene que mandar las cabeceras que la app lee:

    ```nginx
    proxy_set_header Host              $host;
    proxy_set_header X-Forwarded-For   $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_set_header X-Forwarded-Host  $host;
    proxy_set_header X-Forwarded-Port  $server_port;
    ```

  - **Cloudflare o un balanceador delante de nginx**: sus rangos de IP en
    `TRUSTED_PROXIES` (separados por comas, junto con los de arriba si
    aplican), y que nginx reenvíe sus `X-Forwarded-*`.
  - Nunca `0.0.0.0/0` ni `REMOTE_ADDR` si PHP se puede alcanzar sin pasar por
    nginx: cualquiera podría inventarse su IP.
- Por qué importa: si PHP ve la IP del proxy en vez de la del visitante,
  **todos los límites por IP se vuelven uno solo para toda la plataforma**
  (3 altas por hora en total, 20 mensajes por minuto al camarero para todos
  los clientes de un restaurante, recuperar contraseña, pantalla de carga de
  traducciones). Y si cree que va por http, no manda HSTS, la cookie de sesión
  sale sin `Secure` y se rompen las URLs de Stripe y de los emails.
- Comprobación tras desplegar: el log de una petición debe mostrar la IP real
  del visitante, no la de nginx ni la del balanceador.
- Esto solo arregla las URLs de las peticiones web. Las del cron no tienen
  petición y salen de `DEFAULT_URI` (sección 4).

## 6. Sesiones fuera de /tmp

- Hoy las sesiones van al sitio por defecto de PHP (`/tmp` del contenedor):
  cada despliegue cerraría la sesión de todo el mundo.
- Guardarlas en Postgres (`PdoSessionHandler`) o en un volumen.

## 7. Logs

- Los warnings de la IA (camarero, importar carta) ya salen en producción por
  `php://stderr` con el handler `ai_warnings` de `config/packages/monolog.yaml`.
  Comprobar que se recogen (docker logs o lo que use el servidor).
- La importación de cartas en segundo plano (la lanza la web, no el cron)
  escribe su salida y sus errores, incluidos los fatales de PHP y "sin
  memoria", en `var/log/menu-import.log` (`%kernel.logs_dir%`). `var/log`
  es un volumen (sección 3) y tiene que poder escribirlo el usuario de
  php-fpm: si no, la importación funciona igual pero sin log, con un
  warning.
- logrotate para `/var/log/qrmenu/cron.log` y para `var/log/*.log` (la ruta
  del volumen en el servidor). Sin `copytruncate`: cada importación y cada
  cron vuelven a abrir el fichero.

  ```
  /var/log/qrmenu/cron.log /RUTA/DEL/VOLUMEN/var/log/*.log {
      daily
      rotate 14
      maxsize 50M
      compress
      delaycompress
      missingok
      notifempty
  }
  ```

## 8. En cada despliegue

```sh
php bin/console doctrine:migrations:migrate --no-interaction --env=prod
php bin/console asset-map:compile --env=prod
php bin/console cache:clear --env=prod
php bin/console cache:warmup --env=prod
```

## 9. Comprobaciones de una sola vez, tras el primer despliegue

- **Datos de referencia, antes de abrir la app:** las migraciones solo crean
  tablas, así que una BD nueva no tiene alérgenos ni biblioteca global de
  ingredientes. Tras la primera `doctrine:migrations:migrate`:

  ```sh
  deploy/load-reference-data.sh "$DATABASE_URL"
  ```

  Carga `deploy/reference-data.sql.gz` (14 alérgenos con sus traducciones y el
  esquema UE; 4.703 ingredientes globales con 7.776 traducciones y 1.681
  alérgenos), en una sola transacción, y comprueba los recuentos. Necesita
  `psql` y `gzip` donde se ejecute (si solo el contenedor de Postgres tiene
  `psql`, copiar allí los dos ficheros). Se niega si alguna de las tablas ya
  tiene filas: es de un solo uso. No lleva datos de restaurantes ni
  personales.
- `php bin/console app:stripe:check-prices`: los precios de Stripe frente a
  los de la app.
- `php bin/console app:tags:resync-preset-translations`

## 10. Tareas programadas

- Instalar `deploy/crontab` (revendedores a las 04:00, tipos de cambio a las
  05:30, hora de Madrid). La traducción de ingredientes va **comentada**: está
  pausada. `cache:pool:prune` (04:45) borra cada día las entradas caducadas
  de la caché en disco: sin él, `var/cache/prod/pools` solo crece.
- Al día siguiente, revisar `/var/log/qrmenu/cron.log`.

### Purga diaria

`app:maintenance:purge --force` (04:15) borra lo que solo crece:

| Qué | A partir de |
|---|---|
| Importaciones de carta terminadas o muertas (filas, páginas y su carpeta en `public/uploads/menu-imports`) | 30 días |
| Visitas a platos (`product_view`) | 13 meses |
| Registros del camarero (`smart_waiter_exchange_log`) | 13 meses |
| Meses del uso de IA de traducción (`translation_ai_usage`) | 13 meses |
| Borradores de fotos IA (`var/ai_photo_drafts`) | 2 días |

Nunca borra una importación pendiente de revisar ni una cuyas fotos IA se
pueden continuar; los platos que creó se quedan. Nunca toca
`var/ai_photo_originals`, las fotos de los platos ni nada de cobros. Las
carpetas de `menu-imports` sin fila solo se listan. Sin `--force` solo
cuenta (filas, ficheros y MB por apartado): úsalo a mano para ver qué haría.

## 11. Copias de seguridad

- `pg_dump` diario y copia de `public/uploads` y `var/ai_photo_originals`
  (las dos carpetas a la vez), todo fuera del servidor. Restaurar las fotos
  sin los originales solo pierde "Volver a la original".
- Probar a restaurar una copia al menos una vez.

## 12. Prueba final sin navegador

- Con una cuenta de prueba, subir una carta por `curl` y comprobar que pasa de
  "subida" a terminada (que la importación en segundo plano arranca con
  php-fpm).

---

## Antes de publicar

- **Stripe en España:** crear los 6 precios con "IVA incluido"
  (`tax_behavior` = `inclusive`) y poner sus IDs en las variables
  `STRIPE_PRICE_*`.
- **Stripe:** activar el email de "pago fallido" al cliente.
- **Legal:** rellenar `config/legal.yaml` (empresa, datos fiscales…).
- **IA:** pasar Gemini y Groq a claves **de pago** (las gratuitas tienen cupo
  diario).
- **Crontab:** instalarlo y revisar `cron.log` al día siguiente.
