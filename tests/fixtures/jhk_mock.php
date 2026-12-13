<?php
// Imita la API JSON de JHK para las pruebas: php -S 127.0.0.1:8091 tests/fixtures/jhk_mock.php
// Formato copiado de respuestas reales (categorías, galería y product.json con combinations).
declare(strict_types=1);
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$out = function (int $code, mixed $data): never { http_response_code($code); echo json_encode($data); exit; };
if (!preg_match('#^/app/es/api/(ci0jhk0token0000000000000000)/(.+)$#', $path, $m)) { $out(404, ['error' => 'Not found']); }
$route = $m[2];
$state = is_file('/tmp/moba-jhk-mock-state') ? trim((string) file_get_contents('/tmp/moba-jhk-mock-state')) : 'normal';
$img = 'https://s3-eu-west-1.amazonaws.com/resources.jhktshirt.com/pictures/catalogue/jhktshirt_tsuaover_0.jpg';
if ($route === 'gallery/categories.json') {
    $out(200, [['slug' => 'hombre', 'name' => 'HOMBRE', 'categories' => ['0' => ['slug' => 'camisetas', 'name' => 'CAMISETAS'], '2' => ['slug' => 'polos', 'name' => 'POLOS']]],
        ['slug' => '', 'name' => '', 'categories' => ['0' => ['slug' => 'urban', 'name' => 'URBAN']]]]);
}
if ($route === 'gallery/camisetas/products.json') { $out(200, [['name' => 'Urban Oversize', 'reference' => 'TSUAOVER', 'image' => $img], ['name' => 'King Size', 'reference' => 'TSKING', 'image' => '']]); }
if ($route === 'gallery/polos/products.json') { $out(200, [['name' => 'Polo Regular', 'reference' => 'POREGULAR', 'image' => 'https://evil.example.com/x.jpg']]); }
if ($route === 'gallery/hombre/products.json' || $route === 'gallery/urban/products.json') { $out(200, [['name' => 'Urban Oversize', 'reference' => 'TSUAOVER', 'image' => $img]]); }
$color = fn($id, $name, $ref) => ['id' => $id, 'name' => $name, 'reference' => $ref, 'image' => "https://s3-eu-west-1.amazonaws.com/jhk-public/uploads/colores/$ref.jpg", 'r_order' => '0'];
$size = fn($id, $ref) => ['id' => $id, 'name' => $ref, 'reference' => $ref, 'r_order' => '0'];
if ($route === 'clothes/5/TSUAOVER/product.json') {
    $out(200, ['name' => 'Urban Oversize', 'reference' => 'TSUAOVER', 'description_plain' => 'Camiseta oversize', 'sizes' => ['1' => $size('1', 'S'), '9' => $size('9', 'XL')],
        'colors' => ['14' => $color('14', 'White', 'WH'), '3' => $color('3', 'Black', 'BK')], 'warehouse' => 'Madrid',
        'combinations' => ['WH' => ['S' => ['stock' => 900, 'stock_shipment' => 0, 'price' => '4.39'], 'XL' => ['stock' => 750, 'stock_shipment' => 0, 'price' => '4.39']],
            'BK' => ['S' => ['stock' => -50, 'stock_shipment' => '12400', 'price' => '4.39'], 'XL' => ['stock' => 650, 'stock_shipment' => '4650', 'price' => '4.89']]],
        'images' => ['//s3-eu-west-1.amazonaws.com/resources.jhktshirt.com/pictures/catalogue/jhktshirt_tsuaover_0.jpg']]);
}
if ($route === 'clothes/5/TSKING/product.json') { $out(200, ['name' => 'King Size', 'reference' => 'TSKING', 'sizes' => [], 'colors' => [], 'warehouse' => 'Madrid', 'combinations' => [], 'images' => []]); }
if ($route === 'clothes/5/POREGULAR/product.json') {
    if ($state === 'fail-polo') { $out(500, ['error' => 'boom']); }
    $out(200, ['name' => 'Polo Regular', 'reference' => 'POREGULAR', 'description_plain' => 'Polo', 'sizes' => ['2' => $size('2', 'M')], 'colors' => ['6' => $color('6', 'Navy', 'NY')], 'warehouse' => 'Madrid',
        'combinations' => ['NY' => ['M' => ['stock' => 10, 'stock_shipment' => 0, 'price' => '7.10']]], 'images' => []]);
}
$out(404, ['error' => 'Not found']);
