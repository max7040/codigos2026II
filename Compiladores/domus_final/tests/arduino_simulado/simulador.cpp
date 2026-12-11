/* ============================================================
 * SIMULADOR DE ESP32 EN LA PC
 *
 * Ejecuta un .ino generado por DOMUS sin placa:
 *
 *   g++ -std=c++17 -I tests/arduino_simulado -x c++ generado/a3/a3.ino
 *       -x none tests/arduino_simulado/simulador.cpp -o simulacion
 *   simulacion 34=4095 13=1
 *
 * Cada argumento "pin=valor" cambia una entrada (analógica
 * 0..4095 o digital 0/1) y ejecuta loop() una vez.
 * Los cambios en las salidas se muestran como  [pin N -> ...].
 * ============================================================
 */

#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <map>

#include "Arduino.h"
#include "ESP32Servo.h"

void setup();
void loop();

namespace {
    std::map<int, int> entradas;
    std::map<int, int> salidas;

    void MostrarSalida(int pin, const char* texto) {
        std::printf("    [pin %d -> %s]\n", pin, texto);
    }
}

String::String(double numero, int decimales) {
    char texto[64];
    std::snprintf(texto, sizeof texto, "%.*f", decimales, numero);
    valor = texto;
}

String operator+(const char* izquierda, const String& derecha) {
    return String(izquierda) + derecha;
}

PuertoSerie Serial;

void PuertoSerie::begin(long) {}
void PuertoSerie::print(const String& texto) { std::printf("%s", texto.c_str()); }
void PuertoSerie::println(const String& texto) { std::printf("%s\n", texto.c_str()); }

void pinMode(int, int) {}

void digitalWrite(int pin, int valor) {
    if (salidas.count(pin) && salidas[pin] == valor) return;
    salidas[pin] = valor;
    MostrarSalida(pin, valor == HIGH ? "HIGH" : "LOW");
}

void analogWrite(int pin, int valor) {
    if (salidas.count(pin) && salidas[pin] == valor) return;
    salidas[pin] = valor;
    char texto[32];
    std::snprintf(texto, sizeof texto, "PWM %d", valor);
    MostrarSalida(pin, texto);
}

int digitalRead(int pin) { return entradas.count(pin) ? (entradas[pin] ? HIGH : LOW) : LOW; }
int analogRead(int pin) { return entradas.count(pin) ? entradas[pin] : 0; }
void delay(unsigned long) {}

void Servo::attach(int numero) { pin = numero; }

void Servo::write(int nuevo) {
    if (grados == nuevo) return;
    grados = nuevo;
    char texto[32];
    std::snprintf(texto, sizeof texto, "servo %d grados", nuevo);
    MostrarSalida(pin, texto);
}

int main(int argc, char** argv) {
    std::printf("--- setup()\n");
    setup();

    for (int i = 1; i < argc; i++) {
        const char* igual = std::strchr(argv[i], '=');
        if (igual == nullptr) continue;
        int pin = std::atoi(argv[i]);
        entradas[pin] = std::atoi(igual + 1);
        std::printf("--- pin %d = %d, loop()\n", pin, entradas[pin]);
        loop();
    }

    return 0;
}
