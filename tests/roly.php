<?php
declare(strict_types=1);
// Importador de Roly (bloques firmados desde GitHub Actions). Solo contra la base desechable de CI.
require __DIR__.'/pricing.php';
require_once __DIR__.'/../app/Records.php';
require_once __DIR__.'/../app/Quotes.php';
require_once __DIR__.'/../app/SupplierSync.php';
function check(bool $ok,string $m):void{if(!$ok)throw new LogicException($m);}
function denied(callable $f):void{try{$f();}catch(InvalidArgumentException){return;}throw new LogicException('Expected denial');}
$db=new PDO(getenv('MOBA_TEST_DSN'),getenv('MOBA_TEST_USER'),getenv('MOBA_TEST_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
$r=new Moba\Records($db);$sync=new Moba\SupplierSync($db,$r);
$tag=strtoupper(bin2hex(random_bytes(2)));$m1='CA65'.$tag;$m2='ST12'.$tag;$m3='CA99'.$tag;
// Firma: correcta, alterada, caducada.
$body='{"a":1}';$ts=(string)time();$sig=base64_encode(hash_hmac('sha256',$ts.'.'.$body,'s3cret',true));
check(Moba\SupplierSync::verify($body,$ts,$sig,'s3cret'),'Valid signature');
check(!Moba\SupplierSync::verify($body.' ',$ts,$sig,'s3cret') && !Moba\SupplierSync::verify($body,$ts,$sig,'other') && !Moba\SupplierSync::verify($body,(string)(time()-1000),base64_encode(hash_hmac('sha256',(time()-1000).'.'.$body,'s3cret',true)),'s3cret') && !Moba\SupplierSync::verify($body,$ts,$sig,''),'Bad signatures rejected');
check(Moba\SupplierSync::basePrice([2.5,2.5,3.1,2.1])===2.5 && Moba\SupplierSync::basePrice([2,3])===3.0,'Base price = most common (tie: highest)');
// Producto creado a mano con la referencia del modelo: se enlaza, no se duplica, y conserva nombre y margen.
$manual=$r->save('product',['name'=>'Camiseta manual','reference'=>$m1,'cost'=>1,'margin'=>50,'techniques'=>['DTF'],'notes'=>'Mis notas']);
$sku=fn($model,$color,$cname,$hex,$size,$price,$stock)=>['sku'=>$model.$size.$color,'color_code'=>$color,'color_name'=>$cname,'color_hex'=>$hex,'size_name'=>$size,'price_unit'=>$price,'price_pack'=>null,'price_box'=>null,'price_ranges'=>[],'onhand'=>$stock,'incoming_date'=>'2027-01-15','incoming_qty'=>500];
check(Moba\SupplierSync::image('https://static.gorfactory.es/a/b.jpg')==='https://static.gorfactory.es/a/b.jpg' && Moba\SupplierSync::image('http://static.gorfactory.es/a.jpg')===null && Moba\SupplierSync::image('https://evil.com/a.jpg')===null && Moba\SupplierSync::image('https://static.gorfactory.es/a.jpg" onerror="x')===null,'Image URL filter');
$model1=['model'=>$m1,'modelid'=>substr($m1,2),'name'=>'Beagle','brand'=>'Roly','family'=>'Camisetas','description'=>'Camiseta algodón','image'=>'https://static.gorfactory.es/m/'.$m1.'.jpg','skus'=>[
  $sku($m1,'01','Blanco','#FFFFFF','S',2.0,100),$sku($m1,'01','Blanco','#FFFFFF','XL',2.0,0),$sku($m1,'60','Rojo','#cc0000','S',2.5,40),$sku($m1,'60','Rojo','#cc0000','XL',3.0,12)]];
$model2=['model'=>$m2,'modelid'=>substr($m2,2),'name'=>'Taza','brand'=>'Stamina','family'=>'Tazas','skus'=>[$sku($m2,'01','Blanco','','U',1.2,900)]];
$model3=['model'=>$m3,'modelid'=>substr($m3,2),'name'=>'Retirable','brand'=>'Roly','family'=>'Gorras','skus'=>[$sku($m3,'02','Negro','#000000','U',4.0,5)]];
$run=fn()=>bin2hex(random_bytes(16));
$full=function(array $chunks)use($sync,$run){$id=$run();$sync->handle(['action'=>'start','run'=>$id,'parts'=>count($chunks)]);$s=[];foreach($chunks as $c)$s[]=$sync->handle(['action'=>'chunk','run'=>$id,'models'=>$c])['summary'];return [$s,$sync->handle(['action'=>'finish','run'=>$id])];};
[$s,$end]=$full([[$model1,$model2],[$model3]]);
check($end['status']==='done' && $s[0]['created']===1 && $s[0]['updated']===1 && $s[0]['linked']===1 && $s[1]['created']===1,'First sync: create and link');
$byModel=fn($m)=>current(array_filter($r->all('product'),fn($p)=>($p['supplier_model']??'')===$m));
$p1=$byModel($m1);check($p1['id']===$manual['id'] && $p1['name']==='Camiseta manual' && $p1['margin']==50 && $p1['techniques']===['DTF'] && $p1['notes']==='Mis notas','Linked product keeps user fields');
check($p1['image']==='https://static.gorfactory.es/m/'.$m1.'.jpg','Model image stored');
check($p1['cost']==2.0 && count($p1['color_ids'])===2 && count($p1['size_ids'])===2 && $p1['source']==='roly','Synced cost/colors/sizes');
$p2=$byModel($m2);check($p2['name']==='Taza' && $p2['reference']===$m2 && $p2['category']==='Tazas' && $r->get('brand',$p2['brand_id'])['name']==='Stamina','New product created');
$white=current(array_filter($r->all('color'),fn($c)=>$c['code']==='01' && $c['supplier_id']===$p1['supplier_id']));check($white['hex']==='#ffffff','Color library with hex');
check(current(array_filter($r->all('color'),fn($c)=>$c['code']==='01'))['name']==='Blanco','Color named');
check(count($sync->variants($m1))===4 && (int)$sync->variants($m1)[0]['onhand']===100,'Variants stored with stock');
// Segunda sincronización sin cambios: no crea versiones nuevas.
$versions=$p1['version'];[$s]=$full([[$model1,$model2,$model3]]);check($s[0]['unchanged']===3 && $byModel($m1)['version']===$versions,'Unchanged models not re-versioned');
// Coste exacto en presupuesto según color y talla.
$red=current(array_filter($r->all('color'),fn($c)=>$c['code']==='60' && $c['supplier_id']===$p1['supplier_id']));
$sizeS=current(array_filter($r->all('size'),fn($x)=>$x['name']==='S'));$sizeXL=current(array_filter($r->all('size'),fn($x)=>$x['name']==='XL'));
$line=(new Moba\Quotes($db,$r))->calculate(['product_id'=>$p1['id'],'distribution'=>[['color_id'=>$white['id'],'size_id'=>$sizeS['id'],'quantity'=>10],['color_id'=>$red['id'],'size_id'=>$sizeXL['id'],'quantity'=>10]],'price'=>6]);
check(abs($line['breakdown']['product']-2.5)<0.0001 && $line['cost']==50.0 && $line['input']['cost_source']==='variants','Exact variant cost in quotes');
$manualCost=(new Moba\Quotes($db,$r))->calculate(['product_id'=>$p1['id'],'distribution'=>[['color_id'=>$white['id'],'size_id'=>$sizeS['id'],'quantity'=>10]],'price'=>6,'unit_cost'=>9]);
check(abs($manualCost['breakdown']['product']-9)<0.0001,'Manual unit cost still wins');
// Cambio de precio: nueva versión del producto con el nuevo coste base.
$model1b=$model1;foreach($model1b['skus'] as &$x){$x['price_unit']=$x['color_code']==='01'?2.2:$x['price_unit'];}unset($x);
[$s]=$full([[$model1b,$model2,$model3]]);check($s[0]['updated']===1 && $byModel($m1)['cost']==2.2,'Price change updates cost');
// Ejecución incompleta: no retira nada.
$id=$run();$sync->handle(['action'=>'start','run'=>$id,'parts'=>2]);$sync->handle(['action'=>'chunk','run'=>$id,'models'=>[$model1b]]);
$inc=$sync->handle(['action'=>'finish','run'=>$id]);check($inc['status']==='incomplete' && $byModel($m3)['active'] && $byModel($m2)['active'],'Incomplete run retires nothing');
denied(fn()=>$sync->handle(['action'=>'chunk','run'=>$id,'models'=>[]]));
// Modelo retirado por Roly: se desactiva; si vuelve, se reactiva.
[,$end]=$full([[$model1b,$model2]]);check($end['deactivated']===1 && !$byModel($m3)['active'] && $byModel($m3)['supplier_retired'],'Missing model retired');
check($sync->variants($m3)===[],'Retired variants hidden');
[,$end]=$full([[$model1b,$model2,$model3]]);check($byModel($m3)['active'] && !$byModel($m3)['supplier_retired'],'Returning model reactivated');
// Desactivado a mano: la sincronización lo respeta.
$p2=$byModel($m2);$p2['active']=false;$r->save('product',$p2,$p2['id'],$p2['version']);
$full([[$model1b,$model2,$model3]]);check(!$byModel($m2)['active'],'Manual deactivation respected');
$st=$sync->status();check($st['status']==='done' && $st['products']>=3,'Status');
denied(fn()=>$sync->handle(['action'=>'start','run'=>'bad','parts'=>1]));
denied(fn()=>$sync->handle(['action'=>'nope','run'=>$run()]));
echo "Roly sync: signature, link, create, unchanged, exact variant cost, price change, incomplete, retire/reactivate, manual deactivation OK\n";
