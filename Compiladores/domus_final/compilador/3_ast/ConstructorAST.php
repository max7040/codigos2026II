<?php

/* ============================================================
 * CONSTRUCTOR DEL AST
 *
 * Recorre los tokens de un programa DOMUS y arma el árbol
 * (clases de AST.php) con descenso recursivo: una función
 * por cada construcción del lenguaje.
 *
 * Se ejecuta DESPUÉS de que el AnalizadorSintactico aceptó el
 * programa, así que no repite sus mensajes de error: si
 * encuentra algo inesperado lanza una excepción, porque
 * significaría que ambas fases no están de acuerdo.
 *
 * Gramática que sigue (la misma que acepta la tabla de
 * transiciones):
 *
 *   programa     → edificio*
 *   edificio     → 'edificio' nombre '{' (piso | controlar)* '}'
 *   piso         → 'piso' nombre '{' espacio* '}'
 *   espacio      → ID [nombre] '{' dispositivo* '}'
 *   dispositivo  → (luz|ventilador|camara|puerta) ID ';'
 *                | 'sensor' ID ['=' literal] ';'
 *   controlar    → 'controlar' bloque
 *   bloque       → '{' instruccion* '}'
 *   instruccion  → accion | velocidad | asignacion | si | cuando
 *   accion       → ACCION (nombre | colectivo) ['en' nombre] ';'
 *   velocidad    → 'velocidad' nombre ['en' nombre] '=' literal ';'
 *   asignacion   → nombre '=' literal ';'
 *   si           → 'si' condicion bloque ['sino' (si | bloque)]
 *   cuando       → 'cuando' condicion bloque
 *   condicion    → terminoY ('o' terminoY)*
 *   terminoY     → comparacion ('y' comparacion)*
 *   comparacion  → '(' condicion ')' | operando OPREL operando
 *   operando     → NUM | CADENA | nombre
 *   nombre       → ID | NUM          (la ubicación se da con 'en')
 *
 * Precedencia: 'y' se agrupa antes que 'o', como en la lógica
 * habitual:  a o b y c  =  a o (b y c).
 * Los ';' sueltos se ignoran, igual que en el autómata.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/../1_lexico/Token.php';
require_once __DIR__ . '/../1_lexico/Tokenizador.php';
require_once __DIR__ . '/../2_sintactico/AnalizadorSintactico.php';
require_once __DIR__ . '/AST.php';


class ConstructorAST
{
    private const ACCIONES = [ENCENDER, APAGAR, ACTIVAR, DESACTIVAR, ABRIR, CERRAR, ESTADO];

    private const COLECTIVOS = [TODO, LUCES, VENTILADORES, CAMARAS, PUERTAS, SENSORES];

    private const DISPOSITIVOS = [LUZ, VENTILADOR, CAMARA, PUERTA, SENSOR];

    private const COMPARADORES = [MAYOR, MENOR, MAYORIGUAL, MENORIGUAL, IGUALIGUAL, DIFERENTE];

    private Tokenizador $tokenizador;

    /** @var Token[] */
    private array $tokens = [];

    private int $pos = 0;


    public function __construct(Tokenizador $tokenizador)
    {
        $this->tokenizador = $tokenizador;
    }


    public function Construir(): NodoPrograma
    {
        $this->tokens = [];
        $this->pos = 0;

        while (true) {
            $token = $this->tokenizador->getToken();
            $this->tokens[] = $token;

            if ($token->token === FIN || $token->token === ERROR) {
                break;
            }
        }

        $edificios = [];

        while (!$this->Es(FIN)) {
            if ($this->Es(PCOMA)) {
                $this->Avanzar();
                continue;
            }
            $edificios[] = $this->Edificio();
        }

        return new NodoPrograma($edificios);
    }


    /* ---------------- estructura ---------------- */

    private function Edificio(): NodoEdificio
    {
        $inicio = $this->Esperar(EDIFICIO);
        $nombre = $this->Esperar(ID, NUM)->lexema;
        $this->Esperar(ALLAVE);

        $pisos = [];
        $controlar = null;

        while (!$this->Es(CLLAVE)) {
            if ($this->Es(PCOMA)) {
                $this->Avanzar();
            } elseif ($this->Es(CONTROLAR)) {
                $this->Avanzar();
                $controlar = $this->Bloque();
            } else {
                $pisos[] = $this->Piso();
            }
        }
        $this->Esperar(CLLAVE);

        return new NodoEdificio($nombre, $pisos, $controlar, $inicio->linea, $inicio->columna);
    }


    private function Piso(): NodoPiso
    {
        $inicio = $this->Esperar(PISO);
        $nombre = $this->Esperar(ID, NUM)->lexema;
        $this->Esperar(ALLAVE);

        $espacios = [];

        while (!$this->Es(CLLAVE)) {
            if ($this->Es(PCOMA)) {
                $this->Avanzar();
            } else {
                $espacios[] = $this->Espacio();
            }
        }
        $this->Esperar(CLLAVE);

        return new NodoPiso($nombre, $espacios, $inicio->linea, $inicio->columna);
    }


    private function Espacio(): NodoEspacio
    {
        $inicio = $this->Esperar(ID);
        $tipo = $inicio->lexema;
        $nombre = $tipo;

        if ($this->Es(ID, NUM)) {
            $nombre = $this->Avanzar()->lexema;
        }
        $this->Esperar(ALLAVE);

        $dispositivos = [];

        while (!$this->Es(CLLAVE)) {
            if ($this->Es(PCOMA)) {
                $this->Avanzar();
            } else {
                $dispositivos[] = $this->Dispositivo();
            }
        }
        $this->Esperar(CLLAVE);

        return new NodoEspacio($tipo, $nombre, $dispositivos, $inicio->linea, $inicio->columna);
    }


    private function Dispositivo(): NodoDispositivo
    {
        $tipo = $this->Esperar(...self::DISPOSITIVOS);
        $nombre = $this->Esperar(ID)->lexema;
        $valorInicial = null;

        if ($tipo->token === SENSOR && $this->Es(IGUAL)) {
            $this->Avanzar();
            $valorInicial = $this->Literal();
        }
        $this->Esperar(PCOMA);

        return new NodoDispositivo(
            $tipo->token,
            $tipo->lexema,
            $nombre,
            $valorInicial,
            $tipo->linea,
            $tipo->columna
        );
    }


    /* ---------------- instrucciones ---------------- */

    private function Bloque(): NodoBloque
    {
        $inicio = $this->Esperar(ALLAVE);
        $instrucciones = [];

        while (!$this->Es(CLLAVE)) {
            if ($this->Es(PCOMA)) {
                $this->Avanzar();
                continue;
            }
            $instrucciones[] = $this->Instruccion();
        }
        $this->Esperar(CLLAVE);

        return new NodoBloque($instrucciones, $inicio->linea, $inicio->columna);
    }


    private function Instruccion(): Nodo
    {
        $actual = $this->Actual();

        return match (true) {
            in_array($actual->token, self::ACCIONES, true) => $this->Accion(),
            $actual->token === VELOCIDAD => $this->Velocidad(),
            $actual->token === SI => $this->Si(),
            $actual->token === CUANDO => $this->Cuando(),
            $actual->token === ID => $this->Asignacion(),
            default => $this->Inesperado()
        };
    }


    private function Accion(): NodoAccion
    {
        $accion = $this->Esperar(...self::ACCIONES);

        if ($this->Es(...self::COLECTIVOS)) {
            $tok = $this->Avanzar();
            $objetivo = new NodoColectivo($tok->token, $tok->lexema, $tok->linea, $tok->columna);
        } else {
            $objetivo = $this->Nombre();
        }

        $espacio = $this->EnEspacio();
        $this->Esperar(PCOMA);

        return new NodoAccion(
            $accion->token,
            $accion->lexema,
            $objetivo,
            $espacio,
            $accion->linea,
            $accion->columna
        );
    }


    private function Velocidad(): NodoVelocidad
    {
        $inicio = $this->Esperar(VELOCIDAD);
        $dispositivo = $this->Nombre();
        $espacio = $this->EnEspacio();
        $this->Esperar(IGUAL);
        $valor = $this->Literal();
        $this->Esperar(PCOMA);

        return new NodoVelocidad($dispositivo, $espacio, $valor, $inicio->linea, $inicio->columna);
    }


    private function Asignacion(): NodoAsignacion
    {
        $destino = $this->Nombre();
        $this->Esperar(IGUAL);
        $valor = $this->Literal();
        $this->Esperar(PCOMA);

        return new NodoAsignacion($destino, $valor, $destino->linea, $destino->columna);
    }


    private function Si(): NodoSi
    {
        $inicio = $this->Esperar(SI);
        $condicion = $this->Condicion();
        $entonces = $this->Bloque();
        $sino = null;

        if ($this->Es(SINO)) {
            $this->Avanzar();
            $sino = $this->Es(SI) ? $this->Si() : $this->Bloque();
        }

        return new NodoSi($condicion, $entonces, $sino, $inicio->linea, $inicio->columna);
    }


    private function Cuando(): NodoCuando
    {
        $inicio = $this->Esperar(CUANDO);
        $condicion = $this->Condicion();
        $cuerpo = $this->Bloque();

        return new NodoCuando($condicion, $cuerpo, $inicio->linea, $inicio->columna);
    }


    /* 'en' nombre  (opcional): un espacio, o un piso para los colectivos */
    private function EnEspacio(): ?NodoNombre
    {
        if (!$this->Es(EN)) {
            return null;
        }
        $this->Avanzar();

        return $this->Nombre();
    }


    /* ---------------- condiciones ---------------- */

    private function Condicion(): Nodo
    {
        $izquierda = $this->TerminoY();

        while ($this->EsConector('o')) {
            $tok = $this->Avanzar();
            $derecha = $this->TerminoY();
            $izquierda = new NodoLogico('o', $izquierda, $derecha, $tok->linea, $tok->columna);
        }

        return $izquierda;
    }


    private function TerminoY(): Nodo
    {
        $izquierda = $this->Comparacion();

        while ($this->EsConector('y')) {
            $tok = $this->Avanzar();
            $derecha = $this->Comparacion();
            $izquierda = new NodoLogico('y', $izquierda, $derecha, $tok->linea, $tok->columna);
        }

        return $izquierda;
    }


    private function Comparacion(): Nodo
    {
        if ($this->Es(APAR)) {
            $this->Avanzar();
            $condicion = $this->Condicion();
            $this->Esperar(CPAR);
            return $condicion;
        }

        $izquierda = $this->Operando();
        $operador = $this->Esperar(...self::COMPARADORES);
        $derecha = $this->Operando();

        return new NodoComparacion(
            $operador->lexema,
            $izquierda,
            $derecha,
            $operador->linea,
            $operador->columna
        );
    }


    /*
     * Un número o una cadena es un Literal; un nombre es un
     * Nombre.
     */
    private function Operando(): NodoNombre|NodoLiteral
    {
        if ($this->Es(ID)) {
            return $this->Nombre();
        }

        return $this->Literal();
    }


    /*
     * 'y' y 'o' llegan como ID (son palabras contextuales: el
     * AnalizadorSintactico los convierte según el estado). Aquí
     * solo se consultan después de una comparación completa,
     * donde no pueden ser otra cosa.
     */
    private function EsConector(string $palabra): bool
    {
        $actual = $this->Actual();
        $token = $palabra === 'y' ? Y : O;

        if ($actual->token === $token) {
            return true;
        }

        return $actual->token === ID
            && $this->tokenizador->getTablaLexica()->Normalizar($actual->lexema) === $palabra;
    }


    /* ---------------- hojas ---------------- */

    private function Nombre(): NodoNombre
    {
        $token = $this->Esperar(ID, NUM);

        return new NodoNombre($token->lexema, $token->linea, $token->columna);
    }


    private function Literal(): NodoLiteral
    {
        $tok = $this->Esperar(NUM, CADENA, ID);

        $tipo = match ($tok->token) {
            NUM => 'numero',
            CADENA => 'cadena',
            ID => 'identificador'
        };

        return new NodoLiteral($tipo, $tok->lexema, $tok->linea, $tok->columna);
    }


    /* ---------------- lectura de tokens ---------------- */

    private function Actual(): Token
    {
        return $this->tokens[$this->pos] ?? $this->tokens[count($this->tokens) - 1];
    }


    private function Avanzar(): Token
    {
        $token = $this->Actual();

        if ($token->token !== FIN) {
            $this->pos++;
        }

        return $token;
    }


    private function Es(int ...$tokens): bool
    {
        return in_array($this->Actual()->token, $tokens, true);
    }


    /* Consume el token actual si es uno de los indicados. */
    private function Esperar(int ...$tokens): Token
    {
        if (!$this->Es(...$tokens)) {
            $this->Inesperado();
        }

        return $this->Avanzar();
    }


    private function Inesperado(): never
    {
        $tok = $this->Actual();

        throw new RuntimeException(sprintf(
            'ConstructorAST: token inesperado %s (%s) en linea %d, columna %d. '
            . 'El programa debe pasar antes por el AnalizadorSintactico.',
            AnalizadorSintactico::NombreToken($tok->token),
            $tok->lexema ?? 'null',
            $tok->linea,
            $tok->columna
        ));
    }
}
