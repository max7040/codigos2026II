<?php

/* ============================================================
 * CODIGO INTERMEDIO DE DOMUS (código de tres direcciones)
 *
 * Representación del programa que está entre el AST y el código
 * final. Cada instrucción hace UNA cosa y tiene a lo sumo tres
 * operandos (resultado, a, b):
 *
 *   t1 = leer temperatura[A101]        lee el valor de un sensor
 *   t2 = t1 > 30                       compara (> < >= <= == !=)
 *   t3 = t2 y t1                       conector lógico (y / o)
 *   si_falso t2 ir L1                  salto condicional
 *   ir L2                              salto
 *   L1:                                etiqueta
 *   encender principal[A101]           acción sobre un dispositivo
 *   velocidad ventilador1[A101] = 4    cambia la velocidad
 *   temperatura[A101] = 30             asigna un valor a un sensor
 *   activar_evento 1                   registra un 'cuando'
 *   retornar t2                        fin de una condición de evento
 *
 * El programa se divide en procedimientos:
 *   controlar_<edificio>   el bloque controlar
 *   condicion_cuandoN      la condición del evento N (retorna verdadero/falso)
 *   cuerpo_cuandoN         lo que hace el evento N al dispararse
 *
 * De esta misma representación salen el .ino (GeneradorArduino)
 * y la simulación de la interfaz (una máquina virtual que la
 * ejecuta); el optimizador la mejora antes.
 * ============================================================
 */

require_once __DIR__ . '/../4_semantico/TablaSimbolos.php';


final class Operando
{
    /**
     * $clase  temporal, numero, texto, booleano, sensor o dispositivo
     * $tipo   tipo de dato: 'número', 'texto' o 'booleano'
     */
    private function __construct(
        public readonly string $clase,
        public readonly string|int|bool $valor,
        public readonly string $tipo,
        public readonly ?Simbolo $simbolo = null
    ) {
    }

    public static function Temporal(int $numero, string $tipo): self
    {
        return new self('temporal', $numero, $tipo);
    }

    public static function Numero(string $valor): self
    {
        return new self('numero', $valor, 'número');
    }

    public static function Cadena(string $valor): self
    {
        return new self('texto', $valor, 'texto');
    }

    public static function Booleano(bool $valor): self
    {
        return new self('booleano', $valor, 'booleano');
    }

    public static function Sensor(Simbolo $simbolo): self
    {
        return new self('sensor', $simbolo->id, $simbolo->TipoDato(), $simbolo);
    }

    public static function Dispositivo(Simbolo $simbolo): self
    {
        return new self('dispositivo', $simbolo->id, $simbolo->NombreTipo(), $simbolo);
    }

    public function EsTemporal(): bool
    {
        return $this->clase === 'temporal';
    }

    public function EsConstante(): bool
    {
        return in_array($this->clase, ['numero', 'texto', 'booleano'], true);
    }

    public function Igual(self $otro): bool
    {
        return $this->clase === $otro->clase && $this->valor === $otro->valor;
    }

    public function Texto(bool $conEdificio = false): string
    {
        return match ($this->clase) {
            'temporal' => "t{$this->valor}",
            'texto' => '"' . $this->valor . '"',
            'booleano' => $this->valor ? 'verdadero' : 'falso',
            'sensor', 'dispositivo' => $this->simbolo->Texto($conEdificio),
            default => (string)$this->valor
        };
    }

    public function ComoArreglo(): array
    {
        return ['clase' => $this->clase, 'valor' => $this->valor, 'tipo' => $this->tipo];
    }
}


final class Instruccion
{
    /**
     * $op     leer, comparar, y, o, si_falso, ir, etiqueta, accion,
     *         velocidad, asignar, evento, retornar
     * $extra  el operador (comparar), la acción (accion) o la etiqueta (saltos)
     */
    public function __construct(
        public string $op,
        public ?Operando $r = null,
        public ?Operando $a = null,
        public ?Operando $b = null,
        public string $extra = '',
        public int $linea = 0
    ) {
    }

    public function Texto(bool $conEdificio = false): string
    {
        $r = $this->r?->Texto($conEdificio);
        $a = $this->a?->Texto($conEdificio);
        $b = $this->b?->Texto($conEdificio);

        return match ($this->op) {
            'leer' => "$r = leer $a",
            'comparar' => "$r = $a {$this->extra} $b",
            'y', 'o' => "$r = $a {$this->op} $b",
            'si_falso' => "si_falso $a ir {$this->extra}",
            'ir' => "ir {$this->extra}",
            'etiqueta' => "{$this->extra}:",
            'accion' => "{$this->extra} $a",
            'velocidad' => "velocidad $a = $b",
            'asignar' => "$a = $b",
            'evento' => "activar_evento {$this->extra}",
            'retornar' => "retornar $a"
        };
    }

    /* Temporales que la instrucción lee (no el que escribe). */
    public function Usos(): array
    {
        return array_values(array_filter([$this->a, $this->b], fn (?Operando $o): bool => $o !== null && $o->EsTemporal()));
    }

    /* Instrucciones sin efectos: si su resultado no se usa, se pueden quitar. */
    public function EsPura(): bool
    {
        return in_array($this->op, ['leer', 'comparar', 'y', 'o'], true);
    }

    public function ComoArreglo(bool $conEdificio = false): array
    {
        return [
            'op' => $this->op,
            'r' => $this->r?->ComoArreglo(),
            'a' => $this->a?->ComoArreglo(),
            'b' => $this->b?->ComoArreglo(),
            'extra' => $this->extra,
            'linea' => $this->linea,
            'texto' => $this->Texto($conEdificio)
        ];
    }
}


final class Procedimiento
{
    /** @var Instruccion[] */
    public array $instrucciones = [];

    /**
     * $tipo   'controlar', 'condicion' o 'cuerpo'
     * $evento número del 'cuando' (solo condicion y cuerpo)
     */
    public function __construct(
        public string $nombre,
        public string $tipo,
        public string $edificio,
        public ?int $evento = null,
        public int $linea = 0
    ) {
    }
}


final class ProgramaIntermedio
{
    /** @var Procedimiento[] */
    public array $procedimientos = [];

    /* Número de evento => ['linea' => ..., 'edificio' => ...] */
    public array $eventos = [];

    public function __construct(public bool $variosEdificios = false)
    {
    }

    public function Cantidad(): int
    {
        return array_sum(array_map(
            fn (Procedimiento $p): int => count(array_filter($p->instrucciones, fn (Instruccion $i): bool => $i->op !== 'etiqueta')),
            $this->procedimientos
        ));
    }

    public function Texto(): string
    {
        $lineas = [];

        foreach ($this->procedimientos as $p) {
            $lineas[] = "{$p->nombre}:";

            foreach ($p->instrucciones as $i) {
                $lineas[] = $i->op === 'etiqueta'
                    ? '  ' . $i->Texto($this->variosEdificios)
                    : sprintf('      %-38s ; linea %d', $i->Texto($this->variosEdificios), $i->linea);
            }

            if ($p->instrucciones === []) {
                $lineas[] = '      (vacio)';
            }

            $lineas[] = '';
        }

        return implode("\n", $lineas);
    }

    public function ComoArreglo(): array
    {
        return [
            'cantidad' => $this->Cantidad(),
            'texto' => $this->Texto(),
            'eventos' => $this->eventos,
            'procedimientos' => array_map(fn (Procedimiento $p): array => [
                'nombre' => $p->nombre,
                'tipo' => $p->tipo,
                'edificio' => $p->edificio,
                'evento' => $p->evento,
                'linea' => $p->linea,
                'instrucciones' => array_map(
                    fn (Instruccion $i): array => $i->ComoArreglo($this->variosEdificios),
                    $p->instrucciones
                )
            ], $this->procedimientos)
        ];
    }

    /* Copia independiente (el optimizador trabaja sobre la copia). */
    public function Copia(): self
    {
        $copia = new self($this->variosEdificios);
        $copia->eventos = $this->eventos;

        foreach ($this->procedimientos as $p) {
            $nuevo = new Procedimiento($p->nombre, $p->tipo, $p->edificio, $p->evento, $p->linea);
            $nuevo->instrucciones = array_map(fn (Instruccion $i): Instruccion => clone $i, $p->instrucciones);
            $copia->procedimientos[] = $nuevo;
        }

        return $copia;
    }
}
