/* Servo simulado (biblioteca ESP32Servo). Ver Arduino.h. */

#ifndef ESP32SERVO_SIMULADO_H
#define ESP32SERVO_SIMULADO_H

class Servo {
public:
    void attach(int pin);
    void write(int grados);

private:
    int pin = -1;
    int grados = -1;
};

#endif
