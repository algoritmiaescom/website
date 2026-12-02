# División Intensiva

El ranking unificado se sirve desde `index.php`. El panel privado está en `admin.php`. Requiere PHP 8.1 con sesiones, PDO MySQL y cURL, y MariaDB. En el servidor del IPN, el PHP de consola es `/usr/local/lsws/lsphp81/bin/php`.

## Configuración de despliegue

1. Guarda un respaldo de los archivos publicados y la base. Configura primero un entorno de prueba.
2. Copia `app/config.example.php` al archivo privado `/home/algoritmia.escom.ipn.mx/.divisionintensiva/config.php` con permisos `0600`. Usa el usuario de la base exclusiva del proyecto. Introduce la contraseña directamente en el servidor mediante un editor. Para pruebas locales es posible proporcionar otra ruta absoluta con la variable `DIVISION_CONFIG`.
3. Desde el directorio del proyecto ejecuta `/usr/local/lsws/lsphp81/bin/php bin/migrate.php`. La primera ejecución crea las tablas e importa los datos históricos. Las siguientes conservan las ediciones hechas en el panel.
4. Crea la cuenta principal desde una sesión SSH interactiva con `/usr/local/lsws/lsphp81/bin/php bin/admin-account.php create TU_USUARIO`. El comando pide la contraseña sin mostrarla. Para recuperar el acceso, usa `reset` con el mismo usuario. Las demás cuentas se crean por invitación en **Accesos** y requieren aprobación.
5. Ejecuta `/usr/local/lsws/lsphp81/bin/php bin/sync.php`. Verifica los resultados de las dos temporadas, el panel y que las rutas `app/` y `bin/` estén bloqueadas por el servidor web. Las URLs históricas redirigen al ranking unificado. Los HTML históricos siguen disponibles como respaldo explícito.
6. Copia `bin/run-sync.sh` a `/home/algoritmia.escom.ipn.mx/.divisionintensiva/run-sync.sh` y dale permisos `0700`. En CyberPanel, la tarea del sitio quedó programada con `45 * * * *` y ejecuta este comando:

   ```bash
   /home/algoritmia.escom.ipn.mx/.divisionintensiva/run-sync.sh
   ```

   El proceso evita sincronizaciones simultáneas. Las horas de inicio y fin, junto con posibles errores, quedan en `/home/algoritmia.escom.ipn.mx/.divisionintensiva/sync.log`.

## Regla de 30 días

Las temporadas importadas y las nuevas comienzan con la regla desactivada. En el panel, **Simular sanciones** usa la vigencia y el cierre del formulario y muestra las nuevas sanciones previstas y cuántos participantes requieren datos adicionales. Al cambiar la vigencia o el cierre con la regla activa, revisa la simulación antes de guardar. Una vigencia vacía deja suspendidas las nuevas sanciones. El proceso programado registra el primer plazo incumplido aunque no haya una ronda en esa fecha. El límite parte del ingreso y suma 30 días por cada ronda Ranked válida en vivo, más 30 días iniciales, con la vigencia como fecha mínima. El primer envío en vivo de cada ronda cuenta si ocurrió antes del límite o exactamente a esa hora. Quitar la vigencia suspende nuevas sanciones y conserva las ya registradas.

## División en rondas dobles

La sincronización consulta el historial de rating de Codeforces para los participantes que
todavía no tienen una división asignada en una ronda que ya inició. Toma como corte el
primero de los dos inicios oficiales y guarda en MariaDB la división y el máximo histórico
observado hasta ese instante. Si falta el historial, la celda queda pendiente hasta la
siguiente sincronización. Para completar solo las divisiones históricas se puede ejecutar
`bin/sync.php --divisions-only` con el PHP de consola del sitio.
