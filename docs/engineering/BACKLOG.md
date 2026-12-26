# Backlog de investigación — 30 de octubre de 2026

Base de observación: `development` SHA `d628fa158bd95cfb1a5da450c3ddf4d473e6807f`. Este archivo **no acredita errores solucionados ni pruebas en servidor**. Confirmar situación antes de crear un fix.

## MB8-UI-001 · Campos, checkbox y toolbars (P1)

- **[OBSERVADO EN CAPTURA]** apariencia inconsistente en grid/checkbox, espaciado y formulario CallerID/Users.
- **[CODIGO]** `classic/src/ux/grid/Panel.js` usa `Ext.selection.CheckboxModel`; `classic/src/view/callerid/Form.js` usa `userlookup` y `booleancombo`; `resources/init.css` contiene reglas `!important` amplias sobre Ext JS.
- **[HIPOTESIS]** cascada, sprite del tema, geometría de layout o cache; **sin causa demostrada**.
- **[PENDIENTE]** browser autenticado, computed CSS, ruta de assets, antes/después, CRUD y al menos dos temas.

## MB8-FE-002 · Bundle y boot (P1)

- **[CODIGO/DOC]** `script/build-frontend.mjs` genera bundle/manifiestos; `ia-docs/playbooks/frontend_boot.md` registra incidencias 404/boot.
- **[PENDIENTE]** comprobar SHA desplegado, asset/version real, consola, fonts y sesión autenticada. El boot mock no valida UX.

- **[CORREGIDO 2026-12-26, P0]** El bundle no incluía 33 archivos de `classic/src/overrides`. Sin `Overrides.ux.grid.FiltersFeature` ni `SearchField`, ninguna lista enviaba bien sus filtros: el reproceso, el cambio masivo y "Borrar todo" con filtro actuaban sobre todos los registros. Se añadieron a `script/frontend-sources.json`, y `build-frontend.mjs` (también con `--check`) falla si falta alguno. Además el servidor rechaza un filtro sin tipo u operador en toda acción que no sea leer. Comprobado en navegador real en Números (menú de columna, buscador y botón Reprocesar); los 91 módulos se abren igual que antes. El resto de filtros no se probó uno por uno.
- **[LECCIÓN]** Las pruebas de permisos llaman al servidor directamente y no ven lo que envía el panel: un cambio en listas o filtros se prueba con el panel abierto.

## MB8-BE-003 · Rotación Caller ID (P0 para investigación)

- **[CODIGO]** `protected/commands/MassiveCallBeforeDial.php` contiene una condición que puede elegir un Caller ID aleatorio con cualquier valor no vacío y una consulta sin filtro explícito por propietario.
- **[RIESGO HIPOTÉTICO]** reemplazo de Caller ID fijo y uso cruzado de números.
- **[DECISION 2026-12-24, propietario del fork]** solo rota una campaña cuyo Caller ID es `DYNAMIC`, y únicamente entre los Caller ID activos de su dueño (`pkg_callerid.id_user`). Un Caller ID fijo se respeta. Si el dueño no tiene números, la llamada sale sin Caller ID.
- **[OBSERVADO]** `php script/test-optimizer-db.php` (MariaDB de prueba, sin Asterisk): escenarios DYNAMIC con números propios, fijo, y DYNAMIC sin números con 30 números de otro cliente; se verifica la línea `Callerid:` de los archivos `.call`.
- **[PENDIENTE]** llamada real en laboratorio (presentación del Caller ID por el trunk) y revisar en producción qué campañas dependían del reemplazo de un Caller ID fijo o de números cargados bajo otro usuario antes de desplegar.

## MB8-BE-004 · Resultado de CampaignOptimizer (P1)

- **[CODIGO]** `protected/commands/CampaignOptimizerCommand.php` registra `FAILED` ante excepción y termina con retorno `0`.
- **[PENDIENTE]** contrato del job runner, inyección de fallo controlado y prueba de exit code/alerta.

## MB8-OPS-005 · Divergencia de ramas y updater (P0 para deploy)

- **[CODIGO]** `protected/commands/update.sh` obtiene `main` y hace `git reset --hard origin/main`.
- **[OBSERVADO GITHUB]** `development` contiene trabajo propio; no asumir sincronía con `main` ni con el servidor.
- **[PENDIENTE]** política de release aprobada, rama/commit real instalado y reversión probada.

## MB8-SEC-006 · Administrador limitado a grupos, y grabaciones (P0)

- **[CORREGIDO 2026-12-24]** Campaign Optimizer, reproceso manual y descarga de grabaciones respetan el límite del administrador restringido a grupos (`pkg_group_user_group`); el parámetro `r` ya no puede sustituir la ruta; `record.php` no usa shell y exige el `uniqueid` exacto. Ver `protected/components/CampaignAccess.php`, `CampaignScopedController.php` y `RecordingLocator.php`.
- **[OBSERVADO]** `php script/test-acl-http.php` (sesiones reales por HTTP contra MariaDB de prueba, sin Asterisk).
- **[CORREGIDO 2026-12-25]** Rol base del administrador limitado: el límite se escribe en el filtro con parámetro enlazado y `SqlInject::trust()` deja pasar solo ese texto exacto (ya no hay listas vacías ni bloqueo de IP); vale en listas, totales, exportaciones y cambios o borrados por filtro. `actionSave` y `actionDestroy` rechazan registros fuera de sus grupos y comprueban el resultado antes de confirmar (nuevo dueño, nueva agenda, nuevo grupo). El límite se lee de la base en cada petición (`CampaignAccess::limitedAdminGroup()`), no solo de `session['adminLimitUsers']`. `campaign/save` ya no deja a clientes ni a administradores limitados enlazar agendas ajenas. Cada módulo declara su dueño en `limitedAdminCondition()`.
- **[COMPORTAMIENTO]** Para un administrador limitado, un módulo cuya tabla no tiene dueño (`id_user`) y que no está en `Controller::$nofilterPerAdminGroup` sale vacío y no admite cambios: `alarm`, `callOnlineChart`, `callSummaryDayTrunk`, `callSummaryMonthDid`, `callSummaryMonthTrunk`, `callSummaryPerDay`, `callSummaryPerMonth`, `callSummaryPerTrunk`, `campaignLog`, `campaignPollInfoChart`, `didHistory`, `groupModule`, `holidays`, `providerCNL`, `rateProvider`, `trunkGroup`, `trunkSipCodes`. Requiere decidir cuáles deben quedar exentos. Tampoco ve ni puede tomar registros sin dueño (p. ej. DID libres).
- **[CORREGIDO 2026-12-25, tras revisión independiente]** (1) Inyección SQL para cualquier usuario con sesión: el filtro de tipo `list` con `tableRelated` escribía tabla y columnas de la petición en la consulta (se leyó `pkg_user` completo desde `phoneNumber/csv`). El panel nunca lo envía; ahora se rechaza en `BaseController::createCondition` y en la copia de `CallFailedController`. (2) `call/getTotal` y `callArchive/getTotal` sumaban las llamadas de todos los grupos. (3) Un administrador limitado podía quitarse su límite desde `groupUserGroup/save` y cambiar cualquier grupo: `groupUser`, `groupUserGroup` y `groupModule` quedan de solo lectura para él (`Controller::$readOnlyForLimitedAdmin`). (4) `callBack/reprocesar` no aplicaba ningún límite: un cliente relanzaba los callbacks de todos.
- **[PENDIENTE]** El resto de módulos exentos (`module`, `configuration`, `plan`, `trunk`, `servers`...) no lleva límite: lo que un administrador limitado puede hacer en ellos depende solo de los permisos de su grupo. Las acciones propias de cada controlador no se auditaron una por una; las que ya comprobaban `adminLimitUsers` ahora reciben el valor en toda petición. `callSummaryDayUser/exportCsvCalls` y `callSummaryPerUser/exportCsvCalls` no llevan el límite (hoy fallan en PHP 8 por una expresión regular inválida). No probado con llave de API ni con controladores de `overrides/`.
- **[PENDIENTE, señalado por la revisión]** `CallController::createCondition`, en su rama para exportar CSV, arma condiciones de texto y fecha pegando el valor entre comillas (con tope de 25 caracteres) y sin lista de campos permitidos. No se verificó si es explotable.
- **[PENDIENTE, mismo origen]** Otros filtros que el servidor escribe con subconsulta siguen rechazados por `SqlInject::sanitize`: `ServicesController::extraFilterCustom` (clientes), `DidController::extraFilterCustomAgent` y `PhoneNumberController::extraFilterCustomAgent` al exportar (revendedores). No verificado por HTTP.
- **[PENDIENTE]** `record.php` sigue sin autenticación: quien conozca usuario y `uniqueid` descarga la grabación. Requiere decidir restricción por IP o firma entre servidores.
- **[PENDIENTE]** `CallArchiveController` (búsqueda y descarga múltiple de grabaciones archivadas) no se revisó a fondo y arma el archivo en la carpeta web. La descarga múltiple de `CallController` vacía `/usr/local/src/magnus/monitor` en cada uso.
- **[NOTA DE DESPLIEGUE]** las grabaciones se buscan solo en la carpeta del dueño de la llamada: si se renombra una cuenta hay que renombrar su carpeta en `/var/spool/asterisk/monitor`. Los servidores remotos deben actualizar `record.php` para la coincidencia exacta.

P0 = alto impacto potencial en datos/llamadas/release; P1 = impacto visual/funcional notable. Priorización no significa que el defecto esté confirmado. Cada ticket debe partir de [WORKFLOW.md](WORKFLOW.md).
