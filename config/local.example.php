<?php
return [
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=moba_erp;charset=utf8mb4',
    'user' => 'moba',
    'password' => '',
    'admin_username' => '',
    'admin_password_hash' => '',
    'secure_cookie' => true,
    // Pedidos de Shopify (opcional). Ver DEPLOY.md > Pedidos de Shopify.
    // 'shopify' => [
    //     'webhook_secret' => '',          // Clave de firma que muestra Shopify en Notificaciones > Webhooks
    //     'assignee_username' => '',       // Usuario (Producción o Administrador) que recibe las órdenes
    //     'shop_domain' => '',             // Opcional: tu-tienda.myshopify.com
    // ],
    // Pedidos de la web Pedidos Pitos (opcional). Ver DEPLOY.md > Pedidos de Pedidos Pitos.
    // 'pedidos' => [
    //     'webhook_secret' => '',          // La misma clave que ERP_WEBHOOK_SECRET en Railway (openssl rand -hex 32)
    //     'assignee_username' => '',       // Usuario (Producción o Administrador) que recibe las órdenes
    // ],
];
