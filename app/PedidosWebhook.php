<?php
declare(strict_types=1);
namespace Moba;

use InvalidArgumentException;
use PDO;

/**
 * Recibe los pedidos nuevos de la web «Pedidos Pitos» (pedidos.mobacreativa.com) y crea una orden de trabajo.
 * Firma: HMAC-SHA256 en base64 de «marca_de_tiempo.cuerpo», cabeceras X-Moba-Timestamp y X-Moba-Signature (máx. 15 min).
 * Configuración privada en config/local.php:
 *   'pedidos' => ['webhook_secret' => '…', 'assignee_username' => 'usuario']
 */
final class PedidosWebhook
{
    public const EVENT = 'order.created';

    public function __construct(private PDO $db, private Records $records, private Users $users, private WorkOrders $orders, private Customers $customers, private array $config) {}

    public static function verify(string $body, string $timestamp, string $signature, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $signature === '' || !ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > 900) { return false; }
        return hash_equals(base64_encode(hash_hmac('sha256', $timestamp . '.' . $body, $secret, true)), $signature);
    }

    /** @return array{status:int, result:string, order_id?:string} */
    public function handle(string $body, array $headers): array
    {
        $cfg = $this->config['pedidos'] ?? [];
        $secret = is_string($cfg['webhook_secret'] ?? null) ? $cfg['webhook_secret'] : '';
        if ($secret === '') { return ['status' => 503, 'result' => 'Webhook de Pedidos Pitos sin configurar.']; }
        if (!self::verify($body, (string) ($headers['timestamp'] ?? ''), (string) ($headers['signature'] ?? ''), $secret)) { return ['status' => 401, 'result' => 'Firma no válida.']; }
        $payload = json_decode($body, true);
        if (!is_array($payload)) { return ['status' => 400, 'result' => 'Datos no válidos.']; }
        if (($payload['event'] ?? '') !== self::EVENT) { return ['status' => 200, 'result' => 'Evento ignorado.']; }
        $order = is_array($payload['order'] ?? null) ? $payload['order'] : [];
        $webId = filter_var($order['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $number = self::text($order['order_number'] ?? '', 40);
        $items = self::items($order);
        if ($webId === false || $number === '' || !$items) { return ['status' => 400, 'result' => 'Pedido no válido.']; }
        $assignee = $this->assignee((string) ($cfg['assignee_username'] ?? ''));

        // Evita duplicados aunque la web reenvíe el pedido o lleguen dos avisos a la vez.
        $this->db->query("SELECT GET_LOCK('moba_pedidos_webhook', 10)");
        try {
            foreach ($this->records->all('work_order') as $existing) {
                if ((string) ($existing['pedidos_order_id'] ?? '') === (string) $webId) { return ['status' => 200, 'result' => 'Pedido ya registrado.', 'order_id' => $existing['id']]; }
            }
            $c = is_array($order['customer'] ?? null) ? $order['customer'] : [];
            $buyer = self::text($c['company'] ?? '', 160) ?: self::text($c['name'] ?? '', 160);
            $saved = $this->orders->save([
                'name' => self::text('Pedidos Pitos ' . $number . ($buyer !== '' ? ' · ' . $buyer : ''), 190),
                'instructions' => self::instructions($order, $number),
                'due_date' => '',
                'order_number' => $number,
                'quote_id' => '',
                'customer_id' => $this->customer($c),
                'assignee_id' => $assignee['id'],
                'items' => $items,
            ], ['id' => 0, 'role' => 'admin', 'username' => 'pedidos', 'name' => 'Pedidos Pitos'], ['source' => 'pedidos', 'pedidos_order_id' => (string) $webId]);
            return ['status' => 200, 'result' => 'Orden creada.', 'order_id' => $saved['id']];
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('moba_pedidos_webhook')");
        }
    }

    private function assignee(string $username): array
    {
        foreach ($this->users->all() as $user) {
            if ($username !== '' && $user['username'] === $username && $user['active'] && in_array($user['role'], ['admin', 'production'], true)) { return $user; }
        }
        throw new InvalidArgumentException('Configura en pedidos.assignee_username un usuario activo de Producción o Administrador creado en la pantalla Usuarios.');
    }

    /** Cliente del ERP: por CIF/NIF, después por email; si no existe, se crea. */
    private function customer(array $c): int
    {
        $taxId = strtoupper((string) preg_replace('/[\s.\-]/', '', self::text($c['tax_id'] ?? '', 40)));
        $email = self::text($c['email'] ?? '', 190);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) { $email = ''; }
        if ($taxId !== '') {
            $q = $this->db->prepare("SELECT id FROM customers WHERE UPPER(REPLACE(REPLACE(REPLACE(tax_id,' ',''),'.',''),'-',''))=? ORDER BY id LIMIT 1");
            $q->execute([$taxId]);
            if (($id = $q->fetchColumn()) !== false) { return (int) $id; }
        }
        if ($email !== '') {
            $q = $this->db->prepare('SELECT id FROM customers WHERE LOWER(email)=LOWER(?) ORDER BY id LIMIT 1');
            $q->execute([$email]);
            if (($id = $q->fetchColumn()) !== false) { return (int) $id; }
        }
        $name = self::text($c['company'] ?? '', 160) ?: self::text($c['name'] ?? '', 160);
        if ($name === '') { return 0; }
        return $this->customers->save([
            'name' => $name,
            'tax_id' => $taxId,
            'email' => $email,
            'phone' => self::text($c['phone'] ?? '', 40),
            'address' => self::text(str_replace("\n", ', ', (string) ($c['address'] ?? '')), 500),
        ]);
    }

    private static function items(array $order): array
    {
        $items = [];
        foreach (array_slice(is_array($order['items'] ?? null) ? $order['items'] : [], 0, 100) as $line) {
            if (!is_array($line)) { continue; }
            $name = self::text($line['name'] ?? '', 150);
            $ref = self::text($line['reference'] ?? '', 36);
            $product = self::text($name . ($ref !== '' ? ' (' . $ref . ')' : ''), 190);
            $qty = filter_var($line['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000000]]);
            if ($name === '' || $qty === false) { continue; }
            $items[] = ['product' => $product, 'quantity' => $qty];
        }
        return $items;
    }

    /** Instrucciones de producción sin precios: observaciones, contacto y envío. */
    private static function instructions(array $order, string $number): string
    {
        $c = is_array($order['customer'] ?? null) ? $order['customer'] : [];
        $date = self::text($order['created_at'] ?? '', 30);
        $out = ['Pedido ' . $number . ' recibido de Pedidos Pitos' . ($date !== '' ? ' el ' . substr($date, 0, 10) : '') . '.'];
        $units = filter_var($order['total_units'] ?? null, FILTER_VALIDATE_INT);
        if ($units !== false) { $out[] = 'Total unidades: ' . $units . '.'; }
        $notes = self::text($order['notes'] ?? '', 5000);
        if ($notes !== '') { $out[] = "\nObservaciones del cliente:\n" . $notes; }
        $who = array_filter([self::text($c['company'] ?? '', 160), self::text($c['name'] ?? '', 160), self::text($c['tax_id'] ?? '', 40) !== '' ? 'CIF/NIF: ' . self::text($c['tax_id'], 40) : '', self::text($c['email'] ?? '', 190)]);
        if ($who) { $out[] = "\nCliente:\n" . implode("\n", $who); }
        $address = self::text($c['address'] ?? '', 500);
        $phone = self::text($c['phone'] ?? '', 40);
        if ($address !== '' || $phone !== '') { $out[] = "\nEnvío:" . ($address !== '' ? "\n" . $address : '') . ($phone !== '' ? "\nTel.: " . $phone : ''); }
        return mb_substr(implode("\n", $out), 0, 20000);
    }

    private static function text(mixed $value, int $max): string
    {
        if (!is_scalar($value)) { return ''; }
        $clean = trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', str_replace("\r\n", "\n", (string) $value)));
        return mb_strcut($clean, 0, $max, 'UTF-8');
    }
}
