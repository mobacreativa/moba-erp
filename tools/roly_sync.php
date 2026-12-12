<?php
declare(strict_types=1);
/*
 * Sincronización Roly → ERP. Se ejecuta en el servidor con una tarea programada de cPanel:
 *   cd ~/moba-erp && php tools/roly_sync.php
 * Lee la configuración de config/local.php ('roly' => ['username', 'password', 'sync_secret', …]).
 * Las variables de entorno ROLY_USERNAME, ROLY_PASSWORD, ROLY_SYNC_SECRET, ERP_URL, ROLY_BASE_URL,
 * ROLY_BRAND, ROLY_WAREHOUSE, ROLY_LANG y ROLY_CONFIG (otra ruta de configuración) tienen prioridad.
 * Nunca imprime precios, artículos, respuestas ni credenciales: solo totales.
 */
if (PHP_SAPI !== 'cli') { exit(1); }

$file = getenv('ROLY_CONFIG') ?: dirname(__DIR__) . '/config/local.php';
$local = is_file($file) ? (require $file) : [];
$roly = is_array($local['roly'] ?? null) ? $local['roly'] : [];
$env = fn(string $k, string $conf, string $d = '') => (string) (getenv($k) !== false && getenv($k) !== '' ? getenv($k) : ($roly[$conf] ?? $d));
$cfg = [
    'user' => $env('ROLY_USERNAME', 'username'), 'pass' => $env('ROLY_PASSWORD', 'password'), 'secret' => $env('ROLY_SYNC_SECRET', 'sync_secret'),
    'erp' => rtrim($env('ERP_URL', 'erp_url', 'https://erp.mobacreativa.com'), '/'),
    'roly' => rtrim($env('ROLY_BASE_URL', 'base_url', 'https://clientsws.gorfactory.es:2096'), '/'),
    'brand' => $env('ROLY_BRAND', 'brand', 'roly_stamina'), 'warehouse' => $env('ROLY_WAREHOUSE', 'warehouse', '2010'), 'lang' => $env('ROLY_LANG', 'lang', 'es-ES'),
];
foreach (['user' => "'username'", 'pass' => "'password'", 'secret' => "'sync_secret'"] as $k => $name) {
    if ($cfg[$k] === '') { fail("Falta $name en el bloque 'roly' de config/local.php."); }
}
// Nunca dos sincronizaciones a la vez (p. ej. una manual mientras corre la programada).
$lockDir = dirname(__DIR__) . '/storage';
if (!is_dir($lockDir)) { @mkdir($lockDir, 0700, true); }
$lock = fopen($lockDir . '/roly-sync.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { fail('Ya hay una sincronización en curso.'); }
step('Inicio: ' . date('Y-m-d H:i:s'));

function fail(string $message): never { fwrite(STDERR, "ERROR: $message\n"); exit(1); }
function step(string $message): void { echo $message, "\n"; }

/** Petición HTTP sin imprimir nunca el cuerpo. Devuelve [código, cuerpo]. */
function http(string $method, string $url, array $headers = [], array|string|null $body = null, int $timeout = 300): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 30, CURLOPT_ENCODING => '', CURLOPT_FOLLOWLOCATION => false]);
    if ($body !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
    $out = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err = curl_errno($ch) ? curl_error($ch) : '';
    curl_close($ch);
    if ($out === false) { fail('No se pudo conectar con ' . parse_url($url, PHP_URL_HOST) . ':' . (parse_url($url, PHP_URL_PORT) ?: 443) . " ($err)."); }
    return [$code, (string) $out];
}

/** Claves en minúsculas en todos los niveles (la API mezcla «Productcode» y «productcode»). */
function lower(mixed $v): mixed
{
    if (!is_array($v)) { return $v; }
    $out = [];
    foreach ($v as $k => $x) { $out[is_string($k) ? strtolower($k) : $k] = lower($x); }
    return $out;
}

/** Busca la primera lista de objetos que contenga $field (la respuesta puede venir envuelta). */
function rows(mixed $json, string $field): array
{
    if (is_array($json) && array_is_list($json) && $json && is_array($json[0]) && array_key_exists($field, $json[0])) { return $json; }
    if (is_array($json)) { foreach ($json as $v) { $r = rows($v, $field); if ($r) { return $r; } } }
    return [];
}

function api(string $what, array $res): array
{
    [$code, $body] = $res;
    if ($code !== 200) { fail("Roly respondió HTTP $code en «{$what}»."); }
    $json = json_decode($body, true);
    if ($json === null) { fail("Respuesta no válida de Roly en «{$what}»."); }
    return lower($json);
}

// 1. Login (token JWT válido 24 h).
[$code, $body] = http('POST', $cfg['roly'] . '/api/v1.0/login', [], ['username' => $cfg['user'], 'password' => $cfg['pass']], 60);
if ($code !== 200) { fail("Login en Roly rechazado (HTTP $code). Revisa usuario, contraseña y que el acceso a la API esté activado."); }
$login = lower(json_decode($body, true));
$token = is_array($login) ? (string) ($login['token'] ?? ($login['data']['token'] ?? '')) : trim($body, "\" \n");
if ($token === '') { fail('Roly no devolvió token.'); }
$auth = ['Authorization: Bearer ' . $token, 'Accept: application/json'];
step('Login en Roly: OK');

// 2. Catálogo, tarifa y stock.
$catalog = rows(api('catálogo', http('GET', $cfg['roly'] . '/api/v2.3/item/getcatalog?' . http_build_query(['lang' => $cfg['lang'], 'brand' => $cfg['brand']]), $auth)), 'itemcode');
if (!$catalog) { fail('El catálogo de Roly llegó vacío.'); }
step('Catálogo: ' . count($catalog) . ' referencias');
$prices = rows(api('tarifa', http('POST', $cfg['roly'] . '/api/v1.0/item/pricelist', $auth, ['brand' => $cfg['brand'], 'includeoutlet' => '0'])), 'productcode');
step('Tarifa: ' . count($prices) . ' precios');
$stock = rows(api('stock', http('POST', $cfg['roly'] . '/api/v1.0/stock/getuserstock', $auth, ['whscode' => $cfg['warehouse'], 'brand' => $cfg['brand']])), 'sku');
step('Stock almacén ' . $cfg['warehouse'] . ': ' . count($stock) . ' referencias');

// 3. Agrupar por modelo.
$num = fn($v) => is_numeric($v) && (float) $v > 0 ? round((float) $v, 4) : null;
$priceBy = [];
foreach ($prices as $p) {
    $ranges = [];
    for ($i = 1; $i <= 4; $i++) { if (($v = $num($p["price_$i"] ?? null)) !== null) { $ranges[] = ['from' => $i === 1 ? 1 : (int) ($p['limit_' . ($i - 1)] ?? 0) + 1, 'price' => $v]; } }
    $priceBy[strtoupper((string) $p['productcode'])] = ['unit' => $num($p['price_unit'] ?? null) ?? ($ranges[0]['price'] ?? null), 'pack' => $num($p['price_pack'] ?? null), 'box' => $num($p['price_box'] ?? null), 'ranges' => $ranges];
}
$stockBy = [];
foreach ($stock as $s) { $stockBy[strtoupper((string) $s['sku'])] = $s; }
$models = [];
foreach ($catalog as $i) {
    $model = (string) ($i['modelcode'] ?? '');
    if ($model === '') { continue; }
    $sku = strtoupper((string) $i['itemcode']);
    $hex = $i['colordata']['hexcode'] ?? '';
    if ($hex === '' || $hex === null) { $hex = explode('/', (string) ($i['colordata']['comphexcode'] ?? ''))[0]; }
    $models[$model] ??= ['model' => $model, 'modelid' => (string) ($i['modelid'] ?? ''), 'name' => (string) ($i['modelname'] ?? $model),
        'brand' => ucfirst(strtolower((string) ($i['originalbrand'] ?? $i['brand'] ?? ''))), 'family' => (string) ($i['family'] ?? ''),
        'description' => mb_substr((string) ($i['description'] ?? ''), 0, 2000), 'image' => (string) ($i['modelimage'] ?? ''), 'skus' => []];
    $p = $priceBy[$sku] ?? null;$st = $stockBy[$sku] ?? null;
    $models[$model]['skus'][] = ['sku' => $sku, 'color_code' => (string) ($i['colorcode'] ?? ''), 'color_name' => (string) ($i['colorname'] ?? ''), 'color_hex' => (string) $hex,
        'size_name' => (string) ($i['sizename'] ?? ''), 'image' => (string) ($i['productimage'] ?? ''), 'price_unit' => $p['unit'] ?? null, 'price_pack' => $p['pack'] ?? null, 'price_box' => $p['box'] ?? null,
        'price_ranges' => $p['ranges'] ?? [], 'onhand' => isset($st['onhand']) ? (int) $st['onhand'] : null,
        'incoming_date' => (string) ($st['incoming'] ?? ''), 'incoming_qty' => isset($st['canteco']) ? (int) $st['canteco'] : null];
}
$withPrice = 0;
foreach ($models as $m) { foreach ($m['skus'] as $s) { if ($s['price_unit'] !== null) { $withPrice++; } } }
step('Modelos: ' . count($models) . ' · referencias con precio: ' . $withPrice);

// 4. Enviar al ERP en bloques de hasta ~1,5 MB.
$chunks = [];$current = [];$size = 0;
foreach ($models as $m) {
    $len = strlen(json_encode($m));
    if ($current && ($size + $len > 1500000 || count($current) >= 25)) { $chunks[] = $current;$current = [];$size = 0; }
    $current[] = $m;$size += $len;
}
if ($current) { $chunks[] = $current; }
$run = bin2hex(random_bytes(16));
$send = function (array $payload) use ($cfg, $run): array {
    $body = json_encode($payload + ['run' => $run], JSON_UNESCAPED_UNICODE);
    $ts = (string) time();
    $sig = base64_encode(hash_hmac('sha256', $ts . '.' . $body, $cfg['secret'], true));
    for ($try = 1; $try <= 3; $try++) {
        [$code, $out] = http('POST', $cfg['erp'] . '/?webhook=roly', ['Content-Type: application/json', 'X-Moba-Timestamp: ' . $ts, 'X-Moba-Signature: ' . $sig], $body, 300);
        if ($code === 200) { return json_decode($out, true) ?: []; }
        if ($code < 500) { break; }
        sleep(5 * $try);
    }
    $msg = json_decode($out, true)['result'] ?? '';
    fail("El ERP respondió HTTP $code" . ($msg !== '' ? ": $msg" : '') . " (acción «{$payload['action']}»).");
};
$send(['action' => 'start', 'parts' => count($chunks)]);
$total = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'linked' => 0, 'colors' => 0, 'sizes' => 0, 'skus' => 0];
foreach ($chunks as $n => $c) {
    $r = $send(['action' => 'chunk', 'part' => $n + 1, 'models' => $c]);
    foreach ($total as $k => $v) { $total[$k] = $v + (int) ($r['summary'][$k] ?? 0); }
}
$end = $send(['action' => 'finish']);
step(sprintf('ERP: %d productos nuevos, %d actualizados, %d sin cambios, %d enlazados con productos existentes, %d retirados · %d colores y %d tallas nuevos o actualizados · %d variantes.',
    $total['created'], $total['updated'], $total['unchanged'], $total['linked'], (int) ($end['deactivated'] ?? 0), $total['colors'], $total['sizes'], $total['skus']));
// Miniaturas de las fotos de los modelos (solo las que falten), para que el catálogo cargue rápido.
if (is_file(dirname(__DIR__) . '/app/Thumbs.php')) {
    require_once dirname(__DIR__) . '/app/Thumbs.php';
    [$made, $thumbFail] = \Moba\Thumbs::warm(array_column($models, 'image'));
    step("Miniaturas: $made nuevas" . ($thumbFail ? " · $thumbFail no se pudieron generar" : ''));
}
if (($end['status'] ?? '') !== 'done') { fail('La sincronización no llegó completa: no se ha retirado ningún producto.'); }
step('Sincronización completada.');
