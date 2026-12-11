<?php

/* ============================================================
 * ARBOL DE SINTAXIS ABSTRACTA (AST) DE DOMUS
 *
 * Cada clase representa una construcción del lenguaje.
 * El árbol se construye con ConstructorAST a partir de los
 * tokens, después de que el AnalizadorSintactico aceptó el
 * programa. Vive en memoria (objetos PHP): las fases
 * siguientes (semántico, generador de código) lo recorren
 * en lugar de volver a leer los tokens.
 *
 * Ejemplo:
 *
 *   si temperatura > 30 { encender v1 en sala; }
 *
 *   Si
 *   ├── condicion: Comparacion >
 *   │   ├── izquierda: Nombre temperatura
 *   │   └── derecha: Literal numero 30
 *   └── entonces: Bloque
 *       └── Accion encender
 *           ├── objetivo: Nombre v1
 *           └── espacio: Nombre sala
 *
 * Todos los nodos guardan la línea y columna donde empiezan,
 * para que las fases siguientes puedan reportar errores.
 *
 * El analizador semántico DECORA el árbol: enlaza cada nombre
 * con su símbolo de la tabla de símbolos.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';


abstract class Nodo
{
    public int $linea;
    public int $columna;

    public function __construct(int $linea, int $columna)
    {
        $this->linea = $linea;
        $this->columna = $columna;
    }

    /* Texto que describe al nodo en la impresión del árbol. */
    abstract public function Etiqueta(): string;

    /*
     * Hijos del nodo para recorrer el árbol:
     * [nombre de la relación => Nodo | Nodo[] | null]
     */
    public function Hijos(): array
    {
        return [];
    }
}


/* ---------------- estructura ---------------- */

class NodoPrograma extends Nodo
{
    /** @param NodoEdificio[] $edificios */
    public function __construct(public array $edificios)
    {
        parent::__construct(1, 1);
    }

    public function Etiqueta(): string
    {
        return 'Programa';
    }

    public function Hijos(): array
    {
        return ['edificios' => $this->edificios];
    }
}


class NodoEdificio extends Nodo
{
    /** @param NodoPiso[] $pisos */
    public function __construct(
        public string $nombre,
        public array $pisos,
        public ?NodoBloque $controlar,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Edificio {$this->nombre}";
    }

    public function Hijos(): array
    {
        return ['pisos' => $this->pisos, 'controlar' => $this->controlar];
    }
}


class NodoPiso extends Nodo
{
    /** @param NodoEspacio[] $espacios */
    public function __construct(
        public string $nombre,
        public array $espacios,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Piso {$this->nombre}";
    }

    public function Hijos(): array
    {
        return ['espacios' => $this->espacios];
    }
}


class NodoEspacio extends Nodo
{
    /**
     * $tipo   es la palabra que abre el espacio (sala, salon, taller...)
     * $nombre es el nombre explícito (salon A201) o, si no tiene,
     *         el mismo tipo (sala { ... } se llama 'sala').
     *
     * @param NodoDispositivo[] $dispositivos
     */
    public function __construct(
        public string $tipo,
        public string $nombre,
        public array $dispositivos,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return $this->tipo === $this->nombre
            ? "Espacio {$this->nombre}"
            : "Espacio {$this->tipo} {$this->nombre}";
    }

    public function Hijos(): array
    {
        return ['dispositivos' => $this->dispositivos];
    }
}


class NodoDispositivo extends Nodo
{
    /**
     * $tipo  constante del token: LUZ, VENTILADOR, CAMARA, PUERTA o SENSOR
     * $valorInicial solo para sensores: sensor temperatura = 28;
     */
    public function __construct(
        public int $tipo,
        public string $nombreTipo,
        public string $nombre,
        public ?NodoLiteral $valorInicial,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Dispositivo {$this->nombreTipo} {$this->nombre}";
    }

    public function Hijos(): array
    {
        return ['valor inicial' => $this->valorInicial];
    }
}


/* ---------------- instrucciones ---------------- */

class NodoBloque extends Nodo
{
    /** @param Nodo[] $instrucciones */
    public function __construct(
        public array $instrucciones,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return 'Bloque';
    }

    public function Hijos(): array
    {
        return ['' => $this->instrucciones];
    }
}


class NodoAccion extends Nodo
{
    /**
     * encender v1 en sala;      objetivo: Nombre v1, espacio: Nombre sala
     * apagar todo;              objetivo: Colectivo todo
     *
     * $accion  constante del token: ENCENDER, APAGAR, ACTIVAR,
     *          DESACTIVAR, ABRIR, CERRAR o ESTADO
     */

    /** @var Simbolo[] Lo completa el semántico: dispositivos a los que afecta la acción. */
    public array $simbolos = [];

    public function __construct(
        public int $accion,
        public string $nombreAccion,
        public NodoNombre|NodoColectivo $objetivo,
        public ?NodoNombre $espacio,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Accion {$this->nombreAccion}";
    }

    public function Hijos(): array
    {
        return ['objetivo' => $this->objetivo, 'espacio' => $this->espacio];
    }
}


class NodoVelocidad extends Nodo
{
    /* velocidad v1 en sala = 3; */
    public function __construct(
        public NodoNombre $dispositivo,
        public ?NodoNombre $espacio,
        public NodoLiteral $valor,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return 'Velocidad';
    }

    public function Hijos(): array
    {
        return [
            'dispositivo' => $this->dispositivo,
            'espacio' => $this->espacio,
            'valor' => $this->valor
        ];
    }
}


class NodoAsignacion extends Nodo
{
    /* temperatura = 34; */
    public function __construct(
        public NodoNombre $destino,
        public NodoLiteral $valor,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return 'Asignacion';
    }

    public function Hijos(): array
    {
        return ['destino' => $this->destino, 'valor' => $this->valor];
    }
}


class NodoSi extends Nodo
{
    /**
     * $sino es null (sin sino), un Bloque (sino { ... })
     * o otro NodoSi (sino si ... { ... }).
     */
    public function __construct(
        public Nodo $condicion,
        public NodoBloque $entonces,
        public NodoBloque|NodoSi|null $sino,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return 'Si';
    }

    public function Hijos(): array
    {
        return [
            'condicion' => $this->condicion,
            'entonces' => $this->entonces,
            'sino' => $this->sino
        ];
    }
}


class NodoCuando extends Nodo
{
    /* cuando movimiento == detectado { ... } */
    public function __construct(
        public Nodo $condicion,
        public NodoBloque $cuerpo,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return 'Cuando';
    }

    public function Hijos(): array
    {
        return ['condicion' => $this->condicion, 'cuerpo' => $this->cuerpo];
    }
}


/* ---------------- condiciones ---------------- */

class NodoLogico extends Nodo
{
    /* a > 1 y b < 2      $operador es 'y' u 'o' */
    public function __construct(
        public string $operador,
        public Nodo $izquierda,
        public Nodo $derecha,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Logico {$this->operador}";
    }

    public function Hijos(): array
    {
        return ['izquierda' => $this->izquierda, 'derecha' => $this->derecha];
    }
}


class NodoComparacion extends Nodo
{
    /* temperatura > 30      $operador: >, <, >=, <=, ==, != */
    public function __construct(
        public string $operador,
        public NodoNombre|NodoLiteral $izquierda,
        public NodoNombre|NodoLiteral $derecha,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Comparacion {$this->operador}";
    }

    public function Hijos(): array
    {
        return ['izquierda' => $this->izquierda, 'derecha' => $this->derecha];
    }
}


/* ---------------- hojas ---------------- */

class NodoNombre extends Nodo
{
    /*
     * Un nombre simple: un dispositivo (v1), un espacio
     * (en sala) o un piso (en piso2). La ubicación se indica
     * siempre con 'en'; DOMUS no tiene rutas con puntos.
     *
     * En una condición, un nombre suelto a la derecha
     * (movimiento == detectado) también es un Nombre: la fase
     * semántica decide si es un sensor o un valor.
     */

    /* Lo completa el semántico: el símbolo al que se refiere (null si es un valor). */
    public ?Simbolo $simbolo = null;

    public function __construct(public string $nombre, int $linea, int $columna)
    {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Nombre {$this->nombre}";
    }
}

class NodoColectivo extends Nodo
{
    /* todo, luces, ventiladores, camaras, puertas, sensores */
    public function __construct(
        public int $tipo,
        public string $nombre,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        return "Colectivo {$this->nombre}";
    }
}


class NodoLiteral extends Nodo
{
    /*
     * $tipo: 'numero', 'cadena' o 'identificador'
     * (sensor puerta1 = abierta;  'abierta' es un identificador)
     */

    /* Lo completa el semántico si el identificador es un sensor (t = u;). */
    public ?Simbolo $simbolo = null;

    public function __construct(
        public string $tipo,
        public string $valor,
        int $linea,
        int $columna
    ) {
        parent::__construct($linea, $columna);
    }

    public function Etiqueta(): string
    {
        $valor = $this->tipo === 'cadena' ? "\"{$this->valor}\"" : $this->valor;
        return "Literal {$this->tipo} {$valor}";
    }
}


/* ============================================================
 * IMPRESION DEL ARBOL
 *
 * Recorre el árbol con Hijos() y lo dibuja con ramas:
 *
 *   Programa
 *   └── Edificio Universidad
 *       ├── pisos
 *       │   └── Piso 2
 * ============================================================
 */

class ImpresorAST
{
    public static function Texto(Nodo $raiz): string
    {
        $lineas = [$raiz->Etiqueta()];
        self::Ramas($raiz, '', $lineas);
        return implode("\n", $lineas) . "\n";
    }


    private static function Ramas(Nodo $nodo, string $prefijo, array &$lineas): void
    {
        /* Quitar relaciones vacías (null o listas sin elementos). */
        $hijos = array_filter(
            $nodo->Hijos(),
            fn ($h): bool => $h !== null && $h !== []
        );

        $total = count($hijos);
        $i = 0;

        foreach ($hijos as $relacion => $hijo) {
            $ultimo = ++$i === $total;

            /*
             * Una lista sin nombre (las instrucciones de un Bloque)
             * se dibuja directamente, sin una rama intermedia.
             */
            if ($relacion === '' && is_array($hijo)) {
                self::Lista($hijo, $prefijo, $lineas);
                continue;
            }

            $rama = $ultimo ? '└── ' : '├── ';
            $siguiente = $prefijo . ($ultimo ? '    ' : '│   ');

            if (is_array($hijo)) {
                $lineas[] = $prefijo . $rama . $relacion;
                self::Lista($hijo, $siguiente, $lineas);
            } else {
                $lineas[] = $prefijo . $rama . $relacion . ': ' . $hijo->Etiqueta();
                self::Ramas($hijo, $siguiente, $lineas);
            }
        }
    }


    private static function Lista(array $nodos, string $prefijo, array &$lineas): void
    {
        $total = count($nodos);

        foreach (array_values($nodos) as $i => $nodo) {
            $ultimo = $i === $total - 1;
            $lineas[] = $prefijo . ($ultimo ? '└── ' : '├── ') . $nodo->Etiqueta();
            self::Ramas($nodo, $prefijo . ($ultimo ? '    ' : '│   '), $lineas);
        }
    }
}
