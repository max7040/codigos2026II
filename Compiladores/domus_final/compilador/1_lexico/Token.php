<?php

/* ============================================================
 * CLASE TOKEN
 *
 * Cada llamada a getToken() devuelve un objeto Token.
 * ============================================================
 */

class Token
{
    public int $token;
    public ?string $lexema;
    public int $linea;
    public int $columna;


    public function __construct(
        int $token,
        ?string $lexema,
        int $linea,
        int $columna
    ) {
        $this->token = $token;
        $this->lexema = $lexema;
        $this->linea = $linea;
        $this->columna = $columna;
    }


    public function Mostrar(): void
    {
        echo "Token(" . $this->token . ") \t";

        echo "Lexema(" .
            ($this->lexema ?? 'null')
            . ") \t";

        echo "Linea(" . $this->linea . ") \t";

        echo "Columna(" . $this->columna . ")";

        echo PHP_EOL;
    }
}
