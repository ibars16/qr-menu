#!/bin/sh
# Carga, UNA sola vez, los datos de referencia en una BD de producción recién
# migrada: los 14 alérgenos (con sus traducciones y el esquema UE) y la
# biblioteca global de ingredientes (con sus traducciones y sus alérgenos).
# Las migraciones solo crean tablas; sin esto la app arranca sin alérgenos.
#
# Datos: deploy/reference-data.sql.gz (pg_dump --data-only desde dev, solo
# estas 7 tablas; ningún dato de restaurantes ni personal). Uso interno para
# montar producción: no se publica.
#
# Uso (necesita psql y gzip; la BD ya migrada, con doctrine:migrations:migrate):
#   deploy/load-reference-data.sh 'postgresql://usuario:clave@host:5432/bd'
#   DATABASE_URL=... deploy/load-reference-data.sh
# Acepta la DATABASE_URL de Symfony tal cual: quita ?serverVersion=…&charset=…
#
# Seguro de repetir por error: si alguna de las 7 tablas ya tiene filas, no
# toca nada y sale con error. Todo va en una transacción: o entra entero o no
# entra nada. Al final compara las filas de cada tabla con las del fichero.

set -eu

fail() {
    echo "ERROR: $*" >&2
    exit 1
}

URL="${1:-${DATABASE_URL:-}}"
[ -n "$URL" ] || fail "falta la URL de la BD (primer argumento o DATABASE_URL)"
URL="${URL%%\?*}"

FILE="$(cd "$(dirname "$0")" && pwd)/reference-data.sql.gz"
TABLES="allergen regulatory_scheme allergen_regulatory_scheme allergen_translation global_ingredient global_ingredient_allergen global_ingredient_translation"

command -v psql >/dev/null 2>&1 || fail "no se encuentra psql"
command -v gzip >/dev/null 2>&1 || fail "no se encuentra gzip"
[ -r "$FILE" ] || fail "no se puede leer $FILE"
gzip -t "$FILE" || fail "$FILE está dañado"

q() {
    psql "$URL" -X -q -A -t -v ON_ERROR_STOP=1 -c "$1"
}

echo "Comprobando la BD…"
for t in $TABLES; do
    [ "$(q "SELECT to_regclass('public.$t') IS NOT NULL")" = "t" ] \
        || fail "falta la tabla $t: ejecuta antes doctrine:migrations:migrate"
    n="$(q "SELECT count(*) FROM public.$t")"
    [ "$n" = "0" ] \
        || fail "la tabla $t ya tiene $n filas: este script es de un solo uso y no ha cargado nada"
done

# Filas que trae el fichero por tabla (las líneas entre cada COPY y su "\.").
EXPECTED="$(gzip -dc "$FILE" | awk '
    /^COPY public\./ { t = $2; sub(/^public\./, "", t); n = 0; inside = 1; next }
    inside && /^\\\.$/ { print t, n; inside = 0; next }
    inside { n++ }
')"
[ "$(printf '%s\n' "$EXPECTED" | wc -l | tr -d ' ')" = "7" ] \
    || fail "el fichero no trae las 7 tablas esperadas"

echo "Cargando $FILE…"
gzip -dc "$FILE" | psql "$URL" -X -q -v ON_ERROR_STOP=1 --single-transaction >/dev/null

echo "Comprobando los recuentos…"
while read -r t n; do
    got="$(q "SELECT count(*) FROM public.$t")"
    printf '  %-32s %6s filas\n' "$t" "$got"
    [ "$got" = "$n" ] || fail "$t tiene $got filas y el fichero trae $n"
done <<EOF
$EXPECTED
EOF

echo "Datos de referencia cargados."
