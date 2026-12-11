/* ============================================================
 * ARDUINO SIMULADO (solo para pruebas en la PC)
 *
 * Declara lo mínimo de la API de Arduino que usa el código
 * generado por DOMUS, para compilar los .ino con g++ y
 * ejecutarlos sin placa. La implementación está en simulador.cpp.
 *
 * No es el Arduino real: en el ESP32 se usa el Arduino.h del
 * núcleo de Espressif.
 * ============================================================
 */

#ifndef ARDUINO_SIMULADO_H
#define ARDUINO_SIMULADO_H

#include <cmath>
#include <string>

#define HIGH 1
#define LOW 0
#define INPUT 0
#define OUTPUT 1
#define INPUT_PULLDOWN 2

using std::round;

/* En Arduino es una macro: limita un valor al intervalo [minimo, maximo]. */
template <typename T> T constrain(T valor, T minimo, T maximo) { return valor < minimo ? minimo : (valor > maximo ? maximo : valor); }

class String {
public:
    String() {}
    String(const char* texto) : valor(texto) {}
    String(const std::string& texto) : valor(texto) {}
    String(int numero) : valor(std::to_string(numero)) {}
    String(long numero) : valor(std::to_string(numero)) {}
    String(float numero, int decimales = 2) : String((double)numero, decimales) {}
    String(double numero, int decimales = 2);

    const char* c_str() const { return valor.c_str(); }

    String operator+(const String& otro) const { return String(valor + otro.valor); }
    bool operator==(const String& otro) const { return valor == otro.valor; }
    bool operator!=(const String& otro) const { return valor != otro.valor; }
    bool operator==(const char* otro) const { return valor == otro; }
    bool operator!=(const char* otro) const { return valor != otro; }

private:
    std::string valor;
};

String operator+(const char* izquierda, const String& derecha);

class PuertoSerie {
public:
    void begin(long baudios);
    void print(const String& texto);
    void println(const String& texto);
};

extern PuertoSerie Serial;

void pinMode(int pin, int modo);
void digitalWrite(int pin, int valor);
int digitalRead(int pin);
int analogRead(int pin);
void analogWrite(int pin, int valor);
void delay(unsigned long milisegundos);

#endif
