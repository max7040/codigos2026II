<?php

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/../1_lexico/Token.php';
require_once __DIR__ . '/../1_lexico/TablaLexica.php';
require_once __DIR__ . '/../1_lexico/Tokenizador.php';



const RETORNO = -1;


class AnalizadorSintactico
{

    private const REMOVIDAS = [
        'casa'      => "'casa' ya no existe en DOMUS: solo se define 'edificio'",
        'granja'    => "'granja' ya no existe en DOMUS: solo se define 'edificio'",
        'regla'     => "'regla' ya no existe en DOMUS; use 'cuando' dentro de 'controlar'",
        'prioridad' => "'prioridad' ya no existe en DOMUS",
        'ejecutar'  => "'ejecutar' no es una palabra reservada de DOMUS; el bloque de instrucciones se llama 'controlar'"
    ];

    private Tokenizador $tokenizador;

    private int $estadoActual = 0;

    private bool $seguimientoActivo;

    private array $seguimiento = [];

    private ?array $error = null;

    /* Todos los errores encontrados (con recuperación en modo pánico). */
    private array $errores = [];

    /* Más errores que estos suelen ser consecuencia de los primeros. */
    private const MAXIMO_ERRORES = 25;

    /* Estado del cuerpo de cada bloque, según la palabra que lo abre. */
    private const CUERPOS = [
        EDIFICIO => 3,
        PISO => 7,
        ID => 10,
        CONTROLAR => 17,
        SI => 17,
        CUANDO => 17,
        ALLAVE => 17
    ];

    /* Ya se cerró al menos un edificio (para volver al estado 45 y no al 0). */
    private bool $huboEdificio = false;

    private array $transiciones;

    private array $apilar;

    private array $pila = [];


    public function __construct(
        Tokenizador $tokenizador,
        bool $seguimientoActivo = true
    ) {
        $this->tokenizador = $tokenizador;
        $this->seguimientoActivo = $seguimientoActivo;

        /*
         * ESTADOS DEL AUTOMATA
         *
         *  0  inicio del programa
         *  1  después de 'edificio' (espera el nombre)
         *  2  después del nombre del edificio (espera {)
         *  3  cuerpo del edificio, todavía sin 'controlar'
         *  4  cuerpo del edificio, ya tiene su 'controlar'
         *  5  después de 'piso' (espera número o nombre)
         *  6  después del nombre del piso (espera {)
         *  7  cuerpo del piso (espacios)
         *  8  después del tipo de espacio (espera nombre o {)
         *  9  después del nombre del espacio (espera {)
         * 10  cuerpo del espacio (dispositivos)
         * 11  después de luz / ventilador / camara / puerta
         * 12  nombre del dispositivo leído (espera ;)
         * 13  después de 'sensor'
         * 14  nombre del sensor leído (espera ; o =)
         * 15  después de '=' en la declaración del sensor
         * 16  después de 'controlar' (espera {)
         * 17  cuerpo de instrucciones
         * 18  cuerpo de instrucciones justo después de un 'si'
         *     (es igual al 17, pero además admite 'sino')
         *
         * Acción:   encender x en y;
         * 19  después de la acción (espera el objetivo)
         * 20  nombre del objetivo
         * 22  después de un objetivo colectivo (todo, luces...)
         * 23  después de 'en'
         * 24  nombre del espacio
         *
         * Propiedad:   velocidad v1 en y = 3;
         * 26  después de 'velocidad'
         * 27  nombre del ventilador
         * 29  después de 'en'
         * 30  nombre del espacio
         * 32  después de '=' (espera el valor)
         * 33  valor leído (espera ;)
         *
         * Asignación a un sensor:   temperatura = 34;
         * 34  nombre del sensor
         *
         * Condición (si / cuando):   a > 3 y (b < 2 o c == x)
         * 36  inicio de una comparación (operando o '(')
         * 37  operando izquierdo literal (número o cadena)
         * 38  nombre del operando izquierdo
         * 40  después del operador de comparación
         * 41  nombre del operando derecho
         * 43  comparación completa
         *
         * 44  después de 'sino'
         * 45  fin de un edificio (estado de aceptación)
         */
        $this->transiciones = [

            /* ---------------- estructura del edificio ---------------- */

            0  => [EDIFICIO => 1, PCOMA => 0],
            1  => [ID => 2, NUM => 2],
            2  => [ALLAVE => 3],
            3  => [
                PISO => 5,
                CONTROLAR => 16,
                PCOMA => 3,
                CLLAVE => RETORNO
            ],
            4  => [
                PISO => 5,
                PCOMA => 4,
                CLLAVE => RETORNO
            ],

            /* ---------------- piso y espacio ---------------- */

            5  => [ID => 6, NUM => 6],
            6  => [ALLAVE => 7],
            7  => [
                ID => 8,
                PCOMA => 7,
                CLLAVE => RETORNO
            ],
            8  => [ID => 9, NUM => 9, ALLAVE => 10],
            9  => [ALLAVE => 10],

            /* ---------------- dispositivos ---------------- */

            10 => [
                LUZ => 11,
                VENTILADOR => 11,
                CAMARA => 11,
                PUERTA => 11,
                SENSOR => 13,
                PCOMA => 10,
                CLLAVE => RETORNO
            ],
            11 => [ID => 12],
            12 => [PCOMA => 10],
            13 => [ID => 14],
            14 => [IGUAL => 15, PCOMA => 10],
            15 => [ID => 12, NUM => 12, CADENA => 12],

            /* ---------------- controlar ---------------- */

            16 => [ALLAVE => 17],
            17 => [
                ENCENDER => 19,
                APAGAR => 19,
                ACTIVAR => 19,
                DESACTIVAR => 19,
                ABRIR => 19,
                CERRAR => 19,
                ESTADO => 19,
                VELOCIDAD => 26,
                SI => 36,
                CUANDO => 36,
                ID => 34,
                PCOMA => 17,
                CLLAVE => RETORNO
            ],
            18 => [
                ENCENDER => 19,
                APAGAR => 19,
                ACTIVAR => 19,
                DESACTIVAR => 19,
                ABRIR => 19,
                CERRAR => 19,
                ESTADO => 19,
                VELOCIDAD => 26,
                SI => 36,
                CUANDO => 36,
                ID => 34,
                PCOMA => 17,
                CLLAVE => RETORNO,
                SINO => 44
            ],

            /* ---------------- acción ---------------- */

            19 => [
                ID => 20,
                NUM => 20,
                TODO => 22,
                LUCES => 22,
                VENTILADORES => 22,
                CAMARAS => 22,
                PUERTAS => 22,
                SENSORES => 22
            ],
            20 => [EN => 23, PCOMA => 17],
            22 => [EN => 23, PCOMA => 17],
            23 => [ID => 24, NUM => 24],
            24 => [PCOMA => 17],

            /* ---------------- propiedad ---------------- */

            26 => [ID => 27, NUM => 27],
            27 => [EN => 29, IGUAL => 32],
            29 => [ID => 30, NUM => 30],
            30 => [IGUAL => 32],
            32 => [ID => 33, NUM => 33, CADENA => 33],
            33 => [PCOMA => 17],

            /* ---------------- asignación a un sensor ---------------- */

            34 => [IGUAL => 32],

            /* ---------------- condiciones ---------------- */

            36 => [APAR => 36, NUM => 37, CADENA => 37, ID => 38],
            37 => [
                MAYOR => 40,
                MENOR => 40,
                MAYORIGUAL => 40,
                MENORIGUAL => 40,
                IGUALIGUAL => 40,
                DIFERENTE => 40
            ],
            38 => [
                MAYOR => 40,
                MENOR => 40,
                MAYORIGUAL => 40,
                MENORIGUAL => 40,
                IGUALIGUAL => 40,
                DIFERENTE => 40
            ],
            40 => [NUM => 43, CADENA => 43, ID => 41],
            41 => [
                Y => 36,
                O => 36,
                CPAR => RETORNO,
                ALLAVE => 17
            ],
            43 => [
                Y => 36,
                O => 36,
                CPAR => RETORNO,
                ALLAVE => 17
            ],

            /* ---------------- sino y fin ---------------- */

            44 => [ALLAVE => 17, SI => 36],
            45 => [EDIFICIO => 1, PCOMA => 45, FIN => 45]
        ];


        /*
         * PILA DE RETORNO
         *
         * $apilar[estado][token] = [token que lo cierra, estado de retorno]
         *
         * Al leer el token indicado en ese estado, se guarda en la
         * pila cuál token cerrará el bloque y a qué estado hay que
         * volver cuando llegue.
         *
         * Ejemplo:
         *
         *   3 => [PISO => [CLLAVE, 3]]
         *
         * "Al leer 'piso' en el estado 3, cuando se cierre con }
         *  se vuelve al estado 3."
         */
        $this->apilar = [
            0  => [EDIFICIO => [CLLAVE, 45]],
            3  => [
                PISO => [CLLAVE, 3],
                CONTROLAR => [CLLAVE, 4]
            ],
            4  => [PISO => [CLLAVE, 4]],
            7  => [ID => [CLLAVE, 7]],
            17 => [
                SI => [CLLAVE, 18],
                CUANDO => [CLLAVE, 17]
            ],
            18 => [
                SI => [CLLAVE, 18],
                CUANDO => [CLLAVE, 17]
            ],
            36 => [APAR => [CPAR, 43]],
            44 => [
                SI => [CLLAVE, 18],
                ALLAVE => [CLLAVE, 17]
            ],
            45 => [EDIFICIO => [CLLAVE, 45]]
        ];
    }


    public function Analizar(): bool
    {
        $this->estadoActual = 0;
        $this->pila = [];
        $this->seguimiento = [];
        $this->error = null;
        $this->errores = [];
        $this->huboEdificio = false;
        $paso = 1;
        $anterior = null;
        $pendiente = null;

        while (true) {
            $token = $pendiente ?? $this->tokenizador->getToken();
            $pendiente = null;
            $estadoAnterior = $this->estadoActual;

            if ($token->token === ERROR) {
                $this->RegistrarPaso($paso++, $estadoAnterior, $token, ERROR, null);
                $this->RegistrarError('lexico', $token, $this->DescribirErrorLexico($token));

                if (!$this->PuedeSeguir()) {
                    return false;
                }

                [$seguir, $pendiente] = $this->Recuperar($this->tokenizador->getToken(), $paso);

                if (!$seguir) {
                    return false;
                }
                continue;
            }

            /*
             * 'y' / 'o' son operadores solo en los estados
             * donde la tabla los admite; en cualquier otro
             * lugar siguen siendo identificadores.
             */
            $tokenEfectivo = $this->ClasificarToken($token, $estadoAnterior);

            $estadoSiguiente = $this->transiciones[$estadoAnterior][$tokenEfectivo] ?? null;

            /* Apertura y cierre de bloques y paréntesis. */
            $estadoSiguiente = $this->AplicarPila($estadoAnterior, $tokenEfectivo, $estadoSiguiente);

            $this->RegistrarPaso($paso, $estadoAnterior, $token, $tokenEfectivo, $estadoSiguiente);

            /*
             * Falta el ';' al final de una línea: el error se marca en esa
             * línea y se sigue como si estuviera, sin perder la instrucción
             * siguiente (recuperación a nivel de frase).
             */
            if ($estadoSiguiente === null && $this->FaltaPuntoYComa($estadoAnterior, $token, $anterior)) {
                if (!$this->PuedeSeguir()) {
                    return false;
                }
                $this->estadoActual = $this->transiciones[$estadoAnterior][PCOMA];
                $pendiente = $token;
                $paso++;
                continue;
            }

            if ($estadoSiguiente === null) {
                $this->RegistrarError('sintactico', $token, $this->DescribirError($estadoAnterior, $token, $anterior));

                /* Un final inesperado no tiene de qué recuperarse. */
                if ($token->token === FIN || !$this->PuedeSeguir()) {
                    return false;
                }

                [$seguir, $pendiente] = $this->Recuperar($token, $paso);

                if (!$seguir) {
                    return false;
                }
                $paso++;
                continue;
            }

            $this->estadoActual = $estadoSiguiente;
            $this->huboEdificio = $this->huboEdificio || $estadoSiguiente === 45;
            $anterior = $token;

            if ($token->token === FIN) {
                return $this->errores === [];
            }

            $paso++;
        }
    }


    /*
     * RECUPERACION EN MODO PANICO
     *
     * Después de un error se descartan tokens hasta uno que
     * permita retomar el análisis con seguridad:
     *
     *   ;   fin de una instrucción o declaración: se vuelve al
     *       cuerpo del bloque en el que se estaba
     *   {   abre el bloque cuya cabecera tenía el error
     *       (si t = 3 {  ->  sigue dentro del si)
     *   }   cierra el bloque actual
     *   edificio (fuera de todo bloque) empieza otro edificio
     *
     * Devuelve [se puede seguir, token que hay que volver a analizar].
     */
    private function Recuperar(Token $token, int &$paso): array
    {
        /* Los paréntesis abiertos de una condición con error se abandonan. */
        while (($tope = $this->TopePila()) !== null && $tope['cierra'] === CPAR) {
            array_pop($this->pila);
        }

        while (true) {
            $tope = $this->TopePila();

            switch ($token->token) {
                case FIN:
                    return [false, null];

                case ERROR:
                    $this->RegistrarError('lexico', $token, $this->DescribirErrorLexico($token));
                    if (!$this->PuedeSeguir()) {
                        return [false, null];
                    }
                    break;

                case PCOMA:
                    /* Una cabecera que nunca abrió su bloque (piso 1 ;) se descarta. */
                    if ($tope !== null && !$tope['abierto']) {
                        array_pop($this->pila);
                        $tope = $this->TopePila();
                    }
                    $this->Retomar($tope === null ? $this->EstadoExterior() : $tope['cuerpo'], $token, $paso);
                    return [true, null];

                case ALLAVE:
                    if ($tope !== null && !$tope['abierto']) {
                        $this->pila[count($this->pila) - 1]['abierto'] = true;
                        $this->Retomar($tope['cuerpo'], $token, $paso);
                        return [true, null];
                    }

                    /*
                     * Una llave que no corresponde a ningún bloque conocido
                     * (ejecutar { ... }): no se sabe qué hay adentro, así que se
                     * salta el bloque entero hasta su llave de cierre. Así no
                     * aparecen errores en cascada por su contenido.
                     */
                    $profundidad = 1;

                    while ($profundidad > 0) {
                        $token = $this->tokenizador->getToken();

                        if ($token->token === FIN) {
                            return [false, null];
                        }
                        if ($token->token === ERROR) {
                            $this->RegistrarError('lexico', $token, $this->DescribirErrorLexico($token));
                            if (!$this->PuedeSeguir()) {
                                return [false, null];
                            }
                        }
                        $profundidad += match ($token->token) {
                            ALLAVE => 1,
                            CLLAVE => -1,
                            default => 0
                        };
                    }

                    $this->Retomar($tope['cuerpo'] ?? $this->EstadoExterior(), $token, $paso);
                    return [true, null];

                case CLLAVE:
                    if ($tope !== null && !$tope['abierto']) {
                        array_pop($this->pila);
                        $tope = $this->TopePila();
                    }

                    if ($tope !== null) {
                        array_pop($this->pila);
                        $this->huboEdificio = $this->huboEdificio || $tope['retorno'] === 45;
                        $this->Retomar($tope['retorno'], $token, $paso);
                        return [true, null];
                    }
                    break;

                case EDIFICIO:
                    if ($tope === null) {
                        $this->estadoActual = $this->EstadoExterior();
                        return [true, $token];
                    }
                    break;
            }

            $token = $this->tokenizador->getToken();
        }
    }


    private function FaltaPuntoYComa(int $estado, Token $token, ?Token $anterior): bool
    {
        $siguiente = $this->transiciones[$estado][PCOMA] ?? null;

        if ($anterior === null || $token->token === FIN || $token->linea <= $anterior->linea
            || $siguiente === null || $siguiente === RETORNO || $siguiente === $estado
        ) {
            return false;
        }

        /* Solo si con el ';' el token siguiente sí es válido (si no, insertarlo no arregla nada). */
        if (!isset($this->transiciones[$siguiente][$this->ClasificarToken($token, $siguiente)])) {
            return false;
        }

        $columna = $anterior->columna + mb_strlen((string)$anterior->lexema)
            + ($anterior->token === CADENA ? 2 : 0);
        $error = $this->CrearError('sintactico', $token, '');
        $error['linea'] = $anterior->linea;
        $error['columna'] = $columna;
        $error['mensaje'] = sprintf(
            "Error sintactico en linea %d, columna %d: falta ';' al final de la linea "
            . "(la linea %d continua con '%s').",
            $anterior->linea,
            $columna,
            $token->linea,
            $token->lexema ?? self::NombreToken($token->token)
        );
        $error['detalle'] = "recuperacion a nivel de frase: se inserta ';' y se sigue en el estado "
            . $this->transiciones[$estado][PCOMA];
        $this->error ??= $error;
        $this->errores[] = $error;

        return true;
    }

    private function Retomar(int $estado, Token $token, int &$paso): void
    {
        $paso++;
        $this->RegistrarPaso($paso, $this->estadoActual, $token, $token->token, $estado);
        $this->estadoActual = $estado;
    }


    private function EstadoExterior(): int
    {
        return $this->huboEdificio ? 45 : 0;
    }


    private function PuedeSeguir(): bool
    {
        return count($this->errores) < self::MAXIMO_ERRORES;
    }


    private function RegistrarError(string $tipo, Token $token, string $descripcion): void
    {
        $error = $this->CrearError($tipo, $token, $descripcion);
        $this->error ??= $error;
        $this->errores[] = $error;
    }


    private function DescribirErrorLexico(Token $token): string
    {
        if (str_starts_with($token->lexema ?? '', '"')) {
            return 'El texto no se cerro: falta la comilla de cierre " en la misma linea (por ejemplo: "noche").';
        }

        if ($token->lexema === '/*') {
            return 'El comentario no se cerro: falta */ al final del comentario.';
        }

        if (preg_match('/^-?\d+(\.\d+)*\.?$/', $token->lexema ?? '') && substr_count($token->lexema, '.') > 1) {
            return 'Un numero solo puede tener un punto decimal (por ejemplo: 2.5).';
        }

        return $token->lexema === '.'
            ? "DOMUS no usa rutas con punto; indique la ubicacion con 'en' (por ejemplo: encender principal en A101;)."
            : 'Revise que no haya caracteres extranos (solo letras, numeros, comillas y { } ( ) ; = < > !).';
    }


    public function getErrores(): array
    {
        return $this->errores;
    }

    public function getEstadoActual(): int
    {
        return $this->estadoActual;
    }


    public function getSeguimiento(): array
    {
        return $this->seguimiento;
    }


    public function getError(): ?array
    {
        return $this->error;
    }


    public function getTransiciones(): array
    {
        return $this->transiciones;
    }


    public function getApilar(): array
    {
        return $this->apilar;
    }


    public static function NombreToken(int $token): string
    {
        return match ($token) {
            EDIFICIO => 'EDIFICIO',
            PISO => 'PISO',
            CONTROLAR => 'CONTROLAR',
            LUZ => 'LUZ',
            VENTILADOR => 'VENTILADOR',
            CAMARA => 'CAMARA',
            PUERTA => 'PUERTA',
            SENSOR => 'SENSOR',
            ENCENDER => 'ENCENDER',
            APAGAR => 'APAGAR',
            ACTIVAR => 'ACTIVAR',
            DESACTIVAR => 'DESACTIVAR',
            ABRIR => 'ABRIR',
            CERRAR => 'CERRAR',
            ESTADO => 'ESTADO',
            VELOCIDAD => 'VELOCIDAD',
            EN => 'EN',
            SI => 'SI',
            SINO => 'SINO',
            CUANDO => 'CUANDO',
            TODO => 'TODO',
            LUCES => 'LUCES',
            VENTILADORES => 'VENTILADORES',
            CAMARAS => 'CAMARAS',
            PUERTAS => 'PUERTAS',
            SENSORES => 'SENSORES',
            Y => 'Y',
            O => 'O',
            ALLAVE => 'ALLAVE',
            CLLAVE => 'CLLAVE',
            APAR => 'APAR',
            CPAR => 'CPAR',
            IGUAL => 'IGUAL',
            PCOMA => 'PCOMA',
            COMA => 'COMA',
            MAYOR => 'MAYOR',
            MENOR => 'MENOR',
            MAYORIGUAL => 'MAYORIGUAL',
            MENORIGUAL => 'MENORIGUAL',
            IGUALIGUAL => 'IGUALIGUAL',
            DIFERENTE => 'DIFERENTE',
            ID => 'ID',
            NUM => 'NUM',
            CADENA => 'CADENA',
            FIN => 'FIN',
            ERROR => 'ERROR',
            default => 'TOKEN_' . $token
        };
    }


    /*
     * Convierte un ID en Y / O cuando el estado actual
     * admite esos operadores.
     */
    private function ClasificarToken(Token $token, int $estado): int
    {
        if ($token->token !== ID) {
            return $token->token;
        }

        $tabla = $this->tokenizador->getTablaLexica();

        $elemento = $tabla->BuscarPorLexema(
            $tabla->Normalizar($token->lexema)
        );

        if (
            $elemento !== null &&
            $elemento['tipo'] === 'palabra_contextual' &&
            isset($this->transiciones[$estado][$elemento['token']])
        ) {
            return $elemento['token'];
        }

        return ID;
    }


    /*
     * Maneja la pila de retorno.
     *
     * Devuelve el estado siguiente real, o null si el token
     * no es válido (por ejemplo, un ')' que cierra un bloque
     * en lugar de un paréntesis).
     */
    private function AplicarPila(
        int $estado,
        int $token,
        ?int $siguiente
    ): ?int {

        if ($siguiente === null) {
            return null;
        }


        /*
         * CIERRE: el token debe ser el que espera la pila.
         */
        if ($siguiente === RETORNO) {

            $tope = $this->TopePila();

            if ($tope === null || $tope['cierra'] !== $token) {
                return null;
            }

            array_pop($this->pila);

            return $tope['retorno'];
        }


        /*
         * APERTURA: se guarda el retorno.
         */
        if (isset($this->apilar[$estado][$token])) {

            [$cierra, $retorno] = $this->apilar[$estado][$token];

            $this->pila[] = [
                'cierra'  => $cierra,
                'retorno' => $retorno,
                'cuerpo'  => self::CUERPOS[$token] ?? $retorno,
                'abierto' => false
            ];
        }


        /*
         * Toda llave de apertura exige un bloque pendiente en
         * la pila; si hay un paréntesis sin cerrar, es error.
         */
        if ($token === ALLAVE) {

            $tope = $this->TopePila();

            if ($tope === null || $tope['cierra'] !== CLLAVE) {
                return null;
            }

            $this->pila[count($this->pila) - 1]['abierto'] = true;
            $this->pila[count($this->pila) - 1]['cuerpo'] = $siguiente;
        }


        return $siguiente;
    }


    private function TopePila(): ?array
    {
        if (empty($this->pila)) {
            return null;
        }

        return $this->pila[count($this->pila) - 1];
    }


    private function RegistrarPaso(
        int $paso,
        int $estadoActual,
        Token $token,
        int $tokenEfectivo,
        ?int $estadoSiguiente
    ): void {
        if (!$this->seguimientoActivo) {
            return;
        }

        $this->seguimiento[] = [
            'paso' => $paso,
            'estadoActual' => $estadoActual,
            'token' => $tokenEfectivo,
            'nombreToken' => self::NombreToken($tokenEfectivo),
            'lexema' => $token->lexema,
            'linea' => $token->linea,
            'columna' => $token->columna,
            'estadoSiguiente' => $estadoSiguiente,
            'pila' => array_map(
                fn (array $entrada): int => $entrada['retorno'],
                $this->pila
            )
        ];
    }


    private function CrearError(
        string $tipo,
        Token $token,
        string $descripcion
    ): array {
        $esperados = $this->TokensEsperados($this->estadoActual);
        $nombre = self::NombreToken($token->token);
        $lexema = $token->lexema === null
            ? 'null'
            : "'{$token->lexema}'";
        $listaEsperados = empty($esperados)
            ? 'ninguno'
            : implode(', ', $esperados);

        /* Lo que encontró, como lo escribió el usuario. */
        $encontrado = $token->token === FIN ? 'el final del archivo' : "'{$token->lexema}'";
        $mensaje = $tipo === 'lexico'
            ? sprintf('Error lexico en linea %d, columna %d: %s no es valido en DOMUS. %s',
                $token->linea, $token->columna, $encontrado, $descripcion)
            : sprintf('Error sintactico en linea %d, columna %d: se encontro %s. %s',
                $token->linea, $token->columna, $encontrado, $descripcion);

        return [
            'tipo' => $tipo,
            'linea' => $token->linea,
            'columna' => $token->columna,
            'estado' => $this->estadoActual,
            'token' => $token->token,
            'nombreToken' => $nombre,
            'lexema' => $token->lexema,
            'esperados' => $esperados,
            'descripcion' => $descripcion,
            'mensaje' => rtrim($mensaje),

            /* Lo técnico (estado del autómata y tokens válidos), aparte. */
            'detalle' => sprintf(
                'estado %d del automata, token %s (%s); tokens validos: %s',
                $this->estadoActual,
                $nombre,
                $lexema,
                $listaEsperados
            )
        ];
    }


    private function TokensEsperados(int $estado): array
    {
        $tokens = array_keys($this->transiciones[$estado] ?? []);

        return array_map(
            fn (int $token): string => self::NombreToken($token),
            $tokens
        );
    }


    private function EsAccion(int $token): bool
    {
        return in_array(
            $token,
            [ENCENDER, APAGAR, ACTIVAR, DESACTIVAR, ABRIR, CERRAR, ESTADO],
            true
        );
    }


    private function EsDispositivo(int $token): bool
    {
        return in_array(
            $token,
            [LUZ, VENTILADOR, CAMARA, PUERTA, SENSOR],
            true
        );
    }


    /*
     * Ayuda cuando una palabra aparece en un nivel que no le
     * corresponde.
     */
    private function PistaFueraDeLugar(int $estado, Token $token): string
    {
        if (
            $this->EsAccion($token->token) ||
            in_array($token->token, [VELOCIDAD, SI, CUANDO], true)
        ) {
            return " (las instrucciones van dentro de 'controlar { }')";
        }

        if ($this->EsDispositivo($token->token)) {
            return ' (los dispositivos se declaran dentro de un espacio)';
        }

        if ($token->token === ID && in_array($estado, [0, 3, 4], true)) {
            return ' (los espacios van dentro de un piso)';
        }

        return '';
    }


    private function PalabraRemovida(
        int $estado,
        Token $token,
        ?Token $anterior
    ): ?string {
        $candidato = null;

        if (
            $token->token === ID &&
            in_array($estado, [0, 3, 4, 10, 45], true)
        ) {
            /* casa MiCasa { }    (nivel del programa o del edificio) */
            $candidato = $token;

        } elseif (
            $estado === 34 &&
            $anterior !== null &&
            $anterior->token === ID
        ) {
            /* regla r { }    (dentro de 'controlar') */
            $candidato = $anterior;
        }

        if ($candidato === null) {
            return null;
        }

        return self::REMOVIDAS[$candidato->lexema] ?? null;
    }


    private function DescribirError(
        int $estado,
        Token $token,
        ?Token $anterior
    ): string {

        $removida = $this->PalabraRemovida($estado, $token, $anterior);

        if ($removida !== null) {
            return $removida;
        }

        if ($token->token === FIN) {
            return $this->DescribirErrorFin($estado);
        }

        $tope = $this->TopePila();

        /*
         * Errores de paréntesis y llaves
         */
        if (
            $token->token === CPAR &&
            in_array($estado, [41, 43], true)
        ) {
            return 'Hay un parentesis de cierre sin su parentesis de apertura.';
        }

        if (
            $token->token === ALLAVE &&
            $tope !== null &&
            $tope['cierra'] === CPAR
        ) {
            return 'Falta cerrar un parentesis de la condicion antes de la llave {.';
        }

        if ($token->token === CONTROLAR && $estado === 4) {
            return "Solo puede haber un bloque 'controlar' por edificio.";
        }

        /*
         * Un solo '=' en una comparacion
         */
        $sugerencia = '';

        if (
            $token->token === IGUAL &&
            in_array($estado, [37, 38], true)
        ) {
            $sugerencia = " Quiso decir '=='?";
        }

        $pista = $this->PistaFueraDeLugar($estado, $token);

        return match ($estado) {
            0 => "El programa debe comenzar con la palabra reservada edificio "
                . "(solo se define 'edificio')." . $pista,
            1 => 'Despues de edificio debe aparecer su nombre (identificador o numero).',
            2 => 'Despues del nombre del edificio debe aparecer la llave de apertura {.',
            3 => "El edificio solo admite 'piso', 'controlar' o la llave de cierre }."
                . $pista,
            4 => "El edificio solo admite 'piso' o la llave de cierre }."
                . $pista,
            5 => 'Despues de piso debe aparecer su numero o nombre.',
            6 => 'Despues del nombre del piso debe aparecer la llave de apertura {.',
            7 => 'El piso solo admite espacios (por ejemplo: salon A201 { }) '
                . 'o la llave de cierre }.' . $pista,
            8 => 'Despues del tipo de espacio debe aparecer su nombre o la llave {.',
            9 => 'Despues del nombre del espacio debe aparecer la llave de apertura {.',
            10 => 'El espacio solo admite dispositivos (luz, ventilador, camara, '
                . 'puerta, sensor) o la llave de cierre }.' . $pista,
            11, 13 => 'Despues del tipo de dispositivo debe aparecer su nombre.',
            12 => 'La declaracion del dispositivo debe terminar con punto y coma.',
            14 => 'Despues del nombre del sensor debe aparecer ; o = valor;.',
            15 => 'El valor del sensor debe ser un identificador, un numero o una cadena.',
            16 => "Despues de 'controlar' debe aparecer la llave de apertura {.",
            17, 18 => 'Se esperaba una instruccion (accion, velocidad, si, cuando o '
                . 'asignacion a un sensor) o la llave de cierre }.',
            19 => 'Despues de la accion debe aparecer el objetivo: un nombre '
                . 'o todo, luces, ventiladores, camaras, puertas, sensores.',
            20 => 'Despues del objetivo se esperaba \'en\' o punto y coma.',
            22 => 'Despues del objetivo colectivo se esperaba \'en\' o punto y coma.',
            24 => 'Despues del espacio se esperaba punto y coma.',
            23, 29 => "Despues de 'en' debe aparecer el nombre del espacio.",
            26 => 'Despues de velocidad debe aparecer el nombre del ventilador.',
            27 => 'Despues del ventilador se esperaba \'en\' o =.',
            30 => 'Despues del espacio se esperaba =.',
            32 => 'El valor asignado debe ser un identificador, un numero o una cadena.',
            33 => 'La sentencia debe terminar con punto y coma.',
            34 => 'Despues del sensor se esperaba = (asignacion).',
            36 => 'Se esperaba un operando (sensor, numero o cadena) o un parentesis (.',
            37, 38 => 'Se esperaba un operador de comparacion (>, <, >=, <=, ==, !=).'
                . $sugerencia,
            40 => 'Despues del operador debe aparecer un operando (sensor, numero o cadena).',
            41, 43 => 'Despues de la comparacion se esperaba \'y\', \'o\', ) o la llave { del bloque.',
            44 => "Despues de 'sino' debe aparecer la llave { o un nuevo 'si'.",
            45 => 'No se permite codigo adicional despues de cerrar el edificio; '
                . 'solo puede seguir otro edificio.',
            default => 'Esta palabra o simbolo no corresponde en este lugar.'
        };
    }


    private function DescribirErrorFin(int $estado): string
    {
        return match ($estado) {
            0 => 'La entrada esta vacia; falta el bloque edificio.',
            1 => 'Falta el nombre del edificio.',
            2, 6, 9, 16 => 'Falta la llave de apertura del bloque.',
            3, 4, 7, 10, 17, 18 => 'Falta cerrar el bloque con una llave }.',
            5 => 'Falta el numero o nombre del piso.',
            8 => 'Falta el nombre del espacio o su llave de apertura.',
            11, 13 => 'Falta el nombre del dispositivo.',
            12, 14, 33 => 'Falta el punto y coma al final de la sentencia.',
            15, 32 => 'Falta el valor.',
            19 => 'Falta el objetivo de la accion.',
            20, 22, 24 => 'Falta el punto y coma al final de la instruccion.',
            23, 29 => "Falta el nombre del espacio despues de 'en'.",
            26 => 'Falta el ventilador de la propiedad velocidad.',
            27, 30, 34 => 'Falta el operador = de la asignacion.',
            36, 40 => 'Falta un operando en la condicion.',
            37, 38 => 'Falta el operador de comparacion en la condicion.',
            41, 43 => 'Falta la llave { del bloque despues de la condicion.',
            44 => "Falta la llave { o el nuevo 'si' despues de 'sino'.",
            default => 'El programa termino antes de completar la estructura esperada.'
        };
    }
}
