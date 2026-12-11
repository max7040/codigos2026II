"""
SIMULADOR DE RASPBERRY PI EN LA PC

Ejecuta un .py generado por DOMUS sin placa:

    python tests/raspberry_simulado/simulador.py generado/a3/a3.py GPIO23=1 CH0=0.8

Primero ejecuta iniciar() (el bloque 'controlar'). Despues, cada
argumento "entrada=valor" cambia una entrada (digital 0/1 o canal
del MCP3008 0..1) y ejecuta paso() una vez.
"""

import importlib.util
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import gpiozero  # noqa: E402  (la simulada, de esta carpeta)


def main():
    if len(sys.argv) < 2:
        sys.exit(__doc__)

    especificacion = importlib.util.spec_from_file_location("programa", sys.argv[1])
    programa = importlib.util.module_from_spec(especificacion)
    especificacion.loader.exec_module(programa)

    programa.iniciar()

    for argumento in sys.argv[2:]:
        entrada, valor = argumento.split("=")
        gpiozero.entradas[entrada] = float(valor)
        print(f"--- {entrada} = {valor}", flush=True)
        programa.paso()


if __name__ == "__main__":
    main()
