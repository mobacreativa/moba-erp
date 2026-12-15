// POS en un navegador real: configurar productos, vender, cobrar en efectivo con cambio y con tarjeta, ticket y reimpresión.
// Solo contra la instancia desechable de CI.
const {chromium}=require('playwright');
const assert=require('node:assert/strict');
(async()=>{
 const browser=await chromium.launch();const page=await browser.newPage({viewport:{width:1366,height:900}});
 const errors=[];page.on('pageerror',e=>errors.push(e.message));
 await page.addInitScript(()=>{window.__printed=0;window.print=()=>{window.__printed++;};});
 await page.goto('http://127.0.0.1:8080/');
 await page.getByLabel('Usuario',{exact:true}).fill('ci-admin');await page.getByLabel('Contraseña',{exact:true}).fill('ci-password-only');
 await page.getByRole('button',{name:'Entrar',exact:true}).click();await page.getByRole('heading',{name:'Presupuestos recientes'}).waitFor();
 await page.getByRole('navigation',{name:'Secciones'}).getByRole('link',{name:'POS',exact:true}).click();
 await page.getByRole('heading',{name:'POS',exact:true}).waitFor();
 // Configuración: dos productos, uno con imagen.
 await page.getByRole('button',{name:'Productos y ticket',exact:true}).click();
 const dialog=page.getByRole('dialog');
 const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==','base64');
 await page.getByRole('button',{name:'+ Añadir producto',exact:true}).click();
 await dialog.getByLabel('Nombre',{exact:true}).fill('Camiseta POS');await dialog.getByLabel('Precio con IVA (€)',{exact:true}).fill('12,50');
 await dialog.getByLabel('Imagen (JPG, PNG o WebP, máx. 5 MB)').setInputFiles({name:'camiseta.png',mimeType:'image/png',buffer:png});
 await dialog.getByRole('button',{name:'Guardar',exact:true}).click();await dialog.waitFor({state:'hidden'});
 await page.getByRole('button',{name:'+ Añadir producto',exact:true}).click();
 await dialog.getByLabel('Nombre',{exact:true}).fill('Gorra POS');await dialog.getByLabel('Precio con IVA (€)',{exact:true}).fill('8');
 await dialog.getByRole('button',{name:'Guardar',exact:true}).click();await dialog.waitFor({state:'hidden'});
 await page.getByRole('row',{name:/Camiseta POS/}).locator('img').waitFor();
 // Totales del día antes de vender (puede haber ventas de otras pruebas).
 const totals=async()=>{await page.getByRole('button',{name:'Ventas del día',exact:true}).click();await page.locator('.grid article').first().waitFor();
   const t=(await page.locator('.grid').innerText()).replace(/\s+/g,' ');const v=k=>Math.round(parseFloat(new RegExp(k+' ([\\d.]+,\\d{2})').exec(t)[1].replace(/\./g,'').replace(',','.'))*100);return {card:v('Tarjeta'),cash:v('Efectivo')};};
 const before=await totals();
 // Venta: botones, cantidades y total.
 await page.getByRole('button',{name:'Venta',exact:true}).click();
 const shirt=page.getByRole('button',{name:'Añadir Camiseta POS, 12,50 €'});
 await shirt.locator('img').waitFor();
 await shirt.click();await shirt.click();
 await page.getByRole('button',{name:'Añadir Gorra POS, 8,00 €'}).click();
 assert.equal(await page.getByLabel('Unidades de Camiseta POS',{exact:true}).inputValue(),'2');
 await page.getByRole('button',{name:'Añadir una unidad de Gorra POS'}).click();
 await page.getByRole('button',{name:'Quitar una unidad de Gorra POS'}).click();
 assert.equal((await page.locator('#pos-total').innerText()).replace(/\s/g,' '),'33,00 €');
 // Efectivo: falta dinero → no deja cobrar; con 50 € → cambio 17 €.
 await page.getByRole('button',{name:'Efectivo',exact:true}).click();
 const charge=page.getByRole('button',{name:'Cobrar e imprimir',exact:true});
 await page.getByLabel('Entrega el cliente',{exact:true}).fill('20');
 await page.getByText(/Faltan 13,00\s€/).waitFor();assert.equal(await charge.isDisabled(),true);
 await page.getByRole('button',{name:'50 €',exact:true}).click();
 await page.getByText('Cambio:').waitFor();assert.match(await page.locator('#change').innerText(),/17,00\s€/);
 await charge.click();
 await page.getByText(/Venta T\d{4}-\d{5} registrada: 33,00\s€ · cambio 17,00\s€/).waitFor();
 await page.waitForFunction(()=>window.__printed===1);
 const ticket=await page.locator('#ticket').innerText();
 const plain=ticket.replace(/\s+/g,' ');
 for(const t of ['FACTURA SIMPLIFICADA','2 x Camiseta POS','1 x Gorra POS','TOTAL','33,00 €','Base imponible 21 %','Cuota IVA 21 %','Efectivo','Entregado','50,00 €','Cambio','17,00 €','IVA incluido'])assert(plain.includes(t),'Ticket: '+t);
 // Al imprimir solo sale el ticket.
 await page.emulateMedia({media:'print'});
 assert.equal(await page.locator('#ticket').isVisible(),true);assert.equal(await page.locator('main').isVisible(),false);
 await page.emulateMedia({media:'screen'});
 // Carrito vacío tras cobrar; venta con tarjeta.
 await page.getByText('Pulsa un producto para añadirlo.').waitFor();
 await page.getByRole('button',{name:'Añadir Gorra POS, 8,00 €'}).click();
 await page.getByRole('button',{name:'Tarjeta',exact:true}).click();await charge.click();
 await page.getByText(/Venta T\d{4}-\d{5} registrada: 8,00\s€\./).waitFor();
 assert(!(await page.locator('#ticket').innerText()).includes('Cambio'));
 // Ventas del día: totales por forma de pago y reimpresión.
 const after=await totals();
 await page.getByRole('cell',{name:/2 x Camiseta POS/}).waitFor();
 assert.equal(after.card-before.card,800);assert.equal(after.cash-before.cash,3300);
 await page.getByRole('row',{name:/Camiseta POS/}).getByRole('button',{name:'Reimprimir'}).click();
 await page.waitForFunction(()=>window.__printed===3);
 assert((await page.locator('#ticket').innerText()).includes('2 x Camiseta POS'));
 // Anular el ticket de tarjeta: queda marcado, sale de los totales y se reimprime como anulado.
 const cardRow=page.getByRole('row',{name:/1 x Gorra POS[\s\S]*Tarjeta/});
 await cardRow.getByRole('button',{name:'Anular',exact:true}).click();
 await dialog.getByRole('button',{name:'Anular ticket',exact:true}).click();
 assert.equal(await dialog.getByLabel('Motivo de la anulación').evaluate(el=>el.validity.valueMissing),true); // el navegador exige el motivo
 assert.equal(await dialog.isVisible(),true);
 await dialog.getByLabel('Motivo de la anulación').fill('Ticket de prueba');
 await dialog.getByRole('button',{name:'Anular ticket',exact:true}).click();await dialog.waitFor({state:'hidden'});
 await page.getByText(/Ticket T\d{4}-\d{5} anulado\./).waitFor();
 await cardRow.getByText('Anulado',{exact:true}).waitFor();
 assert.equal(await cardRow.getByRole('button',{name:'Anular',exact:true}).count(),0);
 const afterVoid=await totals();assert.equal(afterVoid.card,before.card);assert.equal(afterVoid.cash-before.cash,3300);
 await cardRow.getByRole('button',{name:'Reimprimir'}).click();await page.waitForFunction(()=>window.__printed===4);
 assert.match(await page.locator('#ticket').innerText(),/TICKET ANULADO[\s\S]*Ticket de prueba/);
 // Ajustes del ticket.
 await page.getByRole('button',{name:'Productos y ticket',exact:true}).click();
 await page.getByLabel('Ancho del papel',{exact:true}).selectOption('58');await page.getByRole('button',{name:'Guardar ajustes',exact:true}).click();
 await page.getByText('Ajustes del ticket guardados.').waitFor();
 await page.getByRole('button',{name:'Imprimir ticket de prueba',exact:true}).click();
 assert.equal(await page.locator('#ticket').getAttribute('class'),'w58');
 // Impresión directa con RawBT (preferencia de este dispositivo): texto de 32 columnas en 58 mm y sin diálogo del navegador.
 await page.getByLabel('Impresora en este dispositivo',{exact:true}).selectOption('rawbt');
 await page.getByText('Este dispositivo imprimirá los tickets directamente con RawBT.').waitFor();
 const text=await page.evaluate(()=>ticketText({id:0,number:'T-X',created_at:'2026-12-15 10:30:00',user_name:'Ana',payment:'cash',total_cents:1250,cash_given_cents:2000,change_cents:750,lines:[{name:'Camiseta con un nombre bastante largo de prueba',quantity:2,unit_cents:625,total_cents:1250}],vat:[{rate:21,base_cents:1033,tax_cents:217}]}));
 for(const l of text.split('\n'))assert.ok(l.length<=32,'línea demasiado larga: '+l);
 assert.match(text,/FACTURA SIMPLIFICADA[\s\S]*Nº T-X[\s\S]*15\/12\/2026 10:30[\s\S]*TOTAL\s+12,50 €[\s\S]*Cambio\s+7,50 €/);
 await page.reload();await page.getByRole('button',{name:'Productos y ticket',exact:true}).click();
 assert.equal(await page.getByLabel('Impresora en este dispositivo',{exact:true}).inputValue(),'rawbt');
 await page.getByLabel('Impresora en este dispositivo',{exact:true}).selectOption('browser');
 // Borrar un producto de prueba (con confirmación).
 await page.getByRole('button',{name:'+ Añadir producto',exact:true}).click();
 await dialog.getByLabel('Nombre',{exact:true}).fill('Producto a borrar');await dialog.getByLabel('Precio con IVA (€)',{exact:true}).fill('1');
 await dialog.getByRole('button',{name:'Guardar',exact:true}).click();await dialog.waitFor({state:'hidden'});
 page.once('dialog',d=>{assert.match(d.message(),/Producto a borrar/);d.accept();});
 await page.getByRole('button',{name:'Eliminar Producto a borrar',exact:true}).click();
 await page.getByText('Producto «Producto a borrar» eliminado.').waitFor();
 assert.equal(await page.getByRole('row',{name:/Producto a borrar/}).count(),0);
 // Móvil: el carrito queda debajo de los productos.
 await page.setViewportSize({width:390,height:844});await page.getByRole('button',{name:'Venta',exact:true}).click();
 await page.getByRole('button',{name:'Añadir Gorra POS, 8,00 €'}).click();
 const tile=await page.locator('.pos-tile').first().boundingBox(),cart=await page.locator('#cart').boundingBox();assert(cart.y>tile.y);
 await page.screenshot({path:'/tmp/moba-pos-mobile.png',fullPage:true});
 assert.deepEqual(errors,[]);
 await browser.close();
 console.log('POS browser: productos con imagen, cantidades, efectivo con cambio, tarjeta, ticket, impresión, ventas del día y móvil OK');
})().catch(e=>{console.error(e);process.exit(1);});
