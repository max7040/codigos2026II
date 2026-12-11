<?php

/* ============================================================
 * GENERADOR DE CODIGO FINAL: CODIGO INTERMEDIO -> PYTHON (.py)
 *
 * Segundo destino del compilador: una Raspberry Pi. Traduce el
 * MISMO código intermedio que usa GeneradorArduino a Python con
 * la biblioteca gpiozero (incluida en Raspberry Pi OS).
 *
 *   código intermedio              Python generado
 *   t1 = leer temperatura[A101]    t1 = temperatura_A101.valor
 *   t2 = t1 > 30                   t2 = (t1 > 30)
 *   si_falso t2 ir L1              if not t2: bloque = "L1"; continue
 *   encender principal[A101]       principal_A101.encender()
 *   activar_evento 1               cuando1.activar()
 *
 * Python no tiene goto. Un procedimiento con saltos se escribe
 * como una máquina de bloques: un ciclo 'while True' con un
 * bloque por etiqueta; saltar es cambiar 'bloque' y continuar.
 * Los procedimientos sin saltos se escriben tal cual.
 *
 * Correspondencia de dispositivos (pines con numeración BCM):
 *
 *   luz         LED                 (salida digital)
 *   ventilador  PWMOutputDevice     (velocidad 0..5 -> 0..1)
 *   camara      LED                 (indicador)
 *   puerta      AngularServo        (abrir = 90°, cerrar = 0°)
 *   sensor      número -> MCP3008   (la Raspberry Pi no tiene
 *                                    entradas analógicas: se usa
 *                                    un conversor; 'pin' = canal)
 *               texto  -> DigitalInputDevice (botón, PIR...)
 *
 * Cómo se ejecuta el programa generado:
 *
 *   iniciar()  ejecuta 'controlar' UNA vez.
 *   paso()     lee los sensores y revisa los eventos; el programa
 *              lo repite cada 100 ms hasta Ctrl+C.
 * ============================================================
 */

require_once __DIR__ . '/Generador.php';


class GeneradorPython extends Generador
{
    /* GPIO (BCM) que se asignan si el archivo de pines no los indica. */
    private const PINES_SALIDA = [17, 27, 22, 5, 6, 13, 19, 26, 12, 16, 20, 21];
    private const PINES_DIGITALES = [23, 24, 25, 4, 18];

    /* Canales del conversor MCP3008 para los sensores numéricos. */
    private const CANALES = [0, 1, 2, 3, 4, 5, 6, 7];

    /* GPIO que usa el bus SPI del MCP3008. */
    private const SPI = [8, 9, 10, 11];

    /* Clase de gpiozero que necesita cada tipo de dispositivo. */
    private const CLASES = [
        'luz' => 'LED',
        'camara' => 'LED',
        'ventilador' => 'PWMOutputDevice',
        'puerta' => 'AngularServo',
        'sensor_numero' => 'MCP3008',
        'sensor_texto' => 'DigitalInputDevice'
    ];


    public function Extension(): string
    {
        return 'py';
    }


    public function Placa(): string
    {
        return 'Raspberry Pi';
    }


    private static function EsAnalogico(array $d): bool
    {
        return $d['tipo'] === SENSOR && $d['lectura'] === 'analogico';
    }


    protected function PinesLibres(array $d): array
    {
        return match (true) {
            $d['tipo'] !== SENSOR => self::PINES_SALIDA,
            self::EsAnalogico($d) => self::CANALES,
            default => self::PINES_DIGITALES
        };
    }


    protected function PinInvalido(array $d, int $pin): ?string
    {
        if (self::EsAnalogico($d)) {
            return in_array($pin, self::CANALES, true)
                ? null
                : "'{$this->Descripcion($d)}' se lee con el MCP3008: su pin es un canal de 0 a 7.";
        }

        if ($pin < 2 || $pin > 27) {
            return "el pin de '{$this->Descripcion($d)}' no es valido (la Raspberry Pi usa GPIO 2 a 27).";
        }

        if (in_array($pin, self::SPI, true)) {
            return "el GPIO $pin lo usa el conversor MCP3008 (SPI); elija otro para '{$this->Descripcion($d)}'.";
        }

        return null;
    }


    protected function ClavePin(array $d, int $pin): string
    {
        return self::EsAnalogico($d) ? "canal $pin" : "gpio $pin";
    }


    protected function TextoPin(array $d): string
    {
        return self::EsAnalogico($d) ? "CH{$d['pin']}" : "GPIO{$d['pin']}";
    }


    protected function Conexion(array $d): string
    {
        return match ($d['tipo']) {
            LUZ, CAMARA => 'LED + resistencia 220 ohm a GND',
            VENTILADOR => 'PWM: LED (brillo = velocidad) o motor con transistor',
            PUERTA => 'servo: senal al pin, V+ a 5V, GND a GND',
            SENSOR => match ($d['lectura']) {
                'analogico' => "MCP3008: potenciometro entre 3V3 y GND (0..1 -> {$d['rango'][0]}..{$d['rango'][1]})",
                'digital' => "digital: boton a 3V3 (alto = {$d['valores'][1]}, bajo = {$d['valores'][0]})",
                default => 'sin conexion (cambia solo con asignaciones)'
            }
        };
    }


    /* ============================================================
     * 1. ESCRITURA DEL PROGRAMA
     * ============================================================
     */

    protected function Escribir(ProgramaIntermedio $programa, string $origen): string
    {
        $tipos = $this->TiposUsados();
        $archivo = preg_replace('/\.domus$/', '', $origen) . '.py';

        $c = [];
        $c[] = '#!/usr/bin/env python3';
        $c[] = '"""';
        $c[] = 'Generado por el compilador DOMUS a partir de ' . self::Docstring($origen);
        $c[] = 'No lo edite a mano: modifique el .domus y vuelva a compilar.';
        $c[] = '';
        $c[] = 'Placa: Raspberry Pi (pines con numeracion BCM).';
        $c[] = 'Requiere gpiozero, incluida en Raspberry Pi OS (si falta: sudo apt install python3-gpiozero).';

        if (in_array('sensor_numero', $tipos, true)) {
            $c[] = 'Los sensores numericos se leen con un conversor MCP3008 conectado por SPI';
            $c[] = '(active SPI con: sudo raspi-config > Interface Options > SPI).';
        }

        $c[] = 'Ejecutar: python3 ' . self::Docstring($archivo) . '   (Ctrl+C para detener)';

        if ($this->dispositivos !== []) {
            $c[] = '';
            $c[] = 'Conexiones:';
            foreach ($this->getConexiones() as $fila) {
                $c[] = sprintf('  %-32s %-7s %s', self::Docstring($fila['dispositivo']), $fila['pin'], self::Docstring($fila['conexion']));
            }
        }

        $c[] = '"""';
        $c[] = '';
        $c[] = 'import time';

        $clases = array_unique(array_map(fn (string $t): string => self::CLASES[$t], $tipos));
        sort($clases);

        if ($clases !== []) {
            $c[] = 'from gpiozero import ' . implode(', ', $clases);
        }

        $c[] = '';
        $c[] = '';
        $c[] = rtrim($this->Biblioteca($tipos));
        $c[] = '';
        $c[] = '';
        $c[] = '# ---------------- dispositivos ----------------';
        $c[] = '';

        foreach ($this->dispositivos as $d) {
            $c[] = $this->DeclaracionDispositivo($d);
        }

        $c[] = '';
        $c[] = '';
        $c[] = '# ---------------- procedimientos (del codigo intermedio) ----------------';

        foreach ($programa->procedimientos as $p) {
            $c[] = '';
            $c[] = '';
            $c[] = $this->Procedimiento($p);
        }

        $c[] = '';
        $c[] = '';
        $c[] = '# ---------------- eventos ----------------';
        $c[] = '';

        foreach ($programa->eventos as $n => $evento) {
            $c[] = "# cuando de la linea {$evento['linea']}: se dispara cuando la condicion pasa de falsa a verdadera.";
            $c[] = "cuando$n = Evento(condicion_cuando$n, cuerpo_cuando$n)";
        }

        $c[] = '';
        $c[] = '';
        $c[] = 'def revisar_eventos():';

        if ($programa->eventos === []) {
            $c[] = '    pass';
        }

        foreach (array_keys($programa->eventos) as $n) {
            $c[] = "    cuando$n.revisar()";
        }

        $c[] = '';
        $c[] = '';
        $c[] = '# ---------------- programa ----------------';
        $c[] = '';
        $c[] = 'def iniciar():';
        $c[] = '    print(' . self::Cadena('DOMUS: ' . $origen) . ', flush=True)';

        foreach ($programa->procedimientos as $p) {
            if ($p->tipo === 'controlar') {
                $c[] = '    ' . self::Identificador($p->nombre) . '()';
            }
        }

        $c[] = '';
        $c[] = '';
        $c[] = 'def paso():';

        foreach ($this->dispositivos as $d) {
            if ($d['tipo'] === SENSOR && $d['pin'] !== null) {
                $c[] = "    {$d['id']}.leer()";
            }
        }

        $c[] = '    revisar_eventos()';
        $c[] = '';
        $c[] = '';
        $c[] = 'if __name__ == "__main__":';
        $c[] = '    iniciar()';
        $c[] = '    try:';
        $c[] = '        while True:';
        $c[] = '            paso()';
        $c[] = '            time.sleep(0.1)';
        $c[] = '    except KeyboardInterrupt:';
        $c[] = '        print("DOMUS: detenido")';

        return implode("\n", $c) . "\n";
    }


    /* ============================================================
     * 2. PROCEDIMIENTOS
     * ============================================================
     */

    private function Procedimiento(Procedimiento $p): string
    {
        $nombre = self::Identificador($p->nombre);
        $lineas = ["def $nombre():"];
        $condicion = $p->tipo === 'condicion';

        /* Etiquetas a las que salta alguien: ahí empieza un bloque. */
        $saltos = [];

        foreach ($p->instrucciones as $i) {
            if ($i->op === 'ir' || $i->op === 'si_falso') {
                $saltos[$i->extra] = true;
            }
        }

        if ($saltos === []) {
            $cuerpo = $this->Instrucciones($p->instrucciones, '    ');

            if ($condicion && ($p->instrucciones === [] || end($p->instrucciones)->op !== 'retornar')) {
                $cuerpo[] = '    return False';
            }

            $lineas = array_merge($lineas, $cuerpo === [] ? ['    pass'] : $cuerpo);

            return implode("\n", $lineas);
        }

        /* Máquina de bloques: se corta el procedimiento en cada etiqueta usada. */
        $bloques = [['etiqueta' => 'inicio', 'instrucciones' => []]];

        foreach ($p->instrucciones as $i) {
            if ($i->op === 'etiqueta' && isset($saltos[$i->extra])) {
                $bloques[] = ['etiqueta' => $i->extra, 'instrucciones' => []];
            } elseif ($i->op !== 'etiqueta') {
                $bloques[count($bloques) - 1]['instrucciones'][] = $i;
            }
        }

        $lineas[] = '    # Python no tiene goto: un bloque por etiqueta; saltar = cambiar de bloque.';
        $lineas[] = '    bloque = "inicio"';
        $lineas[] = '    while True:';

        foreach ($bloques as $k => $b) {
            $lineas[] = '        ' . ($k === 0 ? 'if' : 'elif') . " bloque == \"{$b['etiqueta']}\":";
            $cuerpo = $this->Instrucciones($b['instrucciones'], '            ');
            $ultima = end($b['instrucciones']);

            /* Al terminar el bloque sin saltar ni retornar, sigue el siguiente. */
            if ($ultima === false || ($ultima->op !== 'ir' && $ultima->op !== 'retornar')) {
                $cuerpo = array_merge($cuerpo, isset($bloques[$k + 1])
                    ? ['            bloque = "' . $bloques[$k + 1]['etiqueta'] . '"', '            continue']
                    : ['            break']);
            }

            $lineas = array_merge($lineas, $cuerpo);
        }

        if ($condicion) {
            $lineas[] = '    return False';
        }

        return implode("\n", $lineas);
    }


    /* Instrucciones seguidas, con su línea del .domus y su texto en código intermedio. */
    private function Instrucciones(array $instrucciones, string $sangria): array
    {
        $lineas = [];
        $lineaFuente = null;

        foreach ($instrucciones as $i) {
            if ($i->op === 'etiqueta') {
                continue;
            }

            if ($i->linea !== $lineaFuente) {
                $lineas[] = "$sangria# linea {$i->linea}";
                $lineaFuente = $i->linea;
            }

            $sentencia = $this->Sentencia($i);
            $comentario = '# ' . $i->Texto($this->variosEdificios);
            $primera = array_shift($sentencia);
            $lineas[] = sprintf('%s%-44s  %s', $sangria, $primera, $comentario);

            foreach ($sentencia as $s) {
                $lineas[] = $sangria . $s;
            }
        }

        return $lineas;
    }


    /* Una instrucción del código intermedio como una o más líneas de Python. */
    private function Sentencia(Instruccion $i): array
    {
        return match ($i->op) {
            'leer' => ["{$this->Expresion($i->r)} = {$this->Expresion($i->a)}"],
            'comparar' => ["{$this->Expresion($i->r)} = ({$this->Expresion($i->a)} {$i->extra} {$this->Expresion($i->b)})"],
            'y' => ["{$this->Expresion($i->r)} = {$this->Expresion($i->a)} and {$this->Expresion($i->b)}"],
            'o' => ["{$this->Expresion($i->r)} = {$this->Expresion($i->a)} or {$this->Expresion($i->b)}"],
            'si_falso' => ["if not {$this->Expresion($i->a)}:", "    bloque = \"{$i->extra}\"", '    continue'],
            'ir' => ["bloque = \"{$i->extra}\"", 'continue'],
            'accion' => ["{$this->Id($i->a)}.{$i->extra}()"],
            'velocidad' => ["{$this->Id($i->a)}.cambiar_velocidad({$this->Expresion($i->b)})"],
            'asignar' => ["{$this->Id($i->a)}.asignar({$this->Expresion($i->b)})"],
            'evento' => ["cuando{$i->extra}.activar()"],
            'retornar' => ["return {$this->Expresion($i->a)}"]
        };
    }


    private function Expresion(Operando $o): string
    {
        return match ($o->clase) {
            'temporal' => "t{$o->valor}",
            'numero' => (string)$o->valor,
            'texto' => self::Cadena((string)$o->valor),
            'booleano' => $o->valor ? 'True' : 'False',
            'sensor' => $this->Id($o) . '.valor',
            'dispositivo' => $this->Id($o)
        };
    }


    private function DeclaracionDispositivo(array $d): string
    {
        $nombre = self::Cadena($d['nombre']);
        $espacio = self::Cadena($d['espacio']);
        $pin = $d['pin'] ?? 'None';

        if ($d['tipo'] !== SENSOR) {
            $clase = match ($d['tipo']) {
                LUZ => 'Luz',
                VENTILADOR => 'Ventilador',
                CAMARA => 'Camara',
                PUERTA => 'Puerta'
            };

            return "{$d['id']} = $clase($nombre, $espacio, $pin)";
        }

        $inicial = $d['simbolo']->inicial;

        if ($d['valor'] === 'numero') {
            $valor = $inicial !== null && $inicial->tipo === 'numero' ? $inicial->valor : '0';
            [$minimo, $maximo] = $d['rango'];
            return "{$d['id']} = SensorNumero($nombre, $espacio, $pin, $valor, $minimo, $maximo)";
        }

        [$bajo, $alto] = $d['valores'];
        $valor = self::Cadena($inicial?->valor ?? $bajo);

        return "{$d['id']} = SensorTexto($nombre, $espacio, $pin, $valor, "
            . self::Cadena($bajo) . ', ' . self::Cadena($alto) . ')';
    }


    /* Texto dentro del comentario """ del encabezado. */
    private static function Docstring(string $texto): string
    {
        return str_replace(['\\', '"""'], ['\\\\', '\"\"\"'], $texto);
    }


    /* ============================================================
     * 3. BIBLIOTECA DEL PROGRAMA GENERADO
     *
     * Solo se incluyen las clases que el programa usa.
     * ============================================================
     */

    private function Biblioteca(array $tipos): string
    {
        $codigo = <<<'PY'
# ---------------- biblioteca DOMUS ----------------

def avisar(nombre, espacio, texto):
    print(f"{nombre} ({espacio}): {texto}", flush=True)


def numero_texto(v):
    return str(int(v)) if v == int(v) else f"{v:.1f}"


class Dispositivo:
    def __init__(self, nombre, espacio):
        self.nombre = nombre
        self.espacio = espacio

    def avisar(self, texto):
        avisar(self.nombre, self.espacio, texto)

    def estado(self):
        self.avisar("estado: " + self.describir())


class Evento:
    """Un 'cuando': su cuerpo se ejecuta cuando la condicion pasa de falsa a verdadera."""

    def __init__(self, condicion, cuerpo):
        self.condicion = condicion
        self.cuerpo = cuerpo
        self.activo = False
        self.antes = False

    def activar(self):
        self.activo = True
        self.antes = False
        self.revisar()

    def revisar(self):
        if not self.activo:
            return
        ahora = self.condicion()
        disparar = ahora and not self.antes
        self.antes = ahora
        if disparar:
            self.cuerpo()

PY;

        if (in_array('luz', $tipos, true)) {
            $codigo .= <<<'PY'


class Luz(Dispositivo):
    def __init__(self, nombre, espacio, pin):
        super().__init__(nombre, espacio)
        self.salida = LED(pin)
        self.encendida = False

    def describir(self):
        return "encendido" if self.encendida else "apagado"

    def encender(self):
        self.encendida = True
        self.salida.on()
        self.avisar("encendido")

    def apagar(self):
        self.encendida = False
        self.salida.off()
        self.avisar("apagado")

PY;
        }

        if (in_array('ventilador', $tipos, true)) {
            $codigo .= <<<'PY'


class Ventilador(Dispositivo):
    """La velocidad (0..5) se convierte en PWM: 5 = 100 %."""

    def __init__(self, nombre, espacio, pin):
        super().__init__(nombre, espacio)
        self.salida = PWMOutputDevice(pin)
        self.encendido = False
        self.velocidad = 5

    def aplicar(self):
        self.salida.value = self.velocidad / 5 if self.encendido else 0

    def describir(self):
        if not self.encendido:
            return "apagado"
        return f"encendido, velocidad {self.velocidad}"

    def encender(self):
        self.encendido = True
        self.aplicar()
        self.avisar(self.describir())

    def apagar(self):
        self.encendido = False
        self.aplicar()
        self.avisar("apagado")

    def cambiar_velocidad(self, valor):
        self.velocidad = max(0, min(5, round(valor)))
        self.aplicar()
        self.avisar(f"velocidad {self.velocidad}")

PY;
        }

        if (in_array('camara', $tipos, true)) {
            $codigo .= <<<'PY'


class Camara(Dispositivo):
    def __init__(self, nombre, espacio, pin):
        super().__init__(nombre, espacio)
        self.salida = LED(pin)
        self.activa = False

    def describir(self):
        return "activado" if self.activa else "desactivado"

    def activar(self):
        self.activa = True
        self.salida.on()
        self.avisar("activado")

    def desactivar(self):
        self.activa = False
        self.salida.off()
        self.avisar("desactivado")

PY;
        }

        if (in_array('puerta', $tipos, true)) {
            $codigo .= <<<'PY'


class Puerta(Dispositivo):
    """Servo: abierta = 90 grados, cerrada = 0 grados."""

    def __init__(self, nombre, espacio, pin):
        super().__init__(nombre, espacio)
        self.servo = AngularServo(pin, min_angle=0, max_angle=180)
        self.servo.angle = 0
        self.abierta = False

    def describir(self):
        return "abierto" if self.abierta else "cerrado"

    def abrir(self):
        self.abierta = True
        self.servo.angle = 90
        self.avisar("abierto")

    def cerrar(self):
        self.abierta = False
        self.servo.angle = 0
        self.avisar("cerrado")

PY;
        }

        if (in_array('sensor_numero', $tipos, true)) {
            $codigo .= <<<'PY'


class SensorNumero(Dispositivo):
    """La lectura del MCP3008 (0..1) se escala a [minimo, maximo].
    canal None: sin conexion, el valor solo cambia con asignaciones."""

    def __init__(self, nombre, espacio, canal, valor, minimo, maximo):
        super().__init__(nombre, espacio)
        self.entrada = MCP3008(channel=canal) if canal is not None else None
        self.valor = valor
        self.minimo = minimo
        self.maximo = maximo

    def describir(self):
        return numero_texto(self.valor)

    def leer(self):
        if self.entrada is None:
            return
        v = round(self.minimo + (self.maximo - self.minimo) * self.entrada.value)
        if v != self.valor:
            self.valor = v
            self.avisar("= " + numero_texto(v))

    def asignar(self, v):
        self.valor = v
        self.avisar("= " + numero_texto(v))
        revisar_eventos()

PY;
        }

        if (in_array('sensor_texto', $tipos, true)) {
            $codigo .= <<<'PY'


class SensorTexto(Dispositivo):
    """Entrada digital: activa = alto, inactiva = bajo.
    pin None: sin conexion, el valor solo cambia con asignaciones."""

    def __init__(self, nombre, espacio, pin, valor, bajo, alto):
        super().__init__(nombre, espacio)
        self.entrada = DigitalInputDevice(pin, pull_up=False) if pin is not None else None
        self.valor = valor
        self.bajo = bajo
        self.alto = alto

    def describir(self):
        return self.valor

    def leer(self):
        if self.entrada is None:
            return
        v = self.alto if self.entrada.value else self.bajo
        if v != self.valor:
            self.valor = v
            self.avisar("= " + v)

    def asignar(self, v):
        self.valor = v
        self.avisar("= " + v)
        revisar_eventos()

PY;
        }

        return $codigo;
    }
}
