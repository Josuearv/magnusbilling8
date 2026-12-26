# Guía del Agente y Manual de Desarrollo - MagnusBilling 8 (Fork Josuearv)

> **POLÍTICA OPERATIVA ACTUALIZADA (2026-10-30):** antes de seguir cualquier ejemplo de este documento, leer [docs/engineering/README.md](docs/engineering/README.md) y aplicar sus controles de QA, desarrollo, permisos y release. Las secciones posteriores ilustran patrones existentes, **no** sustituyen las verificaciones del código y el schema. Si hay conflicto, prevalecen estas reglas, el código de la revisión real y las pruebas observadas.
>
> **Ramas:** `main` es actualmente la rama predeterminada en GitHub y la que consume `protected/commands/update.sh`; `development` es la rama de personalizaciones y trabajo autorizada; `source` es espejo upstream. No asumir que están sincronizadas. Crear una rama pequeña desde `development` para nuevas tareas, salvo autorización explícita de cambio directo. Nunca ejecutar `git reset --hard`, migrar o desplegar en servidores sin permiso y respaldo.
>
> **Pruebas:** `php -l`, el build, o `node script/test-frontend-boot.mjs` no prueban UI autenticada, cobros, ACL, ni llamadas reales. Reportar cada caso como `PASS`, `FAIL`, `NOT RUN` o `BLOCKED` con evidencia. Para cambios de riesgo alto separar QA/AppSec del implementador.
>
> **Compatibilidad:** Asterisk 20/PJSIP es baseline para instalación nueva; **no** reemplazar todas las rutas `SIP/` o `$providertech` sin trazar el flujo y probarlo. Ninguna regla o ID de grupos, tablas o columnas debe inferirse solo de ejemplos.
>
> **Restricción de alcance:** documentación no autoriza cambios en código, configuración, BD ni servicios. El agente debe comunicar rama/SHA, riesgos, archivos, resultados y rollback.
>

Este documento es el **manual de referencia técnica, arquitectura y flujo de trabajo** para agentes de IA y desarrolladores que implementen nuevas funcionalidades, resuelvan incidencias o extiendan el sistema **MagnusBilling 8** en este repositorio.

---

## 1. Identidad y Contexto del Proyecto

* **Repositorio Remoto**: `https://github.com/Josuearv/magnusbilling8`
* **Propietario / Autor del Fork**: Josuearv
* **Stack Tecnológico**:
  * **Lenguaje Backend**: PHP 8.1 / 8.2 / 8.3
  * **Framework Web MVC**: Yii Framework 1.1 (ubicado en `protected/`)
  * **Frontend**: Sencha ExtJS 6 Classic Toolkit (ubicado en `app/` y `classic/`)
  * **Base de Datos**: MariaDB 10.x / MySQL 8.0 (motor InnoDB con transacciones ACID)
  * **Motor VoIP**: Asterisk 20 LTS con **PJSIP** (`chan_pjsip`)
  * **Servidor Web**: Apache 2.4 con `mod_php` o `php-fpm`

---

## 2. Estrategia y Flujo de Ramas (Git Workflow)

El repositorio mantiene una política rigurosa de 3 ramas:

```mermaid
gitGraph
   commit id: "upstream/source"
   branch development
   checkout development
   commit id: "custom-modules"
   commit id: "massivecall-hook"
   branch main
   checkout main
   commit id: "v8-production"
   checkout development
   commit id: "feature-en-desarrollo"
```

| Rama | Propósito | Reglas de Obligatorio Cumplimiento |
| :--- | :--- | :--- |
| **`development`** | **Rama de desarrollo activa (no es la default de GitHub)** | **Base prevista para cambios propios; preferir una rama `feat/*` o `fix/*` desde `development`.** Modificar directamente `development` solo con permiso explícito. |
| **`main`** | **Rama de despliegue en producción** | Utilizada por `script/install.sh` y `update.sh` en los servidores en vivo. **Solo recibe merges desde `development`** una vez que los cambios han sido probados. |
| **`source`** | **Espejo limpio del upstream oficial** | **NUNCA modificar archivos directamente en `source`.** Esta rama solo se actualiza vía `Sync fork` (desde `magnussolution/magnusbilling:source`) para inspeccionar parches oficiales sin conflictos. |

### Convención de Commits:
Utilizar formato [Conventional Commits](https://www.conventionalcommits.org/):
* `feat: <descripción>` -> Nueva funcionalidad o módulo.
* `fix: <descripción>` -> Corrección de error o bug.
* `refactor: <descripción>` -> Reorganización de código sin alterar comportamiento.
* `docs: <descripción>` -> Documentación o comentarios.
* `chore: <descripción>` -> Tareas de mantenimiento, dependencias o configuración.

---

## 3. Mapa del Repositorio (Dónde buscar cada componente)

```text
magnusbilling8/
├── AGENTS.md                       # ESTE DOCUMENTO (Guía maestra para agentes y desarrolladores)
├── ARCHITECTURE.md                 # Arquitectura de alto nivel del sistema
├── PROJECT.md                      # Alcance del producto y prioridades de ingeniería
├── CALL_FAILED_DIAGNOSTIC_CORRELATION.md # Diagnóstico de fallos CDR y uniqueid
├── ia-docs/                        # Base de conocimiento nativa para Agentes e IA
│   ├── domains/                    # Lógica técnica por dominio (billing, massive calls, PJSIP)
│   ├── playbooks/                  # Guías de solución y creación (create_new_module)
│   └── sources/                    # Inventario de tablas de BD y catálogo de módulos
├── cron.php                        # Punto de entrada para comandos CLI y cron
├── index.php                       # Punto de entrada web (Yii Framework)
├── app/                            # Frontend: Modelos y Stores globales ExtJS
│   ├── model/                      # Ext.data.Model (definición de campos y proxys)
│   └── store/                      # Ext.data.Store (colecciones de datos para vistas)
├── classic/                        # Frontend: Vistas y Componentes UI Classic
│   └── src/view/                   # Vistas por módulo (Form.js, List.js, Module.js, Controller.js)
├── protected/                      # Backend Yii 1.1 MVC
│   ├── commands/                   # Comandos de consola y Cron (CLI)
│   │   ├── MassiveCallCommand.php  # Comando de llamadas masivas
│   │   ├── MassiveCallBeforeDial.php # Hook personalizado de rotación de CallerID
│   │   ├── UpdateMysqlCommand.php  # Migrador incremental de base de datos
│   │   └── update.sh               # Script de auto-actualización Git
│   ├── components/                 # Helpers del sistema (AsteriskAccess, Util, Mail)
│   ├── config/                     # Configuración Yii (main.php, cron.php)
│   ├── controllers/                # Controladores HTTP / AJAX para ExtJS
│   ├── models/                     # Modelos de datos ActiveRecord (Yii)
│   └── runtime/                    # Logs de aplicación (application.log)
├── resources/                      # Assets estáticos y telefonía
│   ├── asterisk/                   # Scripts AGI Asterisk (mbilling.php)
│   ├── help/                       # Tooltips de ayuda en interfaz por idioma
│   └── locale/                     # Archivos de traducción i18n
├── script/                         # Despliegue y configuración de servidor
│   ├── database.sql                # Esquema inicial para instalaciones limpias
│   └── install.sh                  # Instalador bash optimizado para VPS
└── lib/                            # Integraciones externas (pasarelas de pago, auth)
```

### Base de Conocimiento y Documentación Integrada

El repositorio cuenta con documentación técnica preexistente de altísimo valor que los agentes deben consultar antes de reinventar la rueda:

1. **`ARCHITECTURE.md`**: Define la arquitectura global, límites de confianza (Asterisk AMI/AGI vs PHP vs Apache), supuestos de despliegue y áreas de alto riesgo (facturación, esquemas de BD, PJSIP).
2. **`PROJECT.md`**: Define el alcance oficial de MagnusBilling 8, la línea base en Asterisk 20 PJSIP, y prioridades de ingeniería (corrección en facturación > estabilidad telefónica > seguridad > mantenibilidad).
3. **`CALL_FAILED_DIAGNOSTIC_CORRELATION.md`**: Manual técnico exhaustivo que explica la correlación de llamadas fallidas entre MariaDB (`pkg_cdr_failed`), Asterisk 20 y `uniqueid`.
4. **`ia-docs/` (Base de Conocimiento RAG para IA)**:
   * **`ia-docs/domains/`**: Desglosa las reglas de negocio por subsistema:
     * `campaigns_and_massive_calls.md`: Explicación del motor de llamadas masivas y spooler.
     * `call_flow_and_billing.md`: Lógica de AGI, cobro en tiempo real y cálculo de CDR.
     * `mbilling8_platform_changes.md`: Inventario de cambios y diferencias entre Magnus 7 y 8.
     * `rates_and_provider_costs.md`: Algoritmos de cálculo de rutas y costos.
     * `sip_and_iax_accounts.md`: Gestión de cuentas SIP y PJSIP endpoints.
     * `payments_and_refill.md`: Pasarelas de pago y recargas.
   * **`ia-docs/playbooks/`**: Guías de acción técnica:
     * `create_new_module_pkg_example.md`: Plantilla de referencia para nuevos módulos `pkg_*`.
     * `troubleshooting_flows.md`: Árboles de decisión para resolución de problemas.
     * `known_issues_fix_patterns.md`: Patrones de parches probados.
   * **`ia-docs/sources/`**:
     * `database_table_index.md`: Índice y descripción de todas las tablas `pkg_*`.
     * `module_catalog.md`: Catálogo de todos los módulos instalados.

---

## 4. Ciclo de Vida para Crear una Nueva Feature (Paso a Paso)

Cuando un agente recibe la tarea de implementar un nuevo módulo o funcionalidad (por ejemplo, una nueva entidad `X`), debe seguir estrictamente este flujo secuencial:

### Paso 1: Base de Datos (`MariaDB` / `MySQL`)
1. **Convención de Nombres**: Toda tabla debe iniciar con el prefijo `pkg_` en minúsculas (ej: `pkg_modulo_nuevo`).
2. **Campos Estándar**:
   * `id`: Clave primaria entera `INT NOT NULL AUTO_INCREMENT PRIMARY KEY`.
   * Claves foráneas: Con prefijo `id_` (ej: `id_user INT NOT NULL`).
   * Estado activo/inactivo: `activated TINYINT(1) NOT NULL DEFAULT 1`.
3. **Migración en Código**:
   * Registrar la creación de la tabla en `protected/commands/UpdateMysqlCommand.php` verificando existencia previa:
     ```php
     if (!$this->tableExists('pkg_modulo_nuevo')) {
         $this->executeDB("CREATE TABLE `pkg_modulo_nuevo` (
             `id` INT NOT NULL AUTO_INCREMENT,
             `id_user` INT NOT NULL,
             `nombre` VARCHAR(100) NOT NULL,
             `activated` TINYINT(1) NOT NULL DEFAULT 1,
             PRIMARY KEY (`id`),
             KEY `id_user` (`id_user`)
         ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
     }
     ```
   * Agregar también el DDL a `script/database.sql` para que las instalaciones nuevas desde cero incluyan la tabla.

---

### Paso 2: Backend Yii 1.1 (Modelo y Controlador)

#### A. Modelo: `protected/models/ModuloNuevo.php`
Hereda de la clase base `Model` (`protected/components/Model.php`):
```php
<?php
class ModuloNuevo extends Model
{
    protected $_module = 'modulonuevo';

    public static function model($className = __CLASS__)
    {
        return parent::model($className);
    }

    public function tableName()
    {
        return 'pkg_modulo_nuevo';
    }

    public function primaryKey()
    {
        return 'id';
    }

    public function rules()
    {
        return [
            ['id_user, nombre', 'required'],
            ['id_user', 'numerical', 'integerOnly' => true],
            ['nombre', 'length', 'max' => 100],
            ['activated', 'boolean'],
        ];
    }

    public function relations()
    {
        return [
            'idUser' => [self::BELONGS_TO, 'User', 'id_user'],
        ];
    }
}
```

#### B. Controlador: `protected/controllers/ModulonuevoController.php`
Hereda de la clase base `Controller` (`protected/components/Controller.php`). Proporciona automáticamente las acciones CRUD (`actionRead`, `actionCreate`, `actionUpdate`, `actionDestroy`, `actionCsv`, `actionPdf`):
```php
<?php
class ModulonuevoController extends Controller
{
    public $attributeOrder = 't.id';
    public $extraValues    = ['idUser' => 'username'];

    public function init()
    {
        $this->instanceModel = new ModuloNuevo;
        $this->abstractModel = ModuloNuevo::model();
        $this->titleReport   = Yii::t('zii', 'Modulo Nuevo');
        parent::init();
    }
}
```

---

### Paso 3: Registro en el Menú y Permisos (ACL)

Para que el módulo sea visible y accesible se deben revisar el registro de módulo y los permisos existentes. **Los IDs y nombres siguientes son solo ejemplos, no valores universales: consultar el esquema y los registros reales antes de insertar; no ejecutarlos directamente en producción.**

1. **`pkg_module`** (Registro del menú):
   * Insertar el módulo indicando el menú padre (`id_module`), ícono FontAwesome (`iconCls`), y orden:
     * Menús padres comunes: `1` = Clientes, `7` = Facturación, `8` = Tarifas, `9` = Reportes, `10` = Rutas, `12` = Configuración, `13` = Marcación Masiva, `85` = Servicios.
     ```sql
     INSERT INTO `pkg_module` (`id`, `text`, `module`, `iconCls`, `id_module`, `order`) 
     VALUES (150, 't(\'Modulo Nuevo\')', 'modulonuevo', 'x-fa fa-cogs', 12, 10);
     ```
2. **`pkg_group_module`** (Permisos de rol):
   * Otorgar permisos a los grupos deseados:
     * Grupo `1` (Administrador): Permiso total `'crud'`.
     * Grupo `2` (Agente/Revendedor): Según requerimiento (ej. `'crud'` o `'r'`).
     * Grupo `3` (Cliente): Según requerimiento.
     ```sql
     INSERT INTO `pkg_group_module` (`id_group`, `id_module`, `action`, `show_menu`, `createShortCut`, `createQuickStart`) 
     VALUES (1, 150, 'crud', 1, 0, 0);
     ```

---

### Paso 4: Frontend Sencha ExtJS 6 Classic

El frontend requiere 4 archivos en la vista y 2 en el núcleo de la aplicación:

1. **Modelo de datos ExtJS**: `app/model/ModuloNuevo.js`
   ```javascript
   Ext.define('MBilling.model.ModuloNuevo', {
       extend: 'Ext.data.Model',
       fields: [
           { name: 'id', type: 'int' },
           { name: 'id_user', type: 'int' },
           { name: 'nombre', type: 'string' },
           { name: 'activated', type: 'int' },
           'idUserusername'
       ],
       proxy: {
           type: 'uxproxy',
           module: 'modulonuevo'
       }
   });
   ```

2. **Store de datos ExtJS**: `app/store/ModuloNuevo.js`
   ```javascript
   Ext.define('MBilling.store.ModuloNuevo', {
       extend: 'Ext.data.Store',
       model: 'MBilling.model.ModuloNuevo'
   });
   ```

3. **Vistas del Módulo**: `classic/src/view/modulonuevo/`
   * **`Module.js`**: Envoltorio principal del panel:
     ```javascript
     Ext.define('MBilling.view.modulonuevo.Module', {
         extend: 'Ext.ux.panel.Module',
         alias: 'widget.modulonuevomodule',
         controller: 'modulonuevo'
     });
     ```
   * **`Controller.js`**: Controlador de interfaz:
     ```javascript
     Ext.define('MBilling.view.modulonuevo.Controller', {
         extend: 'Ext.ux.app.ViewController',
         alias: 'controller.modulonuevo'
     });
     ```
   * **`List.js`**: Grid con tabla de datos, filtros y columnas:
     ```javascript
     Ext.define('MBilling.view.modulonuevo.List', {
         extend: 'Ext.ux.grid.Panel',
         alias: 'widget.modulonuevolist',
         initComponent: function() {
             var me = this;
             me.columns = [
                 { text: t('ID'), dataIndex: 'id', width: 60 },
                 { text: t('Username'), dataIndex: 'idUserusername', flex: 1 },
                 { text: t('Name'), dataIndex: 'nombre', flex: 2 },
                 { text: t('Status'), dataIndex: 'activated', renderer: Helper.rendererBoolean }
             ];
             me.callParent(arguments);
         }
     });
     ```
   * **`Form.js`**: Ventana modal con campos para crear y editar registros:
     ```javascript
     Ext.define('MBilling.view.modulonuevo.Form', {
         extend: 'Ext.ux.form.Panel',
         alias: 'widget.modulonuevoform',
         initComponent: function() {
             var me = this;
             me.items = [
                 { xtype: 'userlookup', name: 'id_user', fieldLabel: t('Username') },
                 { name: 'nombre', fieldLabel: t('Name'), allowBlank: false },
                 { xtype: 'booleancombo', name: 'activated', fieldLabel: t('Status') }
             ];
             me.callParent(arguments);
         }
     });
     ```

#### Reglas Críticas de Maquetación y Geometría en ExtJS:
* **Toolbars Inferiores Acoplados (`dock: 'bottom'`)**: Los contenedores acoplados en `Ext.ux.form.Panel` calculan su altura estática en JavaScript antes de que apliquen los estilos CSS externos. Para evitar que los botones de acción ("Guardar", "Cancelar") queden recortados verticalmente a la mitad por el `overflow: hidden` nativo de ExtJS:
  1. En `classic/src/ux/form/Panel.js`, fijar siempre `minHeight: 42` en el toolbar inferior (`me.dockedItems`).
  2. En `resources/init.css`, mantener `.x-panel .x-toolbar.x-docked-bottom` y `.x-window .x-toolbar.x-docked-bottom` con `min-height: 42px !important; padding: 5px 14px !important; overflow: visible !important;` y sus contenedores `.x-box-inner` con `overflow: visible !important; min-height: 32px !important;`.
  3. Los botones de acción `.mb-btn-primary` y `.mb-btn-secondary` deben mantener dimensiones simétricas: `height: 30px !important; min-height: 30px !important; box-sizing: border-box !important; padding: 3px 14px !important;`.

#### Compilación Obligatoria del Bundle Frontend (`build-frontend.mjs`):
* Sencha ExtJS en MagnusBilling 8 empaqueta todo el código del cliente en `resources/mbilling-bundle.js`. Los archivos individuales en `classic/` o `app/` **NO** se cargan directamente en tiempo de ejecución.
* **CADA VEZ** que se modifique cualquier archivo en `app/`, `classic/src/` o `resources/init.css`, es **ESTRICTAMENTE OBLIGATORIO** ejecutar:
  ```bash
  node script/build-frontend.mjs
  ```
* Este comando regenera `resources/mbilling-bundle.js` con su hash de revisión SHA-256 y actualiza automáticamente los 28 manifiestos JSON (los 27 temas más el manifiesto de contingencia `bootstrap.json`).
* Para validar que no existan manifiestos desfasados antes de comitear:
  ```bash
  node script/build-frontend.mjs --check
  ```

---

### Paso 5: Tareas Programadas y Comandos CLI (Cron)

Si la funcionalidad requiere ejecución periódica o en segundo plano:
1. **Crear Comando**: `protected/commands/MiTareaCommand.php`
   ```php
   <?php
   class MiTareaCommand extends CConsoleCommand
   {
       public function run($args)
       {
           // Lógica de procesamiento
       }
   }
   ```
2. **Invocación desde el Cron**:
   ```bash
   php /var/www/html/mbilling/cron.php MiTarea
   ```

---

### Paso 6: Telefonía, Asterisk 20 y PJSIP

Para cualquier desarrollo que toque llamadas, troncales o numeración:

1. **Tecnología del canal saliente (según trunk y configuración)**:
   ```php
   // Ejemplo orientativo para un trunk PJSIP:
   $dialstr = "PJSIP/$destination@$trunkcode";
   // Otros flujos existentes construyen el canal desde $providertech.
   // No reemplazar globalmente dialstrings sin validar la ruta real.
   ```
   Asterisk 20/PJSIP es la referencia de instalaciones nuevas. Para cambios en llamadas, comprobar el protocolo realmente configurado, el flujo de routing y la compatibilidad antes de editar.
2. **Archivos de Llamada (`.call`)**:
   * Usar siempre el generador atómico:
     ```php
     $callFile = AsteriskAccess::buildCallFile($directives, $variables);
     AsteriskAccess::generateCallFile($callFile);
     ```
   * Esto escribe en `/var/spool/asterisk/outgoing/.magnusbilling-tmp/` y mueve atómicamente el archivo a `/var/spool/asterisk/outgoing/` para evitar que Asterisk lea archivos a medio escribir.
3. **Hook MassiveCall (`MassiveCallBeforeDial.php`)**:
   * Toda lógica previa a la salida de una llamada masiva debe integrarse en este archivo.
   * Rotación de Caller ID: solo para campañas con Caller ID `DYNAMIC` y solo entre los números activos del dueño de la campaña (`pkg_callerid.id_user`); un Caller ID fijo se respeta. Ver MB8-BE-003 en docs/engineering/BACKLOG.md.

---

## 5. Protocolo de Seguridad y Buenas Prácticas

1. **Prevención de Inyecciones SQL (PDO Obligatorio)**:
   * **NUNCA** concatenar variables en cadenas SQL.
   * Usar siempre consultas parametrizadas con `Yii::app()->db->createCommand()`:
     ```php
     $sql = "SELECT * FROM pkg_user WHERE username = :user AND activated = :act";
     $user = Yii::app()->db->createCommand($sql)
         ->bindValue(':user', $username, PDO::PARAM_STR)
         ->bindValue(':act', 1, PDO::PARAM_INT)
         ->queryRow();
     ```
2. **Saltos de Línea LF (Unix)**:
   * Todos los archivos de script (`.sh`, scripts bash) deben guardarse estrictamente con saltos de línea **LF (`\n`)**. NUNCA usar CRLF (`\r\n`), para prevenir el error `\r: command not found` en Linux.
3. **Compatibilidad PHP 8.x**:
   * Declarar propiedades de clase explícitamente (evitar propiedades dinámicas obsoletas en PHP 8.2+).
   * Validar nulos antes de acceder a índices (`$array['key'] ?? null`).
   * No usar funciones eliminadas como `each()` o `create_function()`.

---

## 6. Flujos de Diagnóstico y Depuración (Troubleshooting)

Cuando se presente un fallo o error en el sistema, consultar los logs en el siguiente orden de prioridad:

| Componente | Archivo de Log / Comando de Inspección | Qué buscar |
| :--- | :--- | :--- |
| **Backend Yii** | `/var/www/html/mbilling/protected/runtime/application.log` | Excepciones PHP, errores de SQL, stack traces de controllers. |
| **Frontend / Web** | DevTools del Navegador (`F12`) > Console & Network | Errores HTTP 500 en endpoints AJAX (`statusSystem/read`, etc.), 404 en manifiestos (`bootstrap.json`), y excepciones de ExtJS (`TypeError`). |
| **Asterisk CLI** | `asterisk -rvvvvv` | Fallos de marcado PJSIP, rechazos SIP (403, 404, 503), ejecución de AGI. |
| **Asterisk Log** | `/var/log/asterisk/full` | Registro histórico detallado de llamadas y CDRs. |
| **PJSIP Endpoints** | En Asterisk CLI: `pjsip show endpoints` / `pjsip show aors` | Registro y disponibilidad de troncales y extensiones. |
| **Servidor Web** | `/var/log/apache2/error.log` | Errores 500, bloqueos de `.htaccess`, fallos de PHP-FPM. |
| **Crons y Tareas** | `/var/log/syslog` o `journalctl -u cron -f` | Ejecución y salida de `cron.php MassiveCall` o tareas programadas. |

### Diagnóstico de Consola del Navegador y Filtrado de Ruido de Extensiones

Al depurar incidencias reportadas en la consola de JavaScript (`F12` > Console), el agente debe aplicar este criterio de discriminación inmediata:

1. **Errores de Extensiones de Terceros (Falsos Positivos - Externos al PBX)**:
   * **`chrome-extension://...`**: Recursos bloqueados por Manifest V3 de extensiones del usuario (grabadores de pantalla, Loom, bloqueadores de anuncios).
   * **`content-main.js` / `injectApolloEverywhere` / `TypeError: crypto.randomUUID is not a function`**: Ocurre cuando el panel web se accede mediante protocolo no seguro **HTTP** (`http://`). Los navegadores Chromium desactivan la API criptográfica nativa fuera de contextos seguros (HTTPS o localhost). Extensiones de terceros (como Apollo.io o grabadores) inyectadas en la página fallan al asumir que `crypto.randomUUID()` está disponible. Estos errores corren en el mundo aislado de la extensión y **NO afectan** la lógica del sistema.
   * **Regla Operativa**: Antes de atribuir un fallo a MagnusBilling, solicitar al usuario reproducir el escenario en una **Ventana de Incógnito (`Ctrl + Shift + N`)** sin extensiones activas o configurar certificado SSL (**HTTPS**).

2. **Errores Reales del Microloader de ExtJS**:
   * **`bootstrap.js:1 Failed to load resource: 404 (Not Found)`**: Indica que el microloader intentó cargar el manifiesto de contingencia `bootstrap.json` antes de inicializar el tema dinámico. El archivo `bootstrap.json` debe existir **siempre** en la raíz y ser regenerado junto con los 27 temas mediante `node script/build-frontend.mjs`.

---

## 6.1 Pruebas de regresión del backend

Hay tres scripts PHP sin dependencias externas. Ejecutarlos antes de comitear cambios en importación CSV, marcación masiva o Campaign Optimizer:

| Script | Qué cubre | Requisitos |
| :--- | :--- | :--- |
| `php script/test-csv-import-sql.php` | Que ni las cabeceras ni el delimitador del CSV lleguen al `LOAD DATA`. | Solo PHP (usa una BD simulada). |
| `php script/test-optimizer-db.php` | Auto-reproceso (con el optimizador en ACTIVE vuelven Pendiente, Enviado y AMD; sin él, solo Pendiente), alcance del reproceso manual, zona horaria por campaña, cupo con prefijo de troncal, hora real de despacho, `Reactivar`/`Restringir`, rotación de Caller ID, `LOAD DATA` real con campos entrecomillados y atribución de resultados al dueño de la campaña. También: modo OBSERVATION sin cambios en la campaña (horario, frecuencia, audio y zona horaria), cupo diario y su reserva, reservas abandonadas o canceladas, la línea de cron del optimizador y las migraciones 8.0.0.17 y 8.0.0.18 (estas se omiten si la máquina tiene crontab de root). De MassiveCall: que el lote de un minuto salga dentro del minuto (45, 100, 150 y 240 por minuto), que cada número salga por la troncal de su propia ruta (también en grupos de tipo 3 y 4), el orden en que se eligen los números, el máximo de sentencias SQL por número marcado y los avisos en `cron.log` (pasada saltada, números sin troncal activa). También que los números que el optimizador rechaza se repongan con otros en la misma pasada (con tope de rondas), que un número repetido en el lote respete el cupo diario, que lo que cambia mientras la pasada corre se respete (número reactivado por el reproceso, contacto restringido o suspendido; se simula con un trigger temporal `test_during_pass`), que los grupos de troncales aleatorios sigan repartiendo y que la búsqueda de números bloqueados (`pkg_restrict_phone`) use el índice con las mismas reglas. Las pruebas de sentencias por número y de filas leídas exigen que nada más use ese servidor MariaDB mientras corren. | MariaDB con `script/database.sql` cargado. **Borra filas** de las tablas de campañas: solo arranca si el `dbname` de `/etc/asterisk/res_config_mysql.conf` termina en `_test`. Nunca apuntarlo a producción. |
| `php script/test-acl-http.php` | Permisos por HTTP con sesiones reales (administrador completo, administrador limitado a grupos y cliente): lectura y cambios en el Campaign Optimizer, reproceso manual, descarga de grabaciones (coincidencia exacta del `uniqueid`, carpeta del dueño, sin copias temporales), `record.php` y que el parámetro `r` no sustituya la ruta. Del rol base del administrador limitado: que la lista estándar de cada módulo funcione sin tomarse por ataque (campañas, agendas, números, usuarios, grupos y llamadas con su total), que exportar, cambiar y borrar (por id, por varios ids y por filtro) no salgan de sus grupos, que no pueda mover un registro fuera de ellos ni crear usuarios en otros grupos, y que ni él ni un cliente enlacen a una campaña la agenda de otro. También: que un filtro que nombra otra tabla se rechace (era una inyección SQL), que el total de llamadas y el relanzado de callbacks respeten a cada rol (cliente, revendedor y administrador limitado) y que el administrador limitado no pueda cambiar los grupos ni quitarse su límite. También que un filtro que el servidor no entiende (sin tipo u operador) detenga el cambio, el borrado y el reproceso en vez de aplicarlos a todos los registros. | PHP con cURL y la misma base `_test`. Levanta su propio servidor web en `127.0.0.1`, **borra usuarios, grupos, campañas y CDR** y escribe en `/var/spool/asterisk/monitor`. Nunca en producción. |

El segundo ejecuta `cron.php MassiveCall` y `cron.php PhoneBooksReprocess` reales contra esa base y escribe archivos `.call` en `/var/spool/asterisk/outgoing`, así que debe correrse en una máquina sin Asterisk en servicio. No prueba Asterisk, AGI, cobro ni la interfaz.

---

## 7. Checklist Obligatorio del Agente antes de Finalizar una Tarea

Antes de entregar cualquier cambio al usuario o dar por concluida una tarea, el agente debe verificar cada uno de estos 8 puntos:

- [ ] **1. Rama Correcta**: El cambio está realizado y comiteado en la rama **`development`** (NUNCA en `source`, NUNCA directamente en `main`).
- [ ] **2. Sintaxis PHP**: Todo archivo PHP creado o modificado pasa la validación de sintaxis: `php -l <archivo.php>`.
- [ ] **3. Saltos de Línea**: Todos los archivos `.sh` tienen terminación **LF** sin caracteres de retorno de carro (`\r`).
- [ ] **4. Seguridad SQL**: Todas las consultas a base de datos utilizan binding de parámetros PDO (`:param`).
- [ ] **5. Compatibilidad Asterisk**: Verificar tecnología y dialstring del flujo real; PJSIP es la referencia de instalación nueva, no un reemplazo global automático.
- [ ] **6. Integridad de Migración**: Si se agregaron campos o tablas, están documentados y contemplados en `UpdateMysqlCommand.php` y `script/database.sql`.
- [ ] **7. Compilación y Manifiestos de Frontend**: Si se modificó algún archivo en `app/`, `classic/src/`, `resources/init.css` o `index.html`, se ejecutó `node script/build-frontend.mjs`, se verificó con `node script/build-frontend.mjs --check` (817 fuentes y 28 manifiestos sincronizados incluyendo `bootstrap.json`) y se comiteó el bundle compilado.
- [ ] **8. Push Remoto**: Los commits han sido subidos exitosamente a `origin development` en GitHub.
