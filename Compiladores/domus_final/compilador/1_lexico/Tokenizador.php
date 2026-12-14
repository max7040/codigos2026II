<?php

require_once __DIR__ . '/Tokens.php';
require_once __DIR__ . '/Token.php';
require_once __DIR__ . '/TablaLexica.php';

/* ============================================================
 * CLASE TOKENIZADOR
 *
 * Lee el código fuente.
 *
 * Cada llamada a:
 *
 * getToken()
 *
 * devuelve UN objeto Token.
 * ============================================================
 */

class Tokenizador
{
    private string $codigo;

    private int $indice = 0;

    private int $linea = 1;

    private int $columna = 1;

    /* Lo leído de una cadena que no se cerró (para el mensaje de error). */
    private string $cadenaIncompleta = '';

    /* Lo leído de un número con más de un punto (para el mensaje de error). */
    private string $numeroIncompleto = '';

    private TablaLexica $tablaLexica;


    public function __construct(
        string $codigo,
        TablaLexica $tablaLexica
    ) {
        /*
         * Quitar la marca BOM de UTF-8 y unificar los
         * saltos de línea de Windows (\r\n) con los de Linux (\n).
         */
        if (substr($codigo, 0, 3) === "\xEF\xBB\xBF") {
            $codigo = substr($codigo, 3);
        }

        $this->codigo = str_replace("\r\n", "\n", $codigo);
        $this->tablaLexica = $tablaLexica;
    }


    /*
     * El AnalizadorSintactico necesita consultar la TablaLexica
     * para decidir si 'y' / 'o' actúan como operadores.
     */
    public function getTablaLexica(): TablaLexica
    {
        return $this->tablaLexica;
    }


    /* ========================================================
     * GET TOKEN
     * ========================================================
     */

    public function getToken(): Token
    {
        /*
         * Ignorar:
         *
         * espacios
         * tabulaciones
         * saltos de línea
         * retornos de carro
         * comentarios: // línea   # línea   y los de bloque
         */
        $this->OmitirEspacios();


        /*
         * FIN DEL CÓDIGO
         */
        if ($this->FinCodigo()) {

            return new Token(
                FIN,
                null,
                $this->linea,
                $this->columna
            );
        }


        /*
         * Guardamos dónde comienza el token.
         */
        $lineaInicial = $this->linea;

        $columnaInicial = $this->columna;


        $caracter = $this->CaracterActual();


        /* ====================================================
         * IDENTIFICADOR O PALABRA RESERVADA
         * ====================================================
         */

        if ($this->EsLetra($caracter)) {

            $lexema = $this->LeerIdentificador();


            /*
             * Primero buscamos si el lexema está definido
             * dentro de TablaLexica (sin tildes).
             */
            $elemento =
                $this->tablaLexica
                     ->BuscarPorLexema(
                         $this->tablaLexica->Normalizar($lexema)
                     );


            /*
             * Si existe, es una palabra reservada.
             *
             * 'y' y 'o' son palabras contextuales: aquí se
             * devuelven como ID, y el AnalizadorSintactico las
             * convierte en operador solo donde corresponde.
             */
            if (
                $elemento !== null &&
                $elemento['tipo'] !== 'palabra_contextual'
            ) {

                return new Token(
                    $elemento['token'],
                    $lexema,
                    $lineaInicial,
                    $columnaInicial
                );
            }


            /*
             * Si no es palabra reservada,
             * entonces es un identificador.
             */
            return new Token(
                ID,
                $lexema,
                $lineaInicial,
                $columnaInicial
            );
        }


        /* ====================================================
         * NÚMERO
         *
         * Puede llevar signo negativo: -5
         * ====================================================
         */

        if (
            ctype_digit($caracter) ||
            (
                $caracter === '-' &&
                ctype_digit($this->CaracterSiguiente())
            )
        ) {

            $lexema = $this->LeerNumero();


            /*
             * Si LeerNumero devuelve null,
             * el número tiene un formato incorrecto.
             */
            if ($lexema === null) {

                return new Token(
                    ERROR,
                    $this->numeroIncompleto,
                    $lineaInicial,
                    $columnaInicial
                );
            }


            return new Token(
                NUM,
                $lexema,
                $lineaInicial,
                $columnaInicial
            );
        }


        /* ====================================================
         * CADENA
         *
         * Ejemplo:
         *
         * "Hola mundo"
         * ====================================================
         */

        if ($caracter === '"') {

            $lexema = $this->LeerCadena();


            /*
             * Si no se encontró la comilla final
             * (antes del salto de línea).
             * El lexema es lo que se alcanzó a leer, con su comilla:
             * así el mensaje de error lo muestra.
             */
            if ($lexema === null) {

                return new Token(
                    ERROR,
                    '"' . $this->cadenaIncompleta,
                    $lineaInicial,
                    $columnaInicial
                );
            }


            return new Token(
                CADENA,
                $lexema,
                $lineaInicial,
                $columnaInicial
            );
        }


        /* ====================================================
         * LEXEMA FIJO
         *
         * (
         * )
         * {
         * }
         * =
         * ==
         * !=
         * <
         * <=
         * >
         * >=
         * ;
         * ,
         * ====================================================
         */

        $elemento = $this->LeerLexemaFijo();


        if ($elemento !== null) {

            return new Token(
                $elemento['token'],
                $elemento['lexema'],
                $lineaInicial,
                $columnaInicial
            );
        }


        /* ====================================================
         * CARÁCTER DESCONOCIDO
         * ====================================================
         */

        /*
         * Comentario de bloque sin cerrar (OmitirEspacios lo dejó):
         * todo lo que sigue es comentario, así que se consume hasta el final.
         */
        if ($this->Coincide('/*')) {

            while (!$this->FinCodigo()) {
                $this->Avanzar();
            }

            return new Token(ERROR, '/*', $lineaInicial, $columnaInicial);
        }


        $lexema = $caracter;

        $this->Avanzar();


        return new Token(
            ERROR,
            $lexema,
            $lineaInicial,
            $columnaInicial
        );
    }


    /* ========================================================
     * OMITIR ESPACIOS EN BLANCO Y COMENTARIOS
     *
     * Comentarios permitidos:
     *
     * // hasta el final de la línea
     * #  hasta el final de la línea
     * de bloque (abren con barra-asterisco y cierran con
     * asterisco-barra) que pueden ocupar varias líneas
     *
     * Si un comentario de bloque no se cierra, no se consume:
     * el '/' llegará a getToken() como carácter desconocido.
     * ========================================================
     */

    private function OmitirEspacios(): void
    {
        while (!$this->FinCodigo()) {

            $caracter = $this->CaracterActual();


            /*
             * Espacio en blanco
             */
            if (ctype_space($caracter)) {

                $this->Avanzar();

                continue;
            }


            /*
             * Comentario de línea
             */
            if ($this->Coincide('//') || $caracter === '#') {

                while (
                    !$this->FinCodigo() &&
                    $this->CaracterActual() !== "\n"
                ) {
                    $this->Avanzar();
                }

                continue;
            }


            /*
             * Comentario de bloque
             */
            if ($this->Coincide('/*')) {

                $fin = strpos(
                    $this->codigo,
                    '*/',
                    $this->indice + 2
                );

                /*
                 * Sin cierre: se deja el '/' para que
                 * getToken() lo reporte como ERROR.
                 */
                if ($fin === false) {
                    break;
                }

                while ($this->indice < $fin + 2) {
                    $this->Avanzar();
                }

                continue;
            }


            break;
        }
    }


    /* ========================================================
     * LEER IDENTIFICADOR
     *
     * Regla actual:
     *
     * comienza con letra o guion bajo
     * después puede contener letras, números o guion bajo
     * (las letras pueden llevar tilde o ser ñ)
     *
     * Ejemplos:
     *
     * principal
     * A201
     * baño
     * piso1
     * ========================================================
     */

    private function LeerIdentificador(): string
    {
        $lexema = '';


        while (!$this->FinCodigo()) {

            $caracter = $this->CaracterActual();


            if (
                !$this->EsLetra($caracter) &&
                !$this->EsNumero($caracter)
            ) {
                break;
            }


            $lexema .= $caracter;


            $this->Avanzar();
        }


        return $lexema;
    }


    /* ========================================================
     * LEER NÚMERO
     *
     * Permite:
     *
     * 10
     * 120
     * 3.14
     * -5
     *
     * No permite:
     *
     * 12.4.5
     *
     * El punto solo forma parte del número si le sigue un
     * dígito.
     * ========================================================
     */

    private function LeerNumero(): ?string
    {
        $lexema = '';

        $cantidadPuntos = 0;


        /*
         * Signo negativo
         */
        if ($this->CaracterActual() === '-') {

            $lexema .= '-';

            $this->Avanzar();
        }


        while (!$this->FinCodigo()) {

            $caracter = $this->CaracterActual();


            /*
             * Dígito
             */
            if (ctype_digit($caracter)) {

                $lexema .= $caracter;

                $this->Avanzar();

                continue;
            }


            /*
             * Punto decimal (solo si le sigue un dígito)
             */
            if (
                $caracter === '.' &&
                ctype_digit($this->CaracterSiguiente())
            ) {

                $cantidadPuntos++;


                /*
                 * Solo permitimos un punto decimal.
                 */
                if ($cantidadPuntos > 1) {

                    /*
                     * Se consume el resto del número (dígitos y puntos)
                     * y se guarda lo leído para el mensaje de error.
                     */
                    while (
                        !$this->FinCodigo() &&
                        (ctype_digit($this->CaracterActual()) || $this->CaracterActual() === '.')
                    ) {
                        $lexema .= $this->CaracterActual();
                        $this->Avanzar();
                    }

                    $this->numeroIncompleto = $lexema;

                    return null;
                }


                $lexema .= $caracter;

                $this->Avanzar();

                continue;
            }


            break;
        }


        return $lexema;
    }


    /* ========================================================
     * LEER CADENA
     *
     * Ejemplo:
     *
     * "Hola mundo"
     *
     * La cadena debe cerrarse en la misma línea.
     * ========================================================
     */

    private function LeerCadena(): ?string
    {
        /*
         * Consumir comilla inicial.
         */
        $this->Avanzar();


        $lexema = '';


        while (!$this->FinCodigo()) {

            $caracter = $this->CaracterActual();


            /*
             * Comilla de cierre.
             */
            if ($caracter === '"') {

                $this->Avanzar();

                return $lexema;
            }


            /*
             * Una cadena no puede ocupar varias líneas.
             */
            if ($caracter === "\n") {

                $this->cadenaIncompleta = $lexema;
                return null;
            }


            $lexema .= $caracter;


            $this->Avanzar();
        }


        /*
         * Se llegó al final del código
         * sin encontrar la comilla final.
         */
        $this->cadenaIncompleta = $lexema;
        return null;
    }


    /* ========================================================
     * LEER LEXEMA FIJO
     *
     * Busca siempre el lexema válido más largo.
     * ========================================================
     */

    private function LeerLexemaFijo(): ?array
    {
        $elemento =
            $this->tablaLexica
                 ->BuscarLexemaMasLargo(
                     $this->codigo,
                     $this->indice
                 );


        if ($elemento === null) {
            return null;
        }


        /*
         * Avanzar tantos caracteres como
         * tenga el lexema encontrado.
         */
        for (
            $i = 0;
            $i < $elemento['longitud'];
            $i++
        ) {
            $this->Avanzar();
        }


        return $elemento;
    }


    /* ========================================================
     * CARÁCTER ACTUAL
     *
     * El código fuente está en UTF-8: una letra como 'ñ' o 'á'
     * ocupa 2 bytes. Se devuelve el carácter completo.
     * ========================================================
     */

    private function CaracterActual(): string
    {
        $byte = ord($this->codigo[$this->indice]);

        if ($byte >= 0xF0) {
            $longitud = 4;
        } elseif ($byte >= 0xE0) {
            $longitud = 3;
        } elseif ($byte >= 0xC0) {
            $longitud = 2;
        } else {
            $longitud = 1;
        }

        return substr($this->codigo, $this->indice, $longitud);
    }


    /* ========================================================
     * CARÁCTER SIGUIENTE (solo ASCII)
     *
     * Devuelve '' si no hay más código.
     * ========================================================
     */

    private function CaracterSiguiente(): string
    {
        return $this->codigo[$this->indice + 1] ?? '';
    }


    /* ========================================================
     * ¿EL CÓDIGO COMIENZA AQUÍ CON ESTE TEXTO?
     * ========================================================
     */

    private function Coincide(string $texto): bool
    {
        return substr(
            $this->codigo,
            $this->indice,
            strlen($texto)
        ) === $texto;
    }


    /* ========================================================
     * ES LETRA (incluye tildes, ñ y guion bajo)
     * ========================================================
     */

    private function EsLetra(string $caracter): bool
    {
        return preg_match('/^[\p{L}_]$/u', $caracter) === 1;
    }


    /* ========================================================
     * ES NÚMERO (para continuar un identificador)
     * ========================================================
     */

    private function EsNumero(string $caracter): bool
    {
        return preg_match('/^\p{N}$/u', $caracter) === 1;
    }


    /* ========================================================
     * AVANZAR UNA POSICIÓN
     * ========================================================
     */

    private function Avanzar(): void
    {
        if ($this->FinCodigo()) {
            return;
        }


        $caracter = $this->CaracterActual();


        /*
         * Si encontramos salto de línea,
         * incrementamos línea y reiniciamos columna.
         */
        if ($caracter === "\n") {

            $this->linea++;

            $this->columna = 1;

        } else {

            $this->columna++;
        }


        /*
         * Un carácter UTF-8 puede ocupar varios bytes.
         */
        $this->indice += strlen($caracter);
    }


    /* ========================================================
     * VERIFICAR FIN DEL CÓDIGO
     * ========================================================
     */

    private function FinCodigo(): bool
    {
        return
            $this->indice >= strlen($this->codigo);
    }
}
