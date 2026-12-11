# DOMUS: cómo se desarrolló, con qué y cómo está

Documento de estudio para el equipo: qué es el proyecto, cómo se construyó paso a
paso, qué tecnologías usa y por qué, cómo está organizado y en qué estado queda.
Para el detalle formal de cada fase (gramática, autómatas, tablas) está
[DOCUMENTACION_TECNICA.md](DOCUMENTACION_TECNICA.md).

---

## 1. La idea en una frase

DOMUS es un **lenguaje de dominio específico (DSL) para casas inteligentes** y su
**compilador**: se describe la casa (pisos, espacios, dispositivos) y lo que deben
hacer los dispositivos, y el compilador genera el programa que se carga en una
placa real (ESP32, Arduino Uno o Raspberry Pi).

**Por qué hace falta:** programar un ESP32 a mano exige C++, pines, bibliotecas y
detalles eléctricos. Con DOMUS se escribe `cuando movimiento == detectado { encender
principal; }` y el compilador se encarga del resto, revisando antes que el programa
tenga sentido.

---

## 2. Tecnologías y por qué se eligieron

| Parte | Tecnología | Por qué |
|---|---|---|
| Compilador (7 fases) | **PHP 8** (sin bibliotecas externas) | Lenguaje del curso; corre igual en consola y detrás de la página web. Todo el análisis está escrito a mano: no se usaron generadores como Lex/Yacc. |
| Uso por consola | `domus.php` (PHP CLI) | Para usarlo como `gcc`: `php domus.php casa.domus`. |
| Interfaz web | **HTML + CSS + JavaScript** puro | Sin frameworks: se abre con el servidor que trae PHP (`php -S`, el archivo `interfaz.bat`). |
| Comunicación página ↔ compilador | `interfaz/api.php` (JSON por HTTP) | La página envía el código; PHP devuelve el resultado de todas las fases en JSON. |
| Simulador | JavaScript: una **máquina virtual** del código intermedio | Ejecuta el mismo código intermedio del que sale el programa de la placa. |
| Vista 3D del edificio | **CSS 3D** (transformaciones), sin bibliotecas | Liviano; no necesita WebGL. |
| Código generado | **C++ (Arduino)** para ESP32 y Uno; **Python + gpiozero** para Raspberry Pi | Son los lenguajes con que se programan esas placas. |
| Hardware | **Perfiles JSON** (`placas/*.json`) | Separan el hardware del compilador: una placa nueva es un archivo. |
| Pruebas | `tests/run_tests.php` + **g++** + **Python** | 221 pruebas automáticas. g++ compila el `.ino` con un Arduino falso; Python ejecuta el `.py` con un gpiozero falso. |
| Prueba sin placa | **Wokwi** (simulador en línea) | El compilador genera el circuito (`diagram.json`). |
| Control de versiones | **Git** / GitHub | Historial de cada etapa. |

Tamaño: unas **7 400 líneas** de PHP en el compilador y unas **6 400** entre
interfaz, consola y pruebas.

---

## 3. Cómo se construyó (etapas)

1. **El lenguaje.** Primero se definió qué se quería escribir: `edificio`, `piso`,
   espacios, cinco tipos de dispositivo, acciones, `si/sino`, `cuando` y el bloque
   `controlar`. Con eso se escribió la **gramática** (EBNF).
2. **Léxico.** Un **autómata finito** (`Tokenizador.php`) que lee carácter por
   carácter y entrega tokens: palabras reservadas, identificadores, números, textos,
   operadores. La tabla de palabras reservadas está en `TablaLexica.php`.
3. **Sintáctico.** Un **autómata de pila** con una **tabla de transiciones**
   (`AnalizadorSintactico.php`). La pila guarda a qué estado volver al cerrar cada
   bloque `{ }`. Cuando hay un error se recupera para informar todos, no solo el
   primero: si solo falta un `;` lo da por puesto (recuperación a nivel de frase);
   si no, descarta tokens hasta `;`, `{` o `}` (modo pánico).
4. **AST.** Con los tokens válidos se construye el **árbol de sintaxis abstracta**
   (`ConstructorAST.php`): un nodo por edificio, piso, espacio, dispositivo e
   instrucción.
5. **Semántico.** Se recorre el árbol con una **tabla de símbolos** por ámbitos
   (edificio → piso → espacio). Reglas: que exista lo que se usa, que la acción
   sirva para el dispositivo (no se abre una luz), tipos compatibles (un sensor es
   numérico o de texto según su valor inicial: **inferencia de tipos**), velocidad
   de 0 a 5, nombres ambiguos. También da **advertencias** (dispositivo sin usar).
6. **Código intermedio.** El árbol se traduce a **código de tres direcciones**
   (`t1 = leer temperatura`, `t2 = t1 > 30`, `si_falso t2 ir L1`, etiquetas,
   llamadas a acciones). Cada `cuando` es un procedimiento aparte.
7. **Optimización.** Sobre el intermedio: plegado de constantes (`5 > 3` →
   verdadero), propagación, eliminación de saltos innecesarios y de código
   inalcanzable, etiquetas sin uso, acciones redundantes, lecturas repetidas del
   mismo sensor y código muerto. Se repiten hasta que nada cambia (punto fijo) y
   cada cambio se informa.
8. **Generación.** Del intermedio optimizado se escribe C++ para el Arduino IDE.
   Las instrucciones se traducen una por una; los `cuando` se revisan cada 100 ms
   y se disparan solo cuando la condición **pasa de falsa a verdadera**.
9. **Interfaz web.** Editor con colores, las 7 fases visibles, una pestaña por
   resultado (tokens, autómata paso a paso, árbol, tabla de símbolos, intermedio,
   código) y un **simulador** que ejecuta el intermedio con un edificio en 3D.
10. **Mensajes de error claros.** Se reescribieron para decir qué se esperaba y
    cómo arreglarlo (`falta ';' al final de la linea`, `Quiso decir '=='?`).
11. **Segundo destino: Raspberry Pi.** Se separó la generación en una clase base
    (`Generador`) y una subclase por lenguaje. Python no tiene `goto`, así que
    los saltos se convierten en una "máquina de bloques" (`while` + `if bloque ==`).
    La Pi no tiene entradas analógicas: los sensores numéricos usan un conversor
    MCP3008.
12. **Perfiles de placa.** Todo lo que depende del hardware (pines y para qué sirve
    cada uno, reservados, voltaje, conversor, biblioteca del servo) salió del código
    a `placas/*.json`. El Arduino Uno se agregó **solo con su JSON**. El compilador
    valida cada pin según lo que necesita el dispositivo.
13. **Wokwi.** El compilador arma el circuito para el simulador en línea. Al
    probarlo apareció un error real (ver la sección 6).
14. **Ejemplos y manual** dentro de la interfaz, y esta documentación.

---

## 4. Cómo está organizado

```
domus_final/
├── compilador/            EL COMPILADOR (una carpeta por fase)
│   ├── 1_lexico/          Tokens, TablaLexica, Token, Tokenizador
│   ├── 2_sintactico/      AnalizadorSintactico (autómata de pila)
│   ├── 3_ast/             AST, ConstructorAST
│   ├── 4_semantico/       TablaSimbolos, AnalizadorSemantico
│   ├── 5_intermedio/      CodigoIntermedio, GeneradorIntermedio
│   ├── 6_optimizacion/    Optimizador
│   ├── 7_generador/       PerfilPlaca, Generador, GeneradorArduino,
│   │                      GeneradorPython, DiagramaWokwi
│   └── Compilador.php     une las 7 fases (lo usan la consola, la web y las pruebas)
├── placas/                perfiles: esp32.json, uno.json, raspberry.json
├── domus.php, domus.bat   compilador por consola
├── interfaz/, interfaz.bat  la página web
├── tests/                 pruebas + Arduino y gpiozero falsos
└── documentacion/         esta carpeta
```

Regla de diseño: **`compilador/` no sabe quién lo usa.** La consola, la página y
las pruebas llaman a `Compilador::Compilar()` y reciben lo mismo: tokens,
recorrido del autómata, árbol, símbolos, intermedio, optimizado, código y
conexiones.

**El recorrido de un programa:**

```
casa.domus ─► léxico ─► sintáctico ─► AST ─► semántico ─► intermedio ─► optimización ─► generación
              tokens    autómata de   árbol   tabla de     tres          mismo código     .ino / .py
                        pila                  símbolos     direcciones   más corto        + conexiones
                                                                                          + diagram.json
                                                     ▲                                       ▲
                                                     └──── front-end (análisis) ─┘   back-end: perfil de placa
```

Las fases 1 a 6 **no saben** para qué placa se compila. Por eso agregar una placa
no toca el análisis: es el principio de separar *front-end* y *back-end*.

---

## 5. Cómo se prueba

- `php tests/run_tests.php` ejecuta **221 pruebas**: programas válidos e inválidos
  de cada fase, 32 reglas semánticas, la forma del árbol, cada optimización, la
  recuperación de errores, el código generado para cada placa, los pines, el
  circuito de Wokwi y los 17 ejemplos de la interfaz.
- El `.ino` se **compila con g++** usando un `Arduino.h` falso que imprime lo que
  pasaría en los pines (`[pin 2 -> HIGH]`), y se simula un sensor para ver que el
  `cuando` reacciona.
- El `.py` se ejecuta con un **gpiozero falso** (`[GPIO17 -> on]`).
- Se probó en **Wokwi** con el Arduino Uno y el ESP32: el interruptor dispara el
  evento, se prende el LED y el servo gira.

---

## 6. Problemas que aparecieron y cómo se resolvieron

| Problema | Solución |
|---|---|
| El sintáctico se detenía en el primer error | Recuperación a nivel de frase (el `;` que falta) y modo pánico (se descartan tokens hasta `;`, `{` o `}`). |
| Mensajes técnicos ("se esperaba PCOMA") | Mensajes en lenguaje del usuario, con la línea y una sugerencia. |
| Un error de `;` se marcaba en la línea siguiente | El mensaje lo explica: "falta ';' al final de la línea (la línea 5 continúa con 'luz')". |
| Python no tiene `goto` para los saltos del intermedio | Máquina de bloques: `while True` con un `if` por etiqueta. |
| La Raspberry Pi no lee señales analógicas | Conversor MCP3008; para esos sensores el "pin" es el canal 0–7. |
| Los pines estaban escritos dentro del generador | Perfiles JSON por placa; el Uno se agregó sin tocar código. |
| **El `.ino` no compilaba en el Arduino IDE ni en Wokwi** (sí con g++) | El IDE inserta prototipos antes de la primera función, y `void iniciar(Luz&)` quedaba antes de `struct Luz`. Ahora los `struct` van primero y una prueba lo verifica. |
| "Texto sin cerrar" daba el mensaje `'' no es válido` | El léxico guarda lo leído y el mensaje dice que falta la comilla de cierre. |

---

## 7. Estado actual

**Funciona:**
- Las 7 fases, con todos los errores informados y advertencias.
- Tres placas: ESP32 y Arduino Uno (C++) y Raspberry Pi (Python).
- La interfaz web con simulador 3D, ejemplos y manual.
- Wokwi para el ESP32 y el Uno.
- 221 pruebas automáticas que pasan.

**Límites conocidos:**
- No hay variables de usuario, temporizadores ni horarios (solo sensores).
- Cada programa corre en **una** placa; varias placas no se comunican entre sí.
- Los sensores son simples: un valor numérico (analógico) o dos valores de texto
  (digital). No hay sensores I2C (por ejemplo un DHT22 de temperatura).
- La Raspberry Pi no se puede probar en Wokwi (solo con el simulador de las pruebas).
- La interfaz necesita el servidor de PHP corriendo (`interfaz.bat`).

---

## 8. Mejoras a futuro

| Mejora | Qué agregaría |
|---|---|
| Temporizadores y horarios | `a las 22:00 { apagar todo; }`, `esperar 5 segundos;` |
| Escenas | `escena noche { apagar luces; cerrar puertas; }` y luego `activar noche;` |
| Varias placas conectadas | Un ESP32 por piso comunicado por WiFi/MQTT; el compilador repartiría los dispositivos. |
| Control desde el celular | El ESP32 con un servidor web o integración con Home Assistant. |
| Más sensores y actuadores | DHT22, sensores I2C, relés, motores paso a paso, pantallas. |
| Más placas | ESP8266, Arduino Mega, Raspberry Pi Pico: con lenguaje existente es solo un JSON. |
| Más lenguajes de salida | MicroPython o ESPHome: una subclase de `Generador`. |
| Editor más completo | Autocompletado y marcas de error mientras se escribe (modo LSP). |
| Variables y funciones | Contadores, valores guardados y procedimientos reutilizables. |
