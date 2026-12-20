#!/usr/bin/env bash
set -euo pipefail

RAIZ="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REPO=https://github.com/Andre031222/Cero
TMP=$(mktemp -d "${TMPDIR:-/tmp}/cero-new.XXXXXX")
PID=""
fallos=0
LOCAL=1
[ "${CERO_DESDE_GITHUB:-}" != 1 ] || LOCAL=""

for p in python3.14 python3.13 python3.12 python3; do
  if command -v "$p" >/dev/null && "$p" -c 'import sys; sys.exit(sys.version_info < (3, 12))'; then PY=$p; break; fi
done

limpiar() {
  [ -z "$PID" ] || kill "$PID" 2>/dev/null || true
  rm -rf "$TMP"
}
trap limpiar EXIT

puerto_libre() {
  "$PY" -c 'import socket; s = socket.socket(); s.bind(("127.0.0.1", 0)); print(s.getsockname()[1])'
}

traer() {
  grep -o "git clone .*$REPO.* set $1" "$TMP/demo-$1.log" | sed "${LOCAL:+s|$REPO|file://$RAIZ|}" >"$TMP/traer.sh" &&
    sh "$TMP/traer.sh"
}

construir() {
  case "$1" in
    java)   mvn -B -q package -DskipTests ;;
    rust)   grep -q "git = \"$REPO\"" Cargo.toml
            cargo build --release -q ${LOCAL:+--config "patch.\"$REPO\".cero-http.path=\"$RAIZ/rust/cero-http\""} ;;
    c++)    grep -q "GIT_REPOSITORY $REPO" CMakeLists.txt
            cmake -S . -B build -DCMAKE_BUILD_TYPE=Release ${LOCAL:+-DFETCHCONTENT_SOURCE_DIR_CERO="$RAIZ"} >/dev/null
            cmake --build build -j >/dev/null ;;
    python) grep -q "git+$REPO#subdirectory=python" requirements.txt
            "$PY" -m venv "$TMP/venv"
            sed "${LOCAL:+s|git+$REPO|git+file://$RAIZ|}" requirements.txt >"$TMP/requisitos-locales.txt"
            "$TMP/venv/bin/pip" install -q -r "$TMP/requisitos-locales.txt"
            "$TMP/venv/bin/python" -I -c 'import cero.servidor' ;;
    php)    traer php && php prueba_punta_a_punta.php ;;
    go)     grep -q "go get ${REPO#https://}/go" "$TMP/demo-go.log" &&
            { [ -z "$LOCAL" ] || go mod edit -replace "${REPO#https://}/go=$RAIZ/go"; } &&
            go get "${REPO#https://}/go" && go test -count=1 ./... && go build -o hola . ;;
    csharp) traer csharp && dotnet build -c Release -nologo -v q ;;
    typescript) traer typescript && node vendor/cero/typescript/empaquetar.ts &&
            npm install --no-audit --no-fund && node --test punta_a_punta.test.ts ;;
  esac
}

arrancar() {
  case "$1" in
    java)   PUERTO=$3 exec java -jar "target/$2.jar" ;;
    rust)   PUERTO=$3 exec "./target/release/$2" ;;
    c++)    PUERTO=$3 exec ./build/hola ;;
    python) PUERTO=$3 exec "$TMP/venv/bin/python" -B app.py ;;
    php)    PUERTO=$3 exec php app.php ;;
    go)     PUERTO=$3 exec ./hola ;;
    csharp) PUERTO=$3 exec dotnet "bin/Release/net10.0/$2.dll" ;;
    typescript) PUERTO=$3 exec node app.ts ;;
  esac
}

probar() {
  local lenguaje=$1 nombre="demo-$1" puerto cuerpo="" i
  [ "$lenguaje" != c++ ] || nombre=demo-cxx
  (cd "$TMP" && "$RAIZ/cero" new "$nombre" --lenguaje "$lenguaje") >"$TMP/$nombre.log" 2>&1 || return 1
  (cd "$TMP/$nombre" && construir "$lenguaje") >>"$TMP/$nombre.log" 2>&1 || return 1
  puerto=$(puerto_libre)
  (cd "$TMP/$nombre" && arrancar "$lenguaje" "$nombre" "$puerto") >>"$TMP/$nombre.log" 2>&1 &
  PID=$!
  for i in $(seq 100); do
    cuerpo=$(curl -fsS "http://127.0.0.1:$puerto/" 2>/dev/null) && break
    kill -0 "$PID" 2>/dev/null || break
    sleep 0.2
  done
  kill "$PID" 2>/dev/null || true
  wait "$PID" 2>/dev/null || true
  PID=""
  printf '%s\n' "$cuerpo" >>"$TMP/$nombre.log"
  case "$cuerpo" in
    '{"hola":"mundo"}'|*'"estado":"funcionando"'*) return 0 ;;
    *) return 1 ;;
  esac
}

for lenguaje in ${*:-java rust c++ python php go csharp typescript}; do
  if probar "$lenguaje"; then
    echo "  ok cero new --lenguaje $lenguaje"
  else
    echo "  x  cero new --lenguaje $lenguaje"
    tail -n 15 "$TMP"/demo-*"${lenguaje/++/xx}.log" | sed 's/^/     /'
    fallos=$((fallos + 1))
  fi
done
exit $((fallos > 0))
