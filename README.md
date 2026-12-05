# Plantilla Base · PHP 8 + MySQL (Fase 0)

Plantilla común para **Control horario** (Proyecto A) y **Finanzas** (Proyecto B).
Trae resuelto: login, layout, gestión de usuarios, roles admin/usuario y **control de propiedad de los datos**.

> **Regla de permisos:** todos los datos tienen propietario (`usuario_id`). Un usuario solo ve y modifica lo suyo, el admin todo, y se valida en el servidor en cada operación.

---

## 1. Estructura de archivos

```
plantilla-base/
├── .htaccess                 ← redirige todo a /public (si la carpeta entera está en htdocs)
├── config/
│   ├── config.example.php    ← plantilla versionada en git
│   └── config.php            ← tu copia local con credenciales (en .gitignore)
├── includes/                 ← lógica común (no accesible por web)
│   ├── bootstrap.php         ← se incluye al principio de cada página
│   ├── db.php                ← conexión PDO + query()
│   ├── csrf.php              ← csrfField(), verifyCsrf()
│   ├── auth.php              ← login, currentUser(), requireLogin(), requireAdmin()
│   ├── ownership.php         ← ownerScope(), requireOwned(), writeGuard(), ownerSelector()…
│   └── helpers.php           ← e(), flash(), abort(), icon(), fecha()…
├── templates/
│   ├── header.php / footer.php   ← layout con menú lateral y barra superior
│   ├── error.php                 ← páginas 403 / 404 / 419
│   └── pagination.php
├── public/                   ← RAÍZ WEB
│   ├── index.php             ← panel de inicio
│   ├── login.php / logout.php
│   ├── perfil.php            ← datos propios y cambio de contraseña
│   ├── usuarios.php, usuario_form.php, usuario_borrar.php   ← solo admin
│   ├── notas.php, nota_form.php, nota_borrar.php            ← MÓDULO DE EJEMPLO
│   └── assets/css/app.css, assets/js/app.js
├── scripts/
│   └── crear_admin.php       ← crear/restablecer un admin desde terminal
└── sql/
    └── schema.sql            ← crea la BD, usuarios, notas y el admin inicial
```

## 2. Puesta en marcha en local (XAMPP)

1. Copia la carpeta `plantilla-base` a `C:\xampp\htdocs\` (o `/Applications/XAMPP/htdocs/`).
2. Arranca **Apache** y **MySQL** en el panel de XAMPP.
3. En **phpMyAdmin** crea una base de datos (cotejamiento `utf8mb4_unicode_ci`) con el nombre que pondrás en `DB_NAME`, selecciónala y usa **Importar** con `sql/schema.sql`.
   Por terminal: `mysql -u root -e "CREATE DATABASE plantilla_base CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"` y después `mysql -u root plantilla_base < sql/schema.sql`
4. Copia `config/config.example.php` como `config/config.php` y revísalo (por defecto: `root` sin contraseña, BD `plantilla_base`). `config.php` no se sube a git.
5. Entra en **http://localhost/plantilla-base/**
   - Email: `admin@local.test`
   - Contraseña: `Admin1234!` (te obligará a cambiarla al entrar).

**Alternativa sin Apache** (servidor integrado de PHP, por terminal):
```bash
cd plantilla-base/public
php -S localhost:8000
```
y abre http://localhost:8000

**Crear otro admin por terminal** (útil si te quedas sin acceso):
```bash
php scripts/crear_admin.php "Rubén" ruben@ejemplo.com
```

## 3. Cómo funciona el control de propiedad

| Situación | Qué hace la plantilla |
|---|---|
| Listados y totales | `ownerScope()` añade `usuario_id = :id`. Para el usuario es siempre su id; para el admin, el elegido en **Ver datos de** o ninguno (Todos). |
| Editar / ver un registro (`?id=25`) | `requireOwned('tabla', $id)` responde **404** si no es suyo (no revela que existe) y lo registra en el log. |
| UPDATE / DELETE | `writeGuard()` añade `AND usuario_id = :yo` a la consulta para el usuario normal (defensa en profundidad). |
| Crear | `ownerIdForWrite()` fija el propietario: el usuario normal no puede crear datos a nombre de otro aunque manipule el formulario. |
| Páginas de administración | `requireAdmin()` responde **403** a quien no sea admin. |
| Formularios POST | CSRF validado de forma centralizada en `bootstrap.php` (**419** si falla). |

Otras medidas incluidas: `password_hash`/`password_verify` con rehash automático, `session_regenerate_id` al entrar, cookies `HttpOnly` + `SameSite`, caducidad por inactividad, bloqueo de 15 min tras 5 intentos fallidos, logout solo por POST, escape de toda salida con `e()`, consultas preparadas reales (`EMULATE_PREPARES = false`), el usuario se relee de la BD en cada petición (si lo desactivas, queda fuera al instante) y no se puede dejar la app sin un admin activo.

## 4. Añadir un módulo nuevo (receta)

Copia los tres archivos `nota*.php` y adapta:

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

Para empezar cada proyecto: copia la carpeta, cambia `APP_NAME` y `DB_NAME` en `config.php` y, si quieres, el color `--primary` en `app.css`. Cuando tengas tus tablas puedes borrar la tabla `notas`, sus tres archivos y su enlace del menú.

## 5. Antes de subirlo a un servidor

- `APP_ENV = 'produccion'` en `config.php`.
- Usuario de MySQL propio con contraseña (no `root`).
- Apuntar el dominio a la carpeta `public/` y usar HTTPS.
- Cambiar o eliminar el admin de ejemplo.
