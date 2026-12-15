<?php
declare(strict_types=1);
namespace Moba;

use InvalidArgumentException;
use PDO;

/**
 * Punto de venta temporal: productos propios (sin stock), ventas con ticket numerado (factura simplificada)
 * y ajustes del ticket. Los importes se guardan en céntimos con IVA incluido; el servidor recalcula siempre
 * precios y totales a partir de sus propios productos.
 */
final class Pos
{
    public const MAX_LINES = 100;
    public const SETTINGS = ['ticket_width' => '80', 'footer' => 'Gracias por su compra'];

    public function __construct(private PDO $db, private Records $records, private string $imageDir, private string $timezone = 'Europe/Madrid') {}

    // ---- Productos ----------------------------------------------------------------------------

    public function products(bool $onlyActive = false): array
    {
        $rows = $this->db->query('SELECT id,name,price_cents,vat,image,position,active FROM pos_products ' . ($onlyActive ? 'WHERE active=1 ' : '') . 'ORDER BY position,name,id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map(fn($r) => ['id' => (int) $r['id'], 'name' => $r['name'], 'price_cents' => (int) $r['price_cents'], 'vat' => (float) $r['vat'], 'image' => $r['image'], 'position' => (int) $r['position'], 'active' => (bool) $r['active']], $rows);
    }

    public function saveProduct(array $p, array $actor): array
    {
        Users::allow($actor, ['admin']);
        $id = filter_var($p['id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $name = is_string($p['name'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $p['name'])) : '';
        if ($id === false || $name === '' || mb_strlen($name) > 120) { throw new InvalidArgumentException('Indica un nombre de hasta 120 caracteres.'); }
        $price = self::cents($p['price'] ?? null, 'Precio');
        $vat = filter_var($p['vat'] ?? 21, FILTER_VALIDATE_FLOAT);
        if ($vat === false || !in_array(round($vat, 2), [0.0, 4.0, 10.0, 21.0], true)) { throw new InvalidArgumentException('El IVA debe ser 0, 4, 10 o 21 %.'); }
        $position = filter_var($p['position'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => -9999, 'max_range' => 9999]]);
        if ($position === false) { throw new InvalidArgumentException('Orden no válido.'); }
        $active = !empty($p['active']);
        if ($id > 0) {
            $q = $this->db->prepare('UPDATE pos_products SET name=?,price_cents=?,vat=?,position=?,active=? WHERE id=?');
            $q->execute([$name, $price, $vat, $position, (int) $active, $id]);
            if (!$this->product($id)) { throw new InvalidArgumentException('El producto no existe.'); }
        } else {
            $this->db->prepare('INSERT INTO pos_products(name,price_cents,vat,position,active) VALUES (?,?,?,?,?)')->execute([$name, $price, $vat, $position, (int) $active]);
            $id = (int) $this->db->lastInsertId();
        }
        return $this->product($id);
    }

    /** Borra un producto del POS y su imagen. Los tickets ya emitidos guardan nombre y precio, así que no cambian. */
    public function deleteProduct(array $p, array $actor): array
    {
        Users::allow($actor, ['admin']);
        $product = $this->product((int) ($p['id'] ?? 0));
        if (!$product) { throw new InvalidArgumentException('El producto no existe o ya se eliminó.'); }
        $this->db->prepare('DELETE FROM pos_products WHERE id=?')->execute([$product['id']]);
        if ($product['image']) { @unlink($this->imageDir . '/' . basename($product['image'])); }
        return ['id' => $product['id'], 'name' => $product['name']];
    }

    public function product(int $id): ?array
    {
        foreach ($this->products() as $p) { if ($p['id'] === $id) { return $p; } }
        return null;
    }

    /** Imagen del producto: se reduce a 600 px en JPEG y se guarda fuera de la web. */
    public function uploadImage(array $p, array $file, array $actor): array
    {
        Users::allow($actor, ['admin']);
        $product = $this->product((int) ($p['id'] ?? 0));
        if (!$product) { throw new InvalidArgumentException('Guarda el producto antes de añadir la imagen.'); }
        if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) { throw new InvalidArgumentException('No se recibió la imagen. Máximo 5 MB.'); }
        if (filesize($file['tmp_name']) > 5 * 1024 * 1024) { throw new InvalidArgumentException('La imagen debe ocupar como máximo 5 MB.'); }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) { throw new InvalidArgumentException('Usa una imagen JPG, PNG o WebP.'); }
        if (!function_exists('imagecreatefromstring')) { throw new InvalidArgumentException('El servidor no puede procesar imágenes (falta la extensión GD de PHP).'); }
        $data = (string) file_get_contents($file['tmp_name']);
        $info = @getimagesizefromstring($data);
        if (!$info || $info[0] * $info[1] > 40000000) { throw new InvalidArgumentException('Imagen no válida o demasiado grande.'); }
        $src = @imagecreatefromstring($data);
        if (!$src) { throw new InvalidArgumentException('Imagen no válida.'); }
        $scale = min(1, 600 / max($info[0], $info[1]));
        $w = max(1, (int) round($info[0] * $scale)); $h = max(1, (int) round($info[1] * $scale));
        $dst = imagecreatetruecolor($w, $h);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        if (!is_dir($this->imageDir) && !mkdir($this->imageDir, 0700, true) && !is_dir($this->imageDir)) { throw new \RuntimeException('No se puede preparar el almacenamiento.'); }
        $key = bin2hex(random_bytes(16)) . '.jpg';
        if (!imagejpeg($dst, $this->imageDir . '/' . $key, 85)) { throw new \RuntimeException('No se pudo guardar la imagen.'); }
        if ($product['image']) { @unlink($this->imageDir . '/' . basename($product['image'])); }
        $this->db->prepare('UPDATE pos_products SET image=? WHERE id=?')->execute([$key, $product['id']]);
        return $this->product($product['id']);
    }

    public function serveImage(string $key): never
    {
        if (!preg_match('/^[a-f0-9]{32}\.jpg$/D', $key) || !is_file($path = $this->imageDir . '/' . $key)) { http_response_code(404); exit; }
        header_remove('Pragma');
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=604800, immutable');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }

    // ---- Ventas -------------------------------------------------------------------------------

    /** Registra una venta. Precios e IVA salen de pos_products; nunca de lo que envía el navegador. */
    public function sale(array $p, array $actor): array
    {
        Users::allow($actor, ['admin', 'sales']);
        $input = $p['lines'] ?? null;
        if (!is_array($input) || !array_is_list($input) || !$input || count($input) > self::MAX_LINES) { throw new InvalidArgumentException('Añade al menos un producto.'); }
        $products = [];
        foreach ($this->products(true) as $prod) { $products[$prod['id']] = $prod; }
        $qty = [];
        foreach ($input as $l) {
            $id = filter_var($l['product_id'] ?? null, FILTER_VALIDATE_INT);
            $n = filter_var($l['quantity'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 999]]);
            if ($id === false || !isset($products[$id])) { throw new InvalidArgumentException('Un producto de la venta ya no está disponible. Recarga el POS.'); }
            if ($n === false) { throw new InvalidArgumentException('Las cantidades deben ser números enteros entre 1 y 999.'); }
            $qty[$id] = ($qty[$id] ?? 0) + $n;
        }
        $lines = []; $total = 0;
        foreach ($qty as $id => $n) {
            if ($n > 999) { throw new InvalidArgumentException('Las cantidades deben ser números enteros entre 1 y 999.'); }
            $prod = $products[$id];
            $lines[] = ['product_id' => $id, 'name' => $prod['name'], 'quantity' => $n, 'unit_cents' => $prod['price_cents'], 'vat' => $prod['vat'], 'total_cents' => $n * $prod['price_cents']];
            $total += $n * $prod['price_cents'];
        }
        if ($total <= 0 || $total > 100000000) { throw new InvalidArgumentException('Importe total no válido.'); }
        $payment = $p['payment'] ?? '';
        if (!in_array($payment, ['card', 'cash'], true)) { throw new InvalidArgumentException('Elige la forma de pago: tarjeta o efectivo.'); }
        $given = $change = null;
        if ($payment === 'cash') {
            $given = self::cents($p['cash_given'] ?? null, 'Importe entregado');
            if ($given < $total) { throw new InvalidArgumentException('El importe entregado es menor que el total.'); }
            if ($given > $total + 100000) { throw new InvalidArgumentException('Revisa el importe entregado: el cambio supera 1.000 €.'); }
            $change = $given - $total;
        }
        $now = new \DateTimeImmutable('now', new \DateTimeZone($this->timezone));
        $year = (int) $now->format('Y');
        $own = !$this->db->inTransaction();
        if ($own) { $this->db->beginTransaction(); }
        try {
            $this->db->prepare('INSERT IGNORE INTO pos_sequences(year,last_number) VALUES (?,0)')->execute([$year]);
            $q = $this->db->prepare('SELECT last_number FROM pos_sequences WHERE year=? FOR UPDATE');
            $q->execute([$year]);
            $seq = (int) $q->fetchColumn() + 1;
            $this->db->prepare('UPDATE pos_sequences SET last_number=? WHERE year=?')->execute([$seq, $year]);
            $number = sprintf('T%d-%05d', $year, $seq);
            $this->db->prepare('INSERT INTO pos_sales(number,created_at,user_id,user_name,payment,total_cents,cash_given_cents,change_cents,lines_json) VALUES (?,?,?,?,?,?,?,?,?)')
                ->execute([$number, $now->format('Y-m-d H:i:s'), (int) $actor['id'], (string) ($actor['name'] ?? ''), $payment, $total, $given, $change, json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
            $id = (int) $this->db->lastInsertId();
            if ($own) { $this->db->commit(); }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) { $this->db->rollBack(); }
            throw $e;
        }
        return $this->get($id);
    }

    public function get(int $id): array
    {
        $q = $this->db->prepare('SELECT * FROM pos_sales WHERE id=?');
        $q->execute([$id]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        if (!$r) { throw new InvalidArgumentException('La venta no existe.'); }
        return self::sale_row($r);
    }

    /** Anula un ticket por error o de prueba: se conserva con su número y deja de contar en los totales. */
    public function void(array $p, array $actor): array
    {
        Users::allow($actor, ['admin']);
        $id = filter_var($p['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = is_string($p['reason'] ?? null) ? trim(preg_replace('/\s+/u', ' ', $p['reason'])) : '';
        if ($id === false || $id === null) { throw new InvalidArgumentException('Ticket no válido.'); }
        if (mb_strlen($reason) < 3 || mb_strlen($reason) > 255) { throw new InvalidArgumentException('Indica el motivo de la anulación (entre 3 y 255 caracteres).'); }
        $sale = $this->get($id);
        if ($sale['voided_at']) { throw new InvalidArgumentException('El ticket ya estaba anulado.'); }
        try {
            $q = $this->db->prepare('UPDATE pos_sales SET voided_at=?,voided_by=?,void_reason=? WHERE id=? AND voided_at IS NULL');
            $q->execute([(new \DateTimeImmutable('now', new \DateTimeZone($this->timezone)))->format('Y-m-d H:i:s'), (string) ($actor['name'] ?? ''), $reason, $id]);
        } catch (\PDOException) {
            throw new InvalidArgumentException('Para anular tickets, importa antes database/007_pos_void.sql en phpMyAdmin.');
        }
        if ($q->rowCount() !== 1) { throw new InvalidArgumentException('El ticket ya estaba anulado.'); }
        return $this->get($id);
    }

    /** Ventas de un día (hora de Madrid) con totales por forma de pago. */
    public function sales(string $date): array
    {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))) { throw new InvalidArgumentException('Fecha no válida.'); }
        $q = $this->db->prepare('SELECT * FROM pos_sales WHERE created_at >= ? AND created_at < ? + INTERVAL 1 DAY ORDER BY created_at DESC, id DESC');
        $q->execute([$date . ' 00:00:00', $date . ' 00:00:00']);
        $sales = array_map(self::sale_row(...), $q->fetchAll(PDO::FETCH_ASSOC));
        // Los tickets anulados se listan pero no cuentan en los totales.
        $totals = ['card' => 0, 'cash' => 0, 'count' => 0, 'voided' => 0];
        foreach ($sales as $s) {
            if ($s['voided_at']) { $totals['voided']++; continue; }
            $totals[$s['payment']] += $s['total_cents']; $totals['count']++;
        }
        return ['date' => $date, 'sales' => $sales, 'totals' => $totals];
    }

    // ---- Ajustes y datos del ticket -----------------------------------------------------------

    public function settings(): array
    {
        $out = self::SETTINGS;
        foreach ($this->db->query('SELECT name,value FROM pos_settings')->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) { if (isset($out[$k])) { $out[$k] = $v; } }
        $company = $this->records->all('settings')[0] ?? [];
        $out['company'] = ['name' => (string) ($company['name'] ?? ''), 'tax_id' => (string) ($company['tax_id'] ?? ''), 'address' => (string) ($company['address'] ?? ''), 'phone' => (string) ($company['phone'] ?? ''), 'email' => (string) ($company['email'] ?? '')];
        $out['today'] = (new \DateTimeImmutable('now', new \DateTimeZone($this->timezone)))->format('Y-m-d');
        return $out;
    }

    public function saveSettings(array $p, array $actor): array
    {
        Users::allow($actor, ['admin']);
        $width = (string) ($p['ticket_width'] ?? '80');
        if (!in_array($width, ['58', '80'], true)) { throw new InvalidArgumentException('Ancho de ticket no válido.'); }
        $footer = is_string($p['footer'] ?? null) ? trim($p['footer']) : '';
        if (mb_strlen($footer) > 300) { throw new InvalidArgumentException('El pie del ticket admite hasta 300 caracteres.'); }
        $q = $this->db->prepare('INSERT INTO pos_settings(name,value) VALUES (?,?) ON DUPLICATE KEY UPDATE value=VALUES(value)');
        $q->execute(['ticket_width', $width]);
        $q->execute(['footer', $footer]);
        return $this->settings();
    }

    // ---- Utilidades ---------------------------------------------------------------------------

    /** Importe en euros («12,50», «12.5», 12.5) a céntimos enteros. */
    public static function cents(mixed $value, string $label): int
    {
        $s = is_int($value) || is_float($value) ? (string) $value : (is_string($value) ? str_replace(',', '.', trim($value)) : '');
        if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/D', $s)) { throw new InvalidArgumentException("$label no válido: usa un importe positivo con hasta dos decimales."); }
        return (int) round(((float) $s) * 100);
    }

    private static function sale_row(array $r): array
    {
        $lines = json_decode((string) $r['lines_json'], true) ?: [];
        $vat = [];
        foreach ($lines as $l) {
            $rate = number_format((float) $l['vat'], 2, '.', '');
            $vat[$rate] = ($vat[$rate] ?? 0) + (int) $l['total_cents'];
        }
        $breakdown = [];
        foreach ($vat as $rate => $gross) {
            $base = (int) round($gross / (1 + (float) $rate / 100));
            $breakdown[] = ['rate' => (float) $rate, 'base_cents' => $base, 'tax_cents' => $gross - $base, 'total_cents' => $gross];
        }
        return ['id' => (int) $r['id'], 'number' => $r['number'], 'created_at' => $r['created_at'], 'user_name' => $r['user_name'], 'payment' => $r['payment'],
            'total_cents' => (int) $r['total_cents'], 'cash_given_cents' => $r['cash_given_cents'] === null ? null : (int) $r['cash_given_cents'],
            'change_cents' => $r['change_cents'] === null ? null : (int) $r['change_cents'], 'lines' => $lines, 'vat' => $breakdown,
            'voided_at' => $r['voided_at'] ?? null, 'voided_by' => $r['voided_by'] ?? null, 'void_reason' => $r['void_reason'] ?? null];
    }
}
