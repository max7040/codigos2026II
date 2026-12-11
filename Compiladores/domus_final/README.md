# DOMUS: compilador de domótica para casas inteligentes

DOMUS es un lenguaje para describir un edificio (pisos, espacios y dispositivos)
y programar lo que hacen sus dispositivos. El compilador, escrito en PHP, lee un
archivo `.domus`, lo analiza y lo traduce en 7 fases y genera el programa para la
placa elegida: **C++ (`.ino`) para un ESP32** o **Python (`.py`) para una Raspberry Pi**.
Las fases 1 a 6 no dependen de la placa; solo la última cambia. La interfaz web incluye además un
**simulador**: el edificio en 3D (o en plano) que ejecuta el programa sin necesidad
de placa, con un modelo del ambiente (temperatura, personas, hora del día).

```
             ┌──────────── análisis ────────────┐   ┌──────────────── síntesis ────────────────┐
programa.domus → léxico → sintáctico → AST → semántico → intermedio → optimización → generador ─┬→ programa.ino (ESP32)
                                               │                                  │                └→ programa.py  (Raspberry Pi)
                                       tabla de símbolos                 simulador (interfaz)
```

| Fase | Entrada → salida | Qué hace |
|---|---|---|
| 1. Léxico | texto → tokens | reconoce palabras, números, cadenas y símbolos |
| 2. Sintáctico | tokens → ¿válido? | autómata de pila; **se recupera de los errores** y sigue analizando |
| 3. AST | tokens → árbol | árbol de sintaxis abstracta |
| 4. Semántico | árbol → tabla de símbolos | ámbitos, ubicaciones con `en`, tipos y acciones válidas; decora el árbol |
| 5. Intermedio | árbol → código de tres direcciones | instrucciones simples con temporales (`t1`) y saltos (`L1`) |
| 6. Optimización | intermedio → intermedio | constantes, lecturas repetidas, saltos, código muerto, acciones redundantes |
| 7. Generación | intermedio → C++ o Python | el `.ino` para el ESP32 o el `.py` para la Raspberry Pi, con pines asignados |

La explicación técnica de cada fase (gramática, autómatas, tabla de transiciones,
tabla de símbolos, código intermedio y optimizaciones, con un ejemplo completo)
está en [docs/DOCUMENTACION.md](docs/DOCUMENTACION.md).

Errores: el análisis no se detiene en el primero. El sintáctico usa
**recuperación en modo pánico** (descarta tokens hasta un `;`, `{` o `}` y sigue) y
detecta el `;` que falta al final de una línea; el semántico informa todos sus
errores. Si una fase tiene errores, las siguientes no se ejecutan.
Las **advertencias** (dispositivos sin usar, condiciones siempre verdaderas o
falsas, edificios sin `controlar`) no detienen la compilación.

## Estructura de carpetas

```
domus_final/
├── domus.php              Compilador por consola (como gcc, pero para DOMUS)
├── domus.bat              Atajo en Windows:  domus casa.domus
├── interfaz.bat           Abre la interfaz web en http://localhost:8080
│
├── compilador/            El compilador: una carpeta por fase, en orden
│   ├── 1_lexico/          Fase 1: texto → tokens
│   │   ├── Tokens.php         códigos de los tokens
│   │   ├── TablaLexica.php    palabras reservadas, símbolos y operadores
│   │   ├── Token.php          un token (tipo, lexema, línea, columna)
│   │   └── Tokenizador.php    recorre el texto y entrega un token por llamada
│   ├── 2_sintactico/      Fase 2: valida la gramática (tabla de estados + pila)
│   │   └── AnalizadorSintactico.php
│   ├── 3_ast/             Fase 3: árbol de sintaxis abstracta
│   │   ├── AST.php            clases de los nodos + impresor del árbol
│   │   └── ConstructorAST.php descenso recursivo: tokens → árbol
│   ├── 4_semantico/       Fase 4: ámbitos, ubicaciones con 'en', tipos, acciones válidas
│   │   ├── TablaSimbolos.php       símbolos (edificios, pisos, espacios, dispositivos) y búsqueda
│   │   └── AnalizadorSemantico.php recorre el AST, llena la tabla y lo decora
│   ├── 5_intermedio/      Fase 5: árbol → código de tres direcciones
│   │   ├── CodigoIntermedio.php    operandos, instrucciones y procedimientos
│   │   └── GeneradorIntermedio.php
│   ├── 6_optimizacion/    Fase 6: mejora el código intermedio
│   │   └── Optimizador.php
│   ├── 7_generador/       Fase 7: código intermedio → programa para la placa
│   │   ├── Generador.php           lo común: dispositivos, sensores, pines (clase base)
│   │   ├── GeneradorArduino.php    ESP32 → C++ (.ino)
│   │   └── GeneradorPython.php     Raspberry Pi → Python (.py, gpiozero)
│   └── Compilador.php     Une las 7 fases; lo usan la consola, la interfaz y las pruebas
│
├── interfaz/              Interfaz web
│   ├── index.html         estructura de la página
│   ├── estilo.css         diseño
│   ├── app.js             editor, pestañas y simulador (no compila: lo hace api.php)
│   ├── simulador3d.js     edificio en 3D y modelo del ambiente
│   └── api.php            recibe el código y llama a compilador/Compilador.php
│
├── docs/
│   ├── DOCUMENTACION.md   explicación técnica de cada fase
│   └── PRUEBA_ESP32.md    cómo probarlo en una placa ESP32 real
│
├── tests/
│   ├── run_tests.php      todas las pruebas
│   ├── arduino_simulado/  Arduino.h falso para compilar y ejecutar el .ino en la PC
│   └── raspberry_simulado/ gpiozero falsa para ejecutar el .py en la PC
│
└── generado/              Salida del compilador (se crea sola; está en .gitignore)
```

La regla: **`compilador/` es el compilador**, y `domus.php`, `interfaz/` y `tests/`
son tres formas de usarlo. Ninguna repite lógica del compilador.

## Uso por consola

```
php domus.php <programa.domus> [opciones]
```

| Opción | Qué hace |
|---|---|
| `--destino placa` | `esp32` (C++, por defecto) o `raspberry` (Python) |
| `-o archivo` | Dónde escribir el resultado (por defecto `generado/<nombre>/<nombre>.ino` o `.py`) |
| `--pines archivo.json` | Asigna los pines a mano (ver abajo) |
| `--verificar` | Solo revisa errores; no escribe el programa |
| `--tokens` | Muestra la tabla de tokens |
| `--sintactico` | Muestra el recorrido del autómata de pila |
| `--ast` | Dibuja el árbol de sintaxis abstracta |
| `--simbolos` | Muestra la tabla de símbolos |
| `--intermedio` | Muestra el código intermedio |
| `--optimizado` | Muestra el código optimizado y cada optimización |
| `-O0` | No optimiza: el programa sale del código intermedio tal cual |
| `-h`, `--ayuda` | Ayuda |

En Windows también funciona `domus casa.domus -o casa.ino`. Para la Raspberry Pi:
`php domus.php casa.domus --destino raspberry`.

Los errores salen como en gcc, con la línea y una marca en la columna; se muestran
todos, no solo el primero, y al final las advertencias:

```
casa.domus:7:5: error sintactico
    7 |     ejecutar {
      |     ^
Error sintactico en linea 7, columna 5: se encontro 'ejecutar'. 'ejecutar' no es una palabra reservada de DOMUS; el bloque de instrucciones se llama 'controlar'
  nota: estado 3 del automata, token ID ('ejecutar'); tokens validos: PISO, CONTROLAR, PCOMA, CLLAVE
```

El mensaje explica el error en palabras; la `nota` muestra lo técnico: en qué
estado estaba el autómata y qué tokens hubiera aceptado.

Códigos de salida: `0` compiló, `1` el programa tiene errores, `2` problema con
los argumentos o el archivo.

## Interfaz web

Doble clic en `interfaz.bat` (o `php -S localhost:8080 -t interfaz`) y abra
http://localhost:8080. Necesita PHP en el PATH.

- Editor con colores, números de línea, sangría automática y arrastrar/soltar archivos.
- Compila mientras se escribe; las 7 fases se ponen en verde, o en rojo la que falla.
- Cada error se marca en rojo en su línea, y cada advertencia en amarillo; un clic
  en la lista de problemas lleva a la línea.
- Selector de **placa** en la barra: ESP32 (C++) o Raspberry Pi (Python). Cada placa
  guarda su propia configuración de pines.
- Pestañas: **Resumen**, **Simulación**, **Conexiones** (dibujo de la placa con
  cada dispositivo en su pin), **Tokens**, **Sintáctico**, **AST** (con el símbolo al
  que apunta cada nombre), **Símbolos**, **Intermedio** (antes y después de optimizar,
  con la lista de optimizaciones), **Código .ino / .py** y **Pines**.

### Simulación: el edificio en 3D

El edificio (en **3D** o en **Plano**) se dibuja solo a partir de la tabla de símbolos: cada piso con sus
espacios, y cada espacio con sus dispositivos. El simulador es una **máquina
virtual que ejecuta el código intermedio optimizado**, el mismo del que sale el
`.ino`, así que se comporta igual que el ESP32:

- **Ejecutar** corre el programa animado; **Paso** ejecuta una sola instrucción del
  código intermedio y marca en verde su línea en el editor; **Reiniciar** vuelve al
  estado inicial.
- **Vista 3D** (CSS 3D, sin bibliotecas): cada piso es una planta y cada espacio un
  cuarto con paredes. Las luces iluminan el suelo, los ventiladores giran más rápido
  con más velocidad, las puertas se abren sobre su bisagra y las cámaras muestran su
  campo de visión. Se gira arrastrando, se acerca con la rueda, **Separar pisos**
  abre el edificio para ver adentro y el selector muestra solo hasta un piso.
- **Clic en un dispositivo**: se enciende, apaga, abre o cambia de velocidad a mano,
  como un interruptor en la pared (el programa no se entera). En un sensor, cambia
  su valor.
- **Ambiente**: un modelo físico sencillo que mueve los sensores según su nombre:
  - `temp…`: la temperatura del cuarto tiende a la del exterior; la suben el sol,
    las personas y las luces, y la bajan los ventiladores encendidos (más con más
    velocidad). Una puerta abierta la acerca más rápido al exterior.
  - `mov…`, `presencia`, `pir`, `ocup…`: hay una persona en el cuarto (clic en el
    suelo del cuarto o en **+ persona**).
  - `lum…`, `lux`: luz del día según la hora, más las lámparas encendidas.

  Se elige la temperatura exterior, la hora y la rapidez del tiempo; el cielo
  cambia del día a la noche y el **mapa de calor** colorea los cuartos. La
  **gráfica** muestra cada sensor con el tiempo, la temperatura exterior y los
  **umbrales** con que lo compara el programa (sacados del código intermedio), así
  se ve, por ejemplo, la temperatura subir hasta el umbral, el `cuando` encender el
  ventilador y el cuarto enfriarse.
- Los sensores numéricos tienen un deslizador y los de texto un botón para cambiar
  de valor: al moverlos se disparan los `cuando` (cuando su condición pasa de falsa
  a verdadera).
- El **monitor serie** muestra lo mismo que el ESP32; el panel de memoria muestra
  los temporales, la pila de procedimientos y el estado de cada evento.

- **Referencia** (F1): la sintaxis del lenguaje, con fragmentos para insertar.
- Atajos: `Ctrl+Enter` compilar, `Ctrl+S` guardar `.domus`, `Ctrl+O` abrir.

## El lenguaje

```
edificio MiCasa {
    piso 1 {
        sala {
            luz principal;
            ventilador v1;
            sensor temperatura = 22;
        }
    }
    controlar {
        encender principal en sala;
        si temperatura > 30 {
            velocidad v1 = 3;
        } sino {
            apagar v1 en sala;
        }
        cuando temperatura >= 35 {
            velocidad v1 = 5;
        }
    }
}
```

| Dispositivo | Acciones |
|---|---|
| `luz` | encender, apagar, estado |
| `ventilador` | encender, apagar, estado, velocidad (0 a 5) |
| `camara` | activar, desactivar, estado |
| `puerta` | abrir, cerrar, estado |
| `sensor` | estado, asignación (`x = 5;`) |

La ubicación se indica **siempre con `en`**: `encender principal en A101;`,
`apagar ventilador1 en sala1;`. Sin `en`, el nombre debe ser único en el edificio.
No existen rutas con punto (`Universidad.piso1.A101.principal` es un error léxico);
el punto solo aparece en los números decimales (`2.5`).

Grupos: `todo`, `luces`, `ventiladores`, `camaras`, `puertas`, `sensores`. Un grupo
puede indicar un espacio o un piso: `apagar todo en A101;`, `apagar luces en piso2;`. Condiciones con `> < >= <= == !=`,
`y`, `o` y paréntesis. Comentarios `//`, `#` y `/* */`.

## Qué hace el `.ino` generado

Cada procedimiento del código intermedio se vuelve una función de C++
(`controlar_<edificio>`, `condicion_cuandoN`, `cuerpo_cuandoN`); los saltos, `goto`,
y cada instrucción lleva como comentario la instrucción intermedia de la que salió.

- `setup()` ejecuta el bloque `controlar` una vez, en orden.
- `si` se evalúa una vez, cuando la ejecución llega a él.
- `cuando` es un evento: se dispara cada vez que su condición pasa de falsa a
  verdadera. `loop()` lee los sensores y revisa los eventos cada 100 ms.
- Cada acción se informa por el monitor serie (115200 baudios).

| Dispositivo | Conexión en el ESP32 |
|---|---|
| luz, camara | salida digital (LED + resistencia de 220 Ω) |
| ventilador | salida PWM; velocidad × 51 |
| puerta | servo (biblioteca ESP32Servo): 90° abierta, 0° cerrada |
| sensor numérico | entrada analógica (potenciómetro), escalada a su rango |
| sensor de texto | entrada digital (botón a 3V3); `valores` = [bajo, alto] |

Para probarlo en una placa real (materiales, circuito, Arduino IDE y la salida
esperada) vea [docs/PRUEBA_ESP32.md](docs/PRUEBA_ESP32.md).

## Qué hace el `.py` generado (Raspberry Pi)

Sale del **mismo código intermedio** que el `.ino`. Usa la biblioteca `gpiozero`, que
viene con Raspberry Pi OS; se ejecuta con `python3 programa.py` (Ctrl+C para detener).

- Cada procedimiento del código intermedio es una función de Python. Python no tiene
  `goto`: un procedimiento con saltos se escribe como una **máquina de bloques**
  (`while True` con un bloque por etiqueta; saltar es cambiar de bloque).
- Cada `cuando` es un objeto `Evento` con la misma detección de flanco que en el ESP32.
- `iniciar()` ejecuta `controlar`; `paso()` lee los sensores y revisa los eventos, cada 100 ms.

| Dispositivo | Conexión en la Raspberry Pi (numeración BCM) |
|---|---|
| luz, camara | `LED` (LED + resistencia de 220 Ω) |
| ventilador | `PWMOutputDevice`; velocidad / 5 |
| puerta | `AngularServo`: 90° abierta, 0° cerrada |
| sensor numérico | la Pi no tiene entradas analógicas: conversor **MCP3008** por SPI; el pin es el canal (0–7) |
| sensor de texto | `DigitalInputDevice` (botón a 3V3) |

Pines automáticos: salidas en GPIO 17, 27, 22, 5, 6, 13…; sensores digitales en
GPIO 23, 24, 25, 4, 18; numéricos en los canales 0–7 del MCP3008. Los GPIO 8–11 quedan
para el bus SPI del conversor.

**Agregar otra placa:** una subclase de `Generador` (pines de la placa y cómo se
escribe cada instrucción) y una línea en `Generador::DESTINOS`. Las fases 1 a 6 no cambian.

## Pines

Si no se indican, se asignan solos: salidas en 2, 4, 5, 18, 19, 21, 22, 23, 25…;
sensores analógicos en 34, 35, 36, 39; digitales en 13–17. Para elegirlos se usa un
JSON: en la consola con `--pines`, en la interfaz en la pestaña **Pines** (que puede
generarlo a partir del programa).

```json
{
  "sala.principal": 2,
  "sala.temperatura": { "pin": 34, "lectura": "analogico", "rango": [0, 50] },
  "sala.movimiento": { "pin": 13, "lectura": "digital", "valores": ["ninguno", "detectado"] }
}
```

La clave puede ser `nombre`, `espacio.nombre` o `edificio.espacio.nombre`.
Los pines 34–39 solo sirven como entrada.

## Pruebas

```
php tests/run_tests.php
```

Prueban cada fase con programas escritos dentro del propio archivo de pruebas:
léxico y sintáctico, semántico, AST, código intermedio, cada optimización,
recuperación de errores, advertencias, tabla de símbolos y el compilador completo.
Si hay `g++` en el PATH, además compilan cada `.ino` generado contra
`tests/arduino_simulado` y ejecutan una simulación que comprueba que un `cuando`
reacciona a un sensor. Si hay `python`, hacen lo mismo con cada `.py` generado
usando la `gpiozero` simulada de `tests/raspberry_simulado`.

## Código intermedio y optimización

Ejemplo (`php domus.php casa.domus --optimizado`):

```
domus                                  intermedio                     optimizado
si t > 30 y t < 50 {                   t1 = leer t[sala]              t1 = leer t[sala]
                                       t2 = t1 > 30                   t2 = t1 > 30
                                       t3 = leer t[sala]              t3 = t1 < 50   (reutiliza la lectura)
                                       t4 = t3 < 50                   t4 = t2 y t3
                                       t5 = t2 y t4                   si_falso t4 ir L1
                                       si_falso t5 ir L1
```

| Optimización | Ejemplo |
|---|---|
| Plegado de constantes | `si 5 > 3` se calcula al compilar; el `sino` se elimina (con advertencia) |
| Propagación | `x y verdadero` → `x`; `x o verdadero` → `verdadero` |
| Lecturas repetidas | dos `leer t` en el mismo bloque básico → una sola |
| Saltos | se quitan saltos a la instrucción siguiente y etiquetas sin uso |
| Código inalcanzable | lo que sigue a un `ir` hasta la próxima etiqueta |
| Acciones redundantes | `encender x; apagar x;` → `apagar x` (`estado` corta la secuencia) |
| Código muerto | temporales que nadie usa |

## Reglas semánticas

- Cada edificio tiene su propio ámbito: pisos, espacios y dispositivos.
- Edificios, pisos y espacios no se repiten (un espacio, dentro de su piso);
  dentro de un espacio los nombres de dispositivos y sensores tampoco.
- Si dos pisos tienen espacios con el mismo nombre, usarlos con `en` es ambiguo:
  conviene darles nombres distintos.
- Cada acción solo vale para sus tipos (ver la tabla de arriba); un grupo debe
  alcanzar al menos un dispositivo compatible.
- Un sensor toma el tipo de su valor (número o texto). `>`, `<`, `>=`, `<=` exigen
  números, y `==`, `!=` exigen el mismo tipo en los dos lados.
- La velocidad de un ventilador es un número entre 0 y 5.

El compilador informa todos los errores semánticos del programa, no solo el primero.