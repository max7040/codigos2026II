<?php

/* ============================================================
 * TABLA DE SIMBOLOS
 *
 * Guarda cada nombre declarado en el programa (edificios,
 * pisos, espacios y dispositivos) con su tipo, su ámbito y la
 * línea donde se declaró. La llena el analizador semántico y
 * la consultan las fases siguientes (código intermedio y
 * generador): ninguna vuelve a buscar los nombres por su cuenta.
 *
 * Ámbitos:
 *
 *   edificio            cada edificio tiene sus propios nombres
 *   └── piso            se identifica por su número o nombre
 *       └── espacio     su nombre es único dentro del piso
 *           └── dispositivos y sensores (nombre único en el espacio)
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';


/*
 * Tipo del valor de un sensor: 'número', 'texto' o todavía
 * desconocido (null). Dos sensores sin tipo pueden quedar
 * vinculados (t = u;  si t == u): cuando uno recibe un tipo,
 * el otro recibe el mismo. Se implementa con conjuntos
 * disjuntos (union-find).
 */
final class TipoValor
{
    private ?self $padre = null;

    public function __construct(private ?string $nombre = null)
    {
    }

    private function Raiz(): self
    {
        $actual = $this;

        while ($actual->padre !== null) {
            $actual = $actual->padre;
        }

        if ($actual !== $this) {
            $this->padre = $actual;
        }

        return $actual;
    }

    public function Nombre(): ?string
    {
        return $this->Raiz()->nombre;
    }

    /* Da un tipo a un valor que aún no lo tiene. */
    public function Fijar(string $tipo): void
    {
        $raiz = $this->Raiz();
        $raiz->nombre ??= $tipo;
    }

    /*
     * Une dos valores que deben tener el mismo tipo.
     * $requerido obliga un tipo concreto (por ejemplo, '>' exige números).
     */
    public function Compatibilizar(self $otro, ?string $requerido, string $uso): void
    {
        $a = $this->Raiz();
        $b = $otro->Raiz();
        $tipo = $requerido ?? $a->nombre ?? $b->nombre;

        if (($a->nombre !== null && $a->nombre !== $tipo) || ($b->nombre !== null && $b->nombre !== $tipo)) {
            throw new DomainException("Tipo incompatible en $uso. Se requiere $tipo");
        }

        $a->nombre = $tipo;

        if ($a !== $b) {
            $b->padre = $a;
        }
    }
}


final class Simbolo
{
    public int $id = 0;

    /* Veces que el programa usa el dispositivo (acciones, condiciones, asignaciones). */
    public int $usos = 0;

    /*
     * Solo sensores: constantes con las que se compara o que se
     * le asignan. [['valor' => 'detectado', 'comparacion' => true], ...]
     */
    public array $constantes = [];

    /**
     * $categoria  'edificio', 'piso', 'espacio' o 'dispositivo'
     * $tipo       solo dispositivos: LUZ, VENTILADOR, CAMARA, PUERTA o SENSOR
     * $valor      solo sensores: tipo de su valor
     * $inicial    solo sensores: valor inicial (sensor t = 22;)
     */
    public function __construct(
        public string $categoria,
        public string $nombre,
        public int $ambito,
        public string $edificio,
        public ?string $piso = null,
        public ?string $espacio = null,
        public ?int $tipo = null,
        public ?TipoValor $valor = null,
        public ?NodoLiteral $inicial = null,
        public int $linea = 0,
        public int $columna = 0
    ) {
    }

    public function NombreTipo(): string
    {
        return match ($this->tipo) {
            LUZ => 'luz',
            VENTILADOR => 'ventilador',
            CAMARA => 'camara',
            PUERTA => 'puerta',
            SENSOR => 'sensor',
            default => $this->categoria
        };
    }

    public function EsSensor(): bool
    {
        return $this->tipo === SENSOR;
    }

    /* Tipo del valor de un sensor; los que nunca recibieron uno valen como número. */
    public function TipoDato(): string
    {
        return $this->valor?->Nombre() ?? 'número';
    }

    /* Nombre corto para el código intermedio: principal[A101] */
    public function Texto(bool $conEdificio = false): string
    {
        if ($this->categoria !== 'dispositivo') {
            return $this->nombre;
        }

        $lugar = $conEdificio ? "{$this->edificio}/{$this->espacio}" : $this->espacio;

        return "{$this->nombre}[$lugar]";
    }
}


class TablaSimbolos
{
    /** @var Simbolo[] */
    private array $simbolos = [];

    /*
     * Un ámbito por edificio (por orden de aparición, así dos
     * edificios con el mismo nombre no se mezclan):
     *   ['pisos' => [piso => [espacio => [nombre => Simbolo]]], 'etiquetas' => [texto => true]]
     */
    private array $ambitos = [];

    public function __construct(public bool $variosEdificios = false)
    {
    }


    public function Agregar(Simbolo $simbolo): Simbolo
    {
        $simbolo->id = count($this->simbolos) + 1;
        $this->simbolos[] = $simbolo;

        return $simbolo;
    }


    /* ---------------- ámbitos ---------------- */

    public function AbrirEdificio(int $ambito): void
    {
        /* 'detectado' y 'ninguno' son estados que cualquier sensor puede usar. */
        $this->ambitos[$ambito] = ['pisos' => [], 'etiquetas' => ['detectado' => true, 'ninguno' => true]];
    }

    public function ExistePiso(int $ambito, string $piso): bool
    {
        return isset($this->ambitos[$ambito]['pisos'][$piso]);
    }

    public function AgregarPiso(int $ambito, string $piso): void
    {
        $this->ambitos[$ambito]['pisos'][$piso] = [];
    }

    public function ExisteEspacio(int $ambito, string $piso, string $espacio): bool
    {
        return isset($this->ambitos[$ambito]['pisos'][$piso][$espacio]);
    }

    public function AgregarEspacio(int $ambito, string $piso, string $espacio): void
    {
        $this->ambitos[$ambito]['pisos'][$piso][$espacio] = [];
    }

    public function BuscarEnEspacio(int $ambito, string $piso, string $espacio, string $nombre): ?Simbolo
    {
        return $this->ambitos[$ambito]['pisos'][$piso][$espacio][$nombre] ?? null;
    }

    public function AgregarDispositivo(Simbolo $simbolo): Simbolo
    {
        $this->Agregar($simbolo);
        $this->ambitos[$simbolo->ambito]['pisos'][$simbolo->piso][$simbolo->espacio][$simbolo->nombre] = $simbolo;

        return $simbolo;
    }

    public function AgregarEtiqueta(int $ambito, string $texto): void
    {
        $this->ambitos[$ambito]['etiquetas'][$texto] = true;
    }

    public function EsEtiqueta(int $ambito, string $texto): bool
    {
        return isset($this->ambitos[$ambito]['etiquetas'][$texto]);
    }


    /*
     * Dispositivos que puede designar una ubicación:
     *   null       todo el edificio
     *   'A101'     un espacio (debe existir en un solo piso)
     *   'piso2'    un piso entero (solo para colectivos)
     *
     * @return Simbolo[]
     */
    public function Candidatos(int $ambito, ?string $lugar, bool $permitirPiso): array
    {
        $pisos = $this->ambitos[$ambito]['pisos'] ?? [];
        $grupos = [];

        foreach ($pisos as $espacios) {
            if ($lugar === null) {
                array_push($grupos, ...array_values($espacios));
            } elseif (array_key_exists($lugar, $espacios)) {
                $grupos[] = $espacios[$lugar];
            }
        }

        if ($lugar !== null && $permitirPiso && str_starts_with($lugar, 'piso')) {
            $piso = substr($lugar, 4);

            if (array_key_exists($piso, $pisos)) {
                if ($grupos) {
                    throw new DomainException("Ubicación '$lugar' ambigua entre piso y espacio");
                }
                return self::Aplanar(array_values($pisos[$piso]));
            }
        }

        if ($lugar !== null && !$grupos) {
            throw new DomainException("Ubicación '$lugar' no declarada");
        }

        if ($lugar !== null && count($grupos) > 1) {
            throw new DomainException("Espacio '$lugar' ambiguo entre pisos");
        }

        return self::Aplanar($grupos);
    }


    /** @param Simbolo[] $fichas */
    public static function Buscar(string $nombre, array $fichas): ?Simbolo
    {
        $resultado = null;

        foreach ($fichas as $ficha) {
            if ($ficha->nombre === $nombre) {
                if ($resultado !== null) {
                    throw new DomainException("Referencia '$nombre' ambigua en el edificio");
                }
                $resultado = $ficha;
            }
        }

        return $resultado;
    }


    private static function Aplanar(array $grupos): array
    {
        $fichas = [];

        foreach ($grupos as $grupo) {
            array_push($fichas, ...array_values($grupo));
        }

        return $fichas;
    }


    /* ---------------- consulta ---------------- */

    /** @return Simbolo[] */
    public function Todos(): array
    {
        return $this->simbolos;
    }

    /** @return Simbolo[] dispositivos y sensores, en orden de declaración */
    public function Dispositivos(): array
    {
        return array_values(array_filter($this->simbolos, fn (Simbolo $s): bool => $s->categoria === 'dispositivo'));
    }

    public function Simbolo(int $id): ?Simbolo
    {
        return $this->simbolos[$id - 1] ?? null;
    }


    /* Filas para mostrar la tabla (consola e interfaz). */
    public function ComoArreglo(): array
    {
        return array_map(fn (Simbolo $s): array => [
            'id' => $s->id,
            'categoria' => $s->categoria,
            'nombre' => $s->nombre,
            'tipo' => $s->NombreTipo(),
            'edificio' => $s->edificio,
            'piso' => $s->piso,
            'espacio' => $s->espacio,
            'valor' => $s->EsSensor() ? ($s->valor?->Nombre() ?? 'sin tipo') : null,
            'inicial' => $s->inicial?->valor,
            'usos' => $s->categoria === 'dispositivo' ? $s->usos : null,
            'linea' => $s->linea,
            'columna' => $s->columna
        ], $this->simbolos);
    }
}
