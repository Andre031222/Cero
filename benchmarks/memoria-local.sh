#!/usr/bin/env bash
set -euo pipefail

SEGUNDOS="${1:-25}"
CONNS="${2:-64}"
PUERTO="${MEMORIA_PUERTO:-18322}"
MONTON="${MEMORIA_XMX:-256m}"
JVM="${MEMORIA_JVM--XX:MaxRAM=1g -XX:ActiveProcessorCount=2}"

AQUI="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$AQUI/.." && pwd)"
APP="$AQUI/docker/apps/cero/app"

command -v java >/dev/null || { echo "falta java"; exit 1; }
if lsof -nP -iTCP:"$PUERTO" -sTCP:LISTEN >/dev/null 2>&1; then
  echo "el puerto $PUERTO está ocupado; usa MEMORIA_PUERTO=<otro>"; exit 1
fi

H2="$HOME/.m2/repository/com/h2database/h2/2.2.224/h2-2.2.224.jar"
[ -f "$H2" ] || mvn -B -q dependency:get -Dartifact=com.h2database:h2:2.2.224
[ -n "${MEMORIA_SIN_COMPILAR:-}" ] || { echo "compilando…"; (cd "$REPO/java" && mvn -B -q -DskipTests -pl cero-http,cero-core -am package); }
[ -f "$AQUI/load/LoadClient.class" ] || (cd "$AQUI/load" && javac LoadClient.java)

CLASES=$(mktemp -d)
REGISTRO="$CLASES/gc.log"
cp="$(ls "$REPO"/java/cero-http/target/cero-http-*.jar "$REPO"/java/cero-core/target/cero-core-*.jar | grep -v sources | tr '\n' ':')$H2"
javac -cp "$cp" -d "$CLASES" "$APP"/src/main/java/*.java
HOST=127.0.0.1 PORT="$PUERTO" java -Xmx"$MONTON" $JVM -Xlog:gc:file="$REGISTRO" -cp "$cp:$CLASES" App &
SERVIDOR=$!
trap 'kill $SERVIDOR 2>/dev/null || true; rm -rf "$CLASES"' EXIT

for _ in $(seq 1 100); do
  curl -s -o /dev/null -m 1 "http://127.0.0.1:$PUERTO/plaintext" && break
  sleep 0.2
done

segundos() { jcmd "$SERVIDOR" VM.uptime | awk 'NR == 2 { print $1 }'; }

asignado() {
  awk -v desde="$1" -v hasta="$2" '/Pause/ && match($0, /[0-9]+M->[0-9]+M/) {
    t = substr($1, 2) + 0
    split(substr($0, RSTART, RLENGTH), m, "M->")
    if (t >= desde && t <= hasta && antes != "") total += m[1] - antes
    antes = m[2] + 0
  } END { print total + 0 }' "$REGISTRO"
}

pausas() {
  awk -v desde="$1" -v hasta="$2" '/Pause/ && /->/ {
    t = substr($1, 2) + 0
    if (t >= desde && t <= hasta) { n++; split($0, p, "("); c = p[length(p)] + 0 }
  } END { printf "%d pausas, montón %dM", n, c }' "$REGISTRO"
}

mediana() { sort -n | awk '{ v[NR] = $1 } END { if (NR % 2) print v[(NR + 1) / 2]; else print (v[NR / 2] + v[NR / 2 + 1]) / 2 }'; }

echo "$(uname -sm) · java $(java -version 2>&1 | head -1 | cut -d'"' -f2) · -Xmx$MONTON $JVM · $CONNS conexiones · ${SEGUNDOS}s por ruta"
for ruta in json plaintext; do
  muestras=$(mktemp)
  (cd "$AQUI/load" && java LoadClient "http://127.0.0.1:$PUERTO/$ruta" "$CONNS" "$SEGUNDOS" 5 > "$muestras.csv" 2>/dev/null) &
  CARGA=$!
  sleep 10
  desde=$(segundos)
  while kill -0 $CARGA 2>/dev/null; do
    ps -o rss= -p "$SERVIDOR" | tr -d ' ' >> "$muestras"
    sleep 1
  done
  hasta=$(segundos)
  wait $CARGA
  rss=$(mediana < "$muestras")
  rps=$(cut -d, -f7 "$muestras.csv")
  errores=$(cut -d, -f5 "$muestras.csv")
  bytes=$(echo "$(asignado "$desde" "$hasta") * 1048576 / ($rps * ($hasta - $desde))" | bc -l)
  printf '/%-10s rss mediana %6.1f MB  rps %8s  asignado %5.0f B/petición  %s  errores %s\n' \
    "$ruta" "$(echo "$rss / 1024" | bc -l)" "$rps" "$bytes" "$(pausas "$desde" "$hasta")" "$errores"
  rm -f "$muestras" "$muestras.csv"
done
