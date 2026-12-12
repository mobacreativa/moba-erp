#!/usr/bin/env bash
# Prueba de punta a punta de tools/jhk_sync.php contra una API de JHK simulada y la base de datos de CI.
set -euo pipefail
cd "$(dirname "$0")/.."
: "${MOBA_TEST_DSN:?}" "${MOBA_TEST_USER:?}" "${MOBA_TEST_PASSWORD:?}"
rm -f /tmp/moba-jhk-mock-state
php -S 127.0.0.1:8091 tests/fixtures/jhk_mock.php >/tmp/moba-jhk-mock.log 2>&1 &
MOCK=$!
CONF=$(mktemp --suffix=.php)
trap 'kill $MOCK 2>/dev/null || true; rm -f "$CONF" /tmp/moba-jhk-mock-state' EXIT
for i in $(seq 1 20); do curl -s -o /dev/null http://127.0.0.1:8091/ && break; sleep 0.5; done
conf() { php -r 'echo "<?php return ".var_export(["dsn"=>getenv("MOBA_TEST_DSN"),"user"=>getenv("MOBA_TEST_USER"),"password"=>getenv("MOBA_TEST_PASSWORD"),"jhk"=>["token"=>$argv[1],"base_url"=>"http://127.0.0.1:8091/app"]],true).";";' "$1" > "$CONF"; }
q() { php -r '$db=new PDO(getenv("MOBA_TEST_DSN"),getenv("MOBA_TEST_USER"),getenv("MOBA_TEST_PASSWORD"));echo json_encode($db->query($argv[1])->fetchAll(PDO::FETCH_NUM));' "$1"; }
# Token incorrecto: falla sin mostrarlo.
conf wrongtoken0000000000000000; out=$(JHK_CONFIG="$CONF" php tools/jhk_sync.php 2>&1) && { echo "Debía fallar"; exit 1; }
grep -q "HTTP 404" <<<"$out"; ! grep -q "wrongtoken" <<<"$out"
# Sincronización correcta.
conf ci0jhk0token0000000000000000; out=$(JHK_CONFIG="$CONF" php tools/jhk_sync.php 2>&1)
grep -q "Modelos en el catálogo de JHK: 3" <<<"$out"
grep -q "Modelos descargados: 2 · variantes: 5 · sin variantes en este almacén: 1" <<<"$out"
grep -q "Sincronización completada." <<<"$out"
if grep -Eq "ci0jhk0token|4[.,]39|4[.,]89|7[.,]10|TSUAOVER|Oversize" <<<"$out"; then echo "La salida filtra datos:"; echo "$out"; exit 1; fi
[ "$(q "SELECT sku,price_unit,onhand,incoming_qty,image_url IS NOT NULL FROM supplier_items WHERE supplier='jhk' AND sku='TSUAOVER-BK-XL'")" = '[["TSUAOVER-BK-XL","4.8900",650,4650,1]]' ]
# La imagen de un servidor no autorizado se descarta (se usa la muestra de color de JHK).
[ "$(q "SELECT JSON_VALUE(document,'$.image') LIKE 'https://s3-eu-west-1.amazonaws.com/jhk-public/%' FROM erp_records WHERE kind='product' AND JSON_VALUE(document,'$.supplier_model')='POREGULAR'")" = '[[1]]' ]
[ "$(q "SELECT COUNT(*) FROM supplier_items WHERE image_url LIKE '%evil%'")" = '[[0]]' ]
[ "$(q "SELECT JSON_VALUE(document,'$.cost'),JSON_VALUE(document,'$.category'),JSON_VALUE(document,'$.image') LIKE 'https://s3-eu-west-1.amazonaws.com/resources.jhktshirt.com/%' FROM erp_records WHERE kind='product' AND JSON_VALUE(document,'$.source')='jhk' AND JSON_VALUE(document,'$.supplier_model')='TSUAOVER'")" = '[["4.39","Camisetas",1]]' ]
# Un fallo puntual en un modelo: el resto se actualiza y no se retira nada.
echo fail-polo > /tmp/moba-jhk-mock-state
out=$(JHK_CONFIG="$CONF" php tools/jhk_sync.php 2>&1) && { echo "Debía avisar del fallo"; exit 1; }
grep -q "POREGULAR: JHK respondió HTTP 500" <<<"$out"; grep -q "0 retirados" <<<"$out"
[ "$(q "SELECT JSON_VALUE(document,'$.active') FROM erp_records WHERE kind='product' AND JSON_VALUE(document,'$.supplier_model')='POREGULAR'")" = '[["1"]]' ]
rm -f /tmp/moba-jhk-mock-state
# Sin cambios: idempotente.
out=$(JHK_CONFIG="$CONF" php tools/jhk_sync.php 2>&1); grep -q "0 productos nuevos, 0 actualizados, 2 sin cambios" <<<"$out"
echo "JHK runner: token, catálogo, variantes, imágenes, almacén vacío, fallo parcial sin retirar, sin filtrar datos e idempotencia OK"
