<?php

/* ============================================================
 * OPTIMIZADOR DEL CODIGO INTERMEDIO
 *
 * Mejora el código de tres direcciones sin cambiar lo que hace
 * el programa. Trabaja sobre una copia y registra cada cambio.
 *
 *   1. Plegado y propagación de constantes
 *        t1 = 5 > 3                  ->  (se calcula al compilar: verdadero)
 *        t3 = t1 y t2, t1 verdadero  ->  t3 es t2
 *   2. Reutilización de lecturas (subexpresión común)
 *        t1 = leer t ... t4 = leer t ->  t4 es t1 (si nada cambió el sensor)
 *   3. Saltos
 *        si_falso verdadero ir L1    ->  se quita
 *        si_falso falso ir L1        ->  ir L1
 *        ir L1 seguido de L1:        ->  se quita
 *        código después de 'ir' que nadie alcanza -> se quita
 *        etiquetas sin saltos que lleguen a ellas -> se quitan
 *   4. Acciones redundantes en una secuencia de acciones
 *        encender x; encender x      ->  encender x
 *        encender x; apagar x        ->  apagar x
 *        velocidad x = 2; velocidad x = 4  ->  velocidad x = 4
 *   5. Código muerto: temporales calculados que nadie usa.
 *
 * También avisa cuando una condición es siempre verdadera o
 * siempre falsa (bloques que nunca se ejecutan).
 * ============================================================
 */

require_once __DIR__ . '/../5_intermedio/CodigoIntermedio.php';


class Optimizador
{
    /* Acciones que cambian el mismo aspecto de un dispositivo: la última manda. */
    private const GRUPOS = [
        'encender' => 'energia',
        'apagar' => 'energia',
        'activar' => 'camara',
        'desactivar' => 'camara',
        'abrir' => 'puerta',
        'cerrar' => 'puerta'
    ];

    /* [['tipo', 'linea', 'descripcion'], ...] */
    private array $registro = [];
    private array $advertencias = [];
    private array $avisados = [];


    public function Optimizar(ProgramaIntermedio $original): ProgramaIntermedio
    {
        $programa = $original->Copia();
        $this->registro = [];
        $this->advertencias = [];
        $this->avisados = [];

        foreach ($programa->procedimientos as $procedimiento) {
            /* Cada pasada puede habilitar otra: se repite hasta que nada cambia. */
            for ($vuelta = 0; $vuelta < 20; $vuelta++) {
                $antes = array_map(fn (Instruccion $i): string => $i->Texto(), $procedimiento->instrucciones);

                $this->Constantes($procedimiento);
                $this->Saltos($procedimiento);
                $this->Acciones($procedimiento);
                $this->CodigoMuerto($procedimiento);

                $despues = array_map(fn (Instruccion $i): string => $i->Texto(), $procedimiento->instrucciones);

                if ($antes === $despues) {
                    break;
                }
            }

            $this->Renumerar($procedimiento);
        }

        return $programa;
    }


    public function getRegistro(): array
    {
        return $this->registro;
    }

    public function getAdvertencias(): array
    {
        return $this->advertencias;
    }


    private function Registrar(string $tipo, int $linea, string $descripcion): void
    {
        $this->registro[] = ['tipo' => $tipo, 'linea' => $linea, 'descripcion' => $descripcion];
    }


    private function Advertir(int $linea, string $mensaje): void
    {
        if (!isset($this->avisados[$linea . $mensaje])) {
            $this->avisados[$linea . $mensaje] = true;
            $this->advertencias[] = ['linea' => $linea, 'columna' => 0, 'mensaje' => $mensaje];
        }
    }


    /* ============================================================
     * 1 y 2. CONSTANTES Y LECTURAS REPETIDAS
     * ============================================================
     */

    private function Constantes(Procedimiento $p): void
    {
        $reemplazos = [];   // número de temporal => operando que lo sustituye
        $lecturas = [];     // id del sensor => temporal con su valor
        $resultado = [];

        foreach ($p->instrucciones as $i) {
            $i->a = $this->Sustituir($i->a, $reemplazos);
            $i->b = $this->Sustituir($i->b, $reemplazos);

            /* Una etiqueta puede recibir saltos: lo leído antes ya no sirve. Una asignación
               o un evento pueden cambiar los sensores. */
            if (in_array($i->op, ['etiqueta', 'asignar', 'evento'], true)) {
                $lecturas = [];
            }

            switch ($i->op) {
                case 'leer':
                    $id = $i->a->valor;

                    if (isset($lecturas[$id])) {
                        $reemplazos[$i->r->valor] = $lecturas[$id];
                        $this->Registrar('lectura', $i->linea, "Se reutiliza la lectura de {$i->a->Texto()}: "
                            . "{$i->r->Texto()} pasa a ser {$lecturas[$id]->Texto()}");
                        continue 2;
                    }

                    $lecturas[$id] = $i->r;
                    break;

                case 'comparar':
                    if ($i->a->EsConstante() && $i->b->EsConstante()) {
                        $valor = self::Comparar($i->a, $i->b, $i->extra);
                        $reemplazos[$i->r->valor] = Operando::Booleano($valor);
                        $this->Registrar('plegado', $i->linea, "{$i->a->Texto()} {$i->extra} {$i->b->Texto()} se calcula al compilar: "
                            . ($valor ? 'verdadero' : 'falso'));
                        continue 2;
                    }
                    break;

                case 'y':
                case 'o':
                    $simple = $this->Logico($i);

                    if ($simple !== null) {
                        $reemplazos[$i->r->valor] = $simple;
                        $this->Registrar('plegado', $i->linea, "{$i->a->Texto()} {$i->op} {$i->b->Texto()} se simplifica a {$simple->Texto()}");
                        continue 2;
                    }
                    break;

                case 'si_falso':
                    if ($i->a->clase === 'booleano') {
                        if ($i->a->valor) {
                            $this->Registrar('salto', $i->linea, "La condicion es siempre verdadera: se quita el salto a {$i->extra}");
                            $this->Advertir($i->linea, "La condición del 'si' siempre es verdadera: el 'sino' nunca se ejecuta");
                            continue 2;
                        }

                        $this->Registrar('salto', $i->linea, "La condicion es siempre falsa: el salto a {$i->extra} es incondicional");
                        $this->Advertir($i->linea, "La condición del 'si' siempre es falsa: su bloque nunca se ejecuta");
                        $resultado[] = new Instruccion('ir', extra: $i->extra, linea: $i->linea);
                        continue 2;
                    }
                    break;

                case 'retornar':
                    if ($p->tipo === 'condicion' && $i->a->clase === 'booleano') {
                        $this->Advertir($i->linea, $i->a->valor
                            ? "La condición del 'cuando' siempre es verdadera: solo se dispara al registrarse"
                            : "La condición del 'cuando' nunca se cumple: el evento no se dispara");
                    }
                    break;
            }

            $resultado[] = $i;
        }

        $p->instrucciones = $resultado;
    }


    private function Sustituir(?Operando $operando, array $reemplazos): ?Operando
    {
        while ($operando !== null && $operando->EsTemporal() && isset($reemplazos[$operando->valor])) {
            $operando = $reemplazos[$operando->valor];
        }

        return $operando;
    }


    private static function Comparar(Operando $a, Operando $b, string $operador): bool
    {
        if ($a->tipo === 'número' && $b->tipo === 'número') {
            [$x, $y] = [(float)$a->valor, (float)$b->valor];
        } else {
            [$x, $y] = [(string)$a->valor, (string)$b->valor];
        }

        return match ($operador) {
            '>' => $x > $y,
            '<' => $x < $y,
            '>=' => $x >= $y,
            '<=' => $x <= $y,
            '==' => $x == $y,
            '!=' => $x != $y
        };
    }


    /*
     * verdadero y x = x     falso y x = falso
     * verdadero o x = verdadero     falso o x = x
     */
    private function Logico(Instruccion $i): ?Operando
    {
        foreach ([[$i->a, $i->b], [$i->b, $i->a]] as [$constante, $otro]) {
            if ($constante->clase !== 'booleano') {
                continue;
            }

            if ($i->op === 'y') {
                return $constante->valor ? $otro : Operando::Booleano(false);
            }

            return $constante->valor ? Operando::Booleano(true) : $otro;
        }

        return null;
    }


    /* ============================================================
     * 3. SALTOS
     * ============================================================
     */

    private function Saltos(Procedimiento $p): void
    {
        $instrucciones = $p->instrucciones;

        /* Lo que sigue a un 'ir' o un 'retornar' hasta la próxima etiqueta no se alcanza nunca. */
        $alcanzable = true;
        $resultado = [];

        foreach ($instrucciones as $i) {
            if ($i->op === 'etiqueta') {
                $alcanzable = true;
            }

            if (!$alcanzable) {
                $this->Registrar('inalcanzable', $i->linea, "Codigo inalcanzable eliminado: {$i->Texto()}");
                continue;
            }

            $resultado[] = $i;

            if ($i->op === 'ir' || $i->op === 'retornar') {
                $alcanzable = false;
            }
        }

        /* Un salto a la instrucción siguiente no hace nada. */
        $limpio = [];

        foreach ($resultado as $n => $i) {
            $siguiente = $resultado[$n + 1] ?? null;

            if (in_array($i->op, ['ir', 'si_falso'], true)
                && $siguiente?->op === 'etiqueta' && $siguiente->extra === $i->extra
            ) {
                $this->Registrar('salto', $i->linea, "Salto innecesario eliminado: {$i->Texto()}");
                continue;
            }

            $limpio[] = $i;
        }

        /* Etiquetas a las que ya no salta nadie. */
        $usadas = [];

        foreach ($limpio as $i) {
            if ($i->op === 'ir' || $i->op === 'si_falso') {
                $usadas[$i->extra] = true;
            }
        }

        $p->instrucciones = array_values(array_filter(
            $limpio,
            fn (Instruccion $i): bool => $i->op !== 'etiqueta' || isset($usadas[$i->extra])
        ));
    }


    /* ============================================================
     * 4. ACCIONES REDUNDANTES
     *
     * Dentro de una secuencia de acciones seguidas (sin saltos,
     * lecturas ni asignaciones en medio), de varias acciones que
     * cambian lo mismo de un dispositivo solo cuenta la última.
     * 'estado' muestra el valor, así que corta la secuencia de ese
     * dispositivo.
     * ============================================================
     */

    private function Acciones(Procedimiento $p): void
    {
        $quitar = [];
        $ultima = [];   // "dispositivo:grupo" => índice de la última acción vista

        foreach ($p->instrucciones as $n => $i) {
            if ($i->op !== 'accion' && $i->op !== 'velocidad') {
                $ultima = [];
                continue;
            }

            $dispositivo = $i->a->valor;

            if ($i->op === 'accion' && $i->extra === 'estado') {
                foreach (array_keys($ultima) as $clave) {
                    if (str_starts_with($clave, "$dispositivo:")) {
                        unset($ultima[$clave]);
                    }
                }
                continue;
            }

            /*
             * 'velocidad' tambien enciende el ventilador (y 'velocidad 0' lo apaga):
             * una velocidad constante 0 cuenta como apagar; cualquier otra
             * velocidad corta la secuencia de encender/apagar de ese dispositivo.
             */
            if ($i->op === 'velocidad' && $i->b->clase === 'numero' && (float)$i->b->valor == 0) {
                $clave = "$dispositivo:energia";
            } else {
                if ($i->op === 'velocidad') {
                    unset($ultima["$dispositivo:energia"]);
                }
                $clave = $dispositivo . ':' . ($i->op === 'velocidad' ? 'velocidad' : self::GRUPOS[$i->extra]);
            }

            if (isset($ultima[$clave])) {
                $anterior = $p->instrucciones[$ultima[$clave]];
                $quitar[$ultima[$clave]] = true;
                $this->Registrar('redundante', $anterior->linea, $anterior->Texto() === $i->Texto()
                    ? "Accion repetida eliminada: {$anterior->Texto()}"
                    : "'{$anterior->Texto()}' no tiene efecto: la reemplaza '{$i->Texto()}' (linea {$i->linea})");
            }

            $ultima[$clave] = $n;
        }

        $p->instrucciones = array_values(array_filter(
            $p->instrucciones,
            fn (int $n): bool => !isset($quitar[$n]),
            ARRAY_FILTER_USE_KEY
        ));
    }


    /* ============================================================
     * 5. CODIGO MUERTO
     * ============================================================
     */

    private function CodigoMuerto(Procedimiento $p): void
    {
        do {
            $usados = [];

            foreach ($p->instrucciones as $i) {
                foreach ($i->Usos() as $temporal) {
                    $usados[$temporal->valor] = true;
                }
            }

            $cambio = false;
            $resultado = [];

            foreach ($p->instrucciones as $i) {
                if ($i->EsPura() && !isset($usados[$i->r->valor])) {
                    $this->Registrar('muerto', $i->linea, "Calculo sin uso eliminado: {$i->Texto()}");
                    $cambio = true;
                    continue;
                }
                $resultado[] = $i;
            }

            $p->instrucciones = $resultado;
        } while ($cambio);
    }


    /* Temporales y etiquetas renumerados en orden: t1, t2... L1, L2... */
    private function Renumerar(Procedimiento $p): void
    {
        $temporales = [];
        $etiquetas = [];

        $nuevo = function (?Operando $o) use (&$temporales): ?Operando {
            if ($o === null || !$o->EsTemporal()) {
                return $o;
            }
            $temporales[$o->valor] ??= count($temporales) + 1;

            return Operando::Temporal($temporales[$o->valor], $o->tipo);
        };

        foreach ($p->instrucciones as $i) {
            $i->r = $nuevo($i->r);
            $i->a = $nuevo($i->a);
            $i->b = $nuevo($i->b);

            if (in_array($i->op, ['etiqueta', 'ir', 'si_falso'], true)) {
                $etiquetas[$i->extra] ??= 'L' . (count($etiquetas) + 1);
                $i->extra = $etiquetas[$i->extra];
            }
        }
    }
}
