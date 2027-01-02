<?php
declare(strict_types=1);
require __DIR__.'/../app/Auth.php';
require __DIR__.'/../app/Users.php';
require __DIR__.'/../app/Records.php';
require __DIR__.'/../app/WorkOrders.php';
function check(bool $ok,string $message):void { if(!$ok)throw new LogicException($message); }
function denied(callable $f):void {try{$f();}catch(InvalidArgumentException){return;}throw new LogicException('Expected denial');}
$db=new PDO(getenv('MOBA_TEST_DSN'),getenv('MOBA_TEST_USER'),getenv('MOBA_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$u=new Moba\Users($db,['admin_username'=>'root-admin','admin_password_hash'=>password_hash('root-test-password',PASSWORD_DEFAULT)]);
$root=$u->root();$r=new Moba\Records($db);$w=new Moba\WorkOrders($r,$u);
$worker=$u->save(['username'=>'worker-test','name'=>'Worker','role'=>'production','active'=>true,'password'=>'unique-test-password'],$root);
$other=$u->save(['username'=>'other-test','name'=>'Other','role'=>'production','active'=>true,'password'=>'other-test-password'],$root);
check(!isset($worker['password_hash']),'No hash disclosure');
check($u->login('worker-test','wrong')===null,'Wrong password');
$identity=$u->login('worker-test','unique-test-password');check($identity!==null,'Worker login');
denied(fn()=>$u->save(['username'=>'bad'],$worker));
denied(fn()=>$w->save(['name'=>'Forbidden'],$worker));
$order=$w->save(['name'=>'Print shirts','instructions'=>'30 red XL, chest logo','due_date'=>'2026-10-05','assignee_id'=>$worker['id'],'items'=>[['product'=>'Shirts','quantity'=>'30'],['product'=>'Mugs','quantity'=>12]]],$root);
check(count($w->all($worker))===1 && count($w->all($other))===0,'Assignment isolation');
check($order['order_number']==='','Order number is optional');
check(is_int($order['number']) && $order['number']>=1,'Correlative number assigned');
denied(fn()=>$w->get($order['id'],$other));
denied(fn()=>$w->progress(['id'=>$order['id'],'version'=>1,'status'=>'completed'],$other));
$updated=$w->progress(['id'=>$order['id'],'version'=>1,'status'=>'in_progress','progress'=>'Cutting'],$worker);
check($updated['items']===[['product'=>'Shirts','quantity'=>30],['product'=>'Mugs','quantity'=>12]],'Products preserved on progress');
check($updated['status']==='in_progress' && count($r->history('work_order',$order['id']))===2,'Progress history');
try{$w->progress(['id'=>$order['id'],'version'=>1,'status'=>'completed'],$worker);throw new LogicException('Lost update');}catch(RuntimeException $e){check($e->getCode()===409,'Version conflict');}
// Fecha de creación (versión 1 del historial) y fecha de entrega estimada editable solo por oficina.
check(preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/',(string)($w->get($order['id'],$root)['created_at']??''))===1,'Creation date exposed');
$created=$w->get($order['id'],$root)['created_at'];
denied(fn()=>$w->due(['id'=>$order['id'],'version'=>$updated['version'],'due_date'=>'2026-12-15'],$worker));
denied(fn()=>$w->due(['id'=>$order['id'],'version'=>$updated['version'],'due_date'=>'2026-02-30'],$root));
$dated=$w->due(['id'=>$order['id'],'version'=>$updated['version'],'due_date'=>'2026-12-15'],$root);
check($dated['due_date']==='2026-12-15' && $dated['items']===$updated['items'] && $dated['status']==='in_progress','Due date saved without touching the rest');
check($w->get($order['id'],$root)['created_at']===$created,'Creation date unchanged by edits');
$updated=$w->due(['id'=>$order['id'],'version'=>$dated['version'],'due_date'=>''],$root);
check($updated['due_date']==='','Due date cleared');
// Papelera: solo oficina elimina; la orden desaparece para todos, se puede restaurar y conserva historial.
denied(fn()=>$w->trash(['id'=>$order['id'],'version'=>$updated['version']],$worker));
$gone=$w->trash(['id'=>$order['id'],'version'=>$updated['version']],$root);
check($gone['deleted']===true && count($w->all($root))===0 && count($w->all($root,true))===1,'Trash hides order');
check(count($w->all($worker))===0 && $w->all($worker,true)===[],'Worker loses deleted order');
denied(fn()=>$w->get($order['id'],$worker));
denied(fn()=>$w->progress(['id'=>$order['id'],'version'=>$gone['version'],'status'=>'completed'],$root));
denied(fn()=>$w->save(['id'=>$order['id'],'version'=>$gone['version'],'name'=>'Edit deleted','assignee_id'=>$worker['id']],$root));
denied(fn()=>$w->trash(['id'=>$order['id'],'version'=>$gone['version']],$root));
denied(fn()=>$w->trash(['id'=>$order['id'],'version'=>$gone['version']],$worker,true));
$back=$w->trash(['id'=>$order['id'],'version'=>$gone['version']],$root,true);
check($back['deleted']===false && count($w->all($worker))===1 && $back['items']===$updated['items'] && $back['status']==='in_progress','Restore keeps content');
check(count($r->history('work_order',$order['id']))===6,'Trash and restore keep history');
foreach([0,-1,'1.23456','abc',2000000] as $bad)denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'Test','quantity'=>$bad]]],$root));
denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'','quantity'=>1]]],$root));
$session=['authenticated'=>true,'user_id'=>$worker['id'],'user_version'=>$identity['session_version']];
check($u->current($session)!==null,'Active session');
$worker['password']='replacement-password';$changed=$u->save($worker,$root);
check($u->current($session)===null,'Password update revokes session');
check($u->login('worker-test','unique-test-password')===null,'Old password invalid');
// Número de pedido: opcional, se guarda limpio, se conserva si no llega y se valida la longitud.
$extra=$w->save(['name'=>'Numbered','assignee_id'=>$worker['id']],$root);
$numbered=$w->save(['id'=>$extra['id'],'version'=>$extra['version'],'name'=>'Numbered','order_number'=>'  PED-2026  0042 ','assignee_id'=>$worker['id']],$root);
check($numbered['order_number']==='PED-2026 0042','Order number saved');
$kept=$w->save(['id'=>$extra['id'],'version'=>$numbered['version'],'name'=>'Numbered','assignee_id'=>$worker['id']],$root);
check($kept['order_number']==='PED-2026 0042','Order number kept when not sent');
denied(fn()=>$w->save(['id'=>$extra['id'],'version'=>$kept['version'],'name'=>'Numbered','order_number'=>str_repeat('9',81),'assignee_id'=>$worker['id']],$root));
denied(fn()=>$w->save(['id'=>$extra['id'],'version'=>$kept['version'],'name'=>'Numbered','order_number'=>['x'],'assignee_id'=>$worker['id']],$root));
$cleared=$w->save(['id'=>$extra['id'],'version'=>$kept['version'],'name'=>'Numbered','order_number'=>'','assignee_id'=>$worker['id']],$root);
check($cleared['order_number']==='','Order number cleared');
// Numeración correlativa: cada orden nueva recibe el siguiente número y lo conserva al editarla o cambiar su estado.
$n1=$w->save(['name'=>'Seq A','assignee_id'=>$worker['id']],$root);$n2=$w->save(['name'=>'Seq B','assignee_id'=>$worker['id']],$root);
check($n2['number']===$n1['number']+1,'Numbers are consecutive');
$n1e=$w->save(['id'=>$n1['id'],'version'=>$n1['version'],'name'=>'Seq A edited','assignee_id'=>$worker['id'],'number'=>999],$root);
check($n1e['number']===$n1['number'],'Number kept on edit and not writable');
$paid=$w->progress(['id'=>$n2['id'],'version'=>$n2['version'],'status'=>'paid'],$worker);
check($paid['status']==='paid' && $paid['number']===$n2['number'],'Finalizado y pagado status');
$card=$w->save(['id'=>$n1e['id'],'version'=>$n1e['version'],'name'=>'Seq A edited','assignee_id'=>$worker['id'],'payment_method'=>'card'],$root);
check($card['payment_method']==='card','Card payment');
denied(fn()=>$w->progress(['id'=>$n2['id'],'version'=>$paid['version'],'status'=>'done'],$worker));
// La fecha de creación importada (created_on) se conserva al editar, aunque esté vacía.
$imp=$w->save(['name'=>'Imported','assignee_id'=>$worker['id']],$root,['import'=>'excel-test','created_on'=>'2026-03-04 10:27']);
$imp2=$w->save(['id'=>$imp['id'],'version'=>$imp['version'],'name'=>'Imported edited','assignee_id'=>$worker['id']],$root);
check($imp2['created_on']==='2026-03-04 10:27' && $imp2['import']==='excel-test','Imported creation date kept');

// Productos con cantidad decimal y precio por unidad opcional (coma decimal admitida).
$priced=$w->save(['name'=>'Priced','assignee_id'=>$worker['id'],'items'=>[['product'=>'Lona','quantity'=>'1,6','price'=>'25,5'],['product'=>'Pitos','quantity'=>150,'price'=>'0.085'],['product'=>'Sin precio','quantity'=>'2','price'=>'']]],$root);
check($priced['items']===[['product'=>'Lona','quantity'=>1.6,'price'=>25.5],['product'=>'Pitos','quantity'=>150,'price'=>0.085],['product'=>'Sin precio','quantity'=>2]],'Decimal quantity and unit price');
$seen=$w->progress(['id'=>$priced['id'],'version'=>$priced['version'],'status'=>'in_progress'],$worker);
check($seen['items']===$priced['items'],'Prices kept on progress');
denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'X','quantity'=>'0']]],$root));
denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'X','quantity'=>'1,23456']]],$root));
denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'X','quantity'=>1,'price'=>'-3']]],$root));
denied(fn()=>$w->save(['name'=>'Bad','assignee_id'=>$worker['id'],'items'=>[['product'=>'X','quantity'=>1,'price'=>'abc']]],$root));
$changed['active']=false;$u->save($changed,$root);
check($u->login('worker-test','replacement-password')===null,'Disabled login');
echo "Users and work orders: roles, assignment, history, trash/restore, order number, revocation OK\n";
