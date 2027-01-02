# Paso a los archivos reales de FileMaker

Mientras no se complete el paso 5, la app solo lee los archivos reales. Conviene hacerlo a una hora tranquila y con tiempo para cerrar los primeros casos.

En los comandos, `php` es `/Applications/XAMPP/xamppfiles/bin/php`, y se lanzan desde `/Applications/XAMPP/xamppfiles/htdocs/control-horario`.

## Antes de empezar

- [ ] Probados desde la app, en las copias: bono con saldo, bono que se acaba, tarifa plana, cliente con bono y tarifa, y partes.
- [ ] *Clientes > Sincronizar con FileMaker*, ya fuera del modo de pruebas: entre los que «todavía no están en FileMaker», ninguno que se use a menudo. Lo unido en las pruebas se conserva al salir de ellas.
- [ ] Fuera del modo de pruebas: `php scripts/filemaker/modo_pruebas.php desactivar`.

## 1. Copia de seguridad

1. **FileMaker:** en la Admin Console, página **Backups** > **Back Up Now**. Espera a que termine y comprueba en la pestaña **Preserved** que está. Estas copias no se borran solas.
2. **Base de datos de la app:**
   ```bash
   /Applications/XAMPP/xamppfiles/bin/mysqldump -u root control_horario > ~/control_horario_antes.sql
   ```

## 2. Permisos de AppWeb en los archivos reales

Son los mismos que ya funcionan en las copias (Archivo > Gestionar > Seguridad):

| Archivo | Conjunto de privilegios | fmrest |
|---|---|---|
| bonos, albaran, tarifasPlanas, movim, partes | [Sólo entrada de datos] | Sí |
| gtarifas, clientes | Solo lectura | Sí |

[Sólo entrada de datos] permite también borrar registros. La app no borra nada en FileMaker, pero la clave de AppWeb pasa a ser más delicada: está solo en `config/config.php`.

## 3. Guion App_LineaAlbaran

Hay que crearlo en el archivo real `albaran`, igual que en la copia. El botón CREAR ALBARÁN no se toca.

```
Establecer campo [ albaranes_DetalleALBARANES::id_Producto ; "Bono" & ALBARANES::LimiteHorasBono ]
Establecer campo [ albaranes_DetalleALBARANES::Unidades ; 1 ]
Establecer campo [ albaranes_DetalleALBARANES::Concepto ; "BONO DE " & ALBARANES::LimiteHorasBono & " HORAS (BONO " & ALBARANES::id_Bono & ")" ]
Consignar registros/peticiones [ Con diálogo: Desactivado ]
```

## 4. Comprobar

```bash
php scripts/filemaker/escritura_real.php comprobar
```

Solo lee. Mira las migraciones, los archivos, los campos y el guion. Si sale algún «FALTA», hay que resolverlo antes de seguir. No puede comprobar el permiso para crear y modificar: eso se mira en el paso 2.

Si dice que hay intervenciones de bono sin anotar y ya las pasaste a mano, márcalas como «Anotado» en la ficha del bono. Si no, se podrían anotar dos veces.

## 5. Activar

```bash
php scripts/filemaker/escritura_real.php activar
```

Repite las comprobaciones y pide escribir `ACTIVAR`.

## 6. Primeros casos

Con intervenciones de verdad, de una en una y mirando cada una en FileMaker antes de seguir:

1. Un parte.
2. Una línea en un bono con saldo: horas totales del bono.
3. Una línea de tarifa plana.
4. Un bono nuevo, cuando toque: número, albarán, línea e importe.

## Volver atrás

```bash
php scripts/filemaker/escritura_real.php desactivar
php scripts/filemaker/escritura_real.php resumen
```

La app vuelve a solo leer. Lo que ya haya escrito se queda en FileMaker: `resumen` lo enumera con su fecha, para corregirlo allí a mano. Restaurar la copia del paso 1 es el último recurso, porque también se perdería lo que haya hecho el resto del equipo desde entonces.

## Cuando todo vaya bien

- Borrar las copias `_pruebas` del servidor y del Mac: contienen datos reales de clientes.
- Borrar la base de datos `control_horario_pruebas`.
