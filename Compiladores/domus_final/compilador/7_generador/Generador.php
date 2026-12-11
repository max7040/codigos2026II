<?php

/* ============================================================
 * GENERADOR DE CODIGO FINAL: LA PARTE COMUN A TODAS LAS PLACAS
 *
 * Las fases 1 a 6 no saben nada de placas: hablan de luces,
 * sensores y espacios. Solo esta fase depende del destino.
 * Por eso hay una clase base con lo que comparten todos los
 * destinos y una subclase por destino:
 *
 *   Generador              dispositivos, tipo de cada sensor,
 *   (esta clase)           asignación de pines, tabla de conexiones
 *     ├── GeneradorArduino   ESP32       -> C++ (.ino)
 *     └── GeneradorPython    Raspberry Pi -> Python (.py, gpiozero)
 *
 * Cada subclase indica qué pines tiene su placa y escribe el
 * programa en su lenguaje a partir del MISMO código intermedio.
 * Para agregar otra placa basta otra subclase y una línea en
 * Generador::Crear().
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


abstract class Generador
{
    /* Destinos disponibles: nombre => [clase, descripción]. */
    public const DESTINOS = [
        'esp32' => ['GeneradorArduino', 'ESP32 (Arduino, C++)'],
        'raspberry' => ['GeneradorPython', 'Raspberry Pi (Python, gpiozero)']
    ];

    protected array $configuracion;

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
     */
    public function __construct(array $configuracion = [])
    {
        $this->configuracion = $configuracion;
    }


    /* El generador de un destino ('esp32', 'raspberry'). */
    public static function Crear(string $destino, array $configuracion = []): self
    {
        if (!isset(self::DESTINOS[$destino])) {
            throw new InvalidArgumentException(
                "destino '$destino' desconocido (use " . implode(' o ', array_keys(self::DESTINOS)) . ')'
            );
        }

        $clase = self::DESTINOS[$destino][0];
        require_once __DIR__ . "/$clase.php";

        return new $clase($configuracion);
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
     * LO QUE CADA DESTINO DEFINE
     * ============================================================
     */

    /* Extensión del archivo generado ('ino', 'py'). */
    abstract public function Extension(): string;

    /* Nombre de la placa, para los mensajes ('ESP32'). */
    abstract public function Placa(): string;

    /* El programa completo en el lenguaje del destino. */
    abstract protected function Escribir(ProgramaIntermedio $programa, string $origen): string;

    /* Cómo se conecta un dispositivo (texto para la tabla de conexiones). */
    abstract protected function Conexion(array $d): string;

    /* Pines que se asignan solos a un dispositivo, en orden de preferencia. */
    abstract protected function PinesLibres(array $d): array;

    /* null si el pin sirve para el dispositivo; si no, el motivo. */
    abstract protected function PinInvalido(array $d, int $pin): ?string;

    /* Nombre del pin para mostrarlo ('34', 'GPIO17', 'CH0'). */
    protected function TextoPin(array $d): string
    {
        return (string)$d['pin'];
    }

    /*
     * Dos dispositivos chocan si tienen la misma clave de pin.
     * (En la Raspberry Pi los canales del conversor analógico no
     * chocan con los GPIO del mismo número.)
     */
    protected function ClavePin(array $d, int $pin): string
    {
        return (string)$pin;
    }


    /* Tabla de conexiones (consola, interfaz y simulador). */
    public function getConexiones(): array
    {
        return array_map(fn (array $d): array => [
            'id' => $d['simbolo']->id,
            'dispositivo' => $this->Descripcion($d),
            'pin' => $d['pin'] === null ? '-' : $this->TextoPin($d),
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
                    "no quedan pines libres para '{$this->Descripcion($d)}' en la {$this->Placa()}; indiquelos en el archivo de pines."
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
