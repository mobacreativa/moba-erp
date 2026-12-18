<?php
declare(strict_types=1);
// Entrada de webhooks externos. Sin sesión ni CSRF: cada aviso se autentica con su firma.
require_once __DIR__ . '/Records.php';
require_once __DIR__ . '/WorkOrders.php';
require_once __DIR__ . '/ShopifyWebhook.php';
require_once __DIR__ . '/PedidosWebhook.php';
require_once __DIR__ . '/Pricing.php';
require_once __DIR__ . '/SupplierSync.php';

header('Content-Type: application/json; charset=utf-8');
$reply = static function (int $status, string $result, array $extra = []): never {
    http_response_code($status);
    echo json_encode(['ok' => $status < 300, 'result' => $result] + $extra, JSON_UNESCAPED_UNICODE);
    exit;
};
$kind = (string) ($_GET['webhook'] ?? '');
if (!in_array($kind, ['shopify', 'roly', 'pedidos'], true)) { $reply(404, 'Webhook desconocido.'); }
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { $reply(405, 'Usa POST.'); }
$limit = $kind === 'roly' ? 6000000 : 2000000;
$length = (int) ($_SERVER['CONTENT_LENGTH'] ?? 0);
if ($length <= 0 || $length > $limit) { $reply(413, 'Tamaño no válido.'); }
$body = (string) file_get_contents('php://input', false, null, 0, $limit);
if ($kind === 'roly') {
    // Sincronización de Roly enviada por GitHub Actions: firma HMAC con marca de tiempo (máx. 15 min).
    $secret = (string) ($config['roly']['sync_secret'] ?? '');
    if ($secret === '') { $reply(503, 'Sincronización de Roly sin configurar.'); }
    if (!\Moba\SupplierSync::verify($body, (string) ($_SERVER['HTTP_X_MOBA_TIMESTAMP'] ?? ''), (string) ($_SERVER['HTTP_X_MOBA_SIGNATURE'] ?? ''), $secret)) { $reply(401, 'Firma no válida.'); }
    set_time_limit(300);
    try {
        $db = new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $payload = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($payload)) { $reply(400, 'Datos no válidos.'); }
        $reply(200, 'OK', (new \Moba\SupplierSync($db, new \Moba\Records($db)))->handle($payload));
    } catch (InvalidArgumentException|JsonException $e) {
        $reply(422, $e->getMessage());
    } catch (Throwable $e) {
        error_log('MOBA roly sync: ' . get_class($e) . ': ' . $e->getMessage());
        $reply(500, 'No se pudo importar el bloque. Revisa el log del servidor.');
    }
}
if ($kind === 'pedidos') {
    // Pedidos de la web Pedidos Pitos (Railway): firma HMAC con marca de tiempo (máx. 15 min).
    try {
        $db = new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        $users = new \Moba\Users($db, $config);
        $records = new \Moba\Records($db);
        $hook = new \Moba\PedidosWebhook($db, $records, $users, new \Moba\WorkOrders($records, $users, $db), new \Moba\Customers($db), $config);
        $out = $hook->handle($body, [
            'timestamp' => (string) ($_SERVER['HTTP_X_MOBA_TIMESTAMP'] ?? ''),
            'signature' => (string) ($_SERVER['HTTP_X_MOBA_SIGNATURE'] ?? ''),
        ]);
        $reply($out['status'], $out['result'], isset($out['order_id']) ? ['order_id' => $out['order_id']] : []);
    } catch (Throwable $e) {
        // Pedidos Pitos guarda el fallo y permite reenviarlo; el detalle queda solo en el log del servidor.
        error_log('MOBA pedidos webhook: ' . get_class($e) . ': ' . $e->getMessage());
        $reply(500, 'No se pudo registrar el pedido. Revisa el log del servidor.');
    }
}
try {
    $db = new PDO($config['dsn'], $config['user'], $config['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $users = new \Moba\Users($db, $config);
    $records = new \Moba\Records($db);
    $hook = new \Moba\ShopifyWebhook($db, $records, $users, new \Moba\WorkOrders($records, $users, $db), new \Moba\Customers($db), $config);
    $out = $hook->handle($body, [
        'hmac' => (string) ($_SERVER['HTTP_X_SHOPIFY_HMAC_SHA256'] ?? ''),
        'topic' => (string) ($_SERVER['HTTP_X_SHOPIFY_TOPIC'] ?? ''),
        'shop' => (string) ($_SERVER['HTTP_X_SHOPIFY_SHOP_DOMAIN'] ?? ''),
    ]);
    $reply($out['status'], $out['result'], isset($out['order_id']) ? ['order_id' => $out['order_id']] : []);
} catch (Throwable $e) {
    // Shopify reintentará el aviso; el detalle queda solo en el log del servidor.
    error_log('MOBA shopify webhook: ' . get_class($e) . ': ' . $e->getMessage());
    $reply(500, 'No se pudo registrar el pedido. Revisa el log del servidor.');
}
