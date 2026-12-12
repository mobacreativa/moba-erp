<?php
declare(strict_types=1);
namespace Moba;

use InvalidArgumentException;
use PDO;

/**
 * Importa en el ERP los datos de un proveedor enviados por bloques (start → chunk… → finish).
 * Los productos se crean o enlazan por modelo; la sincronización solo gestiona coste, colores, tallas,
 * marca, proveedor y si está activo. Nombre, márgenes, PVP, técnicas y notas quedan a cargo del usuario.
 */
final class SupplierSync
{
    /** Proveedores sincronizados. Los prefijos de imagen también están permitidos en la CSP de public/index.php. */
    public const SUPPLIERS = [
        'roly' => ['name' => 'Roly (Gorfactory)', 'images' => ['https://static.gorfactory.es/']],
        'jhk' => ['name' => 'JHK', 'images' => ['https://s3-eu-west-1.amazonaws.com/resources.jhktshirt.com/', 'https://s3-eu-west-1.amazonaws.com/jhk-public/']],
    ];
    private string $supplier;
    private array $summary = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'linked' => 0, 'colors' => 0, 'sizes' => 0, 'skus' => 0];

    public function __construct(private PDO $db, private Records $records, string $supplier = 'roly')
    {
        if (!isset(self::SUPPLIERS[$supplier])) { throw new InvalidArgumentException('Proveedor no válido.'); }
        $this->supplier = $supplier;
    }

    public static function verify(string $body, string $timestamp, string $signature, string $secret, ?int $now = null): bool
    {
        if ($secret === '' || $signature === '' || !ctype_digit($timestamp) || abs(($now ?? time()) - (int) $timestamp) > 900) { return false; }
        return hash_equals(base64_encode(hash_hmac('sha256', $timestamp . '.' . $body, $secret, true)), $signature);
    }

    public function handle(array $payload): array
    {
        $run = (string) ($payload['run'] ?? '');
        if (!preg_match('/^[a-f0-9]{32}$/D', $run)) { throw new InvalidArgumentException('Ejecución no válida.'); }
        return match ($payload['action'] ?? '') {
            'start' => $this->start($run, $payload),
            'chunk' => $this->chunk($run, $payload),
            'finish' => $this->finish($run, ($payload['retire'] ?? true) !== false),
            default => throw new InvalidArgumentException('Acción no válida.'),
        };
    }

    private function start(string $run, array $p): array
    {
        $parts = filter_var($p['parts'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 10000]]);
        if ($parts === false) { throw new InvalidArgumentException('Número de bloques no válido.'); }
        $this->db->prepare('INSERT INTO supplier_sync_runs(id,supplier,parts_expected) VALUES (?,?,?)')->execute([$run, $this->supplier, $parts]);
        return ['run' => $run, 'status' => 'running'];
    }

    private function runRow(string $run): array
    {
        $q = $this->db->prepare('SELECT * FROM supplier_sync_runs WHERE id=? AND supplier=?');
        $q->execute([$run, $this->supplier]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['status'] !== 'running') { throw new InvalidArgumentException('La ejecución no existe o ya terminó.'); }
        return $row;
    }

    private function chunk(string $run, array $p): array
    {
        $this->runRow($run);
        $this->summary = array_fill_keys(array_keys($this->summary), 0);
        $models = $p['models'] ?? null;
        if (!is_array($models) || !array_is_list($models) || count($models) > 500) { throw new InvalidArgumentException('Bloque no válido.'); }
        $supplierId = $this->supplierId();
        $colors = $this->index('color', fn($c) => ($c['supplier_id'] ?? '') === $supplierId ? self::key($c['code'] ?? '') : null);
        $sizes = $this->index('size', fn($s) => self::key($s['name'] ?? ''));
        $brands = $this->index('brand', fn($b) => self::key($b['name'] ?? ''));
        $products = $this->records->all('product');
        $byModel = [];$byRef = [];
        foreach ($products as $prod) {
            if (($prod['source'] ?? '') === $this->supplier && ($prod['supplier_model'] ?? '') !== '') { $byModel[self::key($prod['supplier_model'])] = $prod; }
            elseif (($prod['reference'] ?? '') !== '') { $byRef[self::key($prod['reference'])] ??= $prod; }
        }
        foreach ($models as $m) {
            $model = self::text($m['model'] ?? '', 40);
            if ($model === '' || !is_array($m['skus'] ?? null)) { continue; }
            $colorIds = [];$sizeIds = [];
            foreach ($m['skus'] as $s) {
                $code = self::text($s['color_code'] ?? '', 20);
                if ($code !== '' && !isset($colorIds[$code])) { $colorIds[$code] = $this->color($colors, $supplierId, $code, self::text($s['color_name'] ?? '', 120) ?: $code, (string) ($s['color_hex'] ?? '')); }
                $size = self::text($s['size_name'] ?? '', 40);
                if ($size !== '' && !isset($sizeIds[$size])) { $sizeIds[$size] = $this->size($sizes, $size); }
            }
            $brandName = self::text($m['brand'] ?? '', 80);
            $brandId = $brandName !== '' ? $this->brand($brands, $brandName) : '';
            $prices = array_values(array_filter(array_map(fn($s) => is_numeric($s['price_unit'] ?? null) ? round((float) $s['price_unit'], 4) : null, $m['skus']), fn($v) => $v !== null));
            $existing = $byModel[self::key($model)] ?? $byRef[self::key($model)] ?? (($id = self::text($m['modelid'] ?? '', 40)) !== '' ? $byRef[self::key($id)] ?? null : null);
            $managed = [
                'source' => $this->supplier, 'supplier_model' => $model, 'supplier_brand' => $brandName,
                'supplier_id' => $supplierId, 'color_supplier_id' => $supplierId, 'brand_id' => $brandId,
                'cost' => $prices ? self::basePrice($prices) : null,
                'image' => self::image($m['image'] ?? '', $this->supplier) ?? self::image(($m['skus'][0] ?? [])['image'] ?? '', $this->supplier) ?? '',
                'color_ids' => array_values(array_unique(array_values($colorIds))), 'size_ids' => array_values(array_unique(array_values($sizeIds))),
            ];
            if ($existing) {
                // Reactiva solo lo que retiró la propia sincronización; respeta las desactivaciones manuales.
                $managed['active'] = (bool) ($existing['active'] ?? true) || (bool) ($existing['supplier_retired'] ?? false);
                $managed['supplier_retired'] = false;
                $doc = $managed + $existing;
                if (($existing['source'] ?? '') !== $this->supplier) { $this->summary['linked']++; }
                if (self::same($existing, $doc)) { $this->summary['unchanged']++; }
                else { $this->records->save('product', $doc, $existing['id'], (int) $existing['version']); $this->summary['updated']++; }
            } else {
                $doc = $managed + ['active' => true, 'supplier_retired' => false,
                    'name' => self::text($m['name'] ?? '', 190) ?: $model, 'reference' => $model,
                    'category' => self::text($m['family'] ?? '', 120), 'notes' => self::text($m['description'] ?? '', 2000),
                    'calculation' => 'unit', 'min_qty' => 1, 'vat' => 21, 'margin' => 35, 'mode' => 'margin', 'techniques' => [], 'pvp' => null,
                ];
                $this->records->save('product', $doc);
                $this->summary['created']++;
            }
            $this->upsertSkus($run, $model, $m['skus']);
        }
        $this->db->prepare('UPDATE supplier_sync_runs SET parts_received=parts_received+1 WHERE id=?')->execute([$run]);
        return ['run' => $run, 'summary' => $this->summary];
    }

    private function finish(string $run, bool $retire = true): array
    {
        $row = $this->runRow($run);
        // Solo se retira lo que falta si llegaron todos los bloques y el origen no avisó de errores.
        $complete = $retire && (int) $row['parts_received'] === (int) $row['parts_expected'];
        $deactivated = 0;
        if ($complete) {
            $q = $this->db->prepare('SELECT DISTINCT model FROM supplier_items WHERE supplier=? AND seen_run=?');
            $q->execute([$this->supplier, $run]);
            $seen = array_flip(array_map(self::key(...), $q->fetchAll(PDO::FETCH_COLUMN)));
            foreach ($this->records->all('product') as $p) {
                if (($p['source'] ?? '') === $this->supplier && !isset($seen[self::key((string) ($p['supplier_model'] ?? ''))]) && ($p['active'] ?? true)) {
                    $p['active'] = false;$p['supplier_retired'] = true;
                    $this->records->save('product', $p, $p['id'], (int) $p['version']);
                    $deactivated++;
                }
            }
            $this->db->prepare('UPDATE supplier_items SET active=0 WHERE supplier=? AND seen_run<>?')->execute([$this->supplier, $run]);
        }
        $summary = ['deactivated' => $deactivated, 'complete' => $complete];
        $this->db->prepare('UPDATE supplier_sync_runs SET status=?,finished_at=CURRENT_TIMESTAMP,summary=? WHERE id=?')
            ->execute([$complete ? 'done' : 'incomplete', json_encode($summary), $run]);
        return ['run' => $run, 'status' => $complete ? 'done' : 'incomplete'] + $summary;
    }

    /** Coste del modelo: el precio más habitual entre sus variantes (a igualdad, el mayor). */
    public static function basePrice(array $prices): float
    {
        $count = [];
        foreach ($prices as $p) { $k = number_format((float) $p, 4, '.', ''); $count[$k] = ($count[$k] ?? 0) + 1; }
        uksort($count, fn($a, $b) => [$count[$b], (float) $b] <=> [$count[$a], (float) $a]);
        return (float) array_key_first($count);
    }

    /** Coste exacto de un reparto color×talla con los precios de cada variante; null si falta alguno. */
    public function variantCost(array $product, array $distribution): ?float
    {
        $supplier = (string) ($product['source'] ?? '');
        if (!isset(self::SUPPLIERS[$supplier]) || !$distribution) { return null; }
        $q = $this->db->prepare('SELECT price_unit FROM supplier_items WHERE supplier=? AND model=? AND color_code=? AND size_name=? AND active=1 LIMIT 1');
        $total = 0.0;$units = 0;
        foreach ($distribution as $d) {
            $qty = (int) ($d['quantity'] ?? 0);
            if ($qty <= 0) { continue; }
            $q->execute([$supplier, $product['supplier_model'] ?? '', $d['color_code'] ?? '', $d['size_name'] ?? '']);
            $price = $q->fetchColumn();
            if ($price === false || $price === null) { return null; }
            $total += $qty * (float) $price;$units += $qty;
        }
        return $units > 0 ? round($total / $units, 4) : null;
    }

    public function variants(string $model): array
    {
        $q = $this->db->prepare('SELECT sku,color_code,color_name,size_name,image_url,price_unit,price_pack,price_box,onhand,incoming_date,incoming_qty FROM supplier_items WHERE supplier=? AND model=? AND active=1 ORDER BY color_code,size_name');
        $q->execute([$this->supplier, $model]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function status(): ?array
    {
        $q = $this->db->prepare('SELECT id,started_at,finished_at,parts_expected,parts_received,status,summary FROM supplier_sync_runs WHERE supplier=? ORDER BY started_at DESC LIMIT 1');
        $q->execute([$this->supplier]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) { return null; }
        $row['summary'] = json_decode((string) $row['summary'], true) ?: null;
        $q = $this->db->prepare('SELECT COUNT(DISTINCT model), COUNT(*) FROM supplier_items WHERE supplier=? AND active=1');
        $q->execute([$this->supplier]);
        [$row['products'], $row['skus']] = array_map('intval', $q->fetch(PDO::FETCH_NUM));
        return $row;
    }

    private function upsertSkus(string $run, string $model, array $skus): void
    {
        $q = $this->db->prepare('INSERT INTO supplier_items(supplier,sku,model,color_code,color_name,size_name,image_url,price_unit,price_pack,price_box,price_ranges,onhand,incoming_date,incoming_qty,active,seen_run)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)
            ON DUPLICATE KEY UPDATE model=VALUES(model),color_code=VALUES(color_code),color_name=VALUES(color_name),size_name=VALUES(size_name),image_url=VALUES(image_url),price_unit=VALUES(price_unit),price_pack=VALUES(price_pack),price_box=VALUES(price_box),price_ranges=VALUES(price_ranges),onhand=VALUES(onhand),incoming_date=VALUES(incoming_date),incoming_qty=VALUES(incoming_qty),active=1,seen_run=VALUES(seen_run)');
        $num = fn($v) => is_numeric($v) ? round((float) $v, 4) : null;
        $int = fn($v) => is_numeric($v) ? (int) $v : null;
        foreach (array_slice($skus, 0, 2000) as $s) {
            $sku = self::text($s['sku'] ?? '', 40);
            if ($sku === '') { continue; }
            $date = (string) ($s['incoming_date'] ?? '');
            $ranges = is_array($s['price_ranges'] ?? null) && $s['price_ranges'] ? json_encode(array_slice($s['price_ranges'], 0, 10)) : null;
            $q->execute([$this->supplier, $sku, $model, self::text($s['color_code'] ?? '', 20), self::text($s['color_name'] ?? '', 120), self::text($s['size_name'] ?? '', 40), self::image($s['image'] ?? '', $this->supplier),
                $num($s['price_unit'] ?? null), $num($s['price_pack'] ?? null), $num($s['price_box'] ?? null), $ranges,
                $int($s['onhand'] ?? null), preg_match('/^\d{4}-\d{2}-\d{2}$/D', substr($date, 0, 10)) ? substr($date, 0, 10) : null, $int($s['incoming_qty'] ?? null), $run]);
            $this->summary['skus']++;
        }
    }

    private function supplierId(): string
    {
        foreach ($this->records->all('supplier') as $s) { if (($s['source'] ?? '') === $this->supplier) { return $s['id']; } }
        return $this->records->save('supplier', ['name' => self::SUPPLIERS[$this->supplier]['name'], 'source' => $this->supplier, 'active' => true, 'notes' => 'Creado por la sincronización con la API del proveedor.'])['id'];
    }

    private function index(string $kind, callable $key): array
    {
        $out = [];
        foreach ($this->records->all($kind) as $r) { $k = $key($r); if ($k !== null && $k !== '') { $out[$k] ??= $r; } }
        return $out;
    }

    private function color(array &$colors, string $supplierId, string $code, string $name, string $hex): string
    {
        $c = $colors[self::key($code)] ?? null;
        // Sin código de color en este artículo: se conserva el que ya había (o gris si es nuevo).
        $hex = preg_match('/^#?([a-fA-F0-9]{6})/', trim($hex), $m) ? '#' . strtolower($m[1]) : ($c['hex'] ?? '#cccccc');
        if ($c && $c['name'] === $name && $c['hex'] === $hex && $c['active']) { return $c['id']; }
        $doc = ['name' => $name, 'code' => $code, 'hex' => $hex, 'supplier_id' => $supplierId, 'active' => true] + ($c ?? []);
        $doc['name'] = $name;$doc['hex'] = $hex;$doc['active'] = true;
        $saved = $this->records->save('color', $doc, $c['id'] ?? '', (int) ($c['version'] ?? 0));
        $this->summary['colors']++;
        return ($colors[self::key($code)] = $saved)['id'];
    }

    private function size(array &$sizes, string $name): string
    {
        $s = $sizes[self::key($name)] ?? null;
        if ($s && $s['active']) { return $s['id']; }
        $doc = $s ? ['active' => true] + $s : ['name' => $name, 'active' => true];
        $doc['active'] = true;
        $saved = $this->records->save('size', $doc, $s['id'] ?? '', (int) ($s['version'] ?? 0));
        $this->summary['sizes']++;
        return ($sizes[self::key($name)] = $saved)['id'];
    }

    private function brand(array &$brands, string $name): string
    {
        if (isset($brands[self::key($name)])) { return $brands[self::key($name)]['id']; }
        return ($brands[self::key($name)] = $this->records->save('brand', ['name' => $name, 'active' => true]))['id'];
    }

    private static function same(array $a, array $b): bool
    {
        foreach (['source', 'supplier_model', 'supplier_brand', 'supplier_id', 'color_supplier_id', 'brand_id', 'cost', 'image', 'active', 'supplier_retired'] as $k) {
            if (($a[$k] ?? null) != ($b[$k] ?? null)) { return false; }
        }
        foreach (['color_ids', 'size_ids'] as $k) {
            $x = $a[$k] ?? [];$y = $b[$k] ?? [];sort($x);sort($y);
            if ($x !== $y) { return false; }
        }
        return true;
    }

    /** Solo URLs https de los servidores de imágenes del proveedor (o de cualquiera de los permitidos). */
    public static function image(mixed $url, ?string $supplier = null): ?string
    {
        if (!is_string($url)) { return null; }
        $url = trim($url);
        if (str_starts_with($url, '//')) { $url = 'https:' . $url; }
        if (strlen($url) > 500 || !preg_match('#^https://[a-z0-9.-]+/[^\s"\'<>]*$#iD', $url)) { return null; }
        $prefixes = $supplier !== null ? (self::SUPPLIERS[$supplier]['images'] ?? []) : array_merge(...array_column(self::SUPPLIERS, 'images'));
        foreach ($prefixes as $prefix) { if (str_starts_with($url, $prefix) && !str_contains(substr($url, strlen($prefix)), '..')) { return $url; } }
        return null;
    }

    private static function key(string $v): string { return strtoupper((string) preg_replace('/[^a-zA-Z0-9]/', '', $v)); }

    private static function text(mixed $v, int $max): string
    {
        return is_scalar($v) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string) $v)), 0, $max) : '';
    }
}
