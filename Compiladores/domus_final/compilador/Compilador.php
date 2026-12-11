<?php

/* ============================================================
 * COMPILADOR DOMUS: TODAS LAS FASES EN UNA LLAMADA
 *
 *   1. léxico        texto -> tokens
 *   2. sintáctico    tokens -> ¿cumple la gramática? (autómata de pila)
 *   3. AST           tokens -> árbol de sintaxis abstracta
 *   4. semántico     recorre el árbol, llena la tabla de símbolos
 *   5. intermedio    árbol -> código de tres direcciones
 *   6. optimización  mejora el código intermedio
 *   7. generación    código intermedio -> programa para la placa,
 *                    según su perfil (placas/*.json): C++ (.ino) para
 *                    ESP32 o Arduino Uno, Python (.py) para Raspberry Pi
 *
 * Las fases 1 y 2 y la 4 informan TODOS sus errores (no se
 * detienen en el primero). Si una fase tiene errores, las
 * siguientes no se ejecutan. Las advertencias no detienen nada.
 *
 * Devuelve el resultado de cada fase en un arreglo, listo para
 * convertirlo a JSON (lo usan domus.php, interfaz/api.php y las
 * pruebas).
 * ============================================================
 */

require_once __DIR__ . '/1_lexico/Tokens.php';
require_once __DIR__ . '/1_lexico/TablaLexica.php';
require_once __DIR__ . '/1_lexico/Token.php';
require_once __DIR__ . '/1_lexico/Tokenizador.php';
require_once __DIR__ . '/2_sintactico/AnalizadorSintactico.php';
require_once __DIR__ . '/3_ast/ConstructorAST.php';
require_once __DIR__ . '/4_semantico/AnalizadorSemantico.php';
require_once __DIR__ . '/5_intermedio/GeneradorIntermedio.php';
require_once __DIR__ . '/6_optimizacion/Optimizador.php';
require_once __DIR__ . '/7_generador/Generador.php';
require_once __DIR__ . '/7_generador/DiagramaWokwi.php';


class Compilador
{
    /* La velocidad de un ventilador va de 0 a 5 (5 = PWM 255 en el ESP32). */
    public const VELOCIDAD_MINIMA = 0;
    public const VELOCIDAD_MAXIMA = 5;


    /**
     * @param array  $pines      configuración de pines (contenido del JSON)
     * @param string $origen     nombre del archivo, para el encabezado del .ino
     * @param bool   $optimizar  false = el programa sale del código intermedio sin optimizar
     * @param string|array $placa  perfil de la placa: 'esp32', 'raspberry', 'uno' (placas/*.json),
     *                            la ruta de un .json o el perfil ya leído
     */
    public static function Compilar(
        string $codigo,
        array $pines = [],
        string $origen = 'programa.domus',
        bool $optimizar = true,
        string|array $placa = 'esp32'
    ): array {
        $tabla = new TablaLexica();

        $resultado = [
            'aceptado' => false,
            'fase' => null,          // primera fase con errores
            'error' => null,         // el primer error: ['tipo', 'linea', 'columna', 'mensaje']
            'errores' => [],         // todos los errores de esa fase
            'advertencias' => [],    // ['fase', 'linea', 'columna', 'mensaje']
            'tokens' => [],
            'seguimiento' => [],
            'ast' => null,           // árbol como arreglos (para JSON)
            'programa' => null,      // árbol como objetos (NodoPrograma), para la consola
            'simbolos' => [],        // tabla de símbolos
            'intermedio' => null,    // código de tres direcciones
            'optimizado' => null,    // el mismo, optimizado
            'optimizaciones' => [],  // qué cambió el optimizador
            'placa' => null,         // id del perfil de la placa ('esp32', 'raspberry', 'uno')
            'extension' => null,     // 'ino' o 'py'
            'codigo' => null,        // el programa generado
            'conexiones' => [],
            'wokwi' => null          // proyecto para el simulador Wokwi (si la placa esta en Wokwi)
        ];

        /* 1. Léxico: la lista completa de tokens (también los erróneos). */
        $tokenizador = new Tokenizador($codigo, $tabla);

        do {
            $token = $tokenizador->getToken();
            $resultado['tokens'][] = [
                'token' => AnalizadorSintactico::NombreToken($token->token),
                'lexema' => $token->lexema,
                'linea' => $token->linea,
                'columna' => $token->columna
            ];
        } while ($token->token !== FIN && count($resultado['tokens']) < 100000);

        /* 2. Sintáctico (también informa los errores léxicos). */
        $parser = new AnalizadorSintactico(new Tokenizador($codigo, $tabla), true);
        $valido = $parser->Analizar();
        $resultado['seguimiento'] = array_map(fn (array $paso): array => [
            'paso' => $paso['paso'],
            'estado' => $paso['estadoActual'],
            'token' => $paso['nombreToken'],
            'lexema' => $paso['lexema'],
            'siguiente' => $paso['estadoSiguiente'],
            'pila' => $paso['pila']
        ], $parser->getSeguimiento());

        if (!$valido) {
            $errores = array_map(fn (array $e): array => [
                'tipo' => $e['tipo'],
                'linea' => $e['linea'],
                'columna' => $e['columna'],
                'mensaje' => $e['mensaje'],
                'detalle' => $e['detalle'] ?? null
            ], $parser->getErrores());

            return self::Fallo($resultado, $errores);
        }

        /* 3. Árbol de sintaxis abstracta. */
        $arbol = (new ConstructorAST(new Tokenizador($codigo, $tabla)))->Construir();
        $resultado['programa'] = $arbol;

        /* 4. Semántico: tabla de símbolos y comprobaciones sobre el árbol. */
        $semantico = new AnalizadorSemantico(self::VELOCIDAD_MINIMA, self::VELOCIDAD_MAXIMA);
        $correcto = $semantico->Analizar($arbol);
        $resultado['simbolos'] = $semantico->getTabla()->ComoArreglo();
        $resultado['advertencias'] = self::ConFase('semantico', $semantico->getAdvertencias());
        $resultado['ast'] = self::ArbolComoArreglo($arbol);

        if (!$correcto) {
            $errores = array_map(fn (array $e): array => [
                'tipo' => 'semantico',
                'linea' => $e['linea'],
                'columna' => $e['columna'],
                'mensaje' => sprintf('Error semantico en linea %d, columna %d: %s.', $e['linea'], $e['columna'], $e['mensaje'])
            ], $semantico->getErrores());

            return self::Fallo($resultado, $errores);
        }

        /* 5. Código intermedio. */
        $intermedio = (new GeneradorIntermedio())->Generar($arbol);
        $resultado['intermedio'] = $intermedio->ComoArreglo();

        /* 6. Optimización. */
        $final = $intermedio;

        if ($optimizar) {
            $optimizador = new Optimizador();
            $final = $optimizador->Optimizar($intermedio);
            $resultado['optimizaciones'] = $optimizador->getRegistro();
            $resultado['advertencias'] = array_merge(
                $resultado['advertencias'],
                self::ConFase('optimizacion', $optimizador->getAdvertencias())
            );
        }

        $resultado['optimizado'] = $final->ComoArreglo();
        usort($resultado['advertencias'], fn (array $a, array $b): int => $a['linea'] <=> $b['linea']);

        /* 7. Generación del programa para la placa elegida. */
        try {
            $generador = Generador::Crear($placa, $pines);
        } catch (InvalidArgumentException $e) {
            return self::Fallo($resultado, [['tipo' => 'generacion', 'linea' => 0, 'columna' => 0, 'mensaje' => $e->getMessage()]]);
        }

        $resultado['placa'] = $generador->getPerfil()->id;
        $resultado['extension'] = $generador->Extension();

        try {
            $resultado['codigo'] = $generador->Generar($final, $semantico->getTabla(), $origen);
        } catch (ErrorGeneracion $e) {
            return self::Fallo($resultado, [[
                'tipo' => 'generacion',
                'linea' => $e->linea,
                'columna' => $e->columna,
                'mensaje' => $e->getMessage()
            ]]);
        }

        $resultado['conexiones'] = $generador->getConexiones();
        $resultado['wokwi'] = DiagramaWokwi::Crear($resultado['conexiones'], $generador->getPerfil());
        $resultado['aceptado'] = true;

        /* El pin de cada dispositivo también en la tabla de símbolos. */
        $pines = array_column($resultado['conexiones'], 'pin', 'id');

        foreach ($resultado['simbolos'] as &$fila) {
            $fila['pin'] = $pines[$fila['id']] ?? null;
        }

        return $resultado;
    }


    private static function Fallo(array $resultado, array $errores): array
    {
        $resultado['fase'] = $errores[0]['tipo'];
        $resultado['error'] = $errores[0];
        $resultado['errores'] = $errores;

        return $resultado;
    }


    private static function ConFase(string $fase, array $avisos): array
    {
        return array_map(fn (array $a): array => ['fase' => $fase] + $a, $avisos);
    }


    /*
     * Convierte el AST en arreglos anidados:
     * ['etiqueta' => 'Si', 'relacion' => 'sino', 'linea' => 12, 'hijos' => [...]]
     */
    public static function ArbolComoArreglo(Nodo $nodo, string $relacion = ''): array
    {
        $hijos = [];

        foreach ($nodo->Hijos() as $nombre => $hijo) {
            if ($hijo === null || $hijo === []) {
                continue;
            }

            if (is_array($hijo)) {
                /* Lista sin nombre (instrucciones de un Bloque): hijos directos. */
                if ($nombre === '') {
                    foreach ($hijo as $h) {
                        $hijos[] = self::ArbolComoArreglo($h);
                    }
                    continue;
                }

                $hijos[] = [
                    'etiqueta' => $nombre,
                    'relacion' => '',
                    'linea' => null,
                    'grupo' => true,
                    'simbolo' => null,
                    'hijos' => array_map(fn (Nodo $h): array => self::ArbolComoArreglo($h), $hijo)
                ];
                continue;
            }

            $hijos[] = self::ArbolComoArreglo($hijo, $nombre);
        }

        /* Decoración del semántico: a qué símbolo se refiere el nodo. */
        $simbolo = match (true) {
            ($nodo instanceof NodoNombre || $nodo instanceof NodoLiteral) && $nodo->simbolo !== null => $nodo->simbolo->Texto(),
            $nodo instanceof NodoAccion && $nodo->simbolos !== [] => implode(', ', array_map(fn (Simbolo $s): string => $s->Texto(), $nodo->simbolos)),
            default => null
        };

        return [
            'etiqueta' => $nodo->Etiqueta(),
            'relacion' => $relacion,
            'linea' => $nodo instanceof NodoPrograma ? null : $nodo->linea,
            'grupo' => false,
            'simbolo' => $simbolo,
            'hijos' => $hijos
        ];
    }
}
