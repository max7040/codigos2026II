<?php

/* ============================================================
 * GENERADOR DE CODIGO FINAL: CODIGO INTERMEDIO -> ARDUINO (.ino)
 *
 * Traduce cada instrucción del código intermedio (ya optimizado)
 * a C++ para un ESP32. Los dispositivos salen de la tabla de
 * símbolos; los pines, del archivo de pines (JSON) o se asignan
 * automáticamente.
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
require_once __DIR__ . '/../5_intermedio/CodigoIntermedio.php';


class ErrorGeneracion extends RuntimeException
{
    public function __construct(public int $linea, public int $columna, string $descripcion)
    {
        parent::__construct(sprintf(
            'Error de generacion en linea %d, columna %d: %s',
            $linea,
            $columna,
            $descripcion
        ));
    }
}


class GeneradorArduino
{
    /* Pines del ESP32 que se asignan si el archivo de pines no los indica. */
    private const PINES_SALIDA = [2, 4, 5, 18, 19, 21, 22, 23, 25, 26, 27, 32, 33];
    private const PINES_ANALOGICOS = [34, 35, 36, 39];
    private const PINES_DIGITALES = [13, 14, 15, 16, 17];

    /* Pines que el ESP32 solo puede usar como entrada. */
    private const SOLO_ENTRADA = [34, 35, 36, 39];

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

    private array $configuracion;

    /*
     * Un elemento por dispositivo (en orden de declaración):
     * simbolo, edificio, piso, espacio, nombre, tipo, id (nombre en C++),
     * pin, y para los sensores: valor ('numero' o 'texto'), lectura,
     * rango, valores.
     */
    private array $dispositivos = [];

    /* id del símbolo => índice en $dispositivos */
    private array $porSimbolo = [];

    private bool $variosEdificios = false;


    /**
     * $configuracion: contenido del archivo de pines, por ejemplo
     *   { "principal": 2,
     *     "temperatura": {"pin": 34, "lectura": "analogico", "rango": [0, 50]},
     *     "movimiento":  {"pin": 13, "lectura": "digital", "valores": ["ninguno", "detectado"]} }
     * La clave puede ser "nombre", "espacio.nombre" o "edificio.espacio.nombre".
     */
    public function __construct(array $configuracion = [])
    {
        $this->configuracion = $configuracion;
    }


    public function Generar(ProgramaIntermedio $programa, TablaSimbolos $tabla, string $origen = 'programa.domus'): string
    {
        $this->variosEdificios = $tabla->variosEdificios;
        $this->Declarar($tabla);
        $this->TipoSensores();
        $this->AsignarPines();

        return $this->Escribir($programa, $origen);
    }


    /* Tabla de conexiones (consola, interfaz y simulador). */
    public function getConexiones(): array
    {
        return array_map(fn (array $d): array => [
            'id' => $d['simbolo']->id,
            'dispositivo' => $this->Descripcion($d),
            'pin' => $d['pin'] === null ? '-' : (string)$d['pin'],
            'conexion' => $this->Conexion($d),
            'tipo' => $d['simbolo']->NombreTipo(),
            'nombre' => $d['nombre'],
            'piso' => $d['piso'],
            'espacio' => $d['espacio'],
            'edificio' => $d['edificio'],
            'clave' => $this->variosEdificios
                ? "{$d['edificio']}.{$d['espacio']}.{$d['nombre']}"
                : "{$d['espacio']}.{$d['nombre']}",
            'lectura' => $d['lectura'],
            'rango' => $d['tipo'] === SENSOR && $d['valor'] === 'numero' ? $d['rango'] : null,
            'valores' => $d['valores'],
            'inicial' => $d['simbolo']->inicial?->valor
        ], $this->dispositivos);
    }


    /* ============================================================
     * 1. DISPOSITIVOS (desde la tabla de símbolos)
     * ============================================================
     */

    private function Declarar(TablaSimbolos $tabla): void
    {
        $this->dispositivos = [];
        $this->porSimbolo = [];
        $usados = [];

        foreach ($tabla->Dispositivos() as $simbolo) {
            /* Nombre en C++: nombre_espacio (con el edificio delante si hay varios). */
            $partes = $this->variosEdificios
                ? [$simbolo->edificio, $simbolo->espacio, $simbolo->nombre]
                : [$simbolo->nombre, $simbolo->espacio];

            $base = self::Identificador(implode('_', $partes));
            $id = $base;
            $n = 2;

            while (isset($usados[$id])) {
                $id = $base . '_' . $n++;
            }
            $usados[$id] = true;

            $this->porSimbolo[$simbolo->id] = count($this->dispositivos);
            $this->dispositivos[] = [
                'simbolo' => $simbolo,
                'edificio' => $simbolo->edificio,
                'piso' => $simbolo->piso,
                'espacio' => $simbolo->espacio,
                'nombre' => $simbolo->nombre,
                'tipo' => $simbolo->tipo,
                'id' => $id,
                'pin' => null,
                'valor' => null,
                'lectura' => null,
                'rango' => [0, 100],
                'valores' => null
            ];
        }
    }


    /*
     * El tipo de cada sensor (número o texto) ya lo decidió el
     * analizador semántico; el archivo de pines dice cómo leerlo.
     */
    private function TipoSensores(): void
    {
        foreach ($this->dispositivos as $i => $d) {
            if ($d['tipo'] !== SENSOR) {
                continue;
            }

            $simbolo = $d['simbolo'];
            $config = $this->Configuracion($d);
            $lectura = $config['lectura'] ?? null;

            if ($lectura !== null && !in_array($lectura, ['analogico', 'digital', 'ninguna'], true)) {
                throw new ErrorGeneracion(
                    $simbolo->linea,
                    $simbolo->columna,
                    "lectura '$lectura' no valida para '{$d['nombre']}' (use analogico, digital o ninguna)."
                );
            }

            $tipo = match ($simbolo->valor?->Nombre()) {
                'número' => 'numero',
                'texto' => 'texto',
                default => null
            };

            if ($lectura === 'analogico' || $lectura === 'digital') {
                $tipoLectura = $lectura === 'analogico' ? 'numero' : 'texto';

                if ($tipo !== null && $tipo !== $tipoLectura) {
                    throw new ErrorGeneracion(
                        $simbolo->linea,
                        $simbolo->columna,
                        "el sensor '{$d['nombre']}' se usa como $tipo, pero el archivo de pines lo lee como $lectura."
                    );
                }
                $tipo = $tipoLectura;
            }

            $tipo ??= 'numero';
            $lectura ??= $tipo === 'numero' ? 'analogico' : 'digital';

            $this->dispositivos[$i]['valor'] = $tipo;
            $this->dispositivos[$i]['lectura'] = $lectura;

            if ($tipo === 'numero') {
                $rango = $config['rango'] ?? [0, 100];

                if (!is_array($rango) || count($rango) !== 2 || !is_numeric($rango[0] ?? null) || !is_numeric($rango[1] ?? null)) {
                    throw new ErrorGeneracion($simbolo->linea, $simbolo->columna, "el rango de '{$d['nombre']}' debe ser [minimo, maximo].");
                }
                $this->dispositivos[$i]['rango'] = [$rango[0] + 0, $rango[1] + 0];
            } else {
                $this->dispositivos[$i]['valores'] = $config['valores'] ?? $this->ValoresDigitales($simbolo);
            }
        }
    }


    /*
     * Valores de un sensor digital [bajo, alto]:
     * bajo = su valor inicial (o 'ninguno'),
     * alto = la primera constante con la que se compara.
     */
    private function ValoresDigitales(Simbolo $sensor): array
    {
        $inicial = $sensor->inicial;
        $bajo = $inicial !== null && $inicial->tipo !== 'numero' ? $inicial->valor : 'ninguno';
        $alto = null;

        foreach ($sensor->constantes as $c) {
            if ($c['comparacion'] && $c['valor'] !== $bajo) {
                $alto = $c['valor'];
                break;
            }
        }

        return [$bajo, $alto ?? 'activo'];
    }


    /* ============================================================
     * 2. PINES
     * ============================================================
     */

    private function AsignarPines(): void
    {
        $ocupados = [];

        /* Primero los que indica el archivo de pines. */
        foreach ($this->dispositivos as $i => $d) {
            $config = $this->Configuracion($d);

            if (($d['tipo'] === SENSOR && $d['lectura'] === 'ninguna') || !array_key_exists('pin', $config)) {
                continue;
            }

            $pin = $config['pin'];
            $s = $d['simbolo'];

            if (!is_int($pin) || $pin < 0 || $pin > 39) {
                throw new ErrorGeneracion($s->linea, $s->columna, "el pin de '{$this->Descripcion($d)}' no es valido.");
            }

            if ($d['tipo'] !== SENSOR && in_array($pin, self::SOLO_ENTRADA, true)) {
                throw new ErrorGeneracion(
                    $s->linea,
                    $s->columna,
                    "el pin $pin del ESP32 solo es de entrada; no sirve para '{$this->Descripcion($d)}'."
                );
            }

            if (isset($ocupados[$pin])) {
                throw new ErrorGeneracion(
                    $s->linea,
                    $s->columna,
                    "el pin $pin esta asignado a '{$ocupados[$pin]}' y a '{$this->Descripcion($d)}'."
                );
            }

            $ocupados[$pin] = $this->Descripcion($d);
            $this->dispositivos[$i]['pin'] = $pin;
        }

        /* Después, los demás en orden de declaración. */
        foreach ($this->dispositivos as $i => $d) {
            if ($d['pin'] !== null || ($d['tipo'] === SENSOR && $d['lectura'] === 'ninguna')) {
                continue;
            }

            $libres = match (true) {
                $d['tipo'] !== SENSOR => self::PINES_SALIDA,
                $d['lectura'] === 'analogico' => self::PINES_ANALOGICOS,
                default => self::PINES_DIGITALES
            };

            $pin = null;

            foreach ($libres as $candidato) {
                if (!isset($ocupados[$candidato])) {
                    $pin = $candidato;
                    break;
                }
            }

            if ($pin === null) {
                throw new ErrorGeneracion(
                    $d['simbolo']->linea,
                    $d['simbolo']->columna,
                    "no quedan pines libres para '{$this->Descripcion($d)}'; indiquelos en el archivo de pines."
                );
            }

            $ocupados[$pin] = $this->Descripcion($d);
            $this->dispositivos[$i]['pin'] = $pin;
        }
    }


    /* Configuración de un dispositivo: siempre como arreglo. */
    private function Configuracion(array $d): array
    {
        $claves = [
            "{$d['edificio']}.{$d['espacio']}.{$d['nombre']}",
            "{$d['espacio']}.{$d['nombre']}",
            $d['nombre']
        ];

        foreach ($claves as $clave) {
            if (array_key_exists($clave, $this->configuracion)) {
                $valor = $this->configuracion[$clave];
                return is_array($valor) ? $valor : ['pin' => $valor];
            }
        }

        return [];
    }


    /* ============================================================
     * 3. ESCRITURA DEL PROGRAMA
     * ============================================================
     */

    private function Escribir(ProgramaIntermedio $programa, string $origen): string
    {
        $tipos = array_unique(array_map(
            fn (array $d): string => $d['tipo'] === SENSOR ? 'sensor_' . $d['valor'] : $d['simbolo']->NombreTipo(),
            $this->dispositivos
        ));
        $eventos = array_keys($programa->eventos);

        $c = [];
        $c[] = '/*';
        $c[] = " * Generado por el compilador DOMUS a partir de $origen";
        $c[] = ' * No lo edite a mano: modifique el .domus y vuelva a compilar.';
        $c[] = ' *';
        $c[] = ' * Placa: ESP32. Monitor serie a 115200 baudios.';

        if (in_array('puerta', $tipos, true)) {
            $c[] = ' * Requiere la biblioteca ESP32Servo (Arduino IDE: Herramientas > Gestionar bibliotecas).';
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
            $c[] = '#include <ESP32Servo.h>';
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


    private function Id(Operando $o): string
    {
        return $this->dispositivos[$this->porSimbolo[$o->simbolo->id]]['id'];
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
     * 4. TEXTOS
     * ============================================================
     */

    private function Descripcion(array $d): string
    {
        $tipo = $d['simbolo']->NombreTipo();
        $lugar = $this->variosEdificios ? "{$d['edificio']}.{$d['espacio']}" : $d['espacio'];

        return "$tipo {$d['nombre']} ($lugar)";
    }


    private function Conexion(array $d): string
    {
        return match ($d['tipo']) {
            LUZ, CAMARA => 'LED + resistencia 220 ohm a GND',
            VENTILADOR => 'PWM: LED (brillo = velocidad) o motor con transistor',
            PUERTA => 'servo: senal al pin, V+ a 5V, GND a GND',
            SENSOR => match ($d['lectura']) {
                'analogico' => "analogico: potenciometro entre 3V3 y GND (0..4095 -> {$d['rango'][0]}..{$d['rango'][1]})",
                'digital' => "digital: boton a 3V3 (alto = {$d['valores'][1]}, bajo = {$d['valores'][0]})",
                default => 'sin conexion (cambia solo con asignaciones)'
            }
        };
    }


    /* Convierte un nombre de DOMUS en un identificador válido de C++. */
    private static function Identificador(string $nombre): string
    {
        $nombre = strtr($nombre, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N'
        ]);
        $nombre = preg_replace('/[^A-Za-z0-9_]/', '_', $nombre);

        return ctype_digit($nombre[0] ?? '0') ? 'e' . $nombre : $nombre;
    }


    private static function Escapar(string $texto): string
    {
        return addcslashes($texto, "\"\\");
    }


    private static function Cadena(string $texto): string
    {
        return '"' . self::Escapar($texto) . '"';
    }


    /* ============================================================
     * 5. BIBLIOTECA DEL PROGRAMA GENERADO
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
void cambiarVelocidad(Ventilador& d, float valor) {
  int v = constrain((int)round(valor), 0, 5);
  d.velocidad = v;
  aplicar(d);
  avisar(d.nombre, d.espacio, "velocidad " + String(v));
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

// Sensor numerico: la lectura analogica (0..4095) se escala a [minimo, maximo].
// pin -1: sin conexion, el valor solo cambia con asignaciones.
struct SensorNumero { const char* nombre; const char* espacio; int pin; float valor; float minimo; float maximo; };
void iniciar(SensorNumero& s) { }
String describir(const SensorNumero& s) { return numeroTexto(s.valor); }
void leer(SensorNumero& s) {
  if (s.pin < 0) return;
  float v = round(s.minimo + (s.maximo - s.minimo) * analogRead(s.pin) / 4095.0);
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
// pin -1: sin conexion, el valor solo cambia con asignaciones.
struct SensorTexto { const char* nombre; const char* espacio; int pin; String valor; const char* bajo; const char* alto; };
void iniciar(SensorTexto& s) { if (s.pin >= 0) pinMode(s.pin, INPUT_PULLDOWN); }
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

        return $codigo;
    }
}
