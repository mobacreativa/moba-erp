'use strict';
// Punto de venta (POS): venta rápida con botones, cobro con tarjeta o efectivo (con cambio) y ticket térmico.
const $ = id => document.getElementById(id);
const esc = v => String(v ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
const eur = cents => new Intl.NumberFormat('es-ES', {style:'currency', currency:'EUR'}).format((cents || 0) / 100);
const num = cents => new Intl.NumberFormat('es-ES', {minimumFractionDigits:2, maximumFractionDigits:2}).format((cents || 0) / 100);
const toCents = text => { const s = String(text ?? '').trim().replace(/\s|€/g, '').replace(',', '.'); return /^\d{1,7}(\.\d{1,2})?$/.test(s) ? Math.round(parseFloat(s) * 100) : null; };
const payments = {card:'Tarjeta', cash:'Efectivo'};
let data, tab = 'sell', payment = 'card', cashGiven = '', lastSale = null, salesDate = '', editing = null;
const cart = new Map(); // id de producto → cantidad

function notice(text, error = false) { $('notice').textContent = text; $('notice').className = error ? 'error' : 'success'; }
async function api(action, payload, file) {
  let options = {};
  if (payload !== undefined) {
    const body = new FormData(); body.append('csrf', data.csrf); body.append('payload', JSON.stringify(payload));
    if (file) body.append('file', file);
    options = {method:'POST', body};
  }
  const response = await fetch('/?api=' + action, options); let result;
  try { result = await response.json(); } catch { throw Error('Respuesta inesperada. Comprueba la sesión y vuelve a intentarlo.'); }
  if (!result.ok) throw Error(result.error || 'No se pudo completar la operación.');
  return result.data;
}
async function load() { data = await api('pos_load'); }
const img = (p, cls) => p.image ? `<img class="${cls}" src="/?api=pos_image&amp;key=${encodeURIComponent(p.image)}" alt="" loading="lazy" decoding="async">` : `<span class="${cls} pos-noimg" aria-hidden="true">${esc(p.name.trim().slice(0, 2).toUpperCase())}</span>`;
const product = id => data.products.find(p => p.id === id);
const cartTotal = () => [...cart].reduce((t, [id, q]) => t + (product(id)?.price_cents || 0) * q, 0);

function render() {
  document.querySelectorAll('[data-tab]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.tab === tab)));
  if (tab === 'sell') sell(); else if (tab === 'sales') sales(); else config();
}

// ---- Venta ---------------------------------------------------------------------------------------
function sell() {
  const items = data.products.filter(p => p.active);
  const company = data.settings.company;
  $('content').innerHTML = `${!company.name || !company.tax_id ? `<p class="error">Faltan el nombre o el NIF de la empresa para el ticket. ${data.actor.role === 'admin' ? 'Complétalos en <a href="/?view=erp&amp;section=configuration">Configuración general → Datos de empresa</a>.' : 'Pide a un administrador que los complete.'}</p>` : ''}
  <div class="pos">
    <section class="pos-products" aria-label="Productos">${items.map(p => `<button type="button" class="pos-tile" data-add="${p.id}" aria-label="Añadir ${esc(p.name)}, ${esc(eur(p.price_cents))}">${img(p, 'pos-img')}<span class="pos-name">${esc(p.name)}</span><span class="pos-price">${eur(p.price_cents)}</span><span class="pos-count" data-count="${p.id}" aria-hidden="true"></span></button>`).join('')
      || `<p class="muted">No hay productos en el POS. ${data.actor.role === 'admin' ? 'Añádelos en <strong>Productos y ticket</strong>.' : 'Pide a un administrador que los configure.'}</p>`}</section>
    <section class="pos-cart card" aria-label="Venta actual" id="cart"></section>
  </div>`;
  renderCart();
}
function renderCart() {
  const total = cartTotal();
  const given = toCents(cashGiven);
  const enough = payment === 'card' || (given !== null && given >= total);
  const lines = [...cart].filter(([id]) => product(id));
  $('cart').innerHTML = `<h2>Venta actual</h2>
    ${lines.length ? `<ul class="cart-lines">${lines.map(([id, q]) => { const p = product(id); return `<li><div class="cart-name">${esc(p.name)}<small>${eur(p.price_cents)} / ud.</small></div>
      <div class="qty" role="group" aria-label="Cantidad de ${esc(p.name)}"><button type="button" data-dec="${id}" aria-label="Quitar una unidad de ${esc(p.name)}">−</button><input type="number" inputmode="numeric" min="1" max="999" step="1" value="${q}" data-qty="${id}" aria-label="Unidades de ${esc(p.name)}"><button type="button" data-inc="${id}" aria-label="Añadir una unidad de ${esc(p.name)}">+</button></div>
      <strong class="cart-line-total">${eur(p.price_cents * q)}</strong><button type="button" class="cart-remove" data-remove="${id}" aria-label="Eliminar ${esc(p.name)} de la venta">×</button></li>`; }).join('')}</ul>`
      : '<p class="muted">Pulsa un producto para añadirlo.</p>'}
    <p class="pos-total"><span>Total</span><strong id="pos-total">${eur(total)}</strong></p>
    <div class="pay-methods" role="group" aria-label="Forma de pago">${Object.entries(payments).map(([k, label]) => `<button type="button" data-pay="${k}" aria-pressed="${payment === k}">${label}</button>`).join('')}</div>
    ${payment === 'cash' ? `<label class="cash-given">Entrega el cliente<input id="cash-given" inputmode="decimal" autocomplete="off" placeholder="0,00" value="${esc(cashGiven)}"></label>
      <div class="quick-cash" role="group" aria-label="Importes rápidos"><button type="button" data-cash="exact">Importe exacto</button>${[5, 10, 20, 50].map(v => `<button type="button" data-cash="${v}">${v} €</button>`).join('')}</div>
      <p class="change" id="change" aria-live="polite">${changeText(total, given)}</p>` : ''}
    <div class="cart-actions"><button type="button" data-act="clear" ${lines.length ? '' : 'disabled'}>Vaciar</button><button type="button" class="primary pos-charge" data-act="charge" ${lines.length && enough ? '' : 'disabled'}>Cobrar e imprimir</button></div>
    ${lastSale ? `<p class="muted last-sale">Última venta: ${esc(lastSale.number)} · ${eur(lastSale.total_cents)}${lastSale.voided_at ? ' · <span class="tag tag-void">Anulado</span>' : ''} <button type="button" data-reprint="${lastSale.id}">Reimprimir</button>${data.actor.role === 'admin' && !lastSale.voided_at ? ` <button type="button" class="danger" data-void="${lastSale.id}">Anular</button>` : ''}</p>` : ''}`;
  document.querySelectorAll('[data-count]').forEach(el => { const q = cart.get(Number(el.dataset.count)) || 0; el.textContent = q ? q : ''; el.hidden = !q; });
}
function changeText(total, given) {
  if (!total) return '';
  if (given === null) return 'Introduce el importe que entrega el cliente.';
  return given >= total ? `Cambio: <strong>${eur(given - total)}</strong>` : `<span class="missing">Faltan ${eur(total - given)}</span>`;
}
function setQty(id, q) { q = Math.max(0, Math.min(999, Math.floor(Number(q) || 0))); if (q) cart.set(id, q); else cart.delete(id); renderCart(); }

async function charge(button) {
  const total = cartTotal();
  if (!cart.size || !total) return;
  button.disabled = true;
  try {
    const sale = await api('pos_sale', {lines: [...cart].map(([product_id, quantity]) => ({product_id, quantity})), payment, cash_given: payment === 'cash' ? cashGiven : null});
    if (sale.total_cents !== total) notice('Atención: el total se ha recalculado con los precios actuales.', true);
    else notice(`Venta ${sale.number} registrada: ${eur(sale.total_cents)}${sale.change_cents ? ` · cambio ${eur(sale.change_cents)}` : ''}.`);
    lastSale = sale; cart.clear(); cashGiven = ''; payment = 'card';
    renderCart();
    printTicket(sale);
  } catch (e) { notice(e.message, true); button.disabled = false; }
}

// ---- Ticket ---------------------------------------------------------------------------------------
function ticketHtml(sale) {
  const c = data.settings.company;
  const [d, t] = sale.created_at.split(' ');
  const date = d.split('-').reverse().join('/') + ' ' + t.slice(0, 5);
  const voided = sale.voided_at ? `<div class="t-center t-void">*** TICKET ANULADO ***<br><span class="t-small">${esc(sale.voided_at.slice(0, 16).split(' ')[0].split('-').reverse().join('/') + ' ' + sale.voided_at.slice(11, 16))} · ${esc(sale.void_reason || '')}</span></div><hr>` : '';
  return `${voided}<div class="t-center"><strong class="t-company">${esc(c.name || 'MOBA Creativa')}</strong>${c.tax_id ? `<br>NIF: ${esc(c.tax_id)}` : ''}${c.address ? `<br>${esc(c.address)}` : ''}${c.phone ? `<br>Tel. ${esc(c.phone)}` : ''}</div>
    <hr><div class="t-center"><strong>FACTURA SIMPLIFICADA</strong><br>Nº ${esc(sale.number)}<br>${esc(date)}</div><hr>
    ${sale.lines.map(l => `<div class="t-row"><span>${l.quantity} x ${esc(l.name)}</span><span>${num(l.total_cents)}</span></div>${l.quantity > 1 ? `<div class="t-sub">${num(l.unit_cents)} € / ud.</div>` : ''}`).join('')}
    <hr><div class="t-row t-total"><span>TOTAL</span><span>${eur(sale.total_cents)}</span></div>
    ${sale.vat.map(v => { const r = String(v.rate).replace('.', ','); return `<div class="t-row t-small"><span>Base imponible ${r} %</span><span>${num(v.base_cents)}</span></div><div class="t-row t-small"><span>Cuota IVA ${r} %</span><span>${num(v.tax_cents)}</span></div>`; }).join('')}
    <div class="t-small">IVA incluido</div><hr>
    <div class="t-row"><span>Pago</span><span>${payments[sale.payment]}</span></div>
    ${sale.payment === 'cash' ? `<div class="t-row"><span>Entregado</span><span>${eur(sale.cash_given_cents)}</span></div><div class="t-row"><span>Cambio</span><span>${eur(sale.change_cents)}</span></div>` : ''}
    <hr>${data.settings.footer ? `<div class="t-center t-footer">${esc(data.settings.footer)}</div>` : ''}<div class="t-center t-small">Atendido por ${esc(sale.user_name)}</div>`;
}
// Texto plano para RawBT (impresora térmica por USB/Bluetooth/red en Android): 48 columnas en 80 mm, 32 en 58 mm.
function ticketText(sale) {
  const W = data.settings.ticket_width === '58' ? 32 : 48, c = data.settings.company, out = [];
  const clip = v => String(v ?? '').replace(/\s+/g, ' ').trim();
  const wrap = text => { const lines = []; let line = ''; for (const w of clip(text).split(' ')) { if (line && (line + ' ' + w).length > W) { lines.push(line); line = ''; } line = line ? line + ' ' + w : w; while (line.length > W) { lines.push(line.slice(0, W)); line = line.slice(W); } } if (line) lines.push(line); return lines; };
  const center = text => wrap(text).forEach(l => out.push(' '.repeat(Math.floor((W - l.length) / 2)) + l));
  const row = (left, right) => { right = clip(right); const lines = wrap(left); const last = lines.pop() || ''; lines.forEach(l => out.push(l));
    if (last.length + 1 + right.length <= W) out.push(last + ' '.repeat(W - last.length - right.length) + right); else { out.push(last); out.push(' '.repeat(W - right.length) + right); } };
  const hr = () => out.push('-'.repeat(W));
  const fdate = v => v.slice(0, 10).split('-').reverse().join('/') + ' ' + v.slice(11, 16);
  if (sale.voided_at) { center('*** TICKET ANULADO ***'); center(fdate(sale.voided_at) + ' · ' + (sale.void_reason || '')); hr(); }
  center((c.name || 'MOBA Creativa').toUpperCase()); if (c.tax_id) center('NIF: ' + c.tax_id); if (c.address) center(c.address); if (c.phone) center('Tel. ' + c.phone);
  hr(); center('FACTURA SIMPLIFICADA'); center('Nº ' + sale.number); center(fdate(sale.created_at)); hr();
  sale.lines.forEach(l => { row(`${l.quantity} x ${l.name}`, num(l.total_cents)); if (l.quantity > 1) out.push('   ' + num(l.unit_cents) + ' € / ud.'); });
  hr(); row('TOTAL', eur(sale.total_cents));
  sale.vat.forEach(v => { const r = String(v.rate).replace('.', ','); row(`Base imponible ${r} %`, num(v.base_cents)); row(`Cuota IVA ${r} %`, num(v.tax_cents)); });
  out.push('IVA incluido'); hr(); row('Pago', payments[sale.payment]);
  if (sale.payment === 'cash') { row('Entregado', eur(sale.cash_given_cents)); row('Cambio', eur(sale.change_cents)); }
  hr(); if (data.settings.footer) data.settings.footer.split(/\r?\n/).forEach(center); center('Atendido por ' + sale.user_name);
  return out.join('\n').replace(/\u00a0|\u202f/g, ' ') + '\n\n\n\n';
}
const printerKey = 'moba-pos-printer';
function printerMode() { try { return localStorage.getItem(printerKey) === 'rawbt' ? 'rawbt' : 'browser'; } catch { return 'browser'; } }
function printTicket(sale) {
  if (printerMode() === 'rawbt') {
    // Abre la app RawBT con el texto del ticket; imprime directamente, sin el diálogo de impresión de Chrome.
    location.href = 'intent:' + encodeURIComponent(ticketText(sale)) + '#Intent;scheme=rawbt;package=ru.a402d.rawbtprinter;end;';
    return;
  }
  const t = $('ticket');
  t.className = 'w' + (data.settings.ticket_width === '58' ? '58' : '80');
  t.innerHTML = ticketHtml(sale);
  setTimeout(() => window.print(), 50);
}

// ---- Ventas del día --------------------------------------------------------------------------------
async function sales() {
  salesDate ||= data.settings.today;
  $('content').innerHTML = '<p class="muted">Cargando…</p>';
  let r;
  try { r = await api('pos_sales&date=' + encodeURIComponent(salesDate)); } catch (e) { $('content').innerHTML = `<p class="error">${esc(e.message)}</p>`; return; }
  if (tab !== 'sales') return;
  const all = r.totals.card + r.totals.cash;
  $('content').innerHTML = `<div class="toolbar"><label>Día<input type="date" id="sales-date" value="${esc(salesDate)}"></label></div>
    <div class="grid"><article>Ventas<b>${r.totals.count}</b>${r.totals.voided ? `<small>${r.totals.voided} anulada${r.totals.voided === 1 ? '' : 's'} (no cuentan)</small>` : ''}</article><article>Tarjeta<b>${eur(r.totals.card)}</b></article><article>Efectivo<b>${eur(r.totals.cash)}</b></article><article>Total<b>${eur(all)}</b></article></div>
    <div class="card scroll"><table><thead><tr><th>Ticket</th><th>Hora</th><th>Productos</th><th>Pago</th><th>Total</th><th></th></tr></thead><tbody>
    ${r.sales.map(s => `<tr class="${s.voided_at ? 'voided' : ''}"><td>${esc(s.number)}${s.voided_at ? `<small><span class="tag tag-void">Anulado</span> ${esc(s.void_reason || '')} · ${esc(s.voided_by || '')}</small>` : ''}</td><td>${esc(s.created_at.slice(11, 16))}</td><td>${s.lines.map(l => `${l.quantity} x ${esc(l.name)}`).join('<br>')}</td><td>${payments[s.payment]}</td><td class="money">${eur(s.total_cents)}</td><td><button type="button" data-reprint="${s.id}">Reimprimir</button>${data.actor.role === 'admin' && !s.voided_at ? ` <button type="button" class="danger" data-void="${s.id}">Anular</button>` : ''}</td></tr>`).join('') || '<tr><td colspan="6">No hay ventas este día.</td></tr>'}
    </tbody></table></div>`;
  sales.cache = new Map(r.sales.map(s => [s.id, s]));
}

// ---- Configuración (administración) --------------------------------------------------------------------
function config() {
  const s = data.settings;
  $('content').innerHTML = `<div class="toolbar"><button type="button" class="primary" data-act="new-product">+ Añadir producto</button></div>
    <div class="card scroll"><table><thead><tr><th>Producto</th><th>Precio (IVA incl.)</th><th>IVA</th><th>Orden</th><th>Estado</th><th></th></tr></thead><tbody>
    ${data.products.map(p => `<tr><td>${img(p, 'thumb')}<strong>${esc(p.name)}</strong></td><td class="money">${eur(p.price_cents)}</td><td>${String(p.vat).replace('.', ',')} %</td><td>${p.position}</td><td>${p.active ? 'Activo' : 'Inactivo'}</td><td><button type="button" data-edit="${p.id}">Editar</button> <button type="button" class="danger" data-delete-product="${p.id}" aria-label="Eliminar ${esc(p.name)}">Eliminar</button></td></tr>`).join('') || '<tr><td colspan="6">Todavía no hay productos en el POS.</td></tr>'}
    </tbody></table></div>
    <form class="card" id="ticket-settings"><h2>Ticket</h2><p class="muted">La cabecera usa los datos de <a href="/?view=erp&amp;section=configuration">Configuración general → Datos de empresa</a>: ${s.company.name ? esc(s.company.name) + (s.company.tax_id ? ' · ' + esc(s.company.tax_id) : ' · <strong>falta el NIF</strong>') : '<strong>sin completar</strong>'}.</p>
      <div class="fields"><label>Ancho del papel<select name="ticket_width" aria-label="Ancho del papel"><option value="80" ${s.ticket_width === '80' ? 'selected' : ''}>80 mm</option><option value="58" ${s.ticket_width === '58' ? 'selected' : ''}>58 mm</option></select></label>
      <label>Impresora en este dispositivo<select id="printer-mode" aria-label="Impresora en este dispositivo"><option value="browser" ${printerMode() === 'browser' ? 'selected' : ''}>Diálogo de impresión del navegador</option><option value="rawbt" ${printerMode() === 'rawbt' ? 'selected' : ''}>Directa con la app RawBT (Android)</option></select></label>
      <label class="full">Pie del ticket<textarea name="footer" rows="2" maxlength="300">${esc(s.footer)}</textarea></label></div>
      <div class="form-actions"><button type="button" data-act="test-ticket">Imprimir ticket de prueba</button><button type="submit" class="primary">Guardar ajustes</button></div></form>`;
}
function voidDialog(sale) {
  editing = {mode: 'void', sale};
  $('fields').innerHTML = `<h2 id="editor-title">Anular ticket ${esc(sale.number)}</h2>
    <p>${eur(sale.total_cents)} · ${payments[sale.payment]} · ${esc(sale.created_at.slice(11, 16))}<br>${sale.lines.map(l => `${l.quantity} x ${esc(l.name)}`).join(', ')}</p>
    <p class="muted">El ticket se conserva con su número (la numeración no puede tener huecos), queda marcado como anulado y deja de contar en los totales. Si se cobró de verdad, devuelve el importe al cliente.</p>
    <label class="full">Motivo de la anulación<textarea name="reason" rows="2" required minlength="3" maxlength="255" placeholder="Por ejemplo: ticket de prueba, error al cobrar…"></textarea></label>`;
  $('formerror').hidden = true;
  $('editform').querySelector('button[type=submit]').textContent = 'Anular ticket';
  $('editor').showModal();
}
function productDialog(p = {active: true, vat: 21, position: 0}) {
  $('editform').querySelector('button[type=submit]').textContent = 'Guardar';
  editing = p;
  $('fields').innerHTML = `<h2 id="editor-title">${p.id ? 'Editar producto del POS' : 'Nuevo producto del POS'}</h2><div class="fields">
    <label class="full">Nombre<input name="name" required maxlength="120" value="${esc(p.name || '')}"></label>
    <label>Precio con IVA (€)<input name="price" required inputmode="decimal" value="${p.price_cents != null ? num(p.price_cents) : ''}"></label>
    <label>IVA<select name="vat" aria-label="IVA">${[21, 10, 4, 0].map(v => `<option value="${v}" ${Number(p.vat) === v ? 'selected' : ''}>${v} %</option>`).join('')}</select></label>
    <label>Orden (menor primero)<input name="position" type="number" step="1" value="${p.position ?? 0}"></label>
    <label class="full">Imagen (JPG, PNG o WebP, máx. 5 MB)<input name="image" type="file" accept="image/jpeg,image/png,image/webp"></label>
    ${p.image ? `<div class="full">${img(p, 'model-image')}</div>` : ''}
    <label class="full"><input name="active" type="checkbox" ${p.active ? 'checked' : ''}> Activo (visible en la venta)</label></div>`;
  $('formerror').hidden = true;
  $('editor').showModal();
}

// ---- Eventos ---------------------------------------------------------------------------------------
document.addEventListener('click', async e => {
  const b = e.target.closest('button'); if (!b) return;
  try {
    if (b.dataset.tab) { tab = b.dataset.tab; notice(''); render(); return; }
    if (b.dataset.add) { const id = Number(b.dataset.add); setQty(id, (cart.get(id) || 0) + 1); return; }
    if (b.dataset.inc) { const id = Number(b.dataset.inc); setQty(id, (cart.get(id) || 0) + 1); return; }
    if (b.dataset.dec) { const id = Number(b.dataset.dec); setQty(id, (cart.get(id) || 0) - 1); return; }
    if (b.dataset.remove) { setQty(Number(b.dataset.remove), 0); return; }
    if (b.dataset.pay) { payment = b.dataset.pay; if (payment === 'card') cashGiven = ''; renderCart(); if (payment === 'cash') $('cash-given').focus(); return; }
    if (b.dataset.cash) { cashGiven = b.dataset.cash === 'exact' ? num(cartTotal()) : String(b.dataset.cash); renderCart(); return; }
    if (b.dataset.reprint) { const id = Number(b.dataset.reprint); const s = lastSale?.id === id ? lastSale : sales.cache?.get(id); if (s) printTicket(s); return; }
    if (b.dataset.void) { const id = Number(b.dataset.void); const s = lastSale?.id === id ? lastSale : sales.cache?.get(id); if (s) voidDialog(s); return; }
    if (b.dataset.deleteProduct) {
      const p = data.products.find(x => x.id === Number(b.dataset.deleteProduct)); if (!p) return;
      if (!confirm(`¿Eliminar «${p.name}» del POS?\n\nSe borra definitivamente junto con su imagen. Los tickets ya emitidos no cambian. Si solo quieres ocultarlo, edítalo y desmarca «Activo».`)) return;
      b.disabled = true;
      await api('pos_product_delete', {id: p.id}); cart.delete(p.id);
      await load(); render(); notice(`Producto «${p.name}» eliminado.`); return;
    }
    if (b.dataset.edit) { productDialog(data.products.find(p => p.id === Number(b.dataset.edit))); return; }
    if (b.dataset.act === 'new-product') { productDialog(); return; }
    if (b.dataset.act === 'clear') { cart.clear(); cashGiven = ''; renderCart(); return; }
    if (b.dataset.act === 'charge') { await charge(b); return; }
    if (b.dataset.act === 'test-ticket') {
      printTicket({id: 0, number: 'PRUEBA', created_at: new Date().toLocaleString('sv-SE').slice(0, 16), user_name: data.actor.name, payment: 'cash', total_cents: 1250, cash_given_cents: 2000, change_cents: 750,
        lines: [{name: 'Producto de prueba', quantity: 2, unit_cents: 625, total_cents: 1250, vat: 21}], vat: [{rate: 21, base_cents: 1033, tax_cents: 217, total_cents: 1250}]}); return;
    }
  } catch (err) { notice(err.message, true); }
});
document.addEventListener('input', e => {
  if (e.target.id === 'cash-given') {
    cashGiven = e.target.value;
    const total = cartTotal(), given = toCents(cashGiven);
    $('change').innerHTML = changeText(total, given);
    document.querySelector('[data-act="charge"]').disabled = !(cart.size && given !== null && given >= total);
  }
});
document.addEventListener('change', e => {
  if (e.target.dataset.qty) { setQty(Number(e.target.dataset.qty), e.target.value); return; }
  if (e.target.id === 'printer-mode') { try { localStorage.setItem(printerKey, e.target.value); notice(e.target.value === 'rawbt' ? 'Este dispositivo imprimirá los tickets directamente con RawBT.' : 'Este dispositivo usará el diálogo de impresión del navegador.'); } catch { notice('Este navegador no permite guardar la preferencia de impresora.', true); } return; }
  if (e.target.id === 'sales-date') { salesDate = e.target.value; sales(); }
});
document.addEventListener('keydown', e => {
  if (e.target.id === 'cash-given' && e.key === 'Enter') { e.preventDefault(); const b = document.querySelector('[data-act="charge"]'); if (b && !b.disabled) b.click(); }
});
$('cancel').addEventListener('click', () => $('editor').close());
$('editform').addEventListener('submit', async e => {
  e.preventDefault();
  const submit = e.submitter; submit.disabled = true;
  const f = new FormData(e.target);
  if (editing?.mode === 'void') {
    try {
      const v = await api('pos_void', {id: editing.sale.id, reason: f.get('reason')});
      if (lastSale?.id === v.id) lastSale = v;
      $('editor').close(); notice(`Ticket ${v.number} anulado.`); if (tab === 'sales') sales(); else render();
    } catch (err) { $('formerror').hidden = false; $('formerror').textContent = err.message; }
    finally { submit.disabled = false; }
    return;
  }
  try {
    let saved = await api('pos_product', {id: editing.id || 0, name: f.get('name'), price: f.get('price'), vat: f.get('vat'), position: f.get('position'), active: f.has('active')});
    const file = f.get('image');
    if (file && file.size) saved = await api('pos_product_image', {id: saved.id}, file);
    $('editor').close(); await load(); render(); notice(`Producto «${saved.name}» guardado.`);
  } catch (err) { $('formerror').hidden = false; $('formerror').textContent = err.message; }
  finally { submit.disabled = false; }
});
document.addEventListener('submit', async e => {
  if (e.target.id !== 'ticket-settings') return;
  e.preventDefault();
  const f = new FormData(e.target);
  try { data.settings = await api('pos_settings', {ticket_width: f.get('ticket_width'), footer: f.get('footer')}); notice('Ajustes del ticket guardados.'); config(); }
  catch (err) { notice(err.message, true); }
});

load().then(() => {
  if (data.missing_table) { $('content').innerHTML = '<div class="card"><p>Falta importar <code>database/006_pos.sql</code> en phpMyAdmin para activar el POS.</p></div>'; notice(''); return; }
  if (data.actor.role === 'admin') document.querySelector('[data-tab="config"]').hidden = false;
  notice(''); render();
}).catch(e => notice(e.message, true));
