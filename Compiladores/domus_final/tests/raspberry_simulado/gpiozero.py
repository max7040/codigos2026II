"""
GPIOZERO SIMULADO (solo para pruebas en la PC)

Imita lo minimo de la biblioteca gpiozero que usa el codigo
generado por DOMUS para la Raspberry Pi, para ejecutarlo sin
placa. Los cambios en las salidas se muestran como
    [GPIO17 -> on]
y las entradas se cambian desde simulador.py.

No es la gpiozero real: en la Raspberry Pi se usa la de
Raspberry Pi OS.
"""

# "GPIO23" -> 0/1 (digital), "CH0" -> 0.0..1.0 (MCP3008)
entradas = {}


def _mostrar(pin, texto):
    print(f"    [{pin} -> {texto}]", flush=True)


class LED:
    def __init__(self, pin):
        self.pin = f"GPIO{pin}"
        self.encendido = False

    def on(self):
        self.encendido = True
        _mostrar(self.pin, "on")

    def off(self):
        self.encendido = False
        _mostrar(self.pin, "off")


class PWMOutputDevice:
    def __init__(self, pin):
        self.pin = f"GPIO{pin}"
        self._valor = 0

    @property
    def value(self):
        return self._valor

    @value.setter
    def value(self, valor):
        self._valor = valor
        _mostrar(self.pin, f"PWM {valor:.2f}")


class AngularServo:
    def __init__(self, pin, min_angle=-90, max_angle=90):
        self.pin = f"GPIO{pin}"
        self._angulo = None

    @property
    def angle(self):
        return self._angulo

    @angle.setter
    def angle(self, grados):
        self._angulo = grados
        _mostrar(self.pin, f"servo {grados}")


class DigitalInputDevice:
    def __init__(self, pin, pull_up=False):
        self.pin = f"GPIO{pin}"

    @property
    def value(self):
        return entradas.get(self.pin, 0)


class MCP3008:
    def __init__(self, channel=0):
        self.pin = f"CH{channel}"

    @property
    def value(self):
        return entradas.get(self.pin, 0.0)
