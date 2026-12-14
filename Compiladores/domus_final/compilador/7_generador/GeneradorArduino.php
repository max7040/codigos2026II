<?php

/* ============================================================
 * GENERADOR DE CODIGO FINAL: CODIGO INTERMEDIO -> ARDUINO (.ino)
 *
 * Traduce cada instrucción del código intermedio (ya optimizado)
 * a C++ para el Arduino IDE. Sirve para cualquier placa cuyo perfil
 * diga "generador": "arduino" (ESP32, Arduino Uno...). Del perfil
 * salen la biblioteca de servos, la resolución del conversor
 * analógico y el modo de las entradas digitales; los pines los
 * asigna y valida la clase base Generador.
 *
 *   código intermedio              C++ generado
 *   t1 = leer temperatura[A101]    t1 = temperatura_A101.valor;
 *   t2 = t1 > 30                   t2 = (t1 > 30);
 *   si_falso t2 ir L1              if (!t2) goto L1;
 *   encender principal[A101]       encender(principal_A101);
 *   L1:                            L1:;
 *
 * Correspondencia de dispositivos:
 *
 *   luz         salida digital   (LED)
 *   ventilador  salida PWM       (LED o motor; velocidad 0..5)
 *   camara      salida digital   (LED indicador)
 *   puerta      servo            (abrir = 90°, cerrar = 0°)
 *   sensor      número -> entrada analógica (potenciómetro, LM35...)
 *               texto  -> entrada digital   (botón, PIR...)
 *
 * Cómo se ejecuta el programa generado:
 *
 *   setup()  inicia los dispositivos y ejecuta 'controlar' UNA vez.
 *   cuando   'activar_evento N' registra el evento; su cuerpo se
 *            ejecuta cada vez que la condición pasa de falsa a
 *            verdadera (también al registrarlo si ya es verdadera).
 *   loop()   lee los sensores y revisa los eventos cada 100 ms.
 *   x = v;   cambia el valor de un sensor y revisa los eventos.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/Generador.php';


class GeneradorArduino extends Generador
{
    /* Función de la biblioteca que ejecuta cada acción. */
    private const FUNCIONES = [
        'encender' => 'encender',
        'apagar' => 'apagar',
        'activar' => 'activar',
        'desactivar' => 'desactivar',
        'abrir' => 'abrir',
        'cerrar' => 'cerrar',
        'estado' => 'estado'
    ];

    /* ============================================================
     * 1. ESCRITURA DEL PROGRAMA
     * ============================================================
     */

    protected function Escribir(ProgramaIntermedio $programa, string $origen): string
    {
        $tipos = $this->TiposUsados();
        $eventos = array_keys($programa->eventos);

        /* C++ lee los sensores numéricos con analogRead: no sabe usar un conversor externo. */
        foreach ($this->dispositivos as $d) {
            if ($this->PorConversor($d)) {
                throw new ErrorGeneracion(
                    $d['simbolo']->linea,
                    $d['simbolo']->columna,
                    "la placa {$this->perfil->Corto()} lee los sensores numericos con un {$this->perfil->Conversor()}, "
                    . "y el generador de C++ solo sabe usar analogRead ('{$d['nombre']}')."
                );
            }
        }

        $c = [];
        $c[] = '/*';
        $c[] = " * Generado por el compilador DOMUS a partir de $origen";
        $c[] = ' * No lo edite a mano: modifique el .domus y vuelva a compilar.';
        $c[] = ' *';
        $c[] = " * Placa: {$this->perfil->Nombre()}. Monitor serie a 115200 baudios.";

        if (in_array('puerta', $tipos, true)) {
            $c[] = " * Requiere la biblioteca {$this->perfil->BibliotecaServo()} (Arduino IDE: Herramientas > Gestionar bibliotecas).";
        }

        if ($this->dispositivos !== []) {
            $c[] = ' *';
            $c[] = ' * Conexiones:';
            foreach ($this->getConexiones() as $fila) {
                $c[] = sprintf(' *   %-32s pin %-3s %s', $fila['dispositivo'], $fila['pin'], $fila['conexion']);
            }
        }

        $c[] = ' */';
        $c[] = '';
        $c[] = '#include <Arduino.h>';

        if (in_array('puerta', $tipos, true)) {
            $c[] = "#include <{$this->perfil->BibliotecaServo()}.h>";
        }

        $c[] = '';
        $c[] = rtrim($this->Biblioteca($tipos));
        $c[] = '';
        $c[] = '';
        $c[] = '/* ---------------- dispositivos ---------------- */';
        $c[] = '';

        foreach ($this->dispositivos as $d) {
            $c[] = $this->DeclaracionDispositivo($d);
        }

        $c[] = '';
        $c[] = '';
        $c[] = '/* ---------------- procedimientos (del codigo intermedio) ---------------- */';
        $c[] = '';

        foreach ($programa->procedimientos as $p) {
            $c[] = $this->Firma($p) . ';';
        }

        if ($eventos !== []) {
            $c[] = '';
            $c[] = '// Eventos (cuando). Activo: ya fue registrado. Antes: valor anterior de su condicion.';

            foreach ($eventos as $n) {
                $c[] = "bool cuando{$n}Activo = false;";
                $c[] = "bool cuando{$n}Antes = false;";
                $c[] = "void cuando$n();";
            }
        }

        foreach ($programa->procedimientos as $p) {
            $c[] = '';
            $c[] = $this->Procedimiento($p);
        }

        $c[] = '';
        $c[] = '';
        $c[] = '/* ---------------- eventos ---------------- */';

        foreach ($programa->eventos as $n => $evento) {
            $c[] = '';
            $c[] = "// cuando de la linea {$evento['linea']}: se dispara cuando la condicion pasa de falsa a verdadera.";
            $c[] = "void cuando$n() {";
            $c[] = "  if (!cuando{$n}Activo) return;";
            $c[] = "  bool ahora = condicion_cuando$n();";
            $c[] = "  bool disparar = ahora && !cuando{$n}Antes;";
            $c[] = "  cuando{$n}Antes = ahora;";
            $c[] = "  if (disparar) cuerpo_cuando$n();";
            $c[] = '}';
        }

        $c[] = '';
        $c[] = 'void revisarEventos() {';
        foreach ($eventos as $n) {
            $c[] = "  cuando$n();";
        }
        $c[] = '}';
        $c[] = '';
        $c[] = '';
        $c[] = '/* ---------------- programa ---------------- */';
        $c[] = '';
        $c[] = 'void setup() {';
        $c[] = '  Serial.begin(115200);';
        $c[] = '  Serial.println("DOMUS: ' . self::Escapar($origen) . '");';

        foreach ($this->dispositivos as $d) {
            $c[] = "  iniciar({$d['id']});";
        }

        foreach ($programa->procedimientos as $p) {
            if ($p->tipo === 'controlar') {
                $c[] = '  ' . self::Identificador($p->nombre) . '();';
            }
        }

        $c[] = '}';
        $c[] = '';
        $c[] = 'void loop() {';

        foreach ($this->dispositivos as $d) {
            if ($d['tipo'] === SENSOR && $d['pin'] !== null) {
                $c[] = "  leer({$d['id']});";
            }
        }

        $c[] = '  revisarEventos();';
        $c[] = '  delay(100);';
        $c[] = '}';

        return implode("\n", $c) . "\n";
    }


    private function Firma(Procedimiento $p): string
    {
        return ($p->tipo === 'condicion' ? 'bool ' : 'void ') . self::Identificador($p->nombre) . '()';
    }


    /* Un procedimiento del código intermedio como función de C++. */
    private function Procedimiento(Procedimiento $p): string
    {
        $lineas = [$this->Firma($p) . ' {'];

        /* Los temporales se declaran al principio: así los 'goto' no saltan declaraciones. */
        $temporales = [];

        foreach ($p->instrucciones as $i) {
            if ($i->r !== null && $i->r->EsTemporal()) {
                $temporales[$i->r->valor] = $i->r->tipo;
            }
        }

        ksort($temporales);

        foreach ($temporales as $n => $tipo) {
            $lineas[] = '  ' . match ($tipo) {
                'número' => "float t$n = 0;",
                'texto' => "String t$n;",
                default => "bool t$n = false;"
            };
        }

        /* Solo se escriben las etiquetas a las que salta alguien. */
        $saltos = [];

        foreach ($p->instrucciones as $i) {
            if ($i->op === 'ir' || $i->op === 'si_falso') {
                $saltos[$i->extra] = true;
            }
        }

        $lineaFuente = null;

        foreach ($p->instrucciones as $i) {
            if ($i->op === 'etiqueta') {
                if (isset($saltos[$i->extra])) {
                    $lineas[] = "{$i->extra}:;";
                }
                continue;
            }

            if ($i->linea !== $lineaFuente) {
                $lineas[] = "  // linea {$i->linea}";
                $lineaFuente = $i->linea;
            }

            $lineas[] = sprintf('  %-44s // %s', $this->Sentencia($i), $i->Texto($this->variosEdificios));
        }

        if ($p->tipo === 'condicion' && ($p->instrucciones === [] || end($p->instrucciones)->op !== 'retornar')) {
            $lineas[] = '  return false;';
        }

        $lineas[] = '}';

        return implode("\n", $lineas);
    }


    private function Sentencia(Instruccion $i): string
    {
        return match ($i->op) {
            'leer' => "{$this->Expresion($i->r)} = {$this->Expresion($i->a)};",
            'comparar' => $this->Comparacion($i),
            'y' => "{$this->Expresion($i->r)} = {$this->Expresion($i->a)} && {$this->Expresion($i->b)};",
            'o' => "{$this->Expresion($i->r)} = {$this->Expresion($i->a)} || {$this->Expresion($i->b)};",
            'si_falso' => "if (!{$this->Expresion($i->a)}) goto {$i->extra};",
            'ir' => "goto {$i->extra};",
            'accion' => self::FUNCIONES[$i->extra] . "({$this->Id($i->a)});",
            'velocidad' => "cambiarVelocidad({$this->Id($i->a)}, {$this->Expresion($i->b)});",
            'asignar' => "asignar({$this->Id($i->a)}, {$this->Expresion($i->b)});",
            'evento' => "cuando{$i->extra}Activo = true; cuando{$i->extra}Antes = false; cuando{$i->extra}();",
            'retornar' => "return {$this->Expresion($i->a)};"
        };
    }


    private function Comparacion(Instruccion $i): string
    {
        $a = $this->Expresion($i->a);
        $b = $this->Expresion($i->b);

        /* Los textos se comparan como String (no como punteros). */
        if ($i->a->tipo === 'texto' || $i->b->tipo === 'texto') {
            $a = "String($a)";
            $b = "String($b)";
        }

        return "{$this->Expresion($i->r)} = ($a {$i->extra} $b);";
    }


    private function Expresion(Operando $o): string
    {
        return match ($o->clase) {
            'temporal' => "t{$o->valor}",
            'numero' => (string)$o->valor,
            'texto' => self::Cadena((string)$o->valor),
            'booleano' => $o->valor ? 'true' : 'false',
            'sensor' => $this->Id($o) . '.valor',
            'dispositivo' => $this->Id($o)
        };
    }


    private function DeclaracionDispositivo(array $d): string
    {
        $nombre = self::Cadena($d['nombre']);
        $espacio = self::Cadena($d['espacio']);
        $pin = $d['pin'] ?? -1;

        return match ($d['tipo']) {
            LUZ => "Luz {$d['id']} = {{$nombre}, $espacio, $pin, false};",
            VENTILADOR => "Ventilador {$d['id']} = {{$nombre}, $espacio, $pin, false, 5};",
            CAMARA => "Camara {$d['id']} = {{$nombre}, $espacio, $pin, false};",
            PUERTA => "Puerta {$d['id']} = {{$nombre}, $espacio, $pin, false};",
            SENSOR => $this->DeclaracionSensor($d, $nombre, $espacio, $pin)
        };
    }


    private function DeclaracionSensor(array $d, string $nombre, string $espacio, int $pin): string
    {
        $inicial = $d['simbolo']->inicial;

        if ($d['valor'] === 'numero') {
            $valor = $inicial !== null && $inicial->tipo === 'numero' ? $inicial->valor : '0';
            [$minimo, $maximo] = $d['rango'];
            return "SensorNumero {$d['id']} = {{$nombre}, $espacio, $pin, $valor, $minimo, $maximo};";
        }

        [$bajo, $alto] = $d['valores'];
        $valor = self::Cadena($inicial?->valor ?? $bajo);

        return "SensorTexto {$d['id']} = {{$nombre}, $espacio, $pin, $valor, "
            . self::Cadena($bajo) . ', ' . self::Cadena($alto) . '};';
    }


    /* ============================================================
     * 2. BIBLIOTECA DEL PROGRAMA GENERADO
     *
     * Solo se incluyen los tipos que el programa usa.
     * ============================================================
     */

    private function Biblioteca(array $tipos): string
    {
        $codigo = <<<'CPP'
/* ---------------- biblioteca DOMUS ---------------- */

void revisarEventos();

void avisar(const char* nombre, const char* espacio, const String& texto) {
  Serial.print(nombre);
  Serial.print(" (");
  Serial.print(espacio);
  Serial.print("): ");
  Serial.println(texto);
}

String numeroTexto(float v) {
  if (v == (long)v) return String((long)v);
  return String(v, 1);
}

CPP;

        if (in_array('luz', $tipos, true)) {
            $codigo .= <<<'CPP'

struct Luz { const char* nombre; const char* espacio; int pin; bool encendida; };
void iniciar(Luz& d) { pinMode(d.pin, OUTPUT); digitalWrite(d.pin, LOW); }
String estadoTexto(const Luz& d) { return d.encendida ? "encendido" : "apagado"; }
String describir(const Luz& d) { return estadoTexto(d); }
int valorNumerico(const Luz& d) { return d.encendida ? 1 : 0; }
void encender(Luz& d) { d.encendida = true; digitalWrite(d.pin, HIGH); avisar(d.nombre, d.espacio, "encendido"); }
void apagar(Luz& d) { d.encendida = false; digitalWrite(d.pin, LOW); avisar(d.nombre, d.espacio, "apagado"); }

CPP;
        }

        if (in_array('ventilador', $tipos, true)) {
            $codigo .= <<<'CPP'

// La velocidad (0..5) se convierte en PWM: 5 = 255.
struct Ventilador { const char* nombre; const char* espacio; int pin; bool encendido; int velocidad; };
void aplicar(Ventilador& d) { analogWrite(d.pin, d.encendido ? d.velocidad * 51 : 0); }
void iniciar(Ventilador& d) { pinMode(d.pin, OUTPUT); aplicar(d); }
String estadoTexto(const Ventilador& d) { return d.encendido ? "encendido" : "apagado"; }
String describir(const Ventilador& d) { return estadoTexto(d) + ", velocidad " + String(d.velocidad); }
int valorNumerico(const Ventilador& d) { return d.encendido ? d.velocidad : 0; }
void encender(Ventilador& d) { d.encendido = true; aplicar(d); avisar(d.nombre, d.espacio, describir(d)); }
void apagar(Ventilador& d) { d.encendido = false; aplicar(d); avisar(d.nombre, d.espacio, "apagado"); }
// velocidad 1..5 enciende el ventilador a esa velocidad; velocidad 0 lo apaga
// (y guarda la velocidad anterior para el proximo 'encender').
void cambiarVelocidad(Ventilador& d, float valor) {
  int v = constrain((int)round(valor), 0, 5);
  if (v == 0) { apagar(d); return; }
  d.velocidad = v;
  d.encendido = true;
  aplicar(d);
  avisar(d.nombre, d.espacio, "encendido, velocidad " + String(v));
}

CPP;
        }

        if (in_array('camara', $tipos, true)) {
            $codigo .= <<<'CPP'

struct Camara { const char* nombre; const char* espacio; int pin; bool activa; };
void iniciar(Camara& d) { pinMode(d.pin, OUTPUT); digitalWrite(d.pin, LOW); }
String estadoTexto(const Camara& d) { return d.activa ? "activado" : "desactivado"; }
String describir(const Camara& d) { return estadoTexto(d); }
int valorNumerico(const Camara& d) { return d.activa ? 1 : 0; }
void activar(Camara& d) { d.activa = true; digitalWrite(d.pin, HIGH); avisar(d.nombre, d.espacio, "activado"); }
void desactivar(Camara& d) { d.activa = false; digitalWrite(d.pin, LOW); avisar(d.nombre, d.espacio, "desactivado"); }

CPP;
        }

        if (in_array('puerta', $tipos, true)) {
            $codigo .= <<<'CPP'

// Servo: abierta = 90 grados, cerrada = 0 grados.
struct Puerta { const char* nombre; const char* espacio; int pin; bool abierta; Servo servo; };
void iniciar(Puerta& d) { d.servo.attach(d.pin); d.servo.write(0); }
String estadoTexto(const Puerta& d) { return d.abierta ? "abierto" : "cerrado"; }
String describir(const Puerta& d) { return estadoTexto(d); }
int valorNumerico(const Puerta& d) { return d.abierta ? 1 : 0; }
void abrir(Puerta& d) { d.abierta = true; d.servo.write(90); avisar(d.nombre, d.espacio, "abierto"); }
void cerrar(Puerta& d) { d.abierta = false; d.servo.write(0); avisar(d.nombre, d.espacio, "cerrado"); }

CPP;
        }

        if (in_array('sensor_numero', $tipos, true)) {
            $codigo .= <<<'CPP'

// Sensor numerico: la lectura analogica (0..MAXIMO_ADC) se escala a [minimo, maximo].
// pin -1: sin conexion, el valor solo cambia con asignaciones.
struct SensorNumero { const char* nombre; const char* espacio; int pin; float valor; float minimo; float maximo; };
void iniciar(SensorNumero& s) { }
String describir(const SensorNumero& s) { return numeroTexto(s.valor); }
void leer(SensorNumero& s) {
  if (s.pin < 0) return;
  float v = round(s.minimo + (s.maximo - s.minimo) * analogRead(s.pin) / MAXIMO_ADC.0);
  if (v != s.valor) {
    s.valor = v;
    avisar(s.nombre, s.espacio, "= " + numeroTexto(v));
  }
}
void asignar(SensorNumero& s, float v) {
  s.valor = v;
  avisar(s.nombre, s.espacio, "= " + numeroTexto(v));
  revisarEventos();
}

CPP;
        }

        if (in_array('sensor_texto', $tipos, true)) {
            $codigo .= <<<'CPP'

// Sensor de texto: entrada digital; HIGH = alto, LOW = bajo.
// Modo de la entrada: con pulldown interno si la placa tiene resistencia interna; si no, INPUT con una de 10k a GND.
// pin -1: sin conexion, el valor solo cambia con asignaciones.
struct SensorTexto { const char* nombre; const char* espacio; int pin; String valor; const char* bajo; const char* alto; };
void iniciar(SensorTexto& s) { if (s.pin >= 0) pinMode(s.pin, MODO_ENTRADA); }
String describir(const SensorTexto& s) { return s.valor; }
void leer(SensorTexto& s) {
  if (s.pin < 0) return;
  String v = digitalRead(s.pin) == HIGH ? s.alto : s.bajo;
  if (v != s.valor) {
    s.valor = v;
    avisar(s.nombre, s.espacio, "= " + v);
  }
}
void asignar(SensorTexto& s, const String& v) {
  s.valor = v;
  avisar(s.nombre, s.espacio, "= " + v);
  revisarEventos();
}

CPP;
        }

        $codigo .= <<<'CPP'

template <typename T>
void estado(const T& d) { avisar(d.nombre, d.espacio, "estado: " + describir(d)); }
CPP;

        /*
         * Los struct van antes de cualquier función: el IDE de Arduino
         * (y Wokwi) escribe solo los prototipos de todas las funciones
         * justo antes de la primera, y un prototipo como
         * "void iniciar(Luz& d);" necesita que Luz ya exista.
         */
        /* Saltos de línea de Unix: el .php puede estar guardado con CRLF (Windows). */
        $codigo = str_replace("\r\n", "\n", $codigo);
        preg_match_all('/^struct .*\n/m', $codigo, $structs);
        $codigo = str_replace(
            "void revisarEventos();\n",
            "// Tipos de dispositivo (antes de las funciones: el IDE de Arduino pone ahi los prototipos).\n"
            . implode('', $structs[0]) . "\nvoid revisarEventos();\n",
            preg_replace('/^struct .*\n/m', '', $codigo)
        );

        /* Lo que cambia según la placa (perfil). */
        return strtr($codigo, [
            'MAXIMO_ADC' => (string)$this->perfil->MaximoAnalogico(),
            'MODO_ENTRADA' => $this->perfil->PulldownInterno() ? 'INPUT_PULLDOWN' : 'INPUT'
        ]);
    }
}
