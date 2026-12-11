<?php

/* ============================================================
 * GENERADOR DE CODIGO INTERMEDIO: AST decorado -> tres direcciones
 *
 * Recorre el árbol ya revisado por el analizador semántico (cada
 * nombre está enlazado a su símbolo) y lo traduce a instrucciones
 * simples. Las estructuras de control se convierten en saltos:
 *
 *   si c { A } sino { B }          t = <c>
 *                                  si_falso t ir L1
 *                                  <A>
 *                                  ir L2
 *                                L1:
 *                                  <B>
 *                                L2:
 *
 *   cuando c { A }                 activar_evento N
 *                                  (y dos procedimientos aparte:
 *                                   condicion_cuandoN y cuerpo_cuandoN)
 *
 * Las acciones sobre grupos (apagar todo en sala) se expanden en
 * una instrucción por dispositivo.
 * ============================================================
 */

require_once __DIR__ . '/../1_lexico/Tokens.php';
require_once __DIR__ . '/../3_ast/AST.php';
require_once __DIR__ . '/CodigoIntermedio.php';


class GeneradorIntermedio
{
    private const ACCIONES = [
        ENCENDER => 'encender',
        APAGAR => 'apagar',
        ACTIVAR => 'activar',
        DESACTIVAR => 'desactivar',
        ABRIR => 'abrir',
        CERRAR => 'cerrar',
        ESTADO => 'estado'
    ];

    private ProgramaIntermedio $programa;
    private Procedimiento $actual;
    private string $edificio = '';

    /* Temporales y etiquetas se numeran dentro de cada procedimiento. */
    private int $temporales = 0;
    private int $etiquetas = 0;


    public function Generar(NodoPrograma $arbol): ProgramaIntermedio
    {
        $this->programa = new ProgramaIntermedio(count($arbol->edificios) > 1);

        foreach ($arbol->edificios as $edificio) {
            $this->edificio = $edificio->nombre;
            $this->Abrir(new Procedimiento('controlar_' . $edificio->nombre, 'controlar', $edificio->nombre, null, $edificio->linea));

            if ($edificio->controlar !== null) {
                $this->Bloque($edificio->controlar);
            }
        }

        return $this->programa;
    }


    private function Abrir(Procedimiento $procedimiento): void
    {
        $this->programa->procedimientos[] = $procedimiento;
        $this->actual = $procedimiento;
        $this->temporales = 0;
        $this->etiquetas = 0;
    }


    private function Emitir(Instruccion $instruccion): void
    {
        $this->actual->instrucciones[] = $instruccion;
    }


    private function NuevoTemporal(string $tipo): Operando
    {
        return Operando::Temporal(++$this->temporales, $tipo);
    }


    private function NuevaEtiqueta(): string
    {
        return 'L' . ++$this->etiquetas;
    }


    /* ---------------- instrucciones ---------------- */

    private function Bloque(NodoBloque $bloque): void
    {
        foreach ($bloque->instrucciones as $instruccion) {
            $this->Instruccion($instruccion);
        }
    }


    private function Instruccion(Nodo $nodo): void
    {
        match (true) {
            $nodo instanceof NodoAccion => $this->Accion($nodo),
            $nodo instanceof NodoVelocidad => $this->Emitir(new Instruccion(
                'velocidad',
                a: Operando::Dispositivo($nodo->dispositivo->simbolo),
                b: $this->Valor($nodo->valor),
                linea: $nodo->linea
            )),
            $nodo instanceof NodoAsignacion => $this->Asignacion($nodo),
            $nodo instanceof NodoSi => $this->Si($nodo),
            $nodo instanceof NodoCuando => $this->Cuando($nodo),
            default => throw new LogicException('Instruccion no soportada: ' . $nodo->Etiqueta())
        };
    }


    private function Accion(NodoAccion $nodo): void
    {
        foreach ($nodo->simbolos as $simbolo) {
            $this->Emitir(new Instruccion(
                'accion',
                a: Operando::Dispositivo($simbolo),
                extra: self::ACCIONES[$nodo->accion],
                linea: $nodo->linea
            ));
        }
    }


    private function Asignacion(NodoAsignacion $nodo): void
    {
        $valor = $this->Valor($nodo->valor);

        $this->Emitir(new Instruccion(
            'asignar',
            a: $this->Sensor($nodo->destino->simbolo),
            b: $valor,
            linea: $nodo->linea
        ));
    }


    private function Si(NodoSi $nodo): void
    {
        $condicion = $this->Condicion($nodo->condicion);
        $falso = $this->NuevaEtiqueta();

        $this->Emitir(new Instruccion('si_falso', a: $condicion, extra: $falso, linea: $nodo->linea));
        $this->Bloque($nodo->entonces);

        if ($nodo->sino === null) {
            $this->Emitir(new Instruccion('etiqueta', extra: $falso, linea: $nodo->linea));
            return;
        }

        $fin = $this->NuevaEtiqueta();
        $this->Emitir(new Instruccion('ir', extra: $fin, linea: $nodo->linea));
        $this->Emitir(new Instruccion('etiqueta', extra: $falso, linea: $nodo->linea));

        if ($nodo->sino instanceof NodoSi) {
            $this->Si($nodo->sino);
        } else {
            $this->Bloque($nodo->sino);
        }

        $this->Emitir(new Instruccion('etiqueta', extra: $fin, linea: $nodo->linea));
    }


    /*
     * El evento se registra donde aparece el 'cuando'; su condición
     * y su cuerpo van en procedimientos propios porque se ejecutan
     * después, cada vez que cambian los sensores.
     */
    private function Cuando(NodoCuando $nodo): void
    {
        $numero = count($this->programa->eventos) + 1;
        $this->programa->eventos[$numero] = ['linea' => $nodo->linea, 'edificio' => $this->edificio];
        $this->Emitir(new Instruccion('evento', extra: (string)$numero, linea: $nodo->linea));

        /* Se guarda el procedimiento en curso para volver a él. */
        [$anterior, $temporales, $etiquetas] = [$this->actual, $this->temporales, $this->etiquetas];

        $this->Abrir(new Procedimiento("condicion_cuando$numero", 'condicion', $this->edificio, $numero, $nodo->linea));
        $condicion = $this->Condicion($nodo->condicion);
        $this->Emitir(new Instruccion('retornar', a: $condicion, linea: $nodo->linea));

        $this->Abrir(new Procedimiento("cuerpo_cuando$numero", 'cuerpo', $this->edificio, $numero, $nodo->linea));
        $this->Bloque($nodo->cuerpo);

        [$this->actual, $this->temporales, $this->etiquetas] = [$anterior, $temporales, $etiquetas];
    }


    /* ---------------- expresiones ---------------- */

    /* Devuelve el operando que contiene el resultado (un temporal booleano). */
    private function Condicion(Nodo $nodo): Operando
    {
        if ($nodo instanceof NodoLogico) {
            $a = $this->Condicion($nodo->izquierda);
            $b = $this->Condicion($nodo->derecha);
            $resultado = $this->NuevoTemporal('booleano');
            $this->Emitir(new Instruccion($nodo->operador, $resultado, $a, $b, linea: $nodo->linea));

            return $resultado;
        }

        /** @var NodoComparacion $nodo */
        $a = $this->Valor($nodo->izquierda);
        $b = $this->Valor($nodo->derecha);
        $resultado = $this->NuevoTemporal('booleano');
        $this->Emitir(new Instruccion('comparar', $resultado, $a, $b, $nodo->operador, $nodo->linea));

        return $resultado;
    }


    /*
     * Un número o una cadena es una constante; un sensor se lee en
     * un temporal; cualquier otro nombre (detectado, ninguno) es un
     * valor de texto.
     */
    private function Valor(NodoNombre|NodoLiteral $nodo): Operando
    {
        if ($nodo->simbolo !== null) {
            $sensor = $this->Sensor($nodo->simbolo);
            $temporal = $this->NuevoTemporal($sensor->tipo);
            $this->Emitir(new Instruccion('leer', $temporal, $sensor, linea: $nodo->linea));

            return $temporal;
        }

        if ($nodo instanceof NodoLiteral && $nodo->tipo === 'numero') {
            return Operando::Numero($nodo->valor);
        }

        return Operando::Cadena($nodo instanceof NodoNombre ? $nodo->nombre : $nodo->valor);
    }


    /* Un sensor que nunca recibió tipo se usa como número. */
    private function Sensor(Simbolo $sensor): Operando
    {
        $sensor->valor->Fijar('número');

        return Operando::Sensor($sensor);
    }
}
