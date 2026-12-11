<?php

/* ============================================================
 * PERFIL DE PLACA: EL HARDWARE, SEPARADO DEL PROGRAMA
 *
 * Un programa .domus no dice nada de pines ni de placas. Todo lo
 * que depende del hardware está en un perfil JSON (carpeta
 * placas/), y el generador lo consulta:
 *
 *   nombre, corto    nombre de la placa ("ESP32 DevKit", "ESP32")
 *   generador        lenguaje de salida: "arduino" (C++) o "python"
 *   voltaje          3.3 o 5 (para las instrucciones de conexión)
 *   pines            para qué sirve cada pin, en orden de preferencia:
 *                      salida     salida digital   (luz, cámara)
 *                      pwm        salida PWM       (ventilador)
 *                      servo      servomotor       (puerta)
 *                      entrada    entrada digital  (sensor de texto)
 *                      analogico  entrada analógica (sensor numérico)
 *   reservados       pines que no se pueden usar, con el motivo
 *   nombres          nombre de un pin si no es su número ("14": "A0")
 *   prefijo          antes del número al mostrarlo ("GPIO" -> GPIO17)
 *   analogico        {"maximo": 4095}  lectura del conversor interno, o
 *                    {"conversor": "MCP3008", "canales": 8}  conversor
 *                    externo: el "pin" de un sensor numérico es el canal
 *   entrada          "pulldown" (resistencia interna) o "externa"
 *   servo            biblioteca de servos (solo C++): "ESP32Servo", "Servo"
 *   descripcion      texto de ayuda para la interfaz
 *   dibujo           cómo dibuja la interfaz la placa (opcional)
 *
 * Así el mismo .domus funciona en otra placa cambiando solo el
 * perfil, y una placa nueva es un JSON más, sin tocar el compilador.
 * ============================================================
 */

class PerfilPlaca
{
    public const CARPETA = __DIR__ . '/../../placas';

    /* Capacidades de un pin y cómo se nombran en los mensajes. */
    public const CAPACIDADES = [
        'salida' => 'salida digital',
        'pwm' => 'salida PWM',
        'servo' => 'servomotor',
        'entrada' => 'entrada digital',
        'analogico' => 'entrada analogica'
    ];

    /* Lenguaje de salida => [clase, extensión del archivo]. */
    public const GENERADORES = [
        'arduino' => ['GeneradorArduino', 'ino'],
        'python' => ['GeneradorPython', 'py']
    ];

    private function __construct(
        public readonly string $id,
        public readonly array $datos
    ) {
    }


    /* ============================================================
     * CARGA
     * ============================================================
     */

    /*
     * Un perfil por su nombre ('esp32', 'raspberry', 'uno'), por la
     * ruta de un archivo .json, o ya leído como arreglo.
     */
    public static function Cargar(string|array $placa): self
    {
        if (is_array($placa)) {
            return self::Validar('personalizada', $placa);
        }

        $archivo = str_ends_with(strtolower($placa), '.json') ? $placa : self::CARPETA . "/$placa.json";

        if (!preg_match('/^[\w\-]+$/', $placa) && !str_ends_with(strtolower($placa), '.json')) {
            throw new InvalidArgumentException("placa '$placa' no valida.");
        }

        if (!is_file($archivo)) {
            throw new InvalidArgumentException(
                "placa '$placa' desconocida (use " . implode(', ', array_keys(self::Disponibles())) . ' o un archivo .json).'
            );
        }

        $datos = json_decode((string)file_get_contents($archivo), true);

        if (!is_array($datos)) {
            throw new InvalidArgumentException("el perfil $archivo no es un JSON valido: " . json_last_error_msg() . '.');
        }

        return self::Validar(pathinfo($archivo, PATHINFO_FILENAME), $datos);
    }


    /* Las placas de la carpeta placas/: id => perfil. */
    public static function Disponibles(): array
    {
        $perfiles = [];

        foreach (glob(self::CARPETA . '/*.json') ?: [] as $archivo) {
            $id = pathinfo($archivo, PATHINFO_FILENAME);
            $perfiles[$id] = self::Cargar($id);
        }

        /* Primero la placa por defecto. */
        uksort($perfiles, fn (string $a, string $b): int => [$a !== 'esp32', $a] <=> [$b !== 'esp32', $b]);

        return $perfiles;
    }


    /* Revisa que el perfil tenga todo lo necesario, con mensajes claros. */
    private static function Validar(string $id, array $d): self
    {
        $error = fn (string $texto) => throw new InvalidArgumentException("perfil de placa '$id': $texto");

        foreach (['nombre', 'generador', 'pines'] as $campo) {
            if (!isset($d[$campo])) {
                $error("falta el campo '$campo'.");
            }
        }

        if (!isset(self::GENERADORES[$d['generador']])) {
            $error("generador '{$d['generador']}' desconocido (use " . implode(' o ', array_keys(self::GENERADORES)) . ').');
        }

        if (!is_array($d['pines'])) {
            $error("'pines' debe ser un objeto: capacidad => lista de pines.");
        }

        foreach ($d['pines'] as $capacidad => $lista) {
            if (!isset(self::CAPACIDADES[$capacidad])) {
                $error("capacidad '$capacidad' desconocida (use " . implode(', ', array_keys(self::CAPACIDADES)) . ').');
            }

            if (!is_array($lista) || array_filter($lista, fn ($p): bool => !is_int($p)) !== []) {
                $error("'pines.$capacidad' debe ser una lista de numeros.");
            }
        }

        $analogico = $d['analogico'] ?? [];

        if (isset($analogico['conversor']) && !is_int($analogico['canales'] ?? null)) {
            $error("'analogico.canales' debe decir cuantos canales tiene el {$analogico['conversor']}.");
        }

        if (isset($d['entrada']) && !in_array($d['entrada'], ['pulldown', 'externa'], true)) {
            $error("'entrada' debe ser 'pulldown' o 'externa'.");
        }

        foreach (['parte', 'gnd', 'vcc'] as $campo) {
            if (isset($d['wokwi']) && !is_string($d['wokwi'][$campo] ?? null)) {
                $error("falta el campo 'wokwi.$campo'.");
            }
        }

        return new self($id, $d);
    }


    /* ============================================================
     * CONSULTAS
     * ============================================================
     */

    public function Nombre(): string
    {
        return $this->datos['nombre'];
    }

    /* Nombre corto para los mensajes ("ESP32"). */
    public function Corto(): string
    {
        return $this->datos['corto'] ?? $this->datos['nombre'];
    }

    public function Generador(): string
    {
        return $this->datos['generador'];
    }

    public function Extension(): string
    {
        return self::GENERADORES[$this->Generador()][1];
    }

    public function Voltaje(): float
    {
        return (float)($this->datos['voltaje'] ?? 3.3);
    }

    /* Cómo se llama el pin de alimentación del voltaje lógico: "3V3" o "5V". */
    public function PinVoltaje(): string
    {
        return $this->Voltaje() < 4 ? '3V3' : '5V';
    }

    /* Pines con una capacidad, en orden de preferencia. */
    public function Pines(string $capacidad): array
    {
        return $this->datos['pines'][$capacidad] ?? [];
    }

    /* Para qué sirve un pin (lista de capacidades). */
    public function Capacidades(int $pin): array
    {
        return array_keys(array_filter(
            $this->datos['pines'],
            fn (array $lista): bool => in_array($pin, $lista, true)
        ));
    }

    /* Motivo por el que un pin está reservado, o null. */
    public function Reservado(int $pin): ?string
    {
        return $this->datos['reservados'][(string)$pin] ?? null;
    }

    /* Conversor externo para los sensores numéricos ("MCP3008"), o null. */
    public function Conversor(): ?string
    {
        return $this->datos['analogico']['conversor'] ?? null;
    }

    public function Canales(): int
    {
        return $this->datos['analogico']['canales'] ?? 0;
    }

    /* Valor máximo de una lectura analógica (4095 en el ESP32, 1023 en el Uno). */
    public function MaximoAnalogico(): int
    {
        return $this->datos['analogico']['maximo'] ?? 1023;
    }

    /* ¿La placa tiene resistencia interna para las entradas digitales? */
    public function PulldownInterno(): bool
    {
        return ($this->datos['entrada'] ?? 'pulldown') === 'pulldown';
    }

    public function BibliotecaServo(): string
    {
        return $this->datos['servo'] ?? 'Servo';
    }

    /* Datos para armar el circuito en el simulador Wokwi, o null si Wokwi no tiene la placa. */
    public function Wokwi(): ?array
    {
        return $this->datos['wokwi'] ?? null;
    }

    /* Cómo se muestra un pin: "A0", "GPIO17", "34". */
    public function TextoPin(int $pin): string
    {
        return $this->datos['nombres'][(string)$pin] ?? ($this->datos['prefijo'] ?? '') . $pin;
    }


    /* Datos para la interfaz (lista de placas y dibujo). */
    public function ComoArreglo(): array
    {
        /* Pines por capacidad, ordenados; las capacidades con los mismos pines van juntas. */
        $grupos = [];

        foreach (self::CAPACIDADES as $capacidad => $texto) {
            $pines = $this->Pines($capacidad);

            if ($pines === [] || ($capacidad === 'analogico' && $this->Conversor() !== null)) {
                continue;
            }

            sort($pines);
            $clave = implode(',', $pines);
            $grupos[$clave]['nombres'][] = $texto;
            $grupos[$clave]['pines'] = $pines;
        }

        $leyenda = [];

        foreach ($grupos as $g) {
            $ultimo = array_pop($g['nombres']);
            $nombres = $g['nombres'] === [] ? $ultimo : implode(', ', $g['nombres']) . " y $ultimo";
            $leyenda[] = ucfirst($nombres) . ': ' . implode(', ', array_map(fn (int $p): string => $this->TextoPin($p), $g['pines']));
        }

        if ($this->Conversor() !== null) {
            $leyenda[] = 'Sensores numericos: canal 0–' . ($this->Canales() - 1) . " del {$this->Conversor()}";
        }

        $reservados = [];

        foreach ($this->datos['reservados'] ?? [] as $pin => $motivo) {
            $reservados[] = $this->TextoPin((int)$pin);
        }

        if (!empty($reservados)) {
            $leyenda[] = 'Reservados: ' . implode(', ', $reservados);
        }

        return [
            'id' => $this->id,
            'nombre' => $this->Nombre(),
            'corto' => $this->Corto(),
            'generador' => $this->Generador(),
            'extension' => $this->Extension(),
            'voltaje' => $this->Voltaje(),
            'descripcion' => $this->datos['descripcion'] ?? '',
            'leyenda' => implode(' · ', $leyenda),
            'dibujo' => $this->datos['dibujo'] ?? null
        ];
    }
}
