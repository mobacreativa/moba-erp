<?php
declare(strict_types=1);
/*
 * Sincronización JHK → ERP. Se ejecuta en el servidor con una tarea programada de cPanel:
 *   cd ~/moba-erp && php tools/jhk_sync.php
 * Lee config/local.php: 'jhk' => ['token' => '…'] (opcionales: 'warehouse' => '5', 'lang' => 'es', 'base_url').
 * JHK_CONFIG permite indicar otro archivo de configuración (pruebas).
 * Guarda directamente en la base de datos del ERP. Nunca imprime el token, precios ni artículos: solo totales.
 */
if (PHP_SAPI !== 'cli') { exit(1); }
require_once dirname(__DIR__) . '/app/Pricing.php';
require_once dirname(__DIR__) . '/app/Records.php';
require_once dirname(__DIR__) . '/app/SupplierSync.php';
require_once dirname(__DIR__) . '/app/Thumbs.php';

function fail(string $message): never { fwrite(STDERR, "ERROR: $message\n"); exit(1); }
function step(string $message): void { echo $message, "\n"; }

$file = getenv('JHK_CONFIG') ?: dirname(__DIR__) . '/config/local.php';
if (!is_file($file)) { fail('No se encuentra config/local.php.'); }
$config = require $file;
$jhk = is_array($config['jhk'] ?? null) ? $config['jhk'] : [];
$token = (string) ($jhk['token'] ?? '');
if (!preg_match('/^[A-Za-z0-9]{16,128}$/D', $token)) { fail("Falta un 'token' válido en el bloque 'jhk' de config/local.php."); }
$warehouse = (string) ($jhk['warehouse'] ?? '5');
$lang = (string) ($jhk['lang'] ?? 'es');
$base = rtrim((string) ($jhk['base_url'] ?? 'https://www.jhktshirt.com/app'), '/') . '/' . rawurlencode($lang) . '/api/' . $token . '/';

$lockDir = dirname(__DIR__) . '/storage';
if (!is_dir($lockDir)) { @mkdir($lockDir, 0700, true); }
$lock = fopen($lockDir . '/jhk-sync.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fail('Ya hay una sincronización de JHK en curso.'); }
step('Inicio: ' . date('Y-m-d H:i:s'));

/** GET JSON de la API de JHK. En los errores se muestra la ruta sin el token. */
function jhk(string $base, string $path): mixed
{
    for ($try = 1; $try <= 3; $try++) {
        $ch = curl_init($base . $path);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_ENCODING => '', CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($code === 200 && is_string($body)) {
            $json = json_decode($body, true);
            if ($json !== null) { return $json; }
        }
        if ($code >= 400 && $code < 500 && $code !== 429) { break; }
        usleep(800000 * $try);
    }
    throw new RuntimeException("JHK respondió HTTP $code en «{$path}».");
}

// 1. Modelos de todas las categorías (las colecciones no añaden modelos nuevos).
try { $cats = jhk($base, 'gallery/categories.json'); } catch (RuntimeException $e) { fail($e->getMessage() . ' Revisa el token.'); }
if (!is_array($cats) || !$cats) { fail('JHK no devolvió categorías.'); }
$types = []; $groups = [];
foreach ($cats as $c) {
    if (!is_array($c)) { continue; }
    $subs = array_values(array_filter((array) ($c['categories'] ?? []), 'is_array'));
    if (($c['slug'] ?? '') !== '') { $groups[$c['slug']] = (string) ($c['name'] ?? $c['slug']); foreach ($subs as $s) { $types[$s['slug']] = (string) ($s['name'] ?? $s['slug']); } }
    else { foreach ($subs as $s) { $groups[$s['slug']] = (string) ($s['name'] ?? $s['slug']); } }
}
$refs = []; $category = [];
// Primero los tipos de prenda (Camisetas, Polos…) para usarlos como categoría; después grupos y colecciones.
foreach ($types + $groups as $slug => $name) {
    if (!preg_match('/^[a-z0-9-]+$/D', (string) $slug)) { continue; }
    try { $list = jhk($base, "gallery/$slug/products.json"); } catch (RuntimeException $e) { fail($e->getMessage()); }
    foreach (is_array($list) ? $list : [] as $p) {
        $ref = (string) ($p['reference'] ?? '');
        if ($ref === '' || !preg_match('/^[A-Za-z0-9_-]{1,40}$/D', $ref)) { continue; }
        $refs[$ref] ??= ['name' => (string) ($p['name'] ?? $ref), 'image' => (string) ($p['image'] ?? '')];
        $category[$ref] ??= isset($types[$slug]) ? mb_convert_case(mb_strtolower($name), MB_CASE_TITLE) : '';
    }
    usleep(150000);
}
if (!$refs) { fail('JHK no devolvió ningún modelo.'); }
step('Modelos en el catálogo de JHK: ' . count($refs));

// 2. Detalle de cada modelo en el almacén: tallas, colores, precio, stock y unidades en camino.
$models = []; $failed = 0; $variants = 0; $failedRefs = []; $empty = 0;
foreach ($refs as $ref => $info) {
    try { $d = jhk($base, 'clothes/' . rawurlencode($warehouse) . '/' . rawurlencode($ref) . '/product.json'); }
    catch (RuntimeException $e) { $failed++; $failedRefs[$ref] = $e->getMessage(); continue; }
    if (!is_array($d) || !is_array($d['combinations'] ?? null)) { $failed++; $failedRefs[$ref] = 'respuesta sin combinaciones'; continue; }
    if (!$d['combinations']) { $empty++; continue; } // Sin variantes en este almacén: no se importa (sin precio ni stock).
    $colors = []; foreach ((array) ($d['colors'] ?? []) as $c) { if (is_array($c) && isset($c['reference'])) { $colors[(string) $c['reference']] = $c; } }
    $sizes = []; foreach ((array) ($d['sizes'] ?? []) as $s) { if (is_array($s) && isset($s['reference'])) { $sizes[(string) $s['reference']] = $s; } }
    $skus = [];
    foreach ($d['combinations'] as $colorRef => $bySize) {
        foreach ((array) $bySize as $sizeRef => $v) {
            if (!is_array($v)) { continue; }
            $skus[] = ['sku' => "$ref-$colorRef-$sizeRef", 'color_code' => (string) $colorRef, 'color_name' => (string) ($colors[$colorRef]['name'] ?? $colorRef), 'color_hex' => '',
                'size_name' => (string) ($sizes[$sizeRef]['name'] ?? $sizeRef), 'image' => (string) ($colors[$colorRef]['image'] ?? ''),
                'price_unit' => is_numeric($v['price'] ?? null) && (float) $v['price'] > 0 ? round((float) $v['price'], 4) : null, 'price_pack' => null, 'price_box' => null, 'price_ranges' => [],
                'onhand' => is_numeric($v['stock'] ?? null) ? (int) $v['stock'] : null, 'incoming_date' => '',
                'incoming_qty' => is_numeric($v['stock_shipment'] ?? null) && (int) $v['stock_shipment'] > 0 ? (int) $v['stock_shipment'] : null];
        }
    }
    if (!$skus) { $empty++; continue; }
    $image = (string) ($info['image'] ?: (($d['images'] ?? [])[0] ?? ''));
    $models[] = ['model' => $ref, 'modelid' => $ref, 'name' => (string) ($d['name'] ?? $info['name']), 'brand' => 'JHK', 'family' => $category[$ref] ?? '',
        'description' => mb_substr(trim((string) ($d['description_plain'] ?? '')), 0, 2000), 'image' => $image, 'skus' => $skus];
    $variants += count($skus);
    usleep(150000);
}
step('Modelos descargados: ' . count($models) . ' · variantes: ' . $variants . ($empty ? " · sin variantes en este almacén: $empty" : '') . ($failed ? " · modelos con error: $failed" : ''));
foreach (array_slice($failedRefs, 0, 20, true) as $ref => $why) { step("  - $ref: $why"); }
if (!$models) { fail('No se pudo descargar ningún modelo.'); }

// 3. Guardar en el ERP (por bloques, en este mismo servidor).
try {
    $db = new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $sync = new \Moba\SupplierSync($db, new \Moba\Records($db), 'jhk');
    $run = bin2hex(random_bytes(16));
    $chunks = array_chunk($models, 25);
    $sync->handle(['action' => 'start', 'run' => $run, 'parts' => count($chunks)]);
    $total = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'linked' => 0, 'colors' => 0, 'sizes' => 0, 'skus' => 0];
    foreach ($chunks as $c) {
        $r = $sync->handle(['action' => 'chunk', 'run' => $run, 'models' => $c]);
        foreach ($total as $k => $v) { $total[$k] = $v + (int) ($r['summary'][$k] ?? 0); }
    }
    // Si algún modelo falló al descargarse, no se retira nada: podría ser un error puntual de JHK.
    $end = $sync->handle(['action' => 'finish', 'run' => $run, 'retire' => $failed === 0]);
} catch (Throwable $e) {
    fail('No se pudo guardar en el ERP: ' . get_class($e) . '. Revisa la base de datos y que database/005_supplier_items.sql esté importado.');
}
step(sprintf('ERP: %d productos nuevos, %d actualizados, %d sin cambios, %d enlazados con productos existentes, %d retirados · %d colores y %d tallas nuevos o actualizados · %d variantes.',
    $total['created'], $total['updated'], $total['unchanged'], $total['linked'], (int) ($end['deactivated'] ?? 0), $total['colors'], $total['sizes'], $total['skus']));
// Miniaturas de las fotos de los modelos (solo las que falten), para que el catálogo cargue rápido.
[$made, $thumbFail] = \Moba\Thumbs::warm(array_column($models, 'image'));
step("Miniaturas: $made nuevas" . ($thumbFail ? " · $thumbFail no se pudieron generar" : ''));
if ($failed) { fail("$failed modelos no se pudieron descargar; el resto se ha actualizado y no se ha retirado ningún producto."); }
step('Sincronización completada.');
