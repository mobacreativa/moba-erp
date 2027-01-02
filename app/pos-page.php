<!doctype html>
<html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><?= moba_app_meta() ?><title>POS · MOBA ERP</title><link rel="stylesheet" href="/erp.css?v=20270102b"><script src="/pos.js?v=20261218" defer></script></head>
<body class="pos-body"><?= moba_sidebar($actor,'pos') ?><main><header><p class="eyebrow">PUNTO DE VENTA</p><h1>POS</h1><p id="notice" role="status" aria-live="polite">Cargando…</p></header>
<nav class="toolbar pos-tabs" aria-label="Secciones del POS"><button type="button" data-tab="sell" aria-pressed="true">Venta</button><button type="button" data-tab="sales" aria-pressed="false">Ventas del día</button><button type="button" data-tab="config" aria-pressed="false" hidden>Productos y ticket</button></nav>
<section id="content"></section></main>
<dialog id="editor" aria-labelledby="editor-title"><form id="editform"><div id="fields"></div><p id="formerror" class="error" role="alert" hidden></p><footer><button type="button" id="cancel">Cancelar</button><button type="submit">Guardar</button></footer></form></dialog>
<section id="ticket"></section></body></html>
