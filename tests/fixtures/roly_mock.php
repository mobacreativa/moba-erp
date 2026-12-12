<?php
// Imita la API de Roly (GOR_WSCLIENTS) para las pruebas: php -S 127.0.0.1:8090 tests/fixtures/roly_mock.php
declare(strict_types=1);
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$out = function (int $code, mixed $data): never { http_response_code($code); echo json_encode($data); exit; };
if ($path === '/api/v1.0/login' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    if (($_POST['username'] ?? '') === 'ci-roly' && ($_POST['password'] ?? '') === 'ci-roly-pass') { $out(200, ['token' => 'tok-ci']); }
    $out(400, ['message' => 'Acceso denegado']);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer tok-ci') { $out(401, ['message' => 'Unauthorized']); }
$item = fn($model, $id, $name, $color, $cname, $hex, $size, $brand, $family) => ['itemcode' => $model . $size . $color, 'itemname' => "$name $cname $size", 'modelcode' => $model, 'modelid' => $id, 'modelname' => $name,
    'colorcode' => $color, 'colorname' => $cname, 'sizecode' => $size, 'sizename' => $size, 'family' => $family, 'brand' => 'roly_stamina', 'originalbrand' => $brand,
    'description' => "Descripción de $name", 'colordata' => ['hexcode' => $hex, 'comphexcode' => '', 'url' => ''],
    'modelimage' => 'https://static.gorfactory.es/images/models/1138/print/p_1138_29_17_0.jpg', 'productimage' => $brand === 'STAMINA' ? 'https://evil.example.com/x.jpg' : 'https://static.gorfactory.es/images/models/1138/print/p_1138_29_17_0.jpg?c=' . $color];
if ($path === '/api/v2.3/item/getcatalog' && ($_GET['brand'] ?? '') === 'roly_stamina' && ($_GET['lang'] ?? '') === 'es-ES') {
    $out(200, ['items' => [
        $item('CA6502', '6502', 'Beagle', '01', 'Blanco', 'FFFFFF', 'S', 'ROLY', 'Camisetas'), $item('CA6502', '6502', 'Beagle', '01', 'Blanco', 'FFFFFF', 'XL', 'ROLY', 'Camisetas'),
        $item('CA6502', '6502', 'Beagle', '60', 'Rojo', 'C8102E', 'S', 'ROLY', 'Camisetas'), $item('CA6502', '6502', 'Beagle', '60', 'Rojo', 'C8102E', 'XL', 'ROLY', 'Camisetas'),
        $item('ST4100', '4100', 'Taza Cerámica', '01', 'Blanco', '', 'U', 'STAMINA', 'Tazas'),
    ]]);
}
if ($path === '/api/v1.0/item/pricelist' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['brand'] ?? '') === 'roly_stamina') {
    $p = fn($code, $unit) => ['Productcode' => $code, 'Model' => substr($code, 0, 6), 'Currency' => 'EUR', 'Price_unit' => $unit, 'Price_pack' => '', 'Price_box' => ''];
    $out(200, [$p('CA6502S01', '2.15'), $p('CA6502XL01', '2.15'), $p('CA6502S60', '2.75'), $p('CA6502XL60', '3.05'),
        ['Productcode' => 'ST4100U01', 'Price_1' => '1.40', 'Price_2' => '1.20', 'Limit_1' => '99', 'Price_unit' => '']]);
}
if ($path === '/api/v1.0/stock/getuserstock' && $_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['whscode'] ?? '') === '2010') {
    $out(200, [['sku' => 'CA6502S01', 'onhand' => 120, 'incoming' => '', 'canteco' => 0], ['sku' => 'CA6502XL60', 'onhand' => 0, 'incoming' => '2027-01-20', 'canteco' => 300], ['sku' => 'ST4100U01', 'onhand' => 2500]]);
}
$out(404, ['message' => 'Not found']);
