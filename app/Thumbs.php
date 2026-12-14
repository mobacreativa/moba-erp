<?php
declare(strict_types=1);
namespace Moba;

require_once __DIR__ . '/SupplierSync.php';

/** Miniaturas JPEG de imágenes de proveedor, guardadas en storage/thumbs (fuera de la web). */
final class Thumbs
{
    /** Anchos servidos por /?thumb=1. 800 solo se genera al abrir la ficha de un producto. */
    public const WIDTHS = [96, 400, 800];
    /** Anchos que preparan las sincronizaciones (listas y ficha de edición). */
    public const WARM_WIDTHS = [96, 400];

    public static function path(string $url, int $width): string
    {
        return dirname(__DIR__) . '/storage/thumbs/' . hash('sha256', $width . '|' . $url) . '.jpg';
    }

    public static function exists(string $url, int $width): bool
    {
        $f = self::path($url, $width);
        return is_file($f) && filesize($f) > 0;
    }

    /** Devuelve la ruta de la miniatura (creándola si falta) o null si no se puede generar. */
    public static function make(string $url, int $width): ?string
    {
        $url = SupplierSync::image($url);
        if ($url === null || !in_array($width, self::WIDTHS, true)) { return null; }
        if (self::exists($url, $width)) { return self::path($url, $width); }
        return self::render($url, [$width])[$width] ?? null;
    }

    /** Descarga la imagen una sola vez y genera los anchos pedidos. Devuelve [ancho => ruta]. */
    private static function render(string $url, array $widths): array
    {
        if (!function_exists('imagecreatefromstring') || !function_exists('curl_init')) { return []; }
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_NOPROGRESS => false, CURLOPT_PROGRESSFUNCTION => fn($c, $total, $done) => $done > 15000000 ? 1 : 0]);
        $data = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (!is_string($data) || $code !== 200 || $data === '') { return []; }
        $info = @getimagesizefromstring($data);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 40000000) { return []; }
        $src = @imagecreatefromstring($data);
        if (!$src) { return []; }
        $out = [];
        foreach ($widths as $width) {
            $file = self::path($url, $width);
            $scale = min(1, $width / max($info[0], $info[1]));
            $w = max(1, (int) round($info[0] * $scale)); $h = max(1, (int) round($info[1] * $scale));
            $dst = imagecreatetruecolor($w, $h);
            imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // fondo blanco para PNG con transparencia
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
            $dir = dirname($file);
            if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) { return $out; }
            $tmp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (imagejpeg($dst, $tmp, 82) && rename($tmp, $file)) { $out[$width] = $file; } else { @unlink($tmp); }
        }
        return $out;
    }

    /** Prepara las miniaturas que falten (una descarga por imagen). Devuelve [imágenes procesadas, fallidas]. */
    public static function warm(array $urls, int $limit = 400): array
    {
        $made = 0; $failed = 0;
        foreach (array_unique(array_filter(array_map(fn($u) => SupplierSync::image($u), $urls))) as $url) {
            $missing = array_values(array_filter(self::WARM_WIDTHS, fn($w) => !self::exists($url, $w)));
            if (!$missing) { continue; }
            if ($made + $failed >= $limit) { break; }
            self::render($url, $missing) ? $made++ : $failed++;
        }
        return [$made, $failed];
    }
}
