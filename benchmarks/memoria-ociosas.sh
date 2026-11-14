#!/usr/bin/env bash
set -euo pipefail

CONNS="${1:-5000}"
PUERTO="${MEMORIA_PUERTO:-18323}"
MONTON="${MEMORIA_XMX:-512m}"
JVM="${MEMORIA_JVM--XX:MaxRAM=1g -XX:ActiveProcessorCount=2}"

AQUI="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$AQUI/.." && pwd)"
APP="$AQUI/docker/apps/cero/app"

command -v java >/dev/null || { echo "falta java"; exit 1; }
[ "$(ulimit -n)" = unlimited ] || [ "$(ulimit -n)" -ge $((CONNS + 1024)) ] || ulimit -n $((CONNS + 1024))
if lsof -nP -iTCP:"$PUERTO" -sTCP:LISTEN >/dev/null 2>&1; then
  echo "el puerto $PUERTO está ocupado; usa MEMORIA_PUERTO=<otro>"; exit 1
fi

H2="$HOME/.m2/repository/com/h2database/h2/2.2.224/h2-2.2.224.jar"
[ -f "$H2" ] || mvn -B -q dependency:get -Dartifact=com.h2database:h2:2.2.224
[ -n "${MEMORIA_SIN_COMPILAR:-}" ] || { echo "compilando…"; (cd "$REPO/java" && mvn -B -q -DskipTests -pl cero-http,cero-core -am package); }

CLASES=$(mktemp -d)
cp="$(ls "$REPO"/java/cero-http/target/cero-http-*.jar "$REPO"/java/cero-core/target/cero-core-*.jar | grep -v sources | tr '\n' ':')$H2"
javac -cp "$cp" -d "$CLASES" "$APP"/src/main/java/*.java
javac -d "$CLASES/cliente" "$AQUI/load/Ociosas.java"
HOST=127.0.0.1 PORT="$PUERTO" java -Xmx"$MONTON" $JVM -cp "$cp:$CLASES" App &
SERVIDOR=$!
CLIENTE=""
trap 'kill $SERVIDOR $CLIENTE 2>/dev/null || true; rm -rf "$CLASES"' EXIT

for _ in $(seq 1 100); do
  curl -s -o /dev/null -m 1 "http://127.0.0.1:$PUERTO/plaintext" && break
  sleep 0.2
done

usado() {
  jcmd "$SERVIDOR" GC.run >/dev/null
  jcmd "$SERVIDOR" GC.heap_info | awk '/used/ { for (i = 1; i <= NF; i++) if ($i == "used") { print $(i + 1) + 0; exit } }'
}

rss() { ps -o rss= -p "$SERVIDOR" | tr -d ' '; }

antes_monton=$(usado)
antes_rss=$(rss)

java -cp "$CLASES/cliente" Ociosas "$PUERTO" "$CONNS" > "$CLASES/cliente.txt" &
CLIENTE=$!
for _ in $(seq 1 600); do
  grep -q listas "$CLASES/cliente.txt" 2>/dev/null && break
  sleep 0.1
done
sleep 2

despues_monton=$(usado)
despues_rss=$(rss)
abiertas=$(lsof -nP -a -p "$SERVIDOR" -iTCP -sTCP:ESTABLISHED 2>/dev/null | tail -n +2 | wc -l | tr -d ' ')

echo "$(uname -sm) · java $(java -version 2>&1 | head -1 | cut -d'"' -f2) · -Xmx$MONTON $JVM"
echo "cliente: $(cat "$CLASES/cliente.txt") · conexiones abiertas en el servidor: $abiertas"
printf 'montón usado tras GC: %6.1f MB sin conexiones, %6.1f MB con %d ociosas  (%5.0f B por conexión)\n' \
  "$(echo "$antes_monton / 1024" | bc -l)" "$(echo "$despues_monton / 1024" | bc -l)" "$CONNS" \
  "$(echo "($despues_monton - $antes_monton) * 1024 / $CONNS" | bc -l)"
printf 'rss:                  %6.1f MB sin conexiones, %6.1f MB con %d ociosas  (%5.0f B por conexión)\n' \
  "$(echo "$antes_rss / 1024" | bc -l)" "$(echo "$despues_rss / 1024" | bc -l)" "$CONNS" \
  "$(echo "($despues_rss - $antes_rss) * 1024 / $CONNS" | bc -l)"
