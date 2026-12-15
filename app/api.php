<?php

declare(strict_types=1);

require_once __DIR__.'/Pricing.php';

require_once __DIR__.'/Records.php';

require_once __DIR__.'/Quotes.php';
require_once __DIR__.'/SupplierSync.php';
require_once __DIR__.'/Pos.php';

require_once __DIR__.'/Mailer.php';
require_once __DIR__.'/Notifier.php';
require_once __DIR__.'/WorkOrders.php';
require_once __DIR__.'/GeneralTasks.php';
require_once __DIR__.'/Accounting.php';
require_once __DIR__.'/InvoiceReader.php';
require_once __DIR__.'/InvoiceSettings.php';

header('Content-Type: application/json; charset=utf-8');

try {

    if (empty($_SESSION['authenticated'])) { http_response_code(401); throw new InvalidArgumentException('Inicia sesión para continuar.'); }

    $records = new \Moba\Records($db);

    $quotes = new \Moba\Quotes($db,$records);

    $notifier = new \Moba\Notifier($users,new \Moba\Mailer($config),$config);
    $orders = new \Moba\WorkOrders($records,$users,$db,$notifier);

    $reader=new \Moba\InvoiceReader($records,$config['invoice_reader']??[],dirname(__DIR__).'/storage/invoices');
    $tasks = new \Moba\Tasks($records,$users,dirname(__DIR__).'/storage/task-files',$notifier);
    $pos = new \Moba\Pos($db,$records,dirname(__DIR__).'/storage/pos-images',(string)($config['timezone'] ?? 'Europe/Madrid'));
    $action = field($_GET,'api');

    if (!str_starts_with($action,'team_')) { \Moba\Users::allow($actor,['admin','sales']); }

    if ($_SERVER['REQUEST_METHOD'] === 'GET') {

        $action = field($_GET,'api');

        if ($action === 'account_load') { \Moba\Users::allow($actor,['admin']);$entries=$records->all('account_entry');$linked=array_column($entries,'invoice_id');$uploads=array_values(array_filter($records->all('invoice_upload'),fn($i)=>!in_array($i['id'],$linked,true)));$result=['csrf'=>$_SESSION['csrf'],'entries'=>$entries,'uploads'=>array_map(fn($i)=>array_intersect_key($i,array_flip(['id','name','status','version','deleted'])),$uploads),'reader_limits'=>$reader->limits(),'reader_enabled'=>$reader->enabled()];
        } elseif ($action === 'account_invoice_status') { $result=$reader->poll(field($_GET,'id'),$actor);
        } elseif ($action === 'account_invoice_file') { $reader->download(field($_GET,'id'),$actor);
        } elseif ($action === 'team_tasks') {
            $result=['csrf'=>$_SESSION['csrf'],'actor'=>['id'=>(int)$actor['id'],'role'=>$actor['role']],'tasks'=>$tasks->all($actor),'users'=>array_map(fn($u)=>['id'=>(int)$u['id'],'name'=>$u['name']],array_values(array_filter(array_merge([$users->root()],$users->all()),fn($u)=>$u['active'])))];
        } elseif ($action === 'team_file') { $tasks->download(field($_GET,'id'),field($_GET,'file'),$actor);
        } elseif ($action === 'team_load') {

            $result=['csrf'=>$_SESSION['csrf'],'actor'=>['id'=>$actor['id'],'name'=>$actor['name'],'role'=>$actor['role']],'orders'=>$orders->all($actor),'users'=>[],'quotes'=>[]];

            if ($actor['role']!=='production') {
                $result['customers']=$db->query('SELECT id,name FROM customers ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);

                $result['users']=array_map(fn($u)=>$actor['role']==='admin'?$u:array_intersect_key($u,array_flip(['id','name','role','active'])),$users->all());

                $result['quotes']=array_map(fn($q)=>['id'=>$q['id'],'name'=>$q['name']],$records->all('quote'));

                $result['trash']=$orders->all($actor,true);

            }

        } elseif ($action === 'team_history') {

            $orders->get(field($_GET,'id'),$actor);

            $result=$records->history('work_order',field($_GET,'id'));

            if ($actor['role']==='production') { $result=array_values(array_filter($result,fn($o)=>(int)$o['assignee_id']===(int)$actor['id'])); }

        } elseif ($action === 'load') {

            $result = ['csrf'=>$_SESSION['csrf'],'actor'=>['role'=>$actor['role']],'customers'=>$db->query('SELECT * FROM customers ORDER BY name')->fetchAll(PDO::FETCH_ASSOC)];

            foreach (\Moba\Records::KINDS as $kind) { if (!in_array($kind,['work_order','task','account_entry','invoice_upload'],true)) { $result[$kind] = $records->all($kind); } }

        } elseif ($action === 'supplier_variants') {
            // Variantes del proveedor (sin la migración 005 se devuelve una lista vacía).
            try { $result=(new \Moba\SupplierSync($db,$records,field($_GET,'supplier') ?: 'roly'))->variants(substr(field($_GET,'model'),0,40)); } catch (\PDOException) { $result=[]; }
        } elseif ($action === 'pos_load') {
            // Sin la migración 006 el POS indica qué importar en lugar de fallar.
            try { $result=['csrf'=>$_SESSION['csrf'],'actor'=>['role'=>$actor['role'],'name'=>$actor['name']],'products'=>$pos->products($actor['role']!=='admin'),'settings'=>$pos->settings()]; }
            catch (\PDOException) { $result=['missing_table'=>true]; }
        } elseif ($action === 'pos_sales') { $result=$pos->sales(field($_GET,'date'));
        } elseif ($action === 'pos_image') { $pos->serveImage(field($_GET,'key'));
        } elseif ($action === 'supplier_status') {
            $result=[];
            foreach (array_keys(\Moba\SupplierSync::SUPPLIERS) as $key) {
                try { $result[$key]=(new \Moba\SupplierSync($db,$records,$key))->status(); } catch (\PDOException) { $result=['missing_table'=>true];break; }
            }
        } elseif ($action === 'history') { if (in_array(field($_GET,'kind'),['work_order','task','account_entry','invoice_upload'],true)) { throw new InvalidArgumentException('Utiliza el histórico de órdenes.'); } $result = $records->history(field($_GET,'kind'),field($_GET,'id')); }

        else { throw new InvalidArgumentException('Acción no válida.'); }

    } elseif ($_SERVER['REQUEST_METHOD'] === 'POST') {

        if (!hash_equals($_SESSION['csrf'],field($_POST,'csrf'))) { http_response_code(403); throw new InvalidArgumentException('Formulario caducado. Recarga la página.'); }

        if (strlen(field($_POST,'payload')) > 4000000) { throw new InvalidArgumentException('Petición demasiado grande.'); }

        $input = json_decode(field($_POST,'payload'),true,64,JSON_THROW_ON_ERROR);

        if (!is_array($input)) { throw new InvalidArgumentException('Datos no válidos.'); }

        $id = is_string($input['id'] ?? null) ? $input['id'] : '';

        $version = (int)($input['version'] ?? 0);

        $action = field($_GET,'api');

        $result = match ($action) {

            'account_ocr_config' => \Moba\InvoiceSettings::save($input,$actor,dirname(__DIR__).'/config/invoice-reader.php'),
            'account_invoice_trash' => $reader->trash($input,$actor),
            'account_invoice_restore' => $reader->trash($input,$actor,true),
            'account_invoice_local' => $reader->upload($_FILES['file']??[],$actor,$input),
            'account_invoice_upload' => $reader->upload($_FILES['file']??[],$actor),
            'account_trash' => (new \Moba\Accounting($records))->trash($input,$actor),
            'account_restore' => (new \Moba\Accounting($records))->trash($input,$actor,true),
            'account_save' => (new \Moba\Accounting($records))->save($input,$actor),
            'team_task_save' => $tasks->save($input,$actor),
            'team_task_upload' => $tasks->attach($input,$_FILES['file']??[],$actor),
            'pos_product' => $pos->saveProduct($input,$actor),
            'pos_product_delete' => $pos->deleteProduct($input,$actor),
            'pos_product_image' => $pos->uploadImage($input,$_FILES['file']??[],$actor),
            'pos_sale' => $pos->sale($input,$actor),
            'pos_void' => $pos->void($input,$actor),
            'pos_settings' => $pos->saveSettings($input,$actor),
            'team_user' => $users->save($input,$actor),

            'team_order' => $orders->save($input,$actor),

            'team_order_trash' => $orders->trash($input,$actor),

            'team_order_due' => $orders->due($input,$actor),

            'team_order_restore' => $orders->trash($input,$actor,true),

            'team_progress' => $orders->progress($input,$actor),

            'calculate' => $quotes->calculate($input),

            'save_quote' => $quotes->save($input,$id,$version),

            'status' => $quotes->status($id,$version,(string)($input['status'] ?? '')),

            'save' => (function() use ($records,$input,$id,$version,$actor) {

                $kind = (string)($input['kind'] ?? '');

                \Moba\Users::allow($actor,['admin']);

                if (in_array($kind,['quote','work_order','task','account_entry','invoice_upload'],true)) { throw new InvalidArgumentException('Utiliza Guardar presupuesto.'); }

                return $records->save($kind,$input['data'] ?? [],$id,$version);

            })(),

            default => throw new InvalidArgumentException('Acción no válida.'),

        };

    } else { http_response_code(405); throw new InvalidArgumentException('Método no permitido.'); }

    echo json_encode(['ok'=>true,'data'=>$result],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);

} catch (\InvalidArgumentException|\JsonException $e) {

    if (http_response_code() < 400) { http_response_code(422); }

    echo json_encode(['ok'=>false,'error'=>$e->getMessage()],JSON_UNESCAPED_UNICODE);

} catch (\Throwable $e) {

    $conflict = $e->getCode() === 409;

    http_response_code($conflict ? 409 : 503);

    if (!$conflict) { error_log('MOBA ERP API '.get_class($e).' code '.$e->getCode()); }

    echo json_encode(['ok'=>false,'error'=>$conflict ? $e->getMessage() : 'No se pueden cargar los datos. Comprueba la migración de la base de datos.'],JSON_UNESCAPED_UNICODE);

}

exit;


