#!/usr/bin/env bash
# Prueba de punta a punta: tools/roly_sync.php contra una API de Roly simulada y el ERP local (127.0.0.1:8080).
set -euo pipefail
cd "$(dirname "$0")/.."
php -S 127.0.0.1:8090 tests/fixtures/roly_mock.php >/tmp/moba-roly-mock.log 2>&1 &
MOCK=$!
trap 'kill $MOCK 2>/dev/null || true' EXIT
for i in $(seq 1 20); do curl -s -o /dev/null http://127.0.0.1:8090/ && break; sleep 0.5; done
run() { ROLY_BASE_URL=http://127.0.0.1:8090 ERP_URL=http://127.0.0.1:8080 ROLY_USERNAME="$1" ROLY_PASSWORD=ci-roly-pass ROLY_SYNC_SECRET="$2" php tools/roly_sync.php 2>&1; }
# Credenciales incorrectas y firma incorrecta: fallan sin enviar nada.
out=$(run wrong ci-roly-sync-secret) && { echo "Debía fallar el login"; exit 1; }
grep -q "Login en Roly rechazado (HTTP 400)" <<<"$out"
out=$(run ci-roly wrong-secret) && { echo "Debía fallar la firma"; exit 1; }
grep -q "HTTP 401: Firma no válida" <<<"$out"
# Sincronización correcta.
out=$(run ci-roly ci-roly-sync-secret)
grep -q "Catálogo: 5 referencias" <<<"$out"
grep -q "Modelos: 2 · referencias con precio: 5" <<<"$out"
grep -q "Sincronización completada." <<<"$out"
# El registro de GitHub es público: nunca debe contener precios, modelos ni nombres.
if grep -Eq "2[.,]15|3[.,]05|1[.,]40|CA6502|ST4100|Beagle|Taza|Blanco|tok-ci|ci-roly-pass" <<<"$out"; then echo "La salida filtra datos:"; echo "$out"; exit 1; fi
php -r '
$db=new PDO(getenv("MOBA_TEST_DSN"),getenv("MOBA_TEST_USER"),getenv("MOBA_TEST_PASSWORD"));
$v=$db->query("SELECT sku,price_unit,onhand,incoming_date FROM supplier_items WHERE supplier=\"roly\" AND model IN (\"CA6502\",\"ST4100\") AND active=1 ORDER BY sku")->fetchAll(PDO::FETCH_ASSOC);
$by=array_column($v,null,"sku");
if(count($v)!==5||(float)$by["CA6502XL60"]["price_unit"]!==3.05||(int)$by["CA6502S01"]["onhand"]!==120||$by["CA6502XL60"]["incoming_date"]!=="2027-01-20"||(float)$by["ST4100U01"]["price_unit"]!==1.4){fwrite(STDERR,"Variantes incorrectas\n");exit(1);}
$img=$db->query("SELECT sku,image_url FROM supplier_items WHERE supplier=\"roly\" AND model IN (\"CA6502\",\"ST4100\")")->fetchAll(PDO::FETCH_KEY_PAIR);
if(!str_starts_with((string)$img["CA6502S60"],"https://static.gorfactory.es/")||$img["ST4100U01"]!==null){fwrite(STDERR,"Imágenes incorrectas\n");exit(1);}
$p=$db->query("SELECT JSON_VALUE(document,\"$.cost\") c, JSON_VALUE(document,\"$.name\") n FROM erp_records WHERE kind=\"product\" AND JSON_VALUE(document,\"$.supplier_model\")=\"CA6502\"")->fetch(PDO::FETCH_ASSOC);
if(!$p||(float)$p["c"]!==2.15||$p["n"]!=="Beagle"){fwrite(STDERR,"Producto incorrecto\n");exit(1);}
'
# Repetir leyendo credenciales de un archivo de configuración (como en el servidor): sin cambios.
CONF=$(mktemp --suffix=.php)
printf '%s\n' "<?php return ['roly' => ['username' => 'ci-roly', 'password' => 'ci-roly-pass', 'sync_secret' => 'ci-roly-sync-secret', 'base_url' => 'http://127.0.0.1:8090', 'erp_url' => 'http://127.0.0.1:8080']];" > "$CONF"
out=$(ROLY_CONFIG="$CONF" php tools/roly_sync.php 2>&1)
rm -f "$CONF"
grep -q "0 productos nuevos, 0 actualizados, 2 sin cambios" <<<"$out"
# Configuración incompleta: mensaje claro.
CONF=$(mktemp --suffix=.php); echo "<?php return ['roly' => []];" > "$CONF"
out=$(ROLY_CONFIG="$CONF" php tools/roly_sync.php 2>&1) && { echo "Debía fallar sin configuración"; exit 1; }
rm -f "$CONF"; grep -q "Falta 'username'" <<<"$out"
echo "Roly runner: login, firma, catálogo, tarifa, stock, sin filtrar datos e idempotencia OK"
