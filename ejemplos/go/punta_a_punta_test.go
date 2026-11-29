package main

import (
	"io"
	"net"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strconv"
	"strings"
	"testing"
	"time"
)

func arrancar(t *testing.T) string {
	binario := filepath.Join(t.TempDir(), "ejemplo")
	if salida, err := exec.Command("go", "build", "-o", binario, ".").CombinedOutput(); err != nil {
		t.Fatalf("no compila: %v\n%s", err, salida)
	}
	oyente, err := net.Listen("tcp", "127.0.0.1:0")
	if err != nil {
		t.Fatal(err)
	}
	puerto := oyente.Addr().(*net.TCPAddr).Port
	oyente.Close()
	proceso := exec.Command(binario)
	proceso.Env = append(os.Environ(), "PUERTO="+strconv.Itoa(puerto))
	if err := proceso.Start(); err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { proceso.Process.Kill(); proceso.Wait() })
	direccion := "127.0.0.1:" + strconv.Itoa(puerto)
	for limite := time.Now().Add(10 * time.Second); ; time.Sleep(20 * time.Millisecond) {
		if c, err := net.Dial("tcp", direccion); err == nil {
			c.Close()
			return "http://" + direccion
		}
		if time.Now().After(limite) {
			t.Fatalf("el ejemplo no arrancó en %s", direccion)
		}
	}
}

func pedir(t *testing.T, metodo, url, cuerpo string) (int, string) {
	t.Helper()
	peticion, _ := http.NewRequest(metodo, url, strings.NewReader(cuerpo))
	respuesta, err := http.DefaultClient.Do(peticion)
	if err != nil {
		t.Fatal(err)
	}
	defer respuesta.Body.Close()
	leido, _ := io.ReadAll(respuesta.Body)
	return respuesta.StatusCode, string(leido)
}

func TestLasTresRutas(t *testing.T) {
	base := arrancar(t)
	casos := []struct {
		metodo, camino, cuerpo, esperado string
		estado                           int
	}{
		{"GET", "/", "", `{"hola":"mundo"}`, 200},
		{"GET", "/saludo/ana", "", `{"saludo":"hola, ana"}`, 200},
		{"POST", "/eco", `{"a":[1,2],"b":{"c":"ñ"}}`, `{"a":[1,2],"b":{"c":"ñ"}}`, 200},
		{"POST", "/eco", `"hola"`, `"hola"`, 200},
		{"POST", "/eco", "null", "null", 200},
		{"POST", "/eco", "3", "3", 200},
		{"HEAD", "/", "", "", 200},
	}
	for _, c := range casos {
		if estado, cuerpo := pedir(t, c.metodo, base+c.camino, c.cuerpo); estado != c.estado || cuerpo != c.esperado {
			t.Errorf("%s %s: visto %d %q", c.metodo, c.camino, estado, cuerpo)
		}
	}
	if estado, _ := pedir(t, "POST", base+"/eco", "no es json"); estado != 400 {
		t.Errorf("un cuerpo que no es JSON da %d", estado)
	}
}
