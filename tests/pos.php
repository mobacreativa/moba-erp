<?php
declare(strict_types=1);
// Punto de venta: productos, ventas, cambio, numeración e IVA. Solo contra la base desechable de CI.
require __DIR__.'/../app/Auth.php';
require __DIR__.'/../app/Users.php';
require __DIR__.'/../app/Records.php';
require __DIR__.'/../app/Pos.php';
function check(bool $ok,string $m):void{if(!$ok)throw new LogicException($m);}
function denied(callable $f,string $needle=''):void{try{$f();}catch(InvalidArgumentException $e){if($needle===''||str_contains($e->getMessage(),$needle))return;throw new LogicException('Mensaje inesperado: '.$e->getMessage());}throw new LogicException('Expected denial');}
$db=new PDO(getenv('MOBA_TEST_DSN'),getenv('MOBA_TEST_USER'),getenv('MOBA_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$r=new Moba\Records($db);$pos=new Moba\Pos($db,$r,sys_get_temp_dir().'/moba-pos-test');
$admin=['id'=>0,'role'=>'admin','name'=>'Admin','username'=>'admin'];$sales=['id'=>7,'role'=>'sales','name'=>'Comercial','username'=>'c'];$worker=['id'=>8,'role'=>'production','name'=>'Taller','username'=>'w'];
// Importes
check(Moba\Pos::cents('12,5','x')===1250 && Moba\Pos::cents('3','x')===300 && Moba\Pos::cents(0.1,'x')===10 && Moba\Pos::cents('19.99','x')===1999,'Cents parsing');
foreach(['-1','1,234','abc','','1.2.3'] as $bad)denied(fn()=>Moba\Pos::cents($bad,'Precio'),'Precio');
// Productos: solo administración, validación.
denied(fn()=>$pos->saveProduct(['name'=>'X','price'=>'1'],$sales));
denied(fn()=>$pos->saveProduct(['name'=>'','price'=>'1'],$admin),'nombre');
denied(fn()=>$pos->saveProduct(['name'=>'X','price'=>'1','vat'=>7],$admin),'IVA');
$tag=bin2hex(random_bytes(2));
$shirt=$pos->saveProduct(['name'=>"Camiseta evento $tag",'price'=>'12,50','vat'=>21,'position'=>1,'active'=>true],$admin);
$cap=$pos->saveProduct(['name'=>"Gorra $tag",'price'=>'8','vat'=>21,'position'=>2,'active'=>true],$admin);
$book=$pos->saveProduct(['name'=>"Libro $tag",'price'=>'10.40','vat'=>4,'position'=>3,'active'=>true],$admin);
$off=$pos->saveProduct(['name'=>"Inactivo $tag",'price'=>'5','active'=>false],$admin);
check($shirt['price_cents']===1250 && $shirt['vat']===21.0 && $book['vat']===4.0 && !$off['active'],'Products saved');
check(!in_array($off['id'],array_column($pos->products(true),'id'),true) && in_array($off['id'],array_column($pos->products(),'id'),true),'Inactive hidden from sale');
$shirt=$pos->saveProduct(['id'=>$shirt['id'],'name'=>$shirt['name'],'price'=>'12,50','vat'=>21,'position'=>0,'active'=>true],$admin);check($shirt['position']===0,'Product updated');
// Venta con efectivo: el precio lo pone el servidor; líneas repetidas se agrupan; cambio correcto.
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1]],'payment'=>'card'],$worker));
denied(fn()=>$pos->sale(['lines'=>[],'payment'=>'card'],$sales),'producto');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$off['id'],'quantity'=>1]],'payment'=>'card'],$sales),'disponible');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>0]],'payment'=>'card'],$sales),'cantidades');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1.5]],'payment'=>'card'],$sales),'cantidades');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>600],['product_id'=>$shirt['id'],'quantity'=>600]],'payment'=>'card'],$sales),'cantidades');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1]],'payment'=>'bizum'],$sales),'forma de pago');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>2]],'payment'=>'cash','cash_given'=>'20'],$sales),'menor');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1]],'payment'=>'cash','cash_given'=>'2000'],$sales),'1.000');
$before=(int)$db->query('SELECT COUNT(*) FROM pos_sales')->fetchColumn();check($before===0||$before>0,'count');
$s1=$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1,'price'=>0.01],['product_id'=>$cap['id'],'quantity'=>1],['product_id'=>$shirt['id'],'quantity'=>1]],'payment'=>'cash','cash_given'=>'50'],$sales);
check($s1['total_cents']===3300 && $s1['cash_given_cents']===5000 && $s1['change_cents']===1700 && $s1['payment']==='cash','Cash sale totals and change');
check(count($s1['lines'])===2 && $s1['lines'][0]['quantity']===2 && $s1['lines'][0]['unit_cents']===1250 && $s1['user_name']==='Comercial','Lines grouped with server prices');
check($s1['vat']===[['rate'=>21.0,'base_cents'=>2727,'tax_cents'=>573,'total_cents'=>3300]],'VAT breakdown');
$year=(new DateTimeImmutable('now',new DateTimeZone('Europe/Madrid')))->format('Y');
check(preg_match('/^T'.$year.'-\d{5}$/D',$s1['number'])===1,'Ticket number format');
// Venta con tarjeta y varios tipos de IVA; numeración correlativa.
$s2=$pos->sale(['lines'=>[['product_id'=>$book['id'],'quantity'=>1],['product_id'=>$cap['id'],'quantity'=>3]],'payment'=>'card','cash_given'=>'999'],$sales);
check($s2['total_cents']===3440 && $s2['cash_given_cents']===null && $s2['change_cents']===null,'Card sale ignores cash');
check((int)substr($s2['number'],-5)===(int)substr($s1['number'],-5)+1,'Sequential numbering');
$rates=array_column($s2['vat'],null,'rate');check(isset($rates['4'],$rates['21']) && $rates['4']['base_cents']+$rates['4']['tax_cents']===1040 && $rates['21']['total_cents']===2400,'Mixed VAT');
$exact=$pos->sale(['lines'=>[['product_id'=>$cap['id'],'quantity'=>1]],'payment'=>'cash','cash_given'=>'8,00'],$sales);check($exact['change_cents']===0,'Exact cash');
// Ventas del día con totales por forma de pago.
$day=$pos->sales(substr($s1['created_at'],0,10));
$mine=array_values(array_filter($day['sales'],fn($s)=>in_array($s['id'],[$s1['id'],$s2['id'],$exact['id']],true)));
check(count($mine)===3 && $day['totals']['card']>=3440 && $day['totals']['cash']>=4100,'Daily totals');
denied(fn()=>$pos->sales('2026-02-30'),'Fecha');
check($pos->sales('2001-01-01')['totals']['count']===0,'Empty day');
// Anulación: solo administración, con motivo; se conserva y deja de contar en los totales.
$dayBefore=$pos->sales(substr($s2['created_at'],0,10))['totals'];
denied(fn()=>$pos->void(['id'=>$s2['id'],'reason'=>'Prueba'],$sales));
denied(fn()=>$pos->void(['id'=>$s2['id'],'reason'=>'x'],$admin),'motivo');
denied(fn()=>$pos->void(['id'=>999999,'reason'=>'Prueba'],$admin),'no existe');
$v=$pos->void(['id'=>$s2['id'],'reason'=>'Ticket de prueba'],$admin);
check($v['voided_at']!==null && $v['void_reason']==='Ticket de prueba' && $v['voided_by']==='Admin' && $v['number']===$s2['number'] && $v['total_cents']===3440,'Voided sale kept');
denied(fn()=>$pos->void(['id'=>$s2['id'],'reason'=>'Otra vez'],$admin),'ya estaba');
$dayAfter=$pos->sales(substr($s2['created_at'],0,10));
check($dayAfter['totals']['card']===$dayBefore['card']-3440 && $dayAfter['totals']['count']===$dayBefore['count']-1 && $dayAfter['totals']['voided']===$dayBefore['voided']+1,'Voided excluded from totals');
check(in_array($s2['id'],array_column($dayAfter['sales'],'id'),true),'Voided still listed');
$s3=$pos->sale(['lines'=>[['product_id'=>$cap['id'],'quantity'=>1]],'payment'=>'card'],$sales);
check((int)substr($s3['number'],-5)===(int)substr($exact['number'],-5)+1,'Numbering continues after void');
// Ajustes del ticket.
denied(fn()=>$pos->saveSettings(['ticket_width'=>'58'],$sales));
denied(fn()=>$pos->saveSettings(['ticket_width'=>'100'],$admin),'Ancho');
$st=$pos->saveSettings(['ticket_width'=>'58','footer'=>'¡Gracias!'],$admin);check($st['ticket_width']==='58' && $st['footer']==='¡Gracias!' && isset($st['company'],$st['today']),'Settings saved');
$pos->saveSettings(['ticket_width'=>'80','footer'=>'Gracias por su compra'],$admin);
// La imagen solo se sube a productos guardados y con archivo real.
denied(fn()=>$pos->uploadImage(['id'=>999999],[],$admin),'Guarda');
denied(fn()=>$pos->uploadImage(['id'=>$shirt['id']],['error'=>UPLOAD_ERR_OK,'tmp_name'=>'/etc/passwd'],$admin),'No se recibió');
// Borrar productos: solo administración; los tickets ya emitidos no cambian.
denied(fn()=>$pos->deleteProduct(['id'=>$shirt['id']],$sales));
$del=$pos->deleteProduct(['id'=>$shirt['id']],$admin);check($del['name']===$shirt['name'] && $pos->product($shirt['id'])===null,'Product deleted');
denied(fn()=>$pos->deleteProduct(['id'=>$shirt['id']],$admin),'no existe');
$old=$pos->get($s1['id']);check($old['lines'][0]['name']===$shirt['name'] && $old['total_cents']===3300,'Old ticket unchanged after delete');
denied(fn()=>$pos->sale(['lines'=>[['product_id'=>$shirt['id'],'quantity'=>1]],'payment'=>'card'],$sales),'disponible');
echo "POS: productos, permisos, precios del servidor, cambio, IVA, numeración, ventas del día y ajustes OK\n";
