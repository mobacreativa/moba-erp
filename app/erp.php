<!doctype html>

<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?= moba_app_meta() ?><title>MOBA ERP · Presupuestos</title><link rel="stylesheet" href="/erp.css?v=20270102b"><script src="/erp.js?v=20261214c" defer></script></head>

<body><?= moba_sidebar($actor,'home',true) ?><main><header><button type="button" id="go-back" hidden>← Volver</button><p class="eyebrow">TU TALLER, ORGANIZADO</p><h1 id="title">Inicio</h1><p id="notice" role="status" aria-live="polite">Cargando datos…</p></header><section id="content"></section></main><dialog id="editor"><form id="editform"><div id="fields"></div><footer><button type="button" id="cancel">Cancelar</button><button type="submit" class="primary">Guardar</button></footer></form></dialog><dialog id="viewer" aria-labelledby="viewer-title"><div id="viewer-content"></div><footer><button type="button" id="viewer-close">Cerrar</button><button type="button" id="viewer-edit" class="primary">Editar</button></footer></dialog><section id="print"></section></body></html>

