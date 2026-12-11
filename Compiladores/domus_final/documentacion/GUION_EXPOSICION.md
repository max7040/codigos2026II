# Guion de exposición: DOMUS (usando solo la interfaz)

Exposición objetiva de unos **15 minutos**: qué hace, cómo funciona, con qué está
hecho, cómo maneja los errores y qué se puede mejorar. Todo se muestra en la
interfaz; no hacen falta diapositivas.

**Reparto:**
- **Ali:** bloques 1, 2 y 7.
- **Carlos:** bloques 3 y 4.
- **Karlos:** bloques 5 y 6.

Los botones están en **negrita** y lo que se dice va en *cursiva*.

---

## Antes de empezar (5 minutos antes)

1. Doble clic en `interfaz.bat`. Se abre `http://localhost:8080`; deje la ventana negra abierta.
2. Elija la placa **ESP32 · C++** en el selector.
3. Abra una segunda pestaña con un proyecto de Wokwi ya cargado y probado: el ejemplo
   **Garaje automático** desde Conexiones → Probar en Wokwi. Así no se pierde tiempo
   compilando en vivo.
4. Plan B sin internet: la pestaña **Simulación** muestra lo mismo que Wokwi.
5. Opcional, si preguntan por las pruebas: una terminal en la carpeta con
   `php tests/run_tests.php` listo para ejecutar.

---

## 1. Qué es DOMUS (Ali, 1 min)

*Pantalla: la interfaz con el ejemplo **Casa básica** (Ejemplos → Correctos).*

> *"DOMUS es un lenguaje para casas inteligentes y su compilador. A la izquierda
> describimos la casa: un edificio, sus pisos, sus espacios y sus dispositivos, y en
> `controlar` lo que deben hacer. El compilador revisa el programa en 7 fases, que se
> ven arriba, y genera el programa que se carga en una placa real: C++ para un ESP32
> o un Arduino Uno, o Python para una Raspberry Pi."*

Señalar las 7 fases en verde y el botón **Descargar .ino**.

---

## 2. Cómo funciona: las 7 fases (Ali, 4 min)

*Cargar **Ejemplos → Garaje automático (eventos cuando)**.*

> *"Usamos este programa: si hay movimiento en el garaje, se prende la luz y se abre
> el portón; si la temperatura pasa de 30, se prende el ventilador. Seguimos el
> programa fase por fase."*

| Pestaña | Qué mostrar | Qué decir |
|---|---|---|
| **Tokens** | La lista de tokens | *"Fase 1, léxico: un autómata finito lee carácter por carácter y agrupa palabras: palabra reservada, identificador, número, operador. Cada token tiene su línea y columna."* |
| **Sintáctico** | Recorrer la tabla de pasos | *"Fase 2: un autómata de pila con una tabla de transiciones. La pila recuerda qué bloque está abierto, porque los bloques `{ }` se anidan. Aquí se ve cada paso: estado, token y pila."* |
| **AST** | Abrir el árbol | *"Fase 3: el árbol de sintaxis abstracta. Ya no tiene llaves ni punto y coma, solo la estructura: edificio, piso, espacio, dispositivo, instrucciones."* |
| **Símbolos** | La tabla | *"Fase 4, semántico: la tabla de símbolos guarda cada dispositivo con su tipo, su ubicación y cuántas veces se usa. Aquí se revisa que lo que usamos exista y tenga sentido. El tipo del sensor se infiere: `temperatura = 20` es numérico y `movimiento = ninguno` es de texto."* |
| **Intermedio** | Las dos columnas | *"Fase 5: código de tres direcciones: leer el sensor, comparar y saltar. Cada `cuando` es un procedimiento aparte. Fase 6: el optimizador mejora ese código, y a la derecha está el resultado."* |
| **Código .ino** | El programa | *"Fase 7: el programa en C++ para el Arduino IDE. Cada instrucción del intermedio se convierte en una o dos líneas de C++; los comentarios dicen de qué instrucción vienen."* |

Para mostrar la optimización con algo visible, cargar **Ejemplos → Con advertencias**:

> *"`5 > 3` siempre es verdadero: el compilador lo calcula al compilar, quita la
> comparación y el `sino`, y avisa. También avisa que la luz `sobra` no se usa."*

---

## 3. Errores y cómo se solucionan (Carlos, 4 min)

> *"Un compilador también tiene que decir qué está mal y dónde. Tenemos un ejemplo de
> cada tipo de error. La fase con el error se pone en rojo, la línea se marca y abajo
> aparece el mensaje con una sugerencia."*

Cargar cada ejemplo desde **Ejemplos**, leer el mensaje y **corregirlo en vivo**: el
compilador vuelve a revisar mientras se escribe y todo se pone en verde.

| Ejemplo | Fase en rojo | Qué decir | Corrección en vivo |
|---|---|---|---|
| Léxico → **Carácter que no pertenece al lenguaje** | 1 | *"`@` no es parte del alfabeto de DOMUS: el autómata léxico no tiene transición para él."* | cambiar `@` por `en` |
| Sintáctico → **Falta el punto y coma** | 2 | *"El autómata esperaba `;` y encontró `luz` en la línea siguiente. El mensaje lo explica, y el compilador supone el `;` y sigue analizando: no se detiene en el primer error."* | agregar `;` |
| Sintáctico → **'=' en lugar de '=='** | 2 | *"Dentro de una condición la gramática solo acepta comparaciones. Sugiere '=='."* | `==` |
| Semántico → **Dispositivo o ubicación que no existe** | 4 | *"La forma está bien, pero `Cocina` y `lampara` no están en la tabla de símbolos. Da los dos errores a la vez."* | `en S`, quitar `lampara` |
| Semántico → **Tipos incompatibles** | 4 | *"`temperatura` es numérico y `modo` es texto: no se pueden comparar."* | `si temperatura > 25` y borrar `temperatura = "alta";` |
| Placa → **Ventilador en un pin sin PWM (Arduino Uno)** | 7 | *"El programa es correcto, pero el pin 2 del Uno no tiene PWM y no podría regular la velocidad. El compilador lo sabe por el perfil de la placa."* | pestaña **Pines**: cambiar 2 por 3 |

Cierre del bloque:

> *"Resumiendo: léxico es una palabra o un carácter mal escrito; sintáctico, palabras
> en mal orden; semántico, algo que no tiene sentido; y de placa, algo que no se puede
> conectar así."*

---

## 4. Una placa o varias: el perfil de placa (Carlos, 1,5 min)

*Volver al **Garaje automático**. Pestaña **Conexiones**.*

> *"Las fases 1 a 6 no saben para qué placa se compila. Solo la última cambia. Todo
> lo que depende del hardware está en un perfil, un archivo JSON por placa: qué pines
> tiene, para qué sirve cada uno y qué voltaje usa."*

Cambiar el selector de placa **ESP32 → Arduino Uno → Raspberry Pi** y mostrar cómo
cambian el dibujo de la placa, los pines y la pestaña **Código** (C++ → Python):

> *"Es el mismo programa DOMUS. En el Uno el sensor va a A0 y el ventilador a un pin
> PWM. En la Raspberry se genera Python, y como la Pi no lee señales analógicas, el
> sensor usa un conversor MCP3008. El Arduino Uno lo agregamos solo con su archivo
> JSON, sin tocar el compilador."*

Volver a **ESP32**.

---

## 5. Probarlo: simulador y Wokwi (Karlos, 2,5 min)

*Pestaña **Simulación**.*

> *"La interfaz tiene un simulador que ejecuta el código intermedio, el mismo del que
> sale el programa de la placa, sobre el edificio en 3D."*

**▶ Ejecutar**, luego cambiar `movimiento` a `detectado`: se prende la luz y se abre
la puerta. Subir la temperatura sobre 30: se prende el ventilador.

> *"`cuando` se dispara solo cuando la condición pasa de falsa a verdadera, no
> mientras siga verdadera."*

*Pestaña **Conexiones** → **Probar sin la placa, en Wokwi**, y cambiar a la pestaña
de Wokwi ya preparada.*

> *"Para probarlo con hardware sin tener la placa usamos Wokwi, un simulador de
> electrónica. El compilador genera el circuito: LED, potenciómetro, interruptor y
> servo, ya cableados a los pines asignados. Compila el mismo `.ino` que se cargaría
> en un ESP32 real."*

Mover el interruptor (se prende el LED y gira el servo) y girar el potenciómetro (se
prende el LED azul). Mostrar el monitor serie.

> *"Al probar en Wokwi encontramos un error real que nuestras pruebas con g++ no
> veían: el Arduino IDE escribe los prototipos de las funciones antes de la primera
> función, y quedaban antes de los tipos. Lo corregimos y agregamos una prueba."*

---

## 6. Con qué está hecho (Karlos, 1 min)

> *"El compilador está escrito en PHP, sin bibliotecas: el léxico, el autómata de pila
> y las demás fases los programamos nosotros, sin generadores como Lex o Yacc. Se usa
> por consola o desde esta interfaz, que es HTML, CSS y JavaScript sin frameworks y
> se comunica con PHP por JSON. El 3D es CSS. Genera C++ para Arduino y Python con
> gpiozero. Tiene 221 pruebas automáticas: el C++ generado se compila con g++ y se
> ejecuta con un Arduino simulado, y el Python con una gpiozero simulada."*

Si hay tiempo, mostrar **Manual** y **Referencia** (F1):

> *"El manual de usuario y la referencia del lenguaje están dentro de la interfaz."*

---

## 7. Mejoras a futuro y cierre (Ali, 1 min)

> *"Lo que se podría agregar:*
> - *temporizadores y horarios, como `a las 22:00 apagar todo`;*
> - *escenas que agrupen acciones;*
> - *varias placas comunicadas por WiFi con MQTT, una por piso;*
> - *control desde el celular;*
> - *más sensores, como el DHT22 de temperatura y humedad;*
> - *más placas, que con un lenguaje que ya existe son solo un archivo JSON.*
>
> *En resumen: DOMUS lleva una descripción de la casa, por las 7 fases de un
> compilador, a un programa que funciona en una placa real, y avisa con claridad
> cuando algo está mal. Gracias."*

---

## Preguntas probables

| Pregunta | Respuesta corta |
|---|---|
| ¿Qué tipo de analizador sintáctico es? | Un autómata de pila dirigido por una tabla de transiciones. La pila guarda a qué estado volver al cerrar cada bloque. Está escrito a mano. |
| ¿Cómo se recupera de los errores? | Si solo falta un `;`, lo supone (recuperación a nivel de frase). Si no, modo pánico: descarta tokens hasta `;`, `{` o `}` y sigue. Se detiene a los 25 errores. |
| ¿Qué guarda la tabla de símbolos? | Nombre, categoría (edificio, piso, espacio, dispositivo), tipo, ubicación, valor inicial, usos y pin. Tiene ámbitos anidados. |
| ¿Cómo sabe el tipo de un sensor? | Por inferencia: por su valor inicial o por cómo se usa (comparado con un número o con un texto). |
| ¿Por qué código intermedio? | Para optimizar una sola vez y generar para varias placas desde lo mismo. El simulador también lo ejecuta. |
| ¿Qué optimizaciones hace? | Plegado de constantes, propagación, saltos con condición constante, código inalcanzable, saltos y etiquetas sin uso, acciones redundantes, lecturas repetidas y código muerto. Se aplican hasta que nada cambia. |
| ¿Es un compilador o un traductor? | Un compilador de fuente a fuente (*transpilador*): su lenguaje objeto es C++ o Python, que luego el Arduino IDE o Python llevan a la placa. |
| ¿Funciona en una placa real? | Sí: el `.ino` es el que se carga con el Arduino IDE. Está probado en Wokwi, que usa el mismo compilador del IDE. Hay una guía para el ESP32 real (`PRUEBA_ESP32.md`). |
| ¿Cómo se agrega una placa? | Con un archivo JSON en `placas/`. Si usa otro lenguaje, con una subclase de `Generador`. |
