# Probar DOMUS en un ESP32 real

Esta guía carga en una placa ESP32 un programa compilado con DOMUS y comprueba que
hace lo mismo que en el simulador de la interfaz. Se usan componentes baratos: un
LED hace de "luz", otro LED hace de "ventilador" (su brillo es la velocidad), un
potenciómetro hace de sensor de temperatura y un botón hace de sensor.

## 1. Materiales

| Cantidad | Componente | Para qué |
|---|---|---|
| 1 | ESP32 DevKit (30 o 38 pines) y su cable USB **de datos** | la placa |
| 1 | protoboard y cables macho-macho | conexiones |
| 1 | LED + resistencia de 220 Ω | ventilador (brillo = velocidad) |
| 1 | potenciómetro de 10 kΩ | sensor de temperatura |
| 1 | pulsador | sensor de botón |
| (opcional) | LED + resistencia de 220 Ω | luz, si la placa no tiene LED propio en el pin 2 |

La mayoría de los DevKit tienen un LED azul conectado al **GPIO 2**: sirve como
"luz" sin cablear nada.

## 2. Circuito

| Dispositivo DOMUS | Pin ESP32 | Conexión |
|---|---|---|
| `luz principal` | GPIO 2 | LED de la placa (o LED + 220 Ω a GND) |
| `ventilador v1` | GPIO 4 | GPIO 4 → resistencia 220 Ω → pata larga del LED; pata corta → GND |
| `sensor temperatura` | GPIO 34 | potenciómetro: extremos a **3V3** y **GND**, pata del medio a GPIO 34 |
| `sensor boton` | GPIO 13 | pulsador entre **3V3** y GPIO 13 (la placa activa su resistencia interna a GND) |

```
            ESP32
        ┌───────────┐
  3V3 ──┤3V3        │
  GND ──┤GND    D2  ├── LED de la placa (luz)
        │       D4  ├──[220Ω]──▶|── GND        (ventilador)
 pot ───┤D34        │
 (medio)│       D13 ├──[pulsador]── 3V3        (botón)
        └───────────┘
 potenciómetro: un extremo a 3V3, el otro a GND
```

> Use **3V3**, no 5V (VIN), para el potenciómetro y el botón: las entradas del ESP32
> soportan como máximo 3,3 V.

## 3. El programa

`prueba.domus`:

```
edificio Laboratorio {
    piso 1 {
        aula A101 {
            luz principal;
            ventilador v1;
            sensor temperatura = 20;
            sensor boton = ninguno;
        }
    }
    controlar {
        encender principal en A101;
        cuando temperatura > 30 {
            velocidad v1 = 4;
            encender v1;
        }
        cuando temperatura < 25 {
            apagar v1;
        }
        cuando boton == "presionado" {
            apagar principal en A101;
        }
    }
}
```

`pines.json` (para que los pines coincidan con el circuito):

```json
{
  "A101.principal": 2,
  "A101.v1": 4,
  "A101.temperatura": { "pin": 34, "lectura": "analogico", "rango": [0, 50] },
  "A101.boton": { "pin": 13, "lectura": "digital", "valores": ["ninguno", "presionado"] }
}
```

El rango `[0, 50]` convierte la lectura del potenciómetro (0 a 4095) en 0 a 50
"grados". Entre 25 y 30 no pasa nada: así el ventilador no se prende y apaga solo
cuando el valor está justo en el límite.

## 4. Compilar

Por consola:

```
php domus.php prueba.domus --pines pines.json
```

Genera `generado/prueba/prueba.ino` y muestra la tabla de conexiones.

O en la interfaz web: pegue el programa, pegue el JSON en la pestaña **Pines** y
pulse **Descargar .ino**. Antes de cargarlo, puede probarlo en la pestaña
**Simulación**.

## 5. Cargarlo con el Arduino IDE

Solo la primera vez:

1. Instale el [Arduino IDE 2](https://www.arduino.cc/en/software).
2. **Archivo → Preferencias → URLs adicionales de gestor de placas**, agregue:
   `https://espressif.github.io/arduino-esp32/package_esp32_index.json`
3. **Herramientas → Placa → Gestor de placas**, busque **esp32** (de Espressif
   Systems) e instale la versión 3.x.
4. Si el programa usa una `puerta`, instale también la biblioteca **ESP32Servo**
   (**Herramientas → Gestionar bibliotecas**). Este ejemplo no la necesita.

Cada vez:

1. Abra `prueba.ino`. El IDE exige que el archivo esté en una carpeta con su mismo
   nombre (`prueba/prueba.ino`). La consola ya lo genera así; si lo descargó de la
   interfaz, cree la carpeta `prueba` y muévalo adentro.
2. **Herramientas → Placa → esp32 → ESP32 Dev Module**.
3. **Herramientas → Puerto**: el puerto COM que aparece al conectar la placa.
4. Pulse **Subir** (→).
5. Abra **Herramientas → Monitor serie** y elija **115200 baudios**.

## 6. Qué debe pasar

| Acción | Resultado esperado | Monitor serie |
|---|---|---|
| Encender o reiniciar la placa (botón EN) | se enciende el LED del pin 2 | `principal (A101): encendido` |
| | el ventilador arranca apagado (la temperatura inicial es 20 < 25) | `v1 (A101): apagado` |
| Girar el potenciómetro al máximo | el LED del pin 4 se enciende con brillo 4/5 | `temperatura (A101): = 50`, `v1 (A101): velocidad 4`, `v1 (A101): encendido, velocidad 4` |
| Girarlo al mínimo | se apaga el LED del pin 4 | `temperatura (A101): = 0`, `v1 (A101): apagado` |
| Pulsar el botón | se apaga el LED del pin 2 | `boton (A101): = presionado`, `principal (A101): apagado` |

Salida completa esperada (comprobada con el simulador de PC de
`tests/arduino_simulado`, que ejecuta el mismo `.ino`):

```
DOMUS: prueba.domus
principal (A101): encendido
v1 (A101): apagado
temperatura (A101): = 50
v1 (A101): velocidad 4
v1 (A101): encendido, velocidad 4
temperatura (A101): = 12
v1 (A101): apagado
boton (A101): = presionado
principal (A101): apagado
```

Con un potenciómetro real aparecerán además los valores intermedios mientras lo
gira (`temperatura (A101): = 23`, …): el programa informa cada cambio de lectura.

Cada `cuando` se dispara **cuando su condición pasa de falsa a verdadera**: si deja
el potenciómetro al máximo, el ventilador se enciende una sola vez, no en cada
lectura. Para volver a dispararlo hay que bajar de 30 y volver a subir.

## 7. Problemas comunes

| Problema | Solución |
|---|---|
| No aparece ningún puerto COM | el cable USB es solo de carga; use uno de datos. Si sigue sin aparecer, instale el controlador **CP210x** o **CH340** (según el chip USB de la placa) |
| La carga se queda en `Connecting.....` | mantenga pulsado el botón **BOOT** de la placa hasta que empiece a escribir |
| El monitor serie muestra símbolos raros | elija 115200 baudios |
| El monitor no muestra el inicio | pulse el botón **EN** (reinicio) con el monitor abierto |
| `ESP32Servo.h: No such file` | instale la biblioteca ESP32Servo (solo si el programa tiene una puerta) |
| `analogWrite` no declarado | actualice el paquete esp32 a la versión 3.x |
| El botón no hace nada | debe ir a **3V3**, no a GND (la entrada usa resistencia interna a GND) |
| La temperatura salta sola | el potenciómetro está mal conectado: los extremos a 3V3 y GND, el medio a GPIO 34 |
