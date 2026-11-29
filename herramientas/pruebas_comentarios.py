import importlib.util
import os
import subprocess
import sys
import tempfile
import unittest

AQUI = os.path.dirname(os.path.abspath(__file__))
RUTA = os.path.join(AQUI, "comentarios.py")


def cargar():
    espec = importlib.util.spec_from_file_location("comentarios", RUTA)
    modulo = importlib.util.module_from_spec(espec)
    espec.loader.exec_module(modulo)
    return modulo


def quitar(texto, extension):
    return cargar().procesar(texto, extension)[0]


def ejecutar(*argumentos):
    return subprocess.run(
        [sys.executable, "-I", RUTA, *argumentos],
        capture_output=True,
        text=True,
    )


class PruebasComentarios(unittest.TestCase):
    def test_url_en_cadena_se_conserva(self):
        entrada = 'String u = "http://x/*y*/";\n'
        self.assertEqual(quitar(entrada, ".java"), entrada)

    def test_caracter_barra_se_conserva(self):
        self.assertEqual(quitar("char c = '/'; // fin\n", ".java"), "char c = '/';\n")

    def test_bloque_de_texto_java(self):
        entrada = 'String t = """\n    hola // no\n    """;\n'
        self.assertEqual(quitar(entrada, ".java"), entrada)

    def test_cadena_cruda_rust(self):
        entrada = 'let s = r#"a // b"#;\n'
        self.assertEqual(quitar(entrada, ".rs"), entrada)

    def test_lifetime_rust(self):
        self.assertEqual(
            quitar("fn f<'a>(x: &'a str) {} // c\n", ".rs"),
            "fn f<'a>(x: &'a str) {}\n",
        )

    def test_caracteres_rust(self):
        entrada = "let a = '\"'; let b = '\\''; let c = b'x'; // c\n"
        esperado = "let a = '\"'; let b = '\\''; let c = b'x';\n"
        self.assertEqual(quitar(entrada, ".rs"), esperado)

    def test_plantilla_typescript(self):
        entrada = "const u = `http://x/${a}\n// no`; // c\n"
        self.assertEqual(quitar(entrada, ".ts"), "const u = `http://x/${a}\n// no`;\n")

    def test_bloque_dentro_de_una_interpolacion_typescript(self):
        entrada = "const a = `x${f() /* oculto */}y`;\n"
        self.assertEqual(cargar().procesar(entrada, ".ts")[1], [1])
        self.assertEqual(quitar(entrada, ".ts"), "const a = `x${f() }y`;\n")

    def test_linea_dentro_de_una_interpolacion_typescript(self):
        entrada = "const a = `${g() // oculto\n}`;\n"
        self.assertEqual(cargar().procesar(entrada, ".ts")[1], [1])

    def test_plantilla_anidada_typescript(self):
        entrada = "const a = `a${`b${c}`}d`; // c\n"
        self.assertEqual(quitar(entrada, ".ts"), "const a = `a${`b${c}`}d`;\n")

    def test_llaves_dentro_de_una_interpolacion_typescript(self):
        entrada = "const a = `${ {b: 1}.b }`; /* c */\n"
        self.assertEqual(quitar(entrada, ".ts"), "const a = `${ {b: 1}.b }`;\n")

    def test_regex_con_acento_grave_typescript(self):
        entrada = "const r = /`/; // c\nconst s = 1; /* d */\n"
        self.assertEqual(cargar().procesar(entrada, ".ts")[1], [1, 2])

    def test_regex_con_barras_no_es_comentario_typescript(self):
        for entrada in ["const r = /\\/\\//;\n", "f(/[/*]/, x);\n", "return /a\\/b/.test(c);\n", "x => /'/\n"]:
            self.assertEqual(quitar(entrada, ".ts"), entrada, entrada)

    def test_division_no_es_regex_typescript(self):
        entrada = "const x = a / b / c; // c\nconst y = (d) / 2; // e\n"
        self.assertEqual(quitar(entrada, ".ts"), "const x = a / b / c;\nconst y = (d) / 2;\n")

    def test_palabra_clave_tras_un_punto_es_propiedad_typescript(self):
        entrada = "const x = o.delete / 2 // c\n"
        self.assertEqual(cargar().procesar(entrada, ".ts")[1], [1])
        self.assertEqual(quitar(entrada, ".ts"), "const x = o.delete / 2\n")

    def test_incremento_cierra_un_operando_typescript(self):
        for entrada in ["a++ / 2 // c\n", "a-- / 2 // c\n"]:
            self.assertEqual(cargar().procesar(entrada, ".ts")[1], [1], entrada)

    def test_regex_tras_la_condicion_de_un_if_typescript(self):
        for entrada in ["if (x) /\\/\\//.test(y)\n", "while (a(b)) /\\/\\//.exec(c)\n"]:
            self.assertEqual(quitar(entrada, ".ts"), entrada, entrada)
        self.assertEqual(quitar("const y = f(x) / 2; // c\n", ".ts"), "const y = f(x) / 2;\n")

    def test_bloque_anidado_rust(self):
        self.assertEqual(quitar("/* a /* b */ c */ x", ".rs"), "x")

    def test_cadena_literal_csharp(self):
        entrada = 'var s = @"c:\\x"" // no"; // c\n'
        self.assertEqual(quitar(entrada, ".cs"), 'var s = @"c:\\x"" // no";\n')

    def test_cadena_cruda_csharp(self):
        entrada = 'var s = """\n  a // b "" \\\n  """; /* c */\n'
        self.assertEqual(quitar(entrada, ".cs"), 'var s = """\n  a // b "" \\\n  """;\n')
        entrada = 'var j = """{"a":"//"}""";\n'
        self.assertEqual(quitar(entrada, ".cs"), entrada)

    def test_interpolada_csharp(self):
        entrada = 'var s = $@"{x}// no"; var t = $"{y}/*no*/"; // c\n'
        esperado = 'var s = $@"{x}// no"; var t = $"{y}/*no*/";\n'
        self.assertEqual(quitar(entrada, ".cs"), esperado)

    def test_hueco_de_interpolada_csharp(self):
        entrada = 'var s = $"{(b ? "\\"" : "y")} // no"; // c\n'
        esperado = 'var s = $"{(b ? "\\"" : "y")} // no";\n'
        self.assertEqual(quitar(entrada, ".cs"), esperado)
        entrada = 'var t = $@"{f("a", @"b""")} /* no */ {{"; var u = $"{{x}} // no {d["k"]}";\n'
        self.assertEqual(quitar(entrada, ".cs"), entrada)

    def test_linea_entera_desaparece(self):
        entrada = "a\n\n// c\n\nb\n// d\nc\n"
        self.assertEqual(quitar(entrada, ".java"), "a\n\nb\nc\n")

    def test_javadoc_desaparece(self):
        entrada = (
            "class A {\n"
            "    /**\n"
            "     * Hace algo.\n"
            "     */\n"
            "    void f() {}\n"
            "}\n"
        )
        self.assertEqual(quitar(entrada, ".java"), "class A {\n    void f() {}\n}\n")

    def test_python_comentario_y_docstring(self):
        entrada = (
            "#!/usr/bin/env python3\n"
            "# x\n"
            "def f():\n"
            '    """doc"""\n'
            '    s = "#no"  # fuera\n'
            "    return s\n"
        )
        esperado = (
            "#!/usr/bin/env python3\n"
            "def f():\n"
            '    s = "#no"\n'
            "    return s\n"
        )
        self.assertEqual(quitar(entrada, ".py"), esperado)

    def test_python_docstring_unico_queda_con_pass(self):
        entrada = 'class A:\n    """solo"""\n'
        self.assertEqual(quitar(entrada, ".py"), "class A:\n    pass\n")

    def test_directivas_cpp_se_conservan(self):
        entrada = "#pragma once\n#include <x>\nint a; // c\n"
        self.assertEqual(
            quitar(entrada, ".hpp"), "#pragma once\n#include <x>\nint a;\n"
        )

    def test_separador_de_digitos_cpp(self):
        entrada = "int n = 1'000'000; // c\nchar c = '/';\n"
        self.assertEqual(quitar(entrada, ".cpp"), "int n = 1'000'000;\nchar c = '/';\n")

    def test_cadena_cruda_cpp(self):
        entrada = 'auto s = R"x(a // b)x"; /* c */\n'
        self.assertEqual(quitar(entrada, ".cpp"), 'auto s = R"x(a // b)x";\n')

    def test_php_almohadilla_cadenas_y_heredoc(self):
        entrada = (
            "<?php\n"
            "#[Atributo]\n"
            "$a = '// no'; # c\n"
            "$b = \"a\n# no\";\n"
            "$c = <<<FIN\n  // no\n  FIN;\n"
            "/* d */ $d = 1; // e\n"
        )
        esperado = (
            "<?php\n"
            "#[Atributo]\n"
            "$a = '// no';\n"
            "$b = \"a\n# no\";\n"
            "$c = <<<FIN\n  // no\n  FIN;\n"
            "$d = 1;\n"
        )
        self.assertEqual(quitar(entrada, ".php"), esperado)

    def test_php_comillas_invertidas_y_html_tras_cierre(self):
        entrada = (
            "<?php\n"
            "$a = `ls // no`; # c\n"
            "?>\n"
            "<p>don't // no # no</p>\n"
            "<?php $b = 1; // d\n"
        )
        esperado = (
            "<?php\n"
            "$a = `ls // no`;\n"
            "?>\n"
            "<p>don't // no # no</p>\n"
            "<?php $b = 1;\n"
        )
        self.assertEqual(quitar(entrada, ".php"), esperado)

    def test_byte_nulo_en_cadena_se_conserva(self):
        entrada = 'String s = "a\x00b"; // fin\n'
        self.assertEqual(quitar(entrada, ".java"), 'String s = "a\x00b";\n')
        self.assertEqual(quitar('String s = "a\x00b";\n', ".java"), 'String s = "a\x00b";\n')

    def test_bloque_en_medio_de_una_linea(self):
        self.assertEqual(quitar("int /* c */ x;\n", ".java"), "int x;\n")
        self.assertEqual(quitar("int/**/x;\n", ".java"), "int x;\n")

    def test_fin_de_linea_windows(self):
        self.assertEqual(quitar("a // c\r\nb\r\n", ".java"), "a\r\nb\r\n")

    def test_lineas_encontradas(self):
        _, lineas = cargar().procesar("a\n// c\nb /* d\n e */\n", ".java")
        self.assertEqual(lineas, [2, 3])

    def test_cadena_cruda_go(self):
        entrada = 'x := `a // b\n/* c */`\n'
        self.assertEqual(quitar(entrada, ".go"), entrada)

    def test_comentario_go(self):
        self.assertEqual(quitar("r := '/' // c\n", ".go"), "r := '/'\n")

    def test_verificar_sale_con_uno(self):
        with tempfile.TemporaryDirectory() as tmp:
            archivo = os.path.join(tmp, "A.java")
            with open(archivo, "w", encoding="utf-8") as f:
                f.write("class A {} // c\n")
            r = ejecutar("--verificar", tmp)
            self.assertEqual(r.returncode, 1)
            self.assertIn(archivo + ":1", r.stdout)
            with open(archivo, encoding="utf-8") as f:
                self.assertEqual(f.read(), "class A {} // c\n")

    def test_verificar_limpio_sale_con_cero_e_ignora_target(self):
        with tempfile.TemporaryDirectory() as tmp:
            with open(os.path.join(tmp, "A.java"), "w", encoding="utf-8") as f:
                f.write("class A {}\n")
            os.makedirs(os.path.join(tmp, "target"))
            with open(os.path.join(tmp, "target", "B.java"), "w", encoding="utf-8") as f:
                f.write("// c\n")
            os.makedirs(os.path.join(tmp, "obj"))
            with open(os.path.join(tmp, "obj", "C.cs"), "w", encoding="utf-8") as f:
                f.write("// <auto-generated/>\n")
            self.assertEqual(ejecutar("--verificar", tmp).returncode, 0)

    def test_quitar_reescribe_el_archivo(self):
        with tempfile.TemporaryDirectory() as tmp:
            archivo = os.path.join(tmp, "a.rs")
            with open(archivo, "w", encoding="utf-8") as f:
                f.write("fn f() {} // c\n")
            self.assertEqual(ejecutar("--quitar", tmp).returncode, 0)
            with open(archivo, encoding="utf-8") as f:
                self.assertEqual(f.read(), "fn f() {}\n")


if __name__ == "__main__":
    unittest.main()
