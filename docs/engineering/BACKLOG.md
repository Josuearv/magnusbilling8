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
- **[PENDIENTE, también en upstream]** `BaseController::applyFilterToLimitedAdmin` añade una subconsulta que `SqlInject::sanitize` rechaza: las listas estándar del administrador limitado salen vacías y su IP queda en `pkg_firewall` tras tres lecturas. El límite depende además de `session['adminLimitUsers']`, que solo fija `authentication/check` (no la API).
- **[PENDIENTE, también en upstream]** `actionSave` y `actionDestroy` genéricos no comprueban al administrador limitado: puede editar o borrar agendas, números y campañas de otros grupos por id, y `campaign/save` permite cambiar el dueño de una campaña ajena.
- **[PENDIENTE]** `record.php` sigue sin autenticación: quien conozca usuario y `uniqueid` descarga la grabación. Requiere decidir restricción por IP o firma entre servidores.
- **[PENDIENTE]** `CallArchiveController` (búsqueda y descarga múltiple de grabaciones archivadas) no se revisó a fondo y arma el archivo en la carpeta web. La descarga múltiple de `CallController` vacía `/usr/local/src/magnus/monitor` en cada uso.
- **[NOTA DE DESPLIEGUE]** las grabaciones se buscan solo en la carpeta del dueño de la llamada: si se renombra una cuenta hay que renombrar su carpeta en `/var/spool/asterisk/monitor`. Los servidores remotos deben actualizar `record.php` para la coincidencia exacta.

P0 = alto impacto potencial en datos/llamadas/release; P1 = impacto visual/funcional notable. Priorización no significa que el defecto esté confirmado. Cada ticket debe partir de [WORKFLOW.md](WORKFLOW.md).
