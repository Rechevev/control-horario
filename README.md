# Control horario · PHP 8 + MySQL

Control de tiempos por **cliente** y **proyecto** con temporizador, construido sobre la plantilla base (login, roles admin/usuario y control de propiedad de los datos).

> **Regla de permisos:** cada fichaje pertenece a un usuario (`usuario_id`). Un usuario solo ve y modifica lo suyo, el admin todo, y se valida en el servidor en cada operación. Clientes y proyectos son un catálogo **compartido**; la única cifra común es el **total de horas de un proyecto**, que suma las de todos.

## 1. Qué hace

| Pantalla | Para qué |
|---|---|
| **Temporizador** (`temporizador.php`) | Buscador de cliente que filtra al escribir (también por NIF, sin importar tildes) y muestra los recientes al entrar; proyecto opcional con su **total de horas** (todos los usuarios); coste/hora; trabajo realizado; check de facturado; reloj HH:MM:SS; botones Iniciar / Detener; lista de **temporizadores activos** y del trabajo de hoy. Autoguardado del formulario mientras corre. |
| **Fichajes** (`fichajes.php`) | Listado con filtros (fechas, facturado, facturable o garantía, destino —parte, bono, tarifa plana o sin parte— y texto), totales de horas e importe, pendiente de facturar, marcar facturado uno a uno o en lote, **descargar la tabla** filtrada para Excel (CSV) y exportar un día a **Outlook (.ics)**. |
| **Añadir / editar fichaje** (`fichaje_form.php`) | Para corregir horas o registrar un trabajo que no se cronometró. |
| **Cerrar intervención** (`fichaje_cierre.php`) | Al detener el temporizador: confirma el tipo (facturable, garantía, tarifa plana o bono) y, si no quedan horas de bono, pregunta si se crea uno nuevo. Ver [Tipos, bonos y albaranes](#tipos-de-intervención-bonos-y-albaranes). |
| **Bonos** (`bonos.php`), **Tarifas planas** (`tarifas_planas.php`), **Albaranes** (`albaranes.php`) | Saldo y partes de cada bono, partes del mes de cada tarifa plana y albaranes para imprimir. |
| **Clientes** (`clientes.php`) | Catálogo con búsqueda y horas por cliente (las tuyas; el admin, las de todos). Cualquiera puede crear clientes; editar, desactivar y gestionar proyectos es del admin. |
| **Importar clientes** (`clientes_importar.php`, admin) | Desde **Excel (.xlsx)** o **CSV**: detecta encabezados, separador y codificación, vista previa, elegir columnas y qué hacer con los duplicados (por NIF o nombre). |
| **AnyDesk** (opcional, macOS) | Al empezar una conexión, el temporizador arranca solo y el navegador se abre para elegir el cliente. Ver [AnyDesk](#anydesk). |
| **Inicio** | Horas de hoy, semana y mes, pendiente de facturar, clientes del mes y, para el admin, horas del equipo esta semana. |

## 2. Estructura de archivos

```
control-horario/
├── config/config.example.php   ← cópialo como config.php (no se sube a git)
├── includes/
│   ├── bootstrap.php, db.php, csrf.php, auth.php, ownership.php, helpers.php   ← plantilla
│   ├── horario.php             ← funciones del control horario (duraciones, catálogo, totales, filtros)
│   ├── bonos.php               ← tipos de intervención, reparto en bonos y albaranes
│   ├── filemaker.php           ← conexión con FileMaker (Data API)
│   ├── filemaker_bonos.php     ← bonos y tarifas planas leídos de FileMaker
│   ├── filemaker_clientes.php  ← buscar y sincronizar los clientes de FileMaker
│   ├── filemaker_escritura.php ← líneas, bonos y albaranes que la app escribe allí
│   ├── importar.php            ← lectura de CSV y XLSX sin librerías
│   ├── anydesk.php             ← conexiones de AnyDesk en la web (pendientes, cliente habitual)
│   └── anydesk_registro.php    ← interpreta el registro anydesk.trace
├── public/                     ← RAÍZ WEB
│   ├── index.php               ← panel
│   ├── temporizador.php        ← pantalla principal
│   ├── fichaje_accion.php      ← iniciar / guardar / detener / continuar / facturado (POST)
│   ├── fichajes.php, fichaje_form.php, fichaje_borrar.php
│   ├── fichaje_cierre.php      ← tipo de la intervención y bono nuevo al terminar
│   ├── fichaje_fm.php          ← lo anotado en FileMaker y lo que falta
│   ├── bonos.php, bono.php, bono_form.php, albaranes.php, albaran.php, tarifas_planas.php
│   ├── exportar_ics.php, exportar_csv.php
│   ├── clientes.php, cliente_form.php, proyecto_form.php, clientes_importar.php, clientes_sincronizar.php
│   ├── api.php                 ← JSON del buscador (clientes, proyectos) y ping de sesión
│   └── login.php, logout.php, perfil.php, usuarios.php…   ← plantilla
├── sql/
│   ├── schema.sql                        ← instalación nueva completa
│   ├── migracion_001_control_horario.sql ← para una BD que ya tiene la plantilla
│   ├── migracion_002_anydesk.sql         ← conexiones de AnyDesk (la ejecuta instalar.php)
│   ├── migracion_003_bonos.sql           ← tipos de intervención, bonos y albaranes
│   ├── migracion_004_filemaker.sql       ← vínculo con FileMaker
│   ├── migracion_005_filemaker_escritura.sql ← lo que la app escribe en FileMaker
│   ├── migracion_006_motivo.sql              ← motivo de la intervención (obligatoria)
│   ├── migracion_007_parte_garantia.sql      ← si una garantía lleva parte (obligatoria)
│   ├── migracion_008_lugar.sql               ← lugar y salida de los partes (obligatoria)
│   ├── migracion_009_personal_y_sincronizacion.sql ← laboral o personal y clientes de FileMaker (obligatoria)
│   └── migracion_010_clientes_archivados.sql ← clientes quitados de la lista (obligatoria)
└── scripts/
    ├── crear_admin.php
    ├── filemaker/explorar.php  ← comprueba la conexión y lista presentaciones y campos
    └── anydesk/                ← vigilante para macOS: instalar.php, vigilar.php, comun.php
```

## 3. Puesta en marcha (XAMPP en macOS)

**BD que ya tiene la plantilla** (tu caso, `control_horario`):
```bash
cd /Applications/XAMPP/xamppfiles/htdocs/control-horario
git pull
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_001_control_horario.sql
```
(o en phpMyAdmin: BD `control_horario` > Importar > `sql/migracion_001_control_horario.sql`). La migración solo crea tablas nuevas y se puede ejecutar dos veces sin problema. La tabla `notas` del ejemplo no se toca; puedes borrarla cuando quieras.

**Si ya usabas la aplicación**, ejecuta también la migración 003 (los fichajes existentes quedan como facturables):
```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_003_bonos.sql
```

**En `config/config.php`** (tu copia local) cambia:
```php
const APP_NAME     = 'Control horario';
const OWNED_TABLES = ['fichajes'];   // imprescindible: sin esto los fichajes dan error
```

**Instalación nueva:** crea la BD (`utf8mb4_unicode_ci`), importa `sql/schema.sql`, copia `config.example.php` como `config.php` y entra con `admin@local.test` / `Admin1234!`.

Abre **http://localhost/control-horario/**. Alternativa sin Apache: `cd public && php -S localhost:8000`.

### Tarificación por bloques
Los importes se calculan con las **horas facturables** de cada fichaje: mínimo 30 min y después bloques de 30 min con 5 min de cortesía (hasta 35 min = 0,5 h; de 35 a 65 min = 1 h; de 65 a 95 min = 1,5 h…). El listado muestra la duración real y la facturable, y el CSV incluye las dos. El total de horas del proyecto sigue siendo tiempo real. Se ajusta en `config.php` con `TARIFA_MINIMO_MIN`, `TARIFA_BLOQUE_MIN` y `TARIFA_CORTESIA_MIN`.

### Tipos de intervención, bonos y albaranes
| Tipo | Qué ocurre |
|---|---|
| **Facturable** | Queda pendiente de facturar, como hasta ahora. |
| **Garantía** | Cuenta como tiempo; ni se factura ni genera aviso en Outlook. |
| **Tarifa plana** | Igual, y aparece en los partes del mes del cliente (imprimibles). |
| **Bono de horas** | Sus horas se descuentan del bono, con la misma regla de bloques de 30 min. |

- **Garantía:** al cerrarla se pregunta si se crea un parte (facturado, en garantía y con total 0) o si solo queda en la app.
- **Partes:** al cerrar se pregunta si ha sido en remoto, en el taller o a domicilio. A domicilio propone 30 € de salida, que se pueden cambiar (en garantía, 0). Lo fichado desde AnyDesk sale como remoto.
- **Motivo y trabajo:** el motivo se pide al empezar, junto al cliente, y el trabajo efectuado al cerrar. En el bono o la tarifa plana se anota el trabajo efectuado.
- **Al fichar** solo se pregunta si es facturable o garantía. Lo facturable va al bono o a la tarifa plana del cliente; al elegirlo se mira en FileMaker qué tiene. Si no tiene nada, va como parte (facturable), y si tiene ambos, se elige al cerrar. Al detener se vuelve a mirar y se confirma; «Cobrarla de otra forma» permite una excepción.
- **Sin FileMaker** manda el «Tipo habitual al fichar» de la ficha del cliente; en automático, bono si tiene alguno activo.
- **Bono que se acaba:** las horas van siempre al último bono abierto del cliente. Si faltan, se pregunta: **crear un bono nuevo** con su albarán, que recibe el resto, o **facturar aparte** la diferencia. Hasta decidirlo, el fichaje muestra «Faltan X h de bono» y cuenta como pendiente.
- **Correcciones:** cambiar la hora, el tipo o el cliente de un fichaje, o borrarlo, reajusta el saldo solo.
- **Bonos ya empezados:** en *Bonos > Nuevo bono* indica las horas ya gastadas y desmarca el albarán.
- **Permisos:** los bonos y albaranes son comunes. Cualquiera puede crearlos; cambiar importes, cerrar, eliminar y marcar albaranes como facturados es del admin.
- **Numeración:** `ALB-2026-0001`. Para continuar una existente, por ejemplo tras el 57: `INSERT INTO contadores VALUES ('ALB', 2026, 57) ON DUPLICATE KEY UPDATE ultimo = 57;`
- **Opcional en `config.php`:** `const BONO_HORAS = 10;`, `const EMPRESA_NOMBRE = 'Mi empresa';` y `const EMPRESA_DATOS = "CIF…\nDirección";` para la cabecera del albarán.

### Exportar el día a Outlook
Botón **Outlook** en el temporizador (día de hoy) o en Fichajes (eliges el día). Descarga `trabajo_AAAA-MM-DD.ics` con un evento por fichaje terminado (título «Cliente · Proyecto», descripción con el trabajo, duración e importe).
- **Outlook clásico (Mac/Windows):** doble clic en el .ics, o Archivo > Importar.
- **Nuevo Outlook / Outlook web:** Calendario > Agregar calendario > Cargar desde archivo, y eliges tu calendario.

**Recordatorio de facturación:** por cada fichaje **sin facturar**, el .ics añade un evento corto «💶 Pendiente de facturar: Cliente · Proyecto» el siguiente día laborable después del día exportado a las 09:00 (si ya ha pasado, el próximo día laborable a esa hora), con aviso de Outlook al empezar y un enlace al fichaje para marcarlo como facturado. Outlook no importa tareas desde un .ics (las ignora), por eso se hace como evento con aviso. La hora se cambia con `const ICS_RECORDATORIO_HORA = '08:30';` en `config.php`, y `exportar_ics.php?fecha=AAAA-MM-DD&recordatorios=0` exporta sin recordatorios. Si facturas antes de que salte, borra o descarta el recordatorio en Outlook (reimportar no lo elimina).

Cada fichaje lleva un identificador fijo (UID): si vuelves a importar el mismo día, Outlook puede actualizar los eventos en vez de duplicarlos (depende de la versión), así que lo ideal es exportar al terminar la jornada.

### AnyDesk
Un vigilante en segundo plano lee el registro local de AnyDesk (`~/.anydesk/anydesk.trace`). No usa la API de AnyDesk ni necesita una licencia concreta. Se instala desde la terminal, sin `sudo` y con MySQL arrancado, usando el correo con el que entras en la app:
```bash
cd /Applications/XAMPP/xamppfiles/htdocs/control-horario
/Applications/XAMPP/xamppfiles/bin/php scripts/anydesk/instalar.php correo@dominio.com
```
Si la app no está en `http://localhost/control-horario/`, añade su URL al final. Arranca solo al iniciar sesión en el Mac. **Repite el comando después de actualizar el código**; para quitarlo, `instalar.php --quitar`.

- **Al conectar** (cuando el otro equipo acepta) se guarda la hora y se abre el temporizador ya en marcha, pidiendo el cliente. Si ya te conectaste antes a ese equipo, propone el mismo cliente e Intro lo confirma.
- **Mismo trabajo, varios equipos:** «Sumar aquí» une la conexión a un temporizador activo, sin crear otro fichaje (ni otro mínimo de 30 min).
- **Al desconectar** el temporizador sigue, por si queda trabajo; aparece un botón para detenerlo a la hora exacta de la desconexión. Volver al mismo equipo en menos de 5 min cuenta como la misma conexión: no crea otro fichaje y, si habías detenido el temporizador, lo pone de nuevo en marcha (salvo que ya esté facturado).
- **Sin cliente:** la conexión queda en «AnyDesk sin cliente» con sus horas, para asignarla después o descartarla con «No fichar».
- Solo cuentan las conexiones que inicias tú: ni las entrantes ni las rechazadas. Si XAMPP está parado, se apuntan con su hora real cuando arranque.

Comprobar qué detecta, sin guardar nada: `php scripts/anydesk/vigilar.php --simular`. Diario: `~/Library/Application Support/ControlHorario/vigilante.log`.

### FileMaker
Conexión con FileMaker Server por su **Data API**. Solo lee: de allí salen el saldo de los bonos y las tarifas planas abiertas.

1. En la Admin Console de FileMaker Server: *Conectores > API de datos de FileMaker > Activado*. Hazlo cuando nadie más la esté usando, porque reinicia ese servicio.
2. En la base, una cuenta solo para la web con el privilegio extendido `fmrest` y, de momento, acceso de **solo lectura**.
3. Un certificado válido para el nombre del servidor. El que trae FileMaker es solo para pruebas y la conexión lo rechaza a propósito: por ella viajan la cuenta y la clave. Admin Console > *Configuración > Certificado SSL > Solicitar certificado de Let's Encrypt*. Con la validación **DNS** basta con añadir un registro TXT al dominio, sin abrir puertos; dura 90 días como mucho y se renueva a mano. Con la validación HTTP se renueva solo, pero necesita el puerto 80 accesible desde Internet.
4. En `config/config.php`, dentro del apartado de base de datos:
```php
const FM_SERVIDOR = 'https://filemaker.miempresa.com';
const FM_IP       = '';                   // opcional: IP interna del servidor
const FM_BASE     = 'NombreDelArchivo';   // sin .fmp12
const FM_USUARIO  = 'web';
const FM_CLAVE    = '…';
```
5. En la terminal (no consulta ni cambia ningún registro):
```bash
/Applications/XAMPP/xamppfiles/bin/php scripts/filemaker/explorar.php
/Applications/XAMPP/xamppfiles/bin/php scripts/filemaker/explorar.php "Bonos" "Albaranes"
```
Sin nombres, lista los archivos del servidor e indica en cuáles entra la cuenta. Con nombres, enseña sus presentaciones y campos. Si la solución está repartida en varios archivos, la cuenta (mismo nombre y clave, con `fmrest`) tiene que existir en cada uno que se vaya a consultar.

`php scripts/filemaker/comprobar.php` lee los bonos y las tarifas planas y enseña recuentos: si `horasTotales` coincide con la suma de sus líneas, qué significan los estados, la numeración y los id de técnico. No cambia nada ni enseña nombres, descripciones o importes.

**Cómo se rellenan los partes.** `php scripts/filemaker/comprobar_partes.php` mira los últimos 300 y dice qué campos llevan, según el tipo de asistencia, y cómo son los que tienen salida. Solo lee y no enseña datos de clientes ni de equipos.

**Probar los partes en una copia.** `php scripts/filemaker/probar_parte.php` crea en `partes_pruebas` un parte facturable, otro en garantía (precio 0, `Garantia` e `isFacturado` en sí) y otro a domicilio (con salida), y los compara con el último hecho a mano.

**Probar la escritura en una copia.** `php scripts/filemaker/probar_escritura.php` crea un bono, sus líneas, su albarán y una línea de tarifa plana con las mismas funciones que la app. Antes enseña, sin datos de clientes, los importes de los últimos albaranes de bono, para compararlos con el suyo. Solo escribe en `bonos_pruebas`, `albaran_pruebas` y `tarifasplanas_pruebas`; de los originales cuenta los registros antes y después. La cuenta de la app necesita también acceso a `movim_pruebas` (líneas de los albaranes, con permiso para crear) y a `gtarifas_pruebas` (precios). Necesita en `albaran_pruebas` el guion `App_LineaAlbaran`, que se ejecuta sobre el albarán recién creado y no usa el portapapeles:
```
Establecer campo [ albaranes_DetalleALBARANES::id_Producto ; "Bono" & ALBARANES::LimiteHorasBono ]
Establecer campo [ albaranes_DetalleALBARANES::Unidades ; 1 ]
Establecer campo [ albaranes_DetalleALBARANES::Concepto ; "BONO DE " & ALBARANES::LimiteHorasBono & " HORAS (BONO " & ALBARANES::id_Bono & ")" ]
Consignar registros/peticiones [ Con diálogo: Desactivado ]
```

**Usar los bonos de FileMaker.** Ejecuta las migraciones 004 a 010 (hacen falta aunque no uses FileMaker) y añade `const FM_BONOS = true;` en `config/config.php`:
```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_004_filemaker.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_005_filemaker_escritura.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_006_motivo.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_007_parte_garantia.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_008_lugar.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_009_personal_y_sincronizacion.sql
/Applications/XAMPP/xamppfiles/bin/mysql -u root control_horario < sql/migracion_010_clientes_archivados.sql
```
- **Clientes:** manda FileMaker. *Clientes > Sincronizar con FileMaker* (cualquier técnico) trae de la presentación `ClienteLista` los nuevos y los cambios de nombre, y une los que ya había en la app si se llaman igual, sin contar tildes, puntuación ni «S.L.» o «SL». Lo que los une es el número. El buscador mira también en FileMaker, así que un cliente recién creado allí sale sin sincronizar antes.
- **Cliente nuevo:** si aún no está en FileMaker se puede fichar igual con «Cliente nuevo». Su tiempo cuenta, pero la intervención queda *por cerrar*: no va a bono, tarifa plana ni parte, ni se puede marcar como facturada, hasta crear allí su ficha y sincronizar.
- **Eliminar clientes locales** (en *Clientes*): vacía la lista de laborales (admin) o la de tus personales. No toca FileMaker ni sincroniza. Los que tienen trabajos, proyectos o bonos quedan archivados (`clientes.archivado`) y nada de eso cambia; vuelven a la lista al sincronizar, unidos por su número, o al ficharles otra vez.
- **Laboral o personal:** se elige al iniciar, también desde AnyDesk. Lo personal (clientes, proyectos y horas) solo está en MySQL, no consulta ni escribe FileMaker y solo lo ve su dueño, tampoco el administrador. Columnas `clientes.personal_de` y `fichajes.personal`.
- **Al cerrar una intervención** se lee el bono en ese momento. Saldo = `LimiteHorasBono` - `horasTotales` - horas de la app aún **por anotar** en FileMaker. Solo cuentan los bonos con `isEstadoBono = 1`. Sin conexión no se descuenta nada: el tiempo queda guardado y se cierra después.
- **Por anotar / Anotado:** al pasar las horas a la línea del bono en FileMaker, márcalo en la ficha del bono para no contarlas dos veces. Una intervención anotada no se puede cambiar ni borrar aquí.
- Los bonos y albaranes nuevos se crean en FileMaker, a mano o desde la app (siguiente apartado). Los que ya tuviera la app no se borran, pero no se muestran mientras `FM_BONOS` esté activo.

**Escribir en FileMaker (apagado por defecto).** En los archivos reales se enciende y se apaga con `scripts/filemaker/escritura_real.php`; los pasos están en [docs/paso_a_filemaker_real.md](docs/paso_a_filemaker_real.md). En las copias exige `const FM_ESCRIBIR = true;`, `const FM_SUFIJO = '_pruebas';` y una base de datos MySQL aparte cuyo nombre termine en `_pruebas`, porque los números de registro de la copia y del original coinciden. Con cualquier otra configuración no escribe nada. Para activarlo y volver a lo de antes, sin editar nada a mano:
```bash
/Applications/XAMPP/xamppfiles/bin/php scripts/filemaker/modo_pruebas.php activar
/Applications/XAMPP/xamppfiles/bin/php scripts/filemaker/modo_pruebas.php desactivar
```
Al activarlo comprueba que la cuenta entra en las copias, hace una copia de la base de datos MySQL y guarda tu configuración en `config/config.real.php`. Un aviso en la web recuerda que estás en modo de pruebas. El vigilante de AnyDesk se reinicia para apuntar las conexiones en la misma base que mira la web; las que hagas en modo de pruebas se quedan en la copia.
- **Técnico:** las horas se anotan a nombre de quien ha fichado, es decir, de quien ha iniciado sesión. Su id de FileMaker (E1, E4…) se pregunta solo la primera vez; también se puede poner en *Mi perfil* o en su ficha de *Usuarios*. En las tarifas planas se escribe además su nombre tal como aparece en sus líneas anteriores; si es un técnico nuevo, el de su usuario en mayúsculas.
- **Al confirmar el cierre** se añade la línea al bono o a la tarifa plana. La app pone también `horasTotales` (la suma de las líneas) e `isEstadoBono = 0` al llegar al límite, porque por la Data API no se activan los guiones que saltan al escribir en pantalla. Con varios bonos o tarifas abiertos se usa el último (en tarifas, el último que ya había empezado ese día). Si el cliente tiene bono y tarifa plana, hay que elegir.
- **Partes:** si el cliente no tiene bono ni tarifa plana, o la garantía lleva parte, se crea uno cerrado en `partes`: motivo en `Diagnostico`, sede SADAR, tipo de asistencia según el lugar y, a domicilio, una salida. Sin coste por hora, FileMaker pone el suyo. Después se comprueba que el importe cuadra. Para cambiarlo, bórralo en FileMaker y pulsa «He borrado el parte» (la app comprueba que ya no está). `php scripts/filemaker/revisar_partes.php NÚMERO` dice de qué intervención sale cada parte posterior a ese número.
- **Bono que se acaba:** crea otro con las mismas horas y su albarán. Si no es de 10 h, avisa de que hay que ajustar su precio según el acuerdo con el cliente. FileMaker calcula el importe del albarán al guardarlo con la línea ya puesta: la app lo guarda de nuevo y comprueba que la base coincide con la línea; si no, avisa.
- **Si se corta la conexión,** la línea queda «Sin confirmar». Al reintentar se mira antes si ya está en FileMaker, así que no se duplica; con el bono y el albarán, igual.

## 4. Cómo funciona el control de propiedad

| Situación | Qué hace la plantilla |
|---|---|
| Listados y totales | `ownerScope()` añade `usuario_id = :id`. Para el usuario es siempre su id; para el admin, el elegido en **Ver datos de** o ninguno (Todos). |
| Editar / ver un registro (`?id=25`) | `requireOwned('tabla', $id)` responde **404** si no es suyo (no revela que existe) y lo registra en el log. |
| UPDATE / DELETE | `writeGuard()` añade `AND usuario_id = :yo` a la consulta para el usuario normal (defensa en profundidad). |
| Crear | `ownerIdForWrite()` fija el propietario: el usuario normal no puede crear datos a nombre de otro aunque manipule el formulario. |
| Páginas de administración | `requireAdmin()` responde **403** a quien no sea admin. |
| Formularios POST | CSRF validado de forma centralizada en `bootstrap.php` (**419** si falla). |

Otras medidas incluidas: `password_hash`/`password_verify` con rehash automático, `session_regenerate_id` al entrar, cookies `HttpOnly` + `SameSite`, caducidad por inactividad, bloqueo de 15 min tras 5 intentos fallidos, logout solo por POST, escape de toda salida con `e()`, consultas preparadas reales (`EMULATE_PREPARES = false`), el usuario se relee de la BD en cada petición (si lo desactivas, queda fuera al instante) y no se puede dejar la app sin un admin activo.

## 5. Añadir un módulo nuevo (receta)

Usa como modelo `fichajes.php`, `fichaje_form.php` y `fichaje_borrar.php` y adapta:

1. **SQL:** crea la tabla con `usuario_id INT UNSIGNED NOT NULL`, índice y FK a `usuarios(id)`.
2. **config.php:** añade la tabla a `OWNED_TABLES`.
3. **Listado:**
   ```php
   [$where, $params] = ownerScope('f');          // siempre lo primero del WHERE
   $where .= ' AND f.fecha >= :desde';            // tus filtros
   $params[':desde'] = $desde;
   $filas = query("SELECT f.* FROM fichajes f WHERE $where", $params)->fetchAll();
   ```
4. **Editar:** `$reg = requireOwned('fichajes', $_GET['id'] ?? null);` y en el UPDATE `WHERE id = :id $guard` con `[$guard, $gp] = writeGuard();`.
5. **Borrar:** solo por POST: `requireOwned()` + `deleteOwned()`.
6. **Crear:** `usuario_id = ownerIdForWrite(intParam($_POST, 'usuario_id'))`.
7. **Menú:** añade el enlace en `templates/header.php`.



## 6. Antes de subirlo a un servidor

- `APP_ENV = 'produccion'` en `config.php`.
- Usuario de MySQL propio con contraseña (no `root`).
- Apuntar el dominio a la carpeta `public/` y usar HTTPS.
- Cambiar o eliminar el admin de ejemplo.
