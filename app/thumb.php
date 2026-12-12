<?php
declare(strict_types=1);
// Miniaturas de imágenes de proveedor para la web (solo con sesión iniciada; ver Moba\Thumbs).
// Si no se puede generar (sin GD, error de red…), se redirige a la imagen original, permitida en la CSP.
require_once __DIR__ . '/Thumbs.php';

$url = \Moba\SupplierSync::image((string) ($_GET['u'] ?? ''));
$width = (int) ($_GET['w'] ?? 96);
if ($url === null || !in_array($width, \Moba\Thumbs::WIDTHS, true)) { http_response_code(404); exit; }
$file = \Moba\Thumbs::make($url, $width);
if ($file === null) { header('Cache-Control: private, max-age=3600'); header('Location: ' . $url, true, 302); exit; }
header_remove('Pragma');
header('Content-Type: image/jpeg');
header('Cache-Control: private, max-age=604800, immutable');
header('Content-Length: ' . filesize($file));
readfile($file);
