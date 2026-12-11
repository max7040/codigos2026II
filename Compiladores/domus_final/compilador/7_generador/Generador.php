<?php

/* ============================================================
 * GENERADOR DE CODIGO FINAL: LA PARTE COMUN A TODAS LAS PLACAS
 *
 * Las fases 1 a 6 no saben nada de placas: hablan de luces,
 * sensores y espacios. Solo esta fase depende del destino, y
 * lo hace en dos partes separadas:
 *
 *   EL HARDWARE   un perfil de placa (placas/*.json, PerfilPlaca):
 *                 qué pines hay, para qué sirve cada uno, voltaje...
 *                 Esta clase lo usa para asignar y validar los pines.
 *
 *   EL LENGUAJE   una subclase por lenguaje de salida:
 *                   GeneradorArduino   C++ (.ino)     ESP32, Arduino Uno...
 *                   GeneradorPython    Python (.py)   Raspberry Pi
 *
 * Las dos reciben el MISMO código intermedio. Una placa nueva con
 * un lenguaje que ya existe es solo un JSON más en placas/.
 * Un lenguaje nuevo es otra subclase y una línea en
 * PerfilPlaca::GENERADORES.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/../5_intermedio/CodigoIntermedio.php';
require_once __DIR__ . '/PerfilPlaca.php';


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


abstract class Generador
{
    /* Qué necesita del pin cada tipo de dispositivo. */
    private const NECESITA = [
        LUZ => 'salida',
        CAMARA => 'salida',
        VENTILADOR => 'pwm',
        PUERTA => 'servo'
    ];

    protected array $configuracion;

    protected PerfilPlaca $perfil;

    /*
     * Un elemento por dispositivo (en orden de declaración):
     * simbolo, edificio, piso, espacio, nombre, tipo, id (nombre en el
     * programa generado), pin, y para los sensores: valor ('numero' o
     * 'texto'), lectura, rango, valores.
     */
    protected array $dispositivos = [];

    /* id del símbolo => índice en $dispositivos */
    protected array $porSimbolo = [];

    protected bool $variosEdificios = false;


    /**
     * $configuracion: contenido del archivo de pines, por ejemplo
     *   { "principal": 2,
     *     "temperatura": {"pin": 34, "lectura": "analogico", "rango": [0, 50]},
     *     "movimiento":  {"pin": 13, "lectura": "digital", "valores": ["ninguno", "detectado"]} }
     * La clave puede ser "nombre", "espacio.nombre" o "edificio.espacio.nombre".
     *
     * $perfil: la placa (por defecto, el ESP32).
     */
    public function __construct(array $configuracion = [], ?PerfilPlaca $perfil = null)
    {
        $this->configuracion = $configuracion;
        $this->perfil = $perfil ?? PerfilPlaca::Cargar('esp32');
    }


    /*
     * El generador de una placa: su nombre ('esp32', 'raspberry', 'uno'),
     * un archivo .json o el perfil como arreglo. El perfil dice qué
     * lenguaje genera.
     */
    public static function Crear(string|array|PerfilPlaca $placa, array $configuracion = []): self
    {
        $perfil = $placa instanceof PerfilPlaca ? $placa : PerfilPlaca::Cargar($placa);
        $clase = PerfilPlaca::GENERADORES[$perfil->Generador()][0];
        require_once __DIR__ . "/$clase.php";

        return new $clase($configuracion, $perfil);
    }


    public function getPerfil(): PerfilPlaca
    {
        return $this->perfil;
    }


    /* Extensión del archivo generado ('ino', 'py'). */
    public function Extension(): string
    {
        return $this->perfil->Extension();
    }


    public function Generar(ProgramaIntermedio $programa, TablaSimbolos $tabla, string $origen = 'programa.domus'): string
    {
        $this->variosEdificios = $tabla->variosEdificios;
        $this->Declarar($tabla);
        $this->TipoSensores();
        $this->AsignarPines();

        return $this->Escribir($programa, $origen);
    }


    /* ============================================================
     * LO QUE CADA LENGUAJE DEFINE
     * ============================================================
     */

    /* El programa completo en el lenguaje de salida. */
    abstract protected function Escribir(ProgramaIntermedio $programa, string $origen): string;


    /* ============================================================
     * EL HARDWARE (desde el perfil de la placa)
     * ============================================================
     */

    /* Capacidad de pin que necesita un dispositivo. */
    private function Necesita(array $d): string
    {
        if ($d['tipo'] !== SENSOR) {
            return self::NECESITA[$d['tipo']];
        }

        return $d['lectura'] === 'analogico' ? 'analogico' : 'entrada';
    }


    /* ¿Es un sensor numérico que se lee por un conversor externo (MCP3008)? */
    protected function PorConversor(array $d): bool
    {
        return $d['tipo'] === SENSOR && $d['lectura'] === 'analogico' && $this->perfil->Conversor() !== null;
    }


    /* Pines que se asignan solos a un dispositivo, en orden de preferencia. */
    private function PinesLibres(array $d): array
    {
        return $this->PorConversor($d)
            ? range(0, $this->perfil->Canales() - 1)
            : $this->perfil->Pines($this->Necesita($d));
    }


    /* null si el pin sirve para el dispositivo; si no, el motivo. */
    private function PinInvalido(array $d, int $pin): ?string
    {
        $placa = $this->perfil->Corto();
        $dispositivo = $this->Descripcion($d);

        if ($this->PorConversor($d)) {
            $ultimo = $this->perfil->Canales() - 1;

            return $pin >= 0 && $pin <= $ultimo
                ? null
                : "'$dispositivo' se lee con el {$this->perfil->Conversor()}: su pin es un canal de 0 a $ultimo.";
        }

        $motivo = $this->perfil->Reservado($pin);

        if ($motivo !== null) {
            return "el pin {$this->perfil->TextoPin($pin)} de la placa $placa esta reservado ($motivo); no sirve para '$dispositivo'.";
        }

        $necesita = $this->Necesita($d);
        $sirve = $this->perfil->Capacidades($pin);

        if (in_array($necesita, $sirve, true)) {
            return null;
        }

        if ($sirve === []) {
            return "el pin $pin no existe en la placa $placa (o no se puede usar).";
        }

        $usos = implode(', ', array_map(fn (string $c): string => PerfilPlaca::CAPACIDADES[$c], $sirve));

        return "el pin {$this->perfil->TextoPin($pin)} de la placa $placa no sirve como "
            . PerfilPlaca::CAPACIDADES[$necesita] . " para '$dispositivo' (sirve como: $usos).";
    }


    /*
     * Dos dispositivos chocan si tienen la misma clave de pin.
     * (Los canales de un conversor externo no chocan con los
     * pines del mismo número.)
     */
    private function ClavePin(array $d, int $pin): string
    {
        return $this->PorConversor($d) ? "canal $pin" : "pin $pin";
    }


    /* Nombre del pin para mostrarlo ('34', 'A0', 'GPIO17', 'CH0'). */
    private function TextoPin(array $d): string
    {
        return $this->PorConversor($d) ? "CH{$d['pin']}" : $this->perfil->TextoPin($d['pin']);
    }


    /* Cómo se conecta un dispositivo (texto para la tabla de conexiones). */
    protected function Conexion(array $d): string
    {
        $v = $this->perfil->PinVoltaje();

        return match ($d['tipo']) {
            LUZ, CAMARA => 'LED + resistencia 220 ohm a GND',
            VENTILADOR => 'PWM: LED (brillo = velocidad) o motor con transistor',
            PUERTA => 'servo: senal al pin, V+ a 5V, GND a GND',
            SENSOR => match (true) {
                $this->PorConversor($d) => "{$this->perfil->Conversor()}: potenciometro entre $v y GND (0..1 -> {$d['rango'][0]}..{$d['rango'][1]})",
                $d['lectura'] === 'analogico' => "analogico: potenciometro entre $v y GND (0..{$this->perfil->MaximoAnalogico()} -> {$d['rango'][0]}..{$d['rango'][1]})",
                $d['lectura'] === 'digital' => "digital: boton a $v"
                    . ($this->perfil->PulldownInterno() ? '' : ' + resistencia 10k a GND')
                    . " (alto = {$d['valores'][1]}, bajo = {$d['valores'][0]})",
                default => 'sin conexion (cambia solo con asignaciones)'
            }
        };
    }


    /* Tabla de conexiones (consola, interfaz y simulador). */
    public function getConexiones(): array
    {
        return array_map(fn (array $d): array => [
            'id' => $d['simbolo']->id,
            'dispositivo' => $this->Descripcion($d),
            'pin' => $d['pin'] === null ? '-' : $this->TextoPin($d),
            'gpio' => $d['pin'] === null || $this->PorConversor($d) ? null : $d['pin'],   // número del pin en la placa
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
            /* Nombre en el programa: nombre_espacio (con el edificio delante si hay varios). */
            $partes = $this->variosEdificios
                ? [$simbolo->edificio, $simbolo->espacio, $simbolo->nombre]
                : [$simbolo->nombre, $simbolo->espacio];

            $base = static::Identificador(implode('_', $partes));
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

            if (!is_int($pin)) {
                throw new ErrorGeneracion($s->linea, $s->columna, "el pin de '{$this->Descripcion($d)}' no es valido.");
            }

            $motivo = $this->PinInvalido($d, $pin);

            if ($motivo !== null) {
                throw new ErrorGeneracion($s->linea, $s->columna, $motivo);
            }

            $clave = $this->ClavePin($d, $pin);

            if (isset($ocupados[$clave])) {
                throw new ErrorGeneracion(
                    $s->linea,
                    $s->columna,
                    "el pin $pin esta asignado a '{$ocupados[$clave]}' y a '{$this->Descripcion($d)}'."
                );
            }

            $ocupados[$clave] = $this->Descripcion($d);
            $this->dispositivos[$i]['pin'] = $pin;
        }

        /* Después, los demás en orden de declaración. */
        foreach ($this->dispositivos as $i => $d) {
            if ($d['pin'] !== null || ($d['tipo'] === SENSOR && $d['lectura'] === 'ninguna')) {
                continue;
            }

            $pin = null;

            foreach ($this->PinesLibres($d) as $candidato) {
                if (!isset($ocupados[$this->ClavePin($d, $candidato)])) {
                    $pin = $candidato;
                    break;
                }
            }

            if ($pin === null) {
                throw new ErrorGeneracion(
                    $d['simbolo']->linea,
                    $d['simbolo']->columna,
                    "no quedan pines libres para '{$this->Descripcion($d)}' en la placa {$this->perfil->Corto()}; indiquelos en el archivo de pines."
                );
            }

            $ocupados[$this->ClavePin($d, $pin)] = $this->Descripcion($d);
            $this->dispositivos[$i]['pin'] = $pin;
        }
    }


    /* Configuración de un dispositivo: siempre como arreglo. */
    protected function Configuracion(array $d): array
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
     * 3. AYUDAS PARA ESCRIBIR
     * ============================================================
     */

    protected function Id(Operando $o): string
    {
        return $this->dispositivos[$this->porSimbolo[$o->simbolo->id]]['id'];
    }


    protected function Descripcion(array $d): string
    {
        $tipo = $d['simbolo']->NombreTipo();
        $lugar = $this->variosEdificios ? "{$d['edificio']}.{$d['espacio']}" : $d['espacio'];

        return "$tipo {$d['nombre']} ($lugar)";
    }


    /* Tipos que usa el programa: 'luz', 'puerta', 'sensor_numero'... */
    protected function TiposUsados(): array
    {
        return array_values(array_unique(array_map(
            fn (array $d): string => $d['tipo'] === SENSOR ? 'sensor_' . $d['valor'] : $d['simbolo']->NombreTipo(),
            $this->dispositivos
        )));
    }


    /* Convierte un nombre de DOMUS en un identificador válido (C++ y Python). */
    protected static function Identificador(string $nombre): string
    {
        $nombre = strtr($nombre, [
            'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
            'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N'
        ]);
        $nombre = preg_replace('/[^A-Za-z0-9_]/', '_', $nombre);

        return ctype_digit($nombre[0] ?? '0') ? 'e' . $nombre : $nombre;
    }


    protected static function Escapar(string $texto): string
    {
        return addcslashes($texto, "\"\\");
    }


    protected static function Cadena(string $texto): string
    {
        return '"' . self::Escapar($texto) . '"';
    }
}
