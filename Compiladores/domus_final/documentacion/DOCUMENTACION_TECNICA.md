# DOMUS: documentación técnica del compilador

Este documento describe cómo funciona por dentro el compilador DOMUS, fase por
fase: el analizador léxico y su autómata, la gramática y la tabla de transiciones
del analizador sintáctico, el árbol de sintaxis abstracta, la tabla de símbolos y
las reglas semánticas, el código intermedio, las optimizaciones y la generación de
código para cada placa (ESP32, Arduino Uno y Raspberry Pi). Al final se sigue un mismo programa a través de todas las
fases.

El uso (consola, interfaz web y pines) está en el [README](../README.md).

---

## 1. Qué problema resuelve

DOMUS es un **lenguaje de dominio específico** para domótica: describe un edificio
(pisos, espacios y dispositivos) y lo que deben hacer sus dispositivos. El
compilador traduce ese programa a **C++ para Arduino** (ESP32 o Arduino Uno) o a
**Python** (Raspberry Pi), listo para cargarse en la placa que maneja luces,
ventiladores, cámaras, puertas y sensores reales.

Es un compilador **de varias pasadas** (cada fase recorre el resultado completo de
la anterior) y **de fuente a fuente**: su lenguaje objeto es C++ (que luego el
Arduino IDE compila a código máquina de la placa) o Python. Tiene las dos partes clásicas:

- **Análisis** (front-end): léxico, sintáctico, AST y semántico. Comprueba que el
  programa esté bien escrito y tenga sentido, y construye la tabla de símbolos.
- **Síntesis** (back-end): código intermedio, optimización y generación. Produce
  el programa objeto.

```mermaid
flowchart LR
    F[programa.domus] --> L[1. Léxico]
    L -->|tokens| S[2. Sintáctico]
    S -->|tokens válidos| A[3. AST]
    A -->|árbol| SE[4. Semántico]
    SE -->|árbol decorado| I[5. Intermedio]
    SE -.-> TS[(Tabla de<br>símbolos)]
    I -->|tres direcciones| O[6. Optimización]
    O -->|código optimizado| G[7. Generación]
    TS -.-> G
    G --> INO[programa.ino<br>ESP32]
    G --> PY[programa.py<br>Raspberry Pi]
    O -.-> SIM[Simulador<br>de la interfaz]
```

| Fase | Archivo | Entrada → salida |
|---|---|---|
| 1. Léxico | `compilador/1_lexico/` | texto → tokens |
| 2. Sintáctico | `compilador/2_sintactico/AnalizadorSintactico.php` | tokens → aceptado / errores |
| 3. AST | `compilador/3_ast/` | tokens → árbol de sintaxis abstracta |
| 4. Semántico | `compilador/4_semantico/` | árbol → tabla de símbolos, árbol decorado |
| 5. Intermedio | `compilador/5_intermedio/` | árbol → código de tres direcciones |
| 6. Optimización | `compilador/6_optimizacion/Optimizador.php` | intermedio → intermedio |
| 7. Generación | `compilador/7_generador/` | intermedio + símbolos → C++ (ESP32) o Python (Raspberry Pi) |

`compilador/Compilador.php` une las fases. Si una fase encuentra errores, las
siguientes no se ejecutan. Las fases 1, 2 y 4 informan **todos** sus errores, no
solo el primero.

---

## 2. Fase léxica

El analizador léxico (`Tokenizador.php`) lee el texto carácter por carácter y, en
cada llamada a `getToken()`, devuelve **un** token con su tipo, su lexema, su línea
y su columna. Los tokens fijos (palabras reservadas, símbolos y operadores) están
en `TablaLexica.php`.

### 2.1 Tokens

| Categoría | Tokens | Lexemas |
|---|---|---|
| Estructura | `EDIFICIO` `PISO` `CONTROLAR` | edificio, piso, controlar |
| Dispositivos | `LUZ` `VENTILADOR` `CAMARA` `PUERTA` `SENSOR` | luz, ventilador, camara, puerta, sensor |
| Acciones | `ENCENDER` `APAGAR` `ACTIVAR` `DESACTIVAR` `ABRIR` `CERRAR` `ESTADO` | encender, apagar, … |
| Propiedad y ubicación | `VELOCIDAD` `EN` | velocidad, en |
| Control | `SI` `SINO` `CUANDO` | si, sino, cuando |
| Colectivos | `TODO` `LUCES` `VENTILADORES` `CAMARAS` `PUERTAS` `SENSORES` | todo, luces, … |
| Conectores (contextuales) | `Y` `O` | y, o |
| Símbolos | `ALLAVE` `CLLAVE` `APAR` `CPAR` | `{` `}` `(` `)` |
| Operadores | `IGUAL` `MAYOR` `MENOR` `MAYORIGUAL` `MENORIGUAL` `IGUALIGUAL` `DIFERENTE` | `=` `>` `<` `>=` `<=` `==` `!=` |
| Separador | `PCOMA` | `;` |
| Valores | `ID` `NUM` `CADENA` | nombres, números, textos |
| Especiales | `FIN` `ERROR` | fin del archivo, lexema no válido |

### 2.2 Expresiones regulares

```
letra       = [\p{L}_]                    (cualquier letra Unicode, con tilde o ñ, y _)
digito      = [0-9]
ID          = letra (letra | \p{N})*      principal, A201, baño, piso1
NUM         = -? digito+ ( . digito+ )?   10, 3.14, -5
CADENA      = " [^"\n]* "                 "detectado"   (no cruza de línea)
blanco      = [ \t\r\n]+                  se ignora
comentario  = // [^\n]*  |  # [^\n]*  |  /* … */      se ignoran
```

Reglas de decisión:

- **Palabras reservadas.** Se lee un `ID` completo y se busca en la tabla léxica
  *sin tildes*: `cámara` y `camara` son el mismo token `CAMARA`. Si no está, es un `ID`.
- **El lexema más largo.** Para símbolos y operadores se elige el más largo que
  coincida: `>=` es un solo token `MAYORIGUAL`, no `>` seguido de `=`.
- **El punto.** Solo forma parte de un número si le sigue un dígito (`2.5`). Un
  punto suelto es un `ERROR`: DOMUS no usa rutas con punto (`a.b`), la ubicación se
  indica con `en`.
- **`y` / `o` son contextuales.** El léxico los entrega como `ID`; el sintáctico los
  convierte en operadores solo donde la tabla los admite (después de una
  comparación). Así `y` puede ser también el nombre de un espacio o de un sensor.

### 2.3 Autómata finito del léxico

```mermaid
stateDiagram-v2
    direction LR
    [*] --> q0
    q0 --> q0: blanco
    q0 --> ID: letra
    ID --> ID: letra o dígito
    ID --> [*]: otro → ID / palabra reservada
    q0 --> NUM: dígito
    q0 --> SIGNO: "-"
    SIGNO --> NUM: dígito
    NUM --> NUM: dígito
    NUM --> PUNTO: "." (si sigue dígito)
    PUNTO --> DEC: dígito
    DEC --> DEC: dígito
    NUM --> [*]: otro → NUM
    DEC --> [*]: otro → NUM
    q0 --> CAD: comilla
    CAD --> CAD: cualquier carácter menos comilla y salto de línea
    CAD --> [*]: comilla → CADENA
    CAD --> ERR: salto de línea o fin
    q0 --> COM: "//" o "#"
    COM --> COM: no salto de línea
    COM --> q0: salto de línea
    q0 --> BLO: "/*"
    BLO --> q0: "*/"
    q0 --> SIM: símbolo u operador
    SIM --> [*]: lexema más largo de la tabla
    q0 --> ERR: otro carácter
    ERR --> [*]: ERROR
```

### 2.4 Errores léxicos

Un carácter que no pertenece al lenguaje (`@`, `.` suelto, una cadena sin cerrar)
produce un token `ERROR`. El analizador sintáctico lo informa con su línea y
columna y **sigue** analizando el resto del programa:

```
Error lexico en linea 11, columna 11: '@' no es valido en DOMUS. Revise que no haya caracteres extranos …
```

---

## 3. Fase sintáctica

### 3.1 Gramática (EBNF)

```
programa     → edificio*
edificio     → 'edificio' nombre '{' ( piso | controlar | ';' )* '}'
piso         → 'piso' nombre '{' ( espacio | ';' )* '}'
espacio      → ID [ nombre ] '{' ( dispositivo | ';' )* '}'
dispositivo  → ( 'luz' | 'ventilador' | 'camara' | 'puerta' ) ID ';'
             | 'sensor' ID [ '=' literal ] ';'
controlar    → 'controlar' bloque
bloque       → '{' ( instruccion | ';' )* '}'
instruccion  → accion | velocidad | asignacion | si | cuando
accion       → ACCION ( nombre | colectivo ) [ 'en' nombre ] ';'
velocidad    → 'velocidad' nombre [ 'en' nombre ] '=' literal ';'
asignacion   → ID '=' literal ';'
si           → 'si' condicion bloque [ 'sino' ( si | bloque ) ]
cuando       → 'cuando' condicion bloque
condicion    → terminoY ( 'o' terminoY )*
terminoY     → comparacion ( 'y' comparacion )*
comparacion  → '(' condicion ')' | operando OPREL operando
operando     → ID | NUM | CADENA
literal      → ID | NUM | CADENA
nombre       → ID | NUM

ACCION       → 'encender' | 'apagar' | 'activar' | 'desactivar' | 'abrir' | 'cerrar' | 'estado'
colectivo    → 'todo' | 'luces' | 'ventiladores' | 'camaras' | 'puertas' | 'sensores'
OPREL        → '>' | '<' | '>=' | '<=' | '==' | '!='
```

`y` tiene mayor precedencia que `o`: `a o b y c` equivale a `a o (b y c)`.

### 3.2 Autómata de pila

El analizador sintáctico es un **autómata finito con una pila de retorno**
(`AnalizadorSintactico.php`):

- `transiciones[estado][token] → estado siguiente` reconoce la secuencia de tokens.
- `apilar[estado][token] → (token que cierra, estado de retorno)` guarda en la pila
  a dónde volver cuando se cierre un bloque. Por ejemplo, al leer `piso` en el
  estado 3 se apila `(CLLAVE, 3)`: cuando llegue la `}` de ese piso, el autómata
  vuelve al estado 3 (el cuerpo del edificio).
- La transición `retorno` significa: el token cierra el bloque que está en el tope
  de la pila; se desapila y se va a su estado de retorno.

La pila es lo que permite anidar bloques a cualquier profundidad (un `si` dentro de
un `cuando` dentro de otro `si`…), algo que un autómata finito solo no puede hacer.
La pestaña **Sintáctico** de la interfaz (y `php domus.php x.domus --sintactico`)
muestra el recorrido paso a paso con el contenido de la pila.

Estados de la parte de declaraciones (`eN` es el estado N; los de las instrucciones siguen la misma idea):

```mermaid
stateDiagram-v2
    direction LR
    e0 --> e1: edificio
    e1 --> e2: ID / NUM
    e2 --> e3: {
    e3 --> e5: piso
    e3 --> e16: controlar
    e5 --> e6: ID / NUM
    e6 --> e7: {
    e7 --> e8: ID (tipo de espacio)
    e8 --> e9: ID / NUM
    e8 --> e10: {
    e9 --> e10: {
    e10 --> e11: luz, ventilador, camara, puerta
    e10 --> e13: sensor
    e11 --> e12: ID
    e12 --> e10: ;
    e13 --> e14: ID
    e14 --> e15: =
    e14 --> e10: ;
    e15 --> e12: ID / NUM / CADENA
    e16 --> e17: {
```

### 3.3 Tabla de transiciones

Generada a partir del código (`$transiciones` y `$apilar`). Tiene 39 estados;
`retorno` = desapilar.

| Estado | Transiciones (token → estado) | Pila: token que apila (cierre, retorno) |
|---|---|---|
| 0 | EDIFICIO → 1, PCOMA → 0 | EDIFICIO (CLLAVE, 45) |
| 1 | ID → 2, NUM → 2 |  |
| 2 | ALLAVE → 3 |  |
| 3 | PISO → 5, CONTROLAR → 16, PCOMA → 3, CLLAVE → retorno | PISO (CLLAVE, 3); CONTROLAR (CLLAVE, 4) |
| 4 | PISO → 5, PCOMA → 4, CLLAVE → retorno | PISO (CLLAVE, 4) |
| 5 | ID → 6, NUM → 6 |  |
| 6 | ALLAVE → 7 |  |
| 7 | ID → 8, PCOMA → 7, CLLAVE → retorno | ID (CLLAVE, 7) |
| 8 | ID → 9, NUM → 9, ALLAVE → 10 |  |
| 9 | ALLAVE → 10 |  |
| 10 | LUZ → 11, VENTILADOR → 11, CAMARA → 11, PUERTA → 11, SENSOR → 13, PCOMA → 10, CLLAVE → retorno |  |
| 11 | ID → 12 |  |
| 12 | PCOMA → 10 |  |
| 13 | ID → 14 |  |
| 14 | IGUAL → 15, PCOMA → 10 |  |
| 15 | ID → 12, NUM → 12, CADENA → 12 |  |
| 16 | ALLAVE → 17 |  |
| 17 | ENCENDER, APAGAR, ACTIVAR, DESACTIVAR, ABRIR, CERRAR, ESTADO → 19; VELOCIDAD → 26; SI → 36; CUANDO → 36; ID → 34; PCOMA → 17; CLLAVE → retorno | SI (CLLAVE, 18); CUANDO (CLLAVE, 17) |
| 18 | como 17, y además SINO → 44 | SI (CLLAVE, 18); CUANDO (CLLAVE, 17) |
| 19 | ID → 20, NUM → 20, TODO, LUCES, VENTILADORES, CAMARAS, PUERTAS, SENSORES → 22 |  |
| 20 | EN → 23, PCOMA → 17 |  |
| 22 | EN → 23, PCOMA → 17 |  |
| 23 | ID → 24, NUM → 24 |  |
| 24 | PCOMA → 17 |  |
| 26 | ID → 27, NUM → 27 |  |
| 27 | EN → 29, IGUAL → 32 |  |
| 29 | ID → 30, NUM → 30 |  |
| 30 | IGUAL → 32 |  |
| 32 | ID → 33, NUM → 33, CADENA → 33 |  |
| 33 | PCOMA → 17 |  |
| 34 | IGUAL → 32 |  |
| 36 | APAR → 36, NUM → 37, CADENA → 37, ID → 38 | APAR (CPAR, 43) |
| 37 | MAYOR, MENOR, MAYORIGUAL, MENORIGUAL, IGUALIGUAL, DIFERENTE → 40 |  |
| 38 | MAYOR, MENOR, MAYORIGUAL, MENORIGUAL, IGUALIGUAL, DIFERENTE → 40 |  |
| 40 | NUM → 43, CADENA → 43, ID → 41 |  |
| 41 | Y → 36, O → 36, CPAR → retorno, ALLAVE → 17 |  |
| 43 | Y → 36, O → 36, CPAR → retorno, ALLAVE → 17 |  |
| 44 | ALLAVE → 17, SI → 36 | SI (CLLAVE, 18); ALLAVE (CLLAVE, 17) |
| 45 | EDIFICIO → 1, PCOMA → 45, FIN → 45 | EDIFICIO (CLLAVE, 45) |

El programa es aceptado cuando llega `FIN` en el estado 45 (después de al menos un
edificio) con la pila vacía. El estado 18 es "acabo de cerrar el bloque de un
`si`": ahí, y solo ahí, puede venir `sino`.

### 3.4 Recuperación de errores

El analizador no se detiene en el primer error. Usa dos técnicas:

1. **Recuperación a nivel de frase (`;` que falta).** Si un token aparece en una
   línea nueva y el autómata lo habría aceptado después de un `;`, se informa
   "falta ';' al final de la linea N" y se sigue como si el `;` estuviera. Solo se
   hace si con el `;` el token siguiente pasa a ser válido; si no, insertarlo no
   arreglaría nada.
2. **Modo pánico.** En cualquier otro error se descartan tokens hasta uno de
   sincronización:
   - `;` termina la instrucción o declaración: se vuelve al cuerpo del bloque actual;
   - `{` abre el bloque cuya cabecera tenía el error (`si t = 3 {` sigue dentro del
     `si`); si no corresponde a ningún bloque conocido (`ejecutar { … }`), se salta
     el bloque entero hasta su `}`, para no producir errores en cascada;
   - `}` cierra el bloque actual (se desapila);
   - `edificio`, fuera de todo bloque, empieza otro edificio.

   Los paréntesis abiertos de una condición con error se abandonan.

Más de 25 errores suelen ser consecuencia de los primeros, así que ahí se detiene.

Cada error tiene un **mensaje** en lenguaje normal y una **nota** técnica con el
estado del autómata y los tokens que hubiera aceptado:

```
Error sintactico en linea 9, columna 10: se encontro '='. Se esperaba un operador de comparacion (>, <, >=, <=, ==, !=). Quiso decir '=='?
  nota: estado 38 del automata, token IGUAL ('='); tokens validos: MAYOR, MENOR, MAYORIGUAL, MENORIGUAL, IGUALIGUAL, DIFERENTE
```

---

## 4. Árbol de sintaxis abstracta (AST)

Cuando el sintáctico acepta el programa, `ConstructorAST.php` arma el árbol con
**descenso recursivo**: una función por cada regla de la gramática. El árbol
conserva solo lo que importa para el significado (no hay `;` ni llaves), y cada
nodo guarda su línea.

| Nodo | Contenido |
|---|---|
| `Programa` | edificios |
| `Edificio` | nombre, pisos, bloque `controlar` |
| `Piso` | nombre, espacios |
| `Espacio` | tipo, nombre, dispositivos |
| `Dispositivo` | tipo, nombre, valor inicial |
| `Bloque` | instrucciones |
| `Accion` | acción, objetivo (`Nombre` o `Colectivo`), espacio |
| `Velocidad` | dispositivo, espacio, valor |
| `Asignacion` | sensor destino, valor |
| `Si` | condición, entonces, sino |
| `Cuando` | condición, cuerpo |
| `Logico` | `y` / `o`, izquierda, derecha |
| `Comparacion` | operador, izquierda, derecha |
| `Nombre`, `Colectivo`, `Literal` | hojas |

El semántico **decora** el árbol: cada `Nombre`, `Literal` y `Accion` queda unido
al símbolo de la tabla al que se refiere (en la interfaz se ve como `→ símbolo`).

---

## 5. Análisis semántico y tabla de símbolos

`AnalizadorSemantico.php` recorre el AST en dos pasadas por edificio: primero las
declaraciones (llenan la tabla de símbolos) y después el bloque `controlar`
(comprueba cada uso).

### 5.1 Tabla de símbolos

`TablaSimbolos.php` guarda un símbolo por cada edificio, piso, espacio y
dispositivo:

| Campo | Ejemplo |
|---|---|
| id | 6 |
| categoría | edificio, piso, espacio, dispositivo |
| nombre | temperatura |
| tipo | sensor |
| ubicación | edificio Casa, piso 1, espacio sala |
| tipo de valor (sensores) | número o texto |
| valor inicial | 22 |
| usos | cuántas veces se usa en `controlar` |
| línea, columna | dónde se declaró |

**Ámbitos.** Cada edificio es un ámbito: un nombre de un edificio no se ve desde
otro. Los espacios pertenecen a un piso.

**Búsqueda de un nombre.** `encender principal en sala` busca `principal` dentro de
`sala`; sin `en`, lo busca en todo el edificio y debe ser único. Los colectivos
(`luces`, `todo`…) aceptan además un piso: `apagar todo en piso2`.

### 5.2 Reglas

| Regla | Mensaje de error |
|---|---|
| Edificios, pisos y espacios (dentro de su piso) no se repiten | `Edificio duplicado`, `Piso duplicado`, `Espacio duplicado en el piso` |
| Dos dispositivos del mismo espacio no comparten nombre | `Identificador duplicado en el mismo espacio` |
| La ubicación de `en` existe | `Ubicación 'x' no declarada` |
| El nombre es único donde se busca | `Referencia 'x' ambigua en el edificio`, `Espacio 'x' ambiguo entre pisos` |
| El dispositivo está en la ubicación indicada | `Dispositivo 'x' no declarado en la ubicación indicada` |
| La acción vale para ese tipo (tabla de abajo) | `Acción 'abrir' incompatible con luz` |
| Un colectivo alcanza al menos un dispositivo compatible | `El colectivo 'x' carece de dispositivos compatibles en esta ubicación` |
| `velocidad` solo para ventiladores, de 0 a 5 | `La propiedad velocidad requiere ventilador, no luz`, `Velocidad fuera del rango configurado` |
| Solo se asigna a sensores | `Sensor 'x' no declarado` |
| En una condición, los operandos son sensores o constantes | `'x' es luz y se requiere un valor de sensor`, `Operando 'x' no declarado` |
| `>`, `<`, `>=`, `<=` exigen números; `==` y `!=`, el mismo tipo en los dos lados | `Tipo incompatible en … Se requiere número` |

Acciones válidas por tipo:

| Acción | luz | ventilador | camara | puerta | sensor |
|---|:-:|:-:|:-:|:-:|:-:|
| encender, apagar | ✓ | ✓ | | | |
| activar, desactivar | | | ✓ | | |
| abrir, cerrar | | | | ✓ | |
| estado | ✓ | ✓ | ✓ | ✓ | ✓ |
| velocidad | | ✓ | | | |

### 5.3 Inferencia de tipos de los sensores

Un sensor no declara su tipo: lo toma de su uso. `sensor t = 22` es número;
`sensor m = ninguno` es texto. Si no tiene valor inicial, el tipo se deduce de las
comparaciones y asignaciones (`si t > 30` lo hace número). Dos sensores comparados
entre sí (`si t == u`) deben tener el mismo tipo; se unen en un mismo grupo
(*union-find*), y si más tarde uno recibe un tipo, el otro también. Si un grupo
recibe tipos distintos, es un error `Tipo incompatible`.

### 5.4 Advertencias

No detienen la compilación:

- un dispositivo declarado que nunca se usa;
- un edificio con dispositivos y sin bloque `controlar`;
- (del optimizador) una condición siempre verdadera o siempre falsa.

---

## 6. Código intermedio

`GeneradorIntermedio.php` recorre el árbol y produce **código de tres
direcciones**: instrucciones simples, con a lo sumo dos operandos y un resultado,
que usan temporales (`t1`, `t2`…) y etiquetas (`L1`, `L2`…). Es independiente de
la plataforma: de él salen tanto el `.ino` como el simulador.

### 6.1 Instrucciones

| Instrucción | Significado |
|---|---|
| `t = leer s` | lee el valor actual del sensor `s` |
| `t = a OP b` | compara (`>`, `<`, `>=`, `<=`, `==`, `!=`); `t` es booleano |
| `t = a y b`, `t = a o b` | conectores lógicos |
| `si_falso t ir L` | salta a `L` si `t` es falso |
| `ir L` | salto incondicional |
| `L:` | etiqueta |
| `encender d`, `apagar d`, … | acción sobre un dispositivo |
| `velocidad d = v` | velocidad de un ventilador |
| `s = v` | asignación a un sensor |
| `activar_evento N` | registra el `cuando` número N |
| `retornar t` | fin de la condición de un `cuando` |

Los operandos son temporales, constantes (número, texto, verdadero/falso) o
símbolos de la tabla (`temperatura[sala]`).

El código se organiza en **procedimientos**:

- `controlar_<edificio>`: el bloque `controlar`.
- `condicion_cuandoN`: calcula la condición del evento N y la devuelve.
- `cuerpo_cuandoN`: lo que hace el evento N.

### 6.2 Esquemas de traducción

```
si C { A } sino { B }          C                       (código de la condición, resultado en t)
                               si_falso t ir L1
                               A
                               ir L2
                          L1:  B
                          L2:

a > 1 y b < 2                  t1 = leer a
                               t2 = t1 > 1
                               t3 = leer b
                               t4 = t3 < 2
                               t5 = t2 y t4

cuando C { A }                 en controlar:        activar_evento 1
                               condicion_cuando1:   C ; retornar t
                               cuerpo_cuando1:      A

apagar luces en sala           apagar l1[sala]
                               apagar l2[sala]     (una instrucción por dispositivo compatible)
```

---

## 7. Optimización

`Optimizador.php` trabaja sobre una **copia** del código intermedio y aplica sus
pasadas una y otra vez hasta que ya nada cambia (punto fijo), porque una
optimización puede habilitar otra. Al final renumera temporales y etiquetas. Cada
cambio queda registrado (pestaña **Intermedio** de la interfaz, o `--optimizado`).

| Optimización | Antes | Después |
|---|---|---|
| Plegado de constantes | `t1 = 5 > 3` | `t1` es `verdadero` (se calcula al compilar) |
| Propagación | `t3 = t1 y verdadero` | `t3` es `t1` |
| Salto con condición constante | `si_falso verdadero ir L1` | (se quita) |
| | `si_falso falso ir L1` | `ir L1` |
| Lecturas repetidas | `t1 = leer t` … `t3 = leer t` | `t3` es `t1` |
| Código inalcanzable | `ir L2` / `apagar x` / `L1:` | `apagar x` se quita |
| Saltos innecesarios | `ir L4` / `L4:` | (se quita) |
| Etiquetas sin uso | `L3:` sin saltos que lleguen | (se quita) |
| Acciones redundantes | `encender x` / `apagar x` | `apagar x` |
| | `velocidad v = 2` / `velocidad v = 4` | `velocidad v = 4` |
| Código muerto | temporal calculado que nadie usa | (se quita) |

Condiciones para que sean correctas:

- Las lecturas solo se reutilizan **dentro de un bloque básico**: una etiqueta
  (puede llegar un salto), una asignación o un evento borran lo recordado, porque
  el valor del sensor pudo cambiar.
- En las acciones redundantes solo cuenta la última de una **secuencia seguida** de
  acciones sobre el mismo aspecto (energía, cámara, puerta, velocidad) del mismo
  dispositivo. `estado x` muestra el valor, así que corta la secuencia.

Si una condición resulta constante, además se avisa: "La condición del 'si'
siempre es verdadera: el 'sino' nunca se ejecuta".

---

## 8. Generación de código

Es la única fase que depende de la placa, y separa dos cosas:

- **El hardware**, en un **perfil de placa** JSON (`placas/esp32.json`,
  `placas/uno.json`, `placas/raspberry.json`): para qué sirve cada pin, qué pines
  están reservados, el voltaje, cómo se leen los sensores numéricos, la biblioteca de
  servos. Se elige con `--placa` en la consola o el selector de la interfaz.
- **El lenguaje**, en una subclase de `Generador` por lenguaje de salida.

| Clase | Qué hace |
|---|---|
| `PerfilPlaca` | lee y valida un perfil (campos obligatorios, capacidades conocidas) |
| `Generador` | lo común, según el perfil: dispositivos desde la tabla de símbolos, tipo y lectura de cada sensor, asignación y validación de pines, tabla de conexiones |
| `GeneradorArduino` | C++ para el Arduino IDE (`.ino`): ESP32 y Arduino Uno |
| `GeneradorPython` | Python con gpiozero (`.py`): Raspberry Pi |

Las subclases reciben **el mismo código intermedio**: el front-end y el optimizador
no saben para qué placa se compila. Una placa nueva con un lenguaje que ya existe es
solo un JSON; un lenguaje nuevo es una subclase más.

**Asignación de pines con el perfil.** Cada dispositivo necesita una *capacidad*:

| Dispositivo | Capacidad |
|---|---|
| luz, camara | `salida` |
| ventilador | `pwm` |
| puerta | `servo` |
| sensor numérico | `analogico` (o un canal del conversor externo) |
| sensor de texto | `entrada` |

Primero se toman los pines del archivo de pines y se validan: el pin no puede estar
reservado y debe tener la capacidad que necesita el dispositivo. Después, a los demás
se les da el primer pin libre de la lista de su capacidad (el orden del perfil es el
orden de preferencia). Un pin ocupado no se repite; los canales de un conversor
externo no chocan con los pines del mismo número.

Lo que el generador de C++ toma del perfil: la resolución del conversor
(`analogRead(pin) / 4095.0` en el ESP32, `/ 1023.0` en el Uno), el modo de las
entradas (`INPUT_PULLDOWN` o `INPUT` con una resistencia externa) y la biblioteca de
servos (`ESP32Servo.h` o `Servo.h`).

Dos detalles del `.ino`:

- **Los `struct` van antes de cualquier función.** El IDE de Arduino escribe solo los
  prototipos de todas las funciones antes de la primera de ellas, y
  `void iniciar(Luz& d);` necesita que `Luz` ya exista.
- **Wokwi.** `DiagramaWokwi` arma, con la tabla de conexiones y los datos `wokwi` del
  perfil, el circuito para el simulador [Wokwi](https://wokwi.com): un LED por luz,
  cámara o ventilador, un servo por puerta, un potenciómetro por sensor numérico y un
  interruptor por sensor de texto, todo cableado a los pines asignados. Ver
  [PRUEBA_WOKWI.md](PRUEBA_WOKWI.md).

### 8.1 C++ (ESP32, Arduino Uno)

`GeneradorArduino.php` traduce cada procedimiento del código intermedio a una
función de C++. Los dispositivos salen de la tabla de símbolos y los pines, del
archivo de pines o se asignan solos.

| Intermedio | C++ |
|---|---|
| `t1 = leer temperatura[sala]` | `t1 = temperatura_sala.valor;` |
| `t2 = t1 > 30` | `t2 = (t1 > 30);` |
| `t3 = t1 == "x"` | `t3 = (String(t1) == String("x"));` |
| `t5 = t2 y t4` | `t5 = t2 && t4;` |
| `si_falso t5 ir L1` | `if (!t5) goto L1;` |
| `L1:` | `L1:;` |
| `encender principal[sala]` | `encender(principal_sala);` |
| `velocidad v1[sala] = 4` | `cambiarVelocidad(v1_sala, 4);` |
| `activar_evento 1` | `cuando1Activo = true; cuando1Antes = false; cuando1();` |
| `retornar t2` | `return t2;` |

Los temporales se declaran al principio de cada función (`float` para números,
`String` para textos, `bool` para condiciones), para que ningún `goto` salte una
declaración. Cada línea lleva como comentario la instrucción intermedia de la que
salió.

**Ejecución en el ESP32:**

- `setup()` inicia los dispositivos y ejecuta cada `controlar_<edificio>` una vez.
- Cada `cuando` tiene dos variables: `Activo` (ya fue registrado) y `Antes` (valor
  anterior de su condición). Se dispara cuando la condición **pasa de falsa a
  verdadera** (detección de flanco), no mientras siga verdadera.
- `loop()` lee los sensores y revisa los eventos cada 100 ms; asignar un valor a un
  sensor también los revisa.

| Dispositivo | Conexión |
|---|---|
| luz, camara | salida digital |
| ventilador | salida PWM (velocidad × 51) |
| puerta | servo: 90° abierta, 0° cerrada |
| sensor numérico | entrada analógica (0..4095 escalado a su rango) |
| sensor de texto | entrada digital (alto / bajo) |

### 8.2 Raspberry Pi (Python)

`GeneradorPython.php` traduce el mismo código intermedio a Python con la
biblioteca `gpiozero`.

| Intermedio | Python |
|---|---|
| `t1 = leer temperatura[sala]` | `t1 = temperatura_sala.valor` |
| `t2 = t1 > 30` | `t2 = (t1 > 30)` |
| `t5 = t2 y t4` | `t5 = t2 and t4` |
| `si_falso t5 ir L1` | `if not t5: bloque = "L1"; continue` |
| `ir L2` | `bloque = "L2"; continue` |
| `encender principal[sala]` | `principal_sala.encender()` |
| `velocidad v1[sala] = 4` | `v1_sala.cambiar_velocidad(4)` |
| `activar_evento 1` | `cuando1.activar()` |
| `retornar t2` | `return t2` |

**Saltos sin `goto`.** Python no tiene `goto`. Un procedimiento con saltos se corta
en **bloques básicos**, uno por cada etiqueta a la que alguien salta, y se escribe
como una máquina de estados:

```python
def controlar_A():
    bloque = "inicio"
    while True:
        if bloque == "inicio":
            t1 = t_s.valor
            t2 = (t1 > 30)
            if not t2:            # si_falso t2 ir L1
                bloque = "L1"
                continue
            v_s.encender()
            bloque = "L2"         # ir L2
            continue
        elif bloque == "L1":
            l_s.estado()
            bloque = "L2"         # sin salto: sigue el bloque siguiente
            continue
        elif bloque == "L2":
            break
```

Un procedimiento sin saltos (como `condicion_cuandoN`) se escribe tal cual.

**Eventos.** Cada `cuando` es un objeto `Evento(condicion, cuerpo)` con `activo` y
`antes`: la misma detección de flanco que en el ESP32.

**Pines.** La Raspberry Pi no tiene entradas analógicas, así que los sensores
numéricos se leen con un conversor **MCP3008** (8 canales, por SPI): para ellos el
"pin" del archivo de pines es el canal (0–7). Los canales y los GPIO no chocan
aunque tengan el mismo número. Los GPIO 8–11 están reservados para el SPI.

| Dispositivo | Clase de gpiozero |
|---|---|
| luz, camara | `LED` |
| ventilador | `PWMOutputDevice` (velocidad / 5) |
| puerta | `AngularServo`: 90° abierta, 0° cerrada |
| sensor numérico | `MCP3008` (0..1 escalado a su rango) |
| sensor de texto | `DigitalInputDevice` |

---

## 9. Simulador

La pestaña **Simulación** de la interfaz es una **máquina virtual** escrita en
JavaScript (`interfaz/app.js`, objeto `Simulador`) que ejecuta el código intermedio
optimizado, el mismo del que sale el `.ino`:

- una **pila de marcos**: cada procedimiento en curso con su contador de
  instrucción y sus temporales;
- el estado de cada **evento** (`activo`, valor anterior de la condición);
- el estado de cada **dispositivo**.

Sigue las mismas reglas que el programa generado: `controlar` una vez y los
`cuando` por flanco. Con **Paso** se ejecuta una instrucción a la vez y se marca su
línea en el editor.

El edificio se dibuja a partir de la **tabla de símbolos** (edificio → pisos →
espacios → dispositivos), en plano o en 3D (`interfaz/simulador3d.js`). La vista 3D
no ejecuta nada: se suscribe a la máquina virtual y muestra su estado; los cambios
manuales y los del ambiente vuelven a ella con `cambiarSensor`, que es lo que hace
`leer()` en el ESP32 y dispara la revisión de los eventos.

El **modelo del ambiente** cambia los sensores como lo haría el mundo real. Para la
temperatura de cada cuarto usa la ley de enfriamiento de Newton, en pasos de
tiempo:

```
objetivo = exterior + 3·sol + 1,5·persona + 0,8·luces − 1,8·Σ velocidad de los ventiladores
T ← T + (objetivo − T) · k          k = 0,035 por paso (0,065 con una puerta abierta)
```

donde `sol` = max(0, sen(π·(hora − 6)/12)). Los **umbrales** de la gráfica se
obtienen del código intermedio: en cada `comparar` entre un temporal leído de un
sensor (`leer`) y una constante, esa constante es un umbral del sensor.

---

## 10. Ejemplo completo

Programa:

```
edificio Casa {
    piso 1 {
        sala {
            luz principal;
            ventilador v1;
            sensor temperatura = 22;
        }
    }
    controlar {
        encender principal en sala;
        si temperatura > 30 y temperatura < 50 {
            velocidad v1 = 4;
            encender v1;
        }
    }
}
```

**Fase 1, tokens** (fragmento de los 49):

```
#     Token          Lexema               Linea:Columna
1     EDIFICIO       edificio             1:1
2     ID             Casa                 1:10
3     ALLAVE         {                    1:15
…
29    SI             si                   11:9
30    ID             temperatura          11:12
31    MAYOR          >                    11:24
32    NUM            30                   11:26
33    ID             y                    11:29      ← el sintáctico lo convierte en Y
34    ID             temperatura          11:31
…
49    FIN            -                    17:1
```

**Fase 3, AST:**

```
Programa
└── edificios
    └── Edificio Casa
        ├── pisos
        │   └── Piso 1
        │       └── espacios
        │           └── Espacio sala
        │               └── dispositivos
        │                   ├── Dispositivo luz principal
        │                   ├── Dispositivo ventilador v1
        │                   └── Dispositivo sensor temperatura
        │                       └── valor inicial: Literal numero 22
        └── controlar: Bloque
            ├── Accion encender
            │   ├── objetivo: Nombre principal
            │   └── espacio: Nombre sala
            └── Si
                ├── condicion: Logico y
                │   ├── izquierda: Comparacion >
                │   │   ├── izquierda: Nombre temperatura
                │   │   └── derecha: Literal numero 30
                │   └── derecha: Comparacion <
                │       ├── izquierda: Nombre temperatura
                │       └── derecha: Literal numero 50
                └── entonces: Bloque
                    ├── Velocidad
                    │   ├── dispositivo: Nombre v1
                    │   └── valor: Literal numero 4
                    └── Accion encender
                        └── objetivo: Nombre v1
```

**Fase 4, tabla de símbolos:**

```
Id   Categoria    Nombre           Tipo        Edificio       Piso   Espacio    Valor     Usos  Linea
1    edificio     Casa             edificio    Casa           -      -          -         -     1
2    piso         1                piso        Casa           -      -          -         -     2
3    espacio      sala             espacio     Casa           1      -          -         -     3
4    dispositivo  principal        luz         Casa           1      sala       -         1     4
5    dispositivo  v1               ventilador  Casa           1      sala       -         2     5
6    dispositivo  temperatura      sensor      Casa           1      sala       número    2     6
```

**Fase 5, código intermedio** (9 instrucciones):

```
controlar_Casa:
      encender principal[sala]               ; linea 10
      t1 = leer temperatura[sala]            ; linea 11
      t2 = t1 > 30                           ; linea 11
      t3 = leer temperatura[sala]            ; linea 11
      t4 = t3 < 50                           ; linea 11
      t5 = t2 y t4                           ; linea 11
      si_falso t5 ir L1                      ; linea 11
      velocidad v1[sala] = 4                 ; linea 12
      encender v1[sala]                      ; linea 13
  L1:
```

**Fase 6, optimizado** (8 instrucciones):

```
controlar_Casa:
      encender principal[sala]               ; linea 10
      t1 = leer temperatura[sala]            ; linea 11
      t2 = t1 > 30                           ; linea 11
      t3 = t1 < 50                           ; linea 11
      t4 = t2 y t3                           ; linea 11
      si_falso t4 ir L1                      ; linea 11
      velocidad v1[sala] = 4                 ; linea 12
      encender v1[sala]                      ; linea 13
  L1:
Optimizaciones:
  linea 11: Se reutiliza la lectura de temperatura[sala]: t3 pasa a ser t1
```

**Fase 7, C++** (la función del bloque `controlar`):

```cpp
void controlar_Casa() {
  float t1 = 0;
  bool t2 = false;
  bool t3 = false;
  bool t4 = false;
  // linea 10
  encender(principal_sala);                    // encender principal[sala]
  // linea 11
  t1 = temperatura_sala.valor;                 // t1 = leer temperatura[sala]
  t2 = (t1 > 30);                              // t2 = t1 > 30
  t3 = (t1 < 50);                              // t3 = t1 < 50
  t4 = t2 && t3;                               // t4 = t2 y t3
  if (!t4) goto L1;                            // si_falso t4 ir L1
  // linea 12
  cambiarVelocidad(v1_sala, 4);                // velocidad v1[sala] = 4
  // linea 13
  encender(v1_sala);                           // encender v1[sala]
L1:;
}
```

Para reproducirlo:

```
php domus.php casa.domus --tokens --ast --simbolos --intermedio --optimizado
```

---

## 11. Pruebas

`php tests/run_tests.php` ejecuta 221 pruebas:

| Sección | Qué prueba |
|---|---|
| 1–3 | programas válidos e inválidos (léxico y sintáctico) |
| 4 | reglas semánticas (32 casos) |
| 5 | forma del AST |
| 6 | el `.ino` generado; si hay `g++`, que compile y que un `cuando` reaccione a un sensor en una simulación |
| 6b | el `.py` para Raspberry Pi: pines, máquina de bloques, errores de pines; si hay `python`, que compile y la misma simulación con una gpiozero falsa |
| 6c | perfiles de placa: el mismo programa para las tres placas, el Arduino Uno (con simulación), pines sin PWM, reservados o inexistentes, perfiles propios y perfiles con errores; el circuito de Wokwi (pines que existen en la placa) y el orden de los `struct` en el `.ino` |
| 7 | el compilador completo |
| 8 | código intermedio |
| 9 | cada optimización y sus advertencias |
| 10 | recuperación de errores, advertencias y tabla de símbolos |
| 11 | los 17 ejemplos de la interfaz (`interfaz/ejemplos.json`): cada uno da el resultado que explica |
