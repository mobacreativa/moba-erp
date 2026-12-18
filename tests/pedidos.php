<?php
declare(strict_types=1);
// Pedidos de la web Pedidos Pitos -> órdenes de trabajo. Solo contra la base desechable de CI.
require __DIR__.'/../app/Auth.php';
require __DIR__.'/../app/Users.php';
require __DIR__.'/../app/Records.php';
require __DIR__.'/../app/Customers.php';
require __DIR__.'/../app/WorkOrders.php';
require __DIR__.'/../app/PedidosWebhook.php';
function check(bool $ok,string $message):void { if(!$ok)throw new LogicException($message); }
$db=new PDO(getenv('MOBA_TEST_DSN'),getenv('MOBA_TEST_USER'),getenv('MOBA_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$u=new Moba\Users($db,['admin_username'=>'root-admin','admin_password_hash'=>password_hash('root-test-password',PASSWORD_DEFAULT)]);
$root=$u->root();$r=new Moba\Records($db);$w=new Moba\WorkOrders($r,$u,$db);$c=new Moba\Customers($db);
$worker=$u->save(['username'=>'pitos-worker-'.bin2hex(random_bytes(3)),'name'=>'Pitos worker','role'=>'production','active'=>true,'password'=>'pitos-worker-password'],$root);
$secret='test-secret-'.bin2hex(random_bytes(4));
$hook=new Moba\PedidosWebhook($db,$r,$u,$w,$c,['pedidos'=>['webhook_secret'=>$secret,'assignee_username'=>$worker['username']]]);
$email='pitos-'.bin2hex(random_bytes(3)).'@example.com';$tax='B'.random_int(10000000,99999999);
$webId=random_int(1000000,9999999);
$order=['id'=>$webId,'order_number'=>'2026-'.$webId,'created_at'=>'2026-12-18T10:00:00.000Z','total_units'=>130,'notes'=>"Entregar antes del día 20\nGracias",
 'customer'=>['name'=>'Ana Ruiz','company'=>'Peña El Pito','email'=>$email,'phone'=>'600111222','tax_id'=>$tax,'address'=>"Calle Feria 3\n41003 Sevilla"],
 'items'=>[['name'=>'Pito grande rojo','reference'=>'PG-01','quantity'=>100,'unit_price'=>1.25],['name'=>'Llavero <b>MOBA</b>','reference'=>null,'quantity'=>30,'unit_price'=>0.8]],
 'subtotal'=>149,'vat_rate'=>21,'total'=>180.29];
$payload=['event'=>'order.created','order'=>$order];
$body=json_encode($payload,JSON_UNESCAPED_UNICODE);
$sign=fn(string $b,string $ts,?string $s=null)=>base64_encode(hash_hmac('sha256',$ts.'.'.$b,$s??$secret,true));
$ts=(string)time();$h=['timestamp'=>$ts,'signature'=>$sign($body,$ts)];
$before=count($w->all($root));$customersBefore=(int)$db->query('SELECT COUNT(*) FROM customers')->fetchColumn();
check($hook->handle($body,['signature'=>$sign($body,$ts,'wrong')]+$h)['status']===401,'Bad signature rejected');
check($hook->handle($body.' ',$h)['status']===401,'Tampered body rejected');
$old=(string)(time()-3600);check($hook->handle($body,['timestamp'=>$old,'signature'=>$sign($body,$old)])['status']===401,'Old timestamp rejected');
check((new Moba\PedidosWebhook($db,$r,$u,$w,$c,[]))->handle($body,$h)['status']===503,'Missing config');
$other=json_encode(['event'=>'order.cancelled','order'=>$order]);check($hook->handle($other,['timestamp'=>$ts,'signature'=>$sign($other,$ts)])['result']==='Evento ignorado.','Other events ignored');
$empty=json_encode(['event'=>'order.created','order'=>['id'=>$webId,'order_number'=>'X','items'=>[]]]);check($hook->handle($empty,['timestamp'=>$ts,'signature'=>$sign($empty,$ts)])['status']===400,'Order without items rejected');
check(count($w->all($root))===$before,'Nothing created by rejected calls');
$out=$hook->handle($body,$h);check($out['status']===200 && $out['result']==='Orden creada.','Order created');
$o=$r->get('work_order',$out['order_id']);
check($o['source']==='pedidos' && $o['pedidos_order_id']===(string)$webId && $o['order_number']===$order['order_number'],'Source fields');
check($o['name']==='Pedidos Pitos '.$order['order_number'].' · Peña El Pito' && (int)$o['assignee_id']===(int)$worker['id'] && $o['status']==='pending','Order basics');
check($o['items']===[['product'=>'Pito grande rojo (PG-01)','quantity'=>100],['product'=>'Llavero <b>MOBA</b>','quantity'=>30]],'Items');
foreach(['Entregar antes del día 20','Calle Feria 3','41003 Sevilla','600111222','Total unidades: 130','CIF/NIF: '.$tax] as $needle)check(str_contains($o['instructions'],$needle),'Instructions contain '.$needle);
foreach(['1.25','180.29','149'] as $needle)check(!str_contains($o['instructions'],$needle),'Instructions exclude price '.$needle);
$cust=$c->find((int)$o['customer_id']);check($cust!==null && $cust['name']==='Peña El Pito' && $cust['tax_id']===$tax && $cust['email']===$email && $cust['address']==='Calle Feria 3, 41003 Sevilla','Customer created');
$dup=$hook->handle($body,$h);check($dup['status']===200 && $dup['order_id']===$out['order_id'] && count($w->all($root))===$before+1,'Duplicate ignored');
$edited=$w->save(['id'=>$o['id'],'version'=>$o['version'],'name'=>'Editada','assignee_id'=>$worker['id'],'customer_id'=>$o['customer_id']],$root);
check($edited['source']==='pedidos' && $edited['pedidos_order_id']===(string)$webId,'Source kept on edit');
check($hook->handle($body,$h)['order_id']===$o['id'],'Still deduplicated after edit');
// Segundo pedido con el mismo CIF escrito de otra forma y otro email: vincula el cliente existente.
$order2=['id'=>$webId+1,'order_number'=>'2026-'.($webId+1),'customer'=>['email'=>'otro-'.$email,'tax_id'=>strtolower(substr($tax,0,1)).'-'.substr($tax,1)]+$order['customer']]+$order;
$body2=json_encode(['event'=>'order.created','order'=>$order2]);
$out2=$hook->handle($body2,['timestamp'=>$ts,'signature'=>$sign($body2,$ts)]);check($r->get('work_order',$out2['order_id'])['customer_id']===$o['customer_id'],'Existing customer linked by tax id');
check((int)$db->query('SELECT COUNT(*) FROM customers')->fetchColumn()===$customersBefore+1,'Only one customer created');
// Responsable mal configurado: error claro y sin orden creada.
$bad=new Moba\PedidosWebhook($db,$r,$u,$w,$c,['pedidos'=>['webhook_secret'=>$secret,'assignee_username'=>'nobody']]);
$order3=['id'=>$webId+2]+$order;$body3=json_encode(['event'=>'order.created','order'=>$order3]);
$count=count($w->all($root));
try{$bad->handle($body3,['timestamp'=>$ts,'signature'=>$sign($body3,$ts)]);throw new LogicException('Expected assignee error');}catch(InvalidArgumentException){}
check(count($w->all($root))===$count,'No order with bad assignee');
echo "Pedidos Pitos webhook: signature, timestamp, dedupe, source, customer, items, edits and config errors OK\n";
