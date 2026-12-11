<?php

/* ============================================================
 * ANALIZADOR SEMANTICO (sobre el AST)
 *
 * Recorre el árbol que construyó la fase anterior, llena la
 * tabla de símbolos y comprueba que el programa tenga sentido:
 *
 *   - nombres duplicados (edificio, piso, espacio, dispositivo)
 *   - que cada nombre usado exista en la ubicación indicada con 'en'
 *   - que la acción sea válida para el tipo del dispositivo
 *   - tipos de los sensores (número o texto) en comparaciones,
 *     asignaciones y velocidad
 *   - rango de la velocidad de un ventilador
 *
 * Además DECORA el árbol: cada nombre usado queda enlazado con su
 * símbolo (NodoNombre->simbolo) y cada acción con los dispositivos
 * a los que afecta (NodoAccion->simbolos). Así el código intermedio
 * no vuelve a buscar nombres.
 *
 * Informa todos los errores (no se detiene en el primero) y
 * también advertencias que no impiden compilar.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/../3_ast/AST.php';
require_once __DIR__ . '/TablaSimbolos.php';


class AnalizadorSemantico
{
    private const COLECTIVOS = [
        TODO => null,
        LUCES => LUZ,
        VENTILADORES => VENTILADOR,
        CAMARAS => CAMARA,
        PUERTAS => PUERTA,
        SENSORES => SENSOR
    ];

    /* Tipos de dispositivo que admite cada acción. */
    private const COMPATIBLES = [
        ENCENDER => [LUZ, VENTILADOR],
        APAGAR => [LUZ, VENTILADOR],
        ACTIVAR => [CAMARA],
        DESACTIVAR => [CAMARA],
        ABRIR => [PUERTA],
        CERRAR => [PUERTA],
        ESTADO => [LUZ, VENTILADOR, CAMARA, PUERTA, SENSOR]
    ];

    private TablaSimbolos $tabla;

    /* [['linea', 'columna', 'mensaje'], ...] */
    private array $errores = [];
    private array $advertencias = [];

    /* Ámbito (edificio) que se está analizando. */
    private int $ambito = 0;
    private string $edificio = '';


    public function __construct(private ?float $velocidadMin = null, private ?float $velocidadMax = null)
    {
        if ($velocidadMin !== null && $velocidadMax !== null && $velocidadMin > $velocidadMax) {
            throw new InvalidArgumentException('El minimo de velocidad supera al maximo.');
        }
    }


    public function Analizar(NodoPrograma $programa): bool
    {
        $this->tabla = new TablaSimbolos(count($programa->edificios) > 1);
        $this->errores = [];
        $this->advertencias = [];
        $vistos = [];

        foreach ($programa->edificios as $ambito => $edificio) {
            $this->ambito = $ambito;
            $this->edificio = $edificio->nombre;

            if (isset($vistos[$edificio->nombre])) {
                $this->Error($edificio, 'Edificio duplicado');
            }
            $vistos[$edificio->nombre] = true;

            $this->tabla->AbrirEdificio($ambito);
            $this->tabla->Agregar(new Simbolo(
                'edificio', $edificio->nombre, $ambito, $edificio->nombre,
                linea: $edificio->linea, columna: $edificio->columna
            ));

            /* Primero todas las declaraciones: una instrucción puede nombrar un piso declarado después. */
            foreach ($edificio->pisos as $piso) {
                $this->Piso($piso);
            }

            if ($edificio->controlar !== null) {
                $this->Bloque($edificio->controlar);
            }
        }

        usort($this->errores, fn (array $a, array $b): int => [$a['linea'], $a['columna']] <=> [$b['linea'], $b['columna']]);
        $this->BuscarAdvertencias($programa);

        return $this->errores === [];
    }


    public function getTabla(): TablaSimbolos
    {
        return $this->tabla;
    }

    public function getErrores(): array
    {
        return $this->errores;
    }

    public function getAdvertencias(): array
    {
        return $this->advertencias;
    }


    /* ============================================================
     * DECLARACIONES
     * ============================================================
     */

    private function Piso(NodoPiso $piso): void
    {
        if ($this->tabla->ExistePiso($this->ambito, $piso->nombre)) {
            /* Lo que contiene un piso duplicado no se registra: no altera el resto del análisis. */
            $this->Error($piso, 'Piso duplicado');
            return;
        }

        $this->tabla->AgregarPiso($this->ambito, $piso->nombre);
        $this->tabla->Agregar(new Simbolo(
            'piso', $piso->nombre, $this->ambito, $this->edificio,
            linea: $piso->linea, columna: $piso->columna
        ));

        foreach ($piso->espacios as $espacio) {
            if ($this->tabla->ExisteEspacio($this->ambito, $piso->nombre, $espacio->nombre)) {
                $this->Error($espacio, 'Espacio duplicado en el piso');
                continue;
            }

            $this->tabla->AgregarEspacio($this->ambito, $piso->nombre, $espacio->nombre);
            $this->tabla->Agregar(new Simbolo(
                'espacio', $espacio->nombre, $this->ambito, $this->edificio, $piso->nombre,
                linea: $espacio->linea, columna: $espacio->columna
            ));

            foreach ($espacio->dispositivos as $dispositivo) {
                $this->Dispositivo($dispositivo, $piso->nombre, $espacio->nombre);
            }
        }
    }


    private function Dispositivo(NodoDispositivo $nodo, string $piso, string $espacio): void
    {
        if ($this->tabla->BuscarEnEspacio($this->ambito, $piso, $espacio, $nodo->nombre) !== null) {
            /* La primera declaración conserva su tipo. */
            $this->Error($nodo, 'Identificador duplicado en el mismo espacio');
            return;
        }

        $valor = null;

        if ($nodo->tipo === SENSOR) {
            $inicial = $nodo->valorInicial;
            $valor = new TipoValor($inicial === null ? null : ($inicial->tipo === 'numero' ? 'número' : 'texto'));

            if ($inicial?->tipo === 'identificador') {
                /* sensor puerta1 = abierta;  'abierta' pasa a ser un valor válido en este edificio. */
                $this->tabla->AgregarEtiqueta($this->ambito, $inicial->valor);
            }
        }

        $this->tabla->AgregarDispositivo(new Simbolo(
            'dispositivo', $nodo->nombre, $this->ambito, $this->edificio, $piso, $espacio,
            $nodo->tipo, $valor, $nodo->valorInicial, $nodo->linea, $nodo->columna
        ));
    }


    /* ============================================================
     * INSTRUCCIONES
     * ============================================================
     */

    private function Bloque(NodoBloque $bloque): void
    {
        foreach ($bloque->instrucciones as $instruccion) {
            $this->Instruccion($instruccion);
        }
    }


    private function Instruccion(Nodo $nodo): void
    {
        if ($nodo instanceof NodoSi) {
            $this->Condicion($nodo);
            $this->Bloque($nodo->entonces);

            if ($nodo->sino instanceof NodoSi) {
                $this->Instruccion($nodo->sino);
            } elseif ($nodo->sino instanceof NodoBloque) {
                $this->Bloque($nodo->sino);
            }
            return;
        }

        if ($nodo instanceof NodoCuando) {
            $this->Condicion($nodo);
            $this->Bloque($nodo->cuerpo);
            return;
        }

        try {
            match (true) {
                $nodo instanceof NodoAccion, $nodo instanceof NodoVelocidad => $this->Accion($nodo),
                $nodo instanceof NodoAsignacion => $this->Asignacion($nodo),
                default => throw new DomainException('Instruccion desconocida')
            };
        } catch (DomainException $e) {
            $this->Error($nodo, $e->getMessage());
        }
    }


    /* encender v1 en sala;   apagar todo en piso2;   velocidad v1 = 3; */
    private function Accion(NodoAccion|NodoVelocidad $nodo): void
    {
        $velocidad = $nodo instanceof NodoVelocidad;
        $accion = $velocidad ? VELOCIDAD : $nodo->accion;
        $palabra = $velocidad ? 'velocidad' : $nodo->nombreAccion;
        $objetivo = $velocidad ? $nodo->dispositivo : $nodo->objetivo;
        $colectivo = $objetivo instanceof NodoColectivo;

        $fichas = $this->tabla->Candidatos($this->ambito, $nodo->espacio?->nombre, $colectivo);

        if ($colectivo) {
            $tipo = self::COLECTIVOS[$objetivo->tipo];
            $permitidos = self::COMPATIBLES[$accion];

            if ($tipo !== null && !in_array($tipo, $permitidos, true)) {
                throw new DomainException("Acción '$palabra' incompatible con '{$objetivo->nombre}'");
            }

            /* 'todo' alcanza solo a los dispositivos que admiten la acción. */
            $seleccion = array_values(array_filter(
                $fichas,
                fn (Simbolo $s): bool => ($tipo === null || $s->tipo === $tipo) && in_array($s->tipo, $permitidos, true)
            ));

            if ($seleccion === []) {
                throw new DomainException("El colectivo '{$objetivo->nombre}' carece de dispositivos compatibles en esta ubicación");
            }

            $nodo->simbolos = $seleccion;
            foreach ($seleccion as $s) {
                $s->usos++;
            }
            return;
        }

        $dispositivo = TablaSimbolos::Buscar($objetivo->nombre, $fichas);

        if ($dispositivo === null) {
            throw new DomainException("Dispositivo '{$objetivo->nombre}' no declarado en la ubicación indicada");
        }

        $objetivo->simbolo = $dispositivo;
        $dispositivo->usos++;
        $tipo = $dispositivo->NombreTipo();

        if ($velocidad) {
            if ($dispositivo->tipo !== VENTILADOR) {
                throw new DomainException("La propiedad velocidad requiere ventilador, no $tipo");
            }

            $this->Operando($nodo->valor)->Compatibilizar(new TipoValor('número'), 'número', 'velocidad');

            if ($nodo->valor->tipo === 'numero' && (
                ($this->velocidadMin !== null && (float)$nodo->valor->valor < $this->velocidadMin) ||
                ($this->velocidadMax !== null && (float)$nodo->valor->valor > $this->velocidadMax)
            )) {
                throw new DomainException('Velocidad fuera del rango configurado');
            }
        } elseif (!in_array($dispositivo->tipo, self::COMPATIBLES[$accion], true)) {
            throw new DomainException("Acción '$palabra' incompatible con $tipo");
        }

        if ($nodo instanceof NodoAccion) {
            $nodo->simbolos = [$dispositivo];
        }
    }


    /* temperatura = 30;   movimiento = detectado; */
    private function Asignacion(NodoAsignacion $nodo): void
    {
        $nombre = $nodo->destino->nombre;
        $sensor = TablaSimbolos::Buscar($nombre, $this->tabla->Candidatos($this->ambito, null, false));

        if ($sensor === null || !$sensor->EsSensor()) {
            throw new DomainException("Sensor '$nombre' no declarado");
        }

        $nodo->destino->simbolo = $sensor;
        $sensor->usos++;

        $dato = $this->Operando($nodo->valor, true);
        $sensor->valor->Compatibilizar($dato, null, "asignación a '$nombre'");
        $this->RegistrarConstante($sensor, $nodo->valor, false);
    }


    /* ============================================================
     * CONDICIONES
     *
     * Se revisan todas las comparaciones (también las unidas con
     * y / o y las que están entre paréntesis). Los errores de una
     * misma condición se informan juntos.
     * ============================================================
     */

    private function Condicion(NodoSi|NodoCuando $nodo): void
    {
        $errores = [];
        $this->Comparaciones($nodo->condicion, $errores);

        if ($errores !== []) {
            $this->Error($nodo, implode('; ', array_unique($errores)));
        }
    }


    private function Comparaciones(Nodo $nodo, array &$errores): void
    {
        if ($nodo instanceof NodoLogico) {
            $this->Comparaciones($nodo->izquierda, $errores);
            $this->Comparaciones($nodo->derecha, $errores);
            return;
        }

        if (!$nodo instanceof NodoComparacion) {
            return;
        }

        $valores = [];

        foreach ([$nodo->izquierda, $nodo->derecha] as $operando) {
            try {
                $valores[] = $this->Operando($operando, true);
            } catch (DomainException $e) {
                $errores[] = $e->getMessage();
            }
        }

        if (count($valores) !== 2) {
            return;
        }

        /* '>', '<', '>=' y '<=' exigen números; '==' y '!=' exigen el mismo tipo a los dos lados. */
        $igualdad = in_array($nodo->operador, ['==', '!='], true);

        try {
            $valores[0]->Compatibilizar($valores[1], $igualdad ? null : 'número', "comparación '{$nodo->operador}'");
        } catch (DomainException $e) {
            $errores[] = $e->getMessage();
            return;
        }

        /* Constantes con las que se compara cada sensor (el generador las usa para los sensores digitales). */
        foreach ([[$nodo->izquierda, $nodo->derecha], [$nodo->derecha, $nodo->izquierda]] as [$a, $b]) {
            if (isset($a->simbolo) && $a->simbolo instanceof Simbolo) {
                $this->RegistrarConstante($a->simbolo, $b, true);
            }
        }
    }


    /*
     * Tipo de un operando:
     *   número / cadena     su tipo
     *   nombre de sensor    el tipo del sensor (y queda enlazado a su símbolo)
     *   otro nombre         un valor de texto, si es una etiqueta conocida
     *                       (detectado, ninguno, o el valor inicial de un sensor)
     */
    private function Operando(NodoNombre|NodoLiteral $operando, bool $etiqueta = false): TipoValor
    {
        if ($operando instanceof NodoLiteral && $operando->tipo !== 'identificador') {
            return new TipoValor($operando->tipo === 'numero' ? 'número' : 'texto');
        }

        $nombre = $operando instanceof NodoNombre ? $operando->nombre : $operando->valor;
        $simbolo = TablaSimbolos::Buscar($nombre, $this->tabla->Candidatos($this->ambito, null, false));

        if ($simbolo !== null) {
            if (!$simbolo->EsSensor()) {
                throw new DomainException("'$nombre' es {$simbolo->NombreTipo()} y se requiere un valor de sensor");
            }

            $operando->simbolo = $simbolo;
            $simbolo->usos++;

            return $simbolo->valor;
        }

        if (!$etiqueta || !$this->tabla->EsEtiqueta($this->ambito, $nombre)) {
            throw new DomainException("Operando '$nombre' no declarado");
        }

        return new TipoValor('texto');
    }


    private function RegistrarConstante(Simbolo $sensor, Nodo $valor, bool $comparacion): void
    {
        if (isset($valor->simbolo) && $valor->simbolo !== null) {
            return;   // es otro sensor, no una constante
        }

        $texto = $valor instanceof NodoNombre ? $valor->nombre : ($valor instanceof NodoLiteral ? $valor->valor : null);

        if ($texto !== null) {
            $sensor->constantes[] = ['valor' => $texto, 'comparacion' => $comparacion];
        }
    }


    /* ============================================================
     * ERRORES Y ADVERTENCIAS
     * ============================================================
     */

    private function Error(Nodo $nodo, string $mensaje): void
    {
        $this->errores[] = ['linea' => $nodo->linea, 'columna' => $nodo->columna, 'mensaje' => $mensaje];
    }


    private function Advertencia(int $linea, int $columna, string $mensaje): void
    {
        $this->advertencias[] = ['linea' => $linea, 'columna' => $columna, 'mensaje' => $mensaje];
    }


    /* Cosas válidas pero probablemente no deseadas. */
    private function BuscarAdvertencias(NodoPrograma $programa): void
    {
        $sinControlar = [];

        foreach ($programa->edificios as $ambito => $edificio) {
            $tieneDispositivos = false;

            foreach ($this->tabla->Dispositivos() as $s) {
                $tieneDispositivos = $tieneDispositivos || $s->ambito === $ambito;
            }

            if ($edificio->controlar === null && $tieneDispositivos) {
                $sinControlar[$ambito] = true;
                $this->Advertencia(
                    $edificio->linea,
                    $edificio->columna,
                    "El edificio '{$edificio->nombre}' no tiene bloque 'controlar': sus dispositivos no hacen nada"
                );
            }
        }

        foreach ($this->tabla->Dispositivos() as $s) {
            if ($s->usos === 0 && !isset($sinControlar[$s->ambito])) {
                $this->Advertencia(
                    $s->linea,
                    $s->columna,
                    "El dispositivo '{$s->nombre}' ({$s->NombreTipo()} en {$s->espacio}) se declara pero no se usa"
                );
            }
        }
    }
}
