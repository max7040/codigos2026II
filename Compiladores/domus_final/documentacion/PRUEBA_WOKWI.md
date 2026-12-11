# Probar DOMUS en Wokwi (sin placa física)

[Wokwi](https://wokwi.com) es un simulador de electrónica que corre en el navegador.
Compila el `.ino` con el mismo compilador del Arduino IDE y simula la placa y los
componentes: LED, potenciómetros, servos e interruptores. Sirve para probar el
programa generado por DOMUS **sin tener un ESP32 ni un Arduino**.

El compilador arma solo el circuito de Wokwi (`diagram.json`) a partir de la tabla
de conexiones. No hace falta poner ni cablear piezas a mano.

| Placa DOMUS | Wokwi | Proyecto nuevo |
|---|---|---|
| `esp32` | ESP32 DevKit C v4 | https://wokwi.com/projects/new/esp32 |
| `uno` | Arduino Uno | https://wokwi.com/projects/new/arduino-uno |
| `raspberry` | — (Wokwi no simula la Raspberry Pi) | use `tests/raspberry_simulado` |

No se necesita cuenta para simular; solo para guardar el proyecto.

## 1. Qué pieza hace de cada dispositivo

| Dispositivo DOMUS | Pieza en Wokwi | Cómo se usa |
|---|---|---|
| `luz`, `camara` | LED + resistencia de 220 Ω | se prende cuando el programa lo enciende |
| `ventilador` | LED azul + resistencia | el brillo es la velocidad (PWM) |
| `puerta` | servomotor | 90° abierta, 0° cerrada |
| sensor numérico | potenciómetro | clic en él y flechas ← →, o Inicio / Fin (mínimo / máximo) |
| sensor de texto | interruptor deslizante | clic: izquierda = primer valor (bajo), derecha = segundo (alto) |

El potenciómetro empieza en el valor inicial del sensor (por ejemplo `= 20` en un
rango 0..100) y el interruptor en su valor inicial.

## 2. Desde la interfaz web

1. Elija la placa (ESP32 o Arduino Uno) en el selector de arriba y compile el programa.
2. Abra la pestaña **Conexiones**. Al final está **Probar sin la placa, en Wokwi**.
3. **1. Abrir Wokwi** abre un proyecto nuevo de esa placa.
4. **2. Copiar sketch.ino**: en Wokwi, pestaña `sketch.ino`, seleccione todo (Ctrl + A) y pegue.
5. **3. Copiar diagram.json**: lo mismo en la pestaña `diagram.json`. Aparecen la placa,
   las piezas y los cables.
6. Si el programa tiene una puerta: **4. Copiar libraries.txt**. En Wokwi, la flecha ▾ junto
   a las pestañas → *New file…* → `libraries.txt`, y pegue. También sirve
   *Library Manager* → **+** → `ESP32Servo` (ESP32) o `Servo` (Uno).
7. Pulse ▶ (verde). La primera compilación tarda unos segundos.

## 3. Desde la consola

```powershell
php domus.php casa.domus --placa uno --wokwi
```

Además del programa, deja `diagram.json` y `libraries.txt` en la misma carpeta
(`generado/casa/`). Después se copian a Wokwi como en el paso 2.

## 4. Ejemplo

```
edificio Casa {
    piso 1 {
        sala S1 {
            luz principal;
            ventilador v1;
            sensor temperatura = 20;
        }
        garaje G1 {
            puerta porton;
            sensor movimiento = ninguno;
        }
    }
    controlar {
        cerrar porton;
        cuando temperatura > 30 { encender v1; }
        cuando movimiento == detectado { encender principal; abrir porton; }
    }
}
```

Al arrancar, el monitor serie (abajo) muestra:

```
DOMUS: casa.domus
porton (G1): cerrado
```

Mueva el interruptor a la derecha:

```
movimiento (G1): = detectado
principal (S1): encendido        ← se prende el LED amarillo
porton (G1): abierto             ← el servo gira a 90°
```

Lleve el potenciómetro al máximo (clic y tecla Fin):

```
temperatura (S1): = 100
v1 (S1): encendido, velocidad 5  ← se prende el LED azul
```

Se probó así en Wokwi con el Arduino Uno y con el ESP32. Es la misma salida que da
la simulación de la pestaña **Simulación** de la interfaz.

## 5. Problemas comunes

| Mensaje en Wokwi | Causa | Solución |
|---|---|---|
| `Servo.h: No such file` o `ESP32Servo.h: No such file` | falta `libraries.txt` | paso 6 de la sección 2 (o el botón *Install* que ofrece Wokwi) |
| las piezas no aparecen | `diagram.json` no se reemplazó entero | Ctrl + A antes de pegar |
| el ESP32 muestra líneas como `rst:0x1` y `load:0x…` | es el arranque normal del ESP32 | esperar a `DOMUS: …` |
| no se ven todas las piezas | el panel de simulación es angosto | arrastrar el fondo o hacer la ventana más ancha |

## 6. Una nota sobre el `.ino`

El Arduino IDE (y Wokwi, que usa el mismo compilador) escribe por su cuenta los
prototipos de todas las funciones justo antes de la primera función del archivo.
Por eso el `.ino` generado declara primero los tipos de dispositivo (`struct Luz`,
`struct Puerta`…) y después las funciones. Si no, un prototipo como
`void iniciar(Luz& d);` quedaría antes de `struct Luz` y no compilaría. Este error
salió al probar en Wokwi; ahora una prueba de `tests/run_tests.php` revisa ese orden.
