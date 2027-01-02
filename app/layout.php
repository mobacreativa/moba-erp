<?php
declare(strict_types=1);

/**
 * Barra lateral común a todas las pantallas autenticadas.
 * $current: home, quotes, customers, product, pos, team, tasks, accounting o configuration.
 * $spa: en la pantalla de presupuestos (erp.js) Inicio, Presupuestos, Productos y Configuración
 * son botones que cambian de vista sin recargar.
 */
/** Etiquetas para instalar el ERP en la pantalla de inicio (iPhone, iPad y Android) y abrirlo a pantalla completa. */
function moba_app_meta(): string
{
    return '<link rel="manifest" href="/manifest.json"><link rel="icon" href="/icon-192.png"><link rel="apple-touch-icon" href="/apple-touch-icon.png">'
        . '<meta name="apple-mobile-web-app-capable" content="yes"><meta name="mobile-web-app-capable" content="yes"><meta name="apple-mobile-web-app-title" content="MOBA ERP"><meta name="theme-color" content="#22211f">';
}

function moba_sidebar(array $actor, string $current, bool $spa = false): string
{
    $office = ($actor['role'] ?? '') !== 'production';
    $items = [
        ['home', 'Inicio', '/?view=erp', $office],
        ['quotes', 'Presupuestos', '/?view=erp&section=quotes', $office],
        ['customers', 'Clientes', '/?view=customers', $office],
        ['product', 'Productos y servicios', '/?view=erp&section=product', $office],
        ['pos', 'POS', '/?view=pos', $office],
        ['team', 'Flujo de trabajo', '/?view=team', true],
        ['tasks', 'Tareas generales', '/?view=tasks', true],
        ['accounting', 'Contabilidad', '/?view=accounting', $office],
        ['configuration', 'Configuración general', '/?view=erp&section=configuration', $office],
    ];
    $nav = '';
    foreach ($items as [$key, $label, $href, $visible]) {
        if (!$visible) { continue; }
        $active = $key === $current;
        if ($spa && in_array($key, ['home', 'quotes', 'product', 'configuration'], true)) {
            $nav .= '<button type="button" data-view="' . e($key) . '"' . ($active ? ' class="selected"' : '') . '>' . e($label) . '</button>';
        } elseif ($key === 'team' && $current === 'team') {
            $nav .= '<button type="button" id="orders" class="selected" aria-current="page">' . e($label) . '</button>';
        } else {
            $nav .= '<a href="' . e($href) . '"' . ($active ? ' class="selected" aria-current="page"' : '') . '>' . e($label) . '</a>';
        }
    }
    $who = trim((string) ($actor['name'] ?? $actor['username'] ?? ''));
    return '<aside><a class="brand" href="' . ($office ? '/?view=erp' : '/?view=team') . '"><img src="/logo-moba.png?v=20261126" alt="MOBA Creativa" width="120" height="118"><small>ERP</small></a>'
        . '<nav aria-label="Secciones">' . $nav . '</nav>'
        . '<form class="logout" method="post" action="/">'
        . ($who !== '' ? '<p class="who">' . e($who) . '</p>' : '')
        . '<input type="hidden" name="csrf" value="' . e($_SESSION['csrf'] ?? '') . '"><input type="hidden" name="action" value="logout"><button>Cerrar sesión</button></form></aside>';
}
