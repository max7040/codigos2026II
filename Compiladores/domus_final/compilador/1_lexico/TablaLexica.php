<?php

require_once __DIR__ . '/Tokens.php';

/* ============================================================
 * CLASE TABLA LEXICA
 *
 * Contiene los lexemas que forman parte de la definicion
 * fija del lenguaje DOMUS.
 *
 * Tipos de lexema:
 *
 * palabra_reservada    no puede usarse como nombre
 * palabra_contextual   'y' y 'o': solo son operadores dentro de
 *                      una condicion; fuera de ella son nombres
 *                      validos (el AnalizadorSintactico decide)
 * simbolo / operador / separador
 * ============================================================
 */

class TablaLexica
{
    /*
     * Las palabras clave se reconocen sin tildes:
     * camara = cámara, ventilador, camaras = cámaras, etc.
     */
    private const ACENTOS = [
        'á' => 'a',
        'é' => 'e',
        'í' => 'i',
        'ó' => 'o',
        'ú' => 'u',
        'ü' => 'u'
    ];

    private array $porToken = [];
    private array $porLexema = [];

    public function __construct()
    {
        /* Estructura del edificio */
        $this->Agregar(EDIFICIO,     'edificio',     'palabra_reservada');
        $this->Agregar(PISO,         'piso',         'palabra_reservada');
        $this->Agregar(CONTROLAR,     'controlar',     'palabra_reservada');

        /* Dispositivos */
        $this->Agregar(LUZ,          'luz',          'palabra_reservada');
        $this->Agregar(VENTILADOR,   'ventilador',   'palabra_reservada');
        $this->Agregar(CAMARA,       'camara',       'palabra_reservada');
        $this->Agregar(PUERTA,       'puerta',       'palabra_reservada');
        $this->Agregar(SENSOR,       'sensor',       'palabra_reservada');

        /* Acciones */
        $this->Agregar(ENCENDER,     'encender',     'palabra_reservada');
        $this->Agregar(APAGAR,       'apagar',       'palabra_reservada');
        $this->Agregar(ACTIVAR,      'activar',      'palabra_reservada');
        $this->Agregar(DESACTIVAR,   'desactivar',   'palabra_reservada');
        $this->Agregar(ABRIR,        'abrir',        'palabra_reservada');
        $this->Agregar(CERRAR,       'cerrar',       'palabra_reservada');
        $this->Agregar(ESTADO,       'estado',       'palabra_reservada');

        /* Propiedad, ubicacion y estructuras de control */
        $this->Agregar(VELOCIDAD,    'velocidad',    'palabra_reservada');
        $this->Agregar(EN,           'en',           'palabra_reservada');
        $this->Agregar(SI,           'si',           'palabra_reservada');
        $this->Agregar(SINO,         'sino',         'palabra_reservada');
        $this->Agregar(CUANDO,       'cuando',       'palabra_reservada');

        /* Objetivos colectivos */
        $this->Agregar(TODO,         'todo',         'palabra_reservada');
        $this->Agregar(LUCES,        'luces',        'palabra_reservada');
        $this->Agregar(VENTILADORES, 'ventiladores', 'palabra_reservada');
        $this->Agregar(CAMARAS,      'camaras',      'palabra_reservada');
        $this->Agregar(PUERTAS,      'puertas',      'palabra_reservada');
        $this->Agregar(SENSORES,     'sensores',     'palabra_reservada');

        /* Conectores logicos */
        $this->Agregar(Y,            'y',            'palabra_contextual');
        $this->Agregar(O,            'o',            'palabra_contextual');

        /* Simbolos */
        $this->Agregar(ALLAVE,       '{',            'simbolo');
        $this->Agregar(CLLAVE,       '}',            'simbolo');
        $this->Agregar(APAR,         '(',            'simbolo');
        $this->Agregar(CPAR,         ')',            'simbolo');

        /* Operadores */
        $this->Agregar(IGUAL,        '=',            'operador');
        $this->Agregar(MAYOR,        '>',            'operador');
        $this->Agregar(MENOR,        '<',            'operador');
        $this->Agregar(MAYORIGUAL,   '>=',           'operador');
        $this->Agregar(MENORIGUAL,   '<=',           'operador');
        $this->Agregar(IGUALIGUAL,   '==',           'operador');
        $this->Agregar(DIFERENTE,    '!=',           'operador');

        /* Separadores */
        $this->Agregar(PCOMA,        ';',            'separador');
        $this->Agregar(COMA,         ',',            'separador');
    }


    private function Agregar(
        int $token,
        string $lexema,
        string $tipo
    ): void {

        $dato = [
            'token'  => $token,
            'lexema' => $lexema,
            'tipo'   => $tipo
        ];

        /*
         * Índice por TOKEN
         *
         * Ejemplo:
         *
         * $porToken[EDIFICIO]
         */
        $this->porToken[$token] = $dato;


        /*
         * Índice por LEXEMA
         *
         * Ejemplo:
         *
         * $porLexema['edificio']
         */
        $this->porLexema[$lexema] = $dato;
    }


    public function BuscarPorToken(int $token): ?array
    {
        return $this->porToken[$token] ?? null;
    }


    public function BuscarPorLexema(string $lexema): ?array
    {
        return $this->porLexema[$lexema] ?? null;
    }


    public function ExisteLexema(string $lexema): bool
    {
        return isset($this->porLexema[$lexema]);
    }


    /*
     * Quita las tildes de un lexema para compararlo con las
     * palabras clave.
     *
     * Ejemplo:
     *
     * 'cámara' => 'camara'
     */
    public function Normalizar(string $lexema): string
    {
        return strtr($lexema, self::ACENTOS);
    }


    /*
     * Busca el lexema válido MÁS LARGO que exista
     * en la TablaLexica desde una posición determinada.
     *
     * Esto permite reconocer:
     *
     * =
     * ==
     * !=
     * <
     * <=
     * >
     * >=
     */
    public function BuscarLexemaMasLargo(
        string $codigo,
        int $posicion
    ): ?array {

        $encontrado = null;

        foreach ($this->porLexema as $lexema => $datos) {

            /*
             * Las palabras reservadas formadas por letras
             * se reconocen previamente en el Tokenizador.
             *
             * Aquí nos interesan principalmente los
             * lexemas fijos:
             *
             * (
             * )
             * {
             * }
             * =
             * ==
             * ;
             * .
             * etc.
             */
            if (ctype_alpha($lexema[0])) {
                continue;
            }

            $longitud = strlen($lexema);

            $fragmento = substr(
                $codigo,
                $posicion,
                $longitud
            );

            if ($fragmento === $lexema) {

                if (
                    $encontrado === null ||
                    $longitud > $encontrado['longitud']
                ) {

                    $encontrado = [
                        'token'    => $datos['token'],
                        'lexema'   => $lexema,
                        'tipo'     => $datos['tipo'],
                        'longitud' => $longitud
                    ];
                }
            }
        }

        return $encontrado;
    }


    public function getTabla(): array
    {
        return $this->porToken;
    }
}
