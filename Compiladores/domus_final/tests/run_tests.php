<?php

/* ============================================================
 * PRUEBAS DEL COMPILADOR DOMUS
 *
 * Uso:  php tests/run_tests.php
 *
 * 1. Los programas completos de prueba (PROGRAMAS, mas abajo)
 *    son sintacticamente correctos.
 * 2. Los programas con errores deben ser RECHAZADOS, indicando
 *    si el error es 'lexico' o 'sintactico'.
 * 3. Programas validos con casos especiales.
 * 4. Semantico (sobre el AST, con tabla de simbolos): ambitos,
 *    ubicaciones con 'en', tipos, acciones y advertencias.
 * 5. El AST se construye para todos los programas y tiene la
 *    forma esperada en los casos especiales.
 * 6. El generador de Arduino (desde el codigo intermedio) produce
 *    un .ino para cada programa aceptado por el semantico, detecta
 *    los errores de generacion y, si hay g++, el .ino compila y se
 *    simula con tests/arduino_simulado.
 * 6b. El generador de Python para Raspberry Pi: el mismo codigo
 *    intermedio, otro destino; si hay Python, los .py compilan y
 *    se simulan con tests/raspberry_simulado.
 * 6c. Perfiles de placa (placas/*.json): el mismo programa para
 *    ESP32, Arduino Uno y Raspberry Pi; pines por capacidad,
 *    reservados, perfiles propios y perfiles con errores.
 * 7. El compilador completo: 'controlar' y 'en' se aceptan;
 *    'ejecutar' y las rutas con punto se rechazan.
 * 8. Codigo intermedio (tres direcciones).
 * 9. Optimizador: cada optimizacion y sus advertencias.
 * 10. Recuperacion de errores: se informan todos los errores.
 * 11. Los ejemplos de la interfaz dan el resultado que explican.
 * ============================================================
 */

require_once __DIR__ . '/../compilador/2_sintactico/AnalizadorSintactico.php';
require_once __DIR__ . '/../compilador/4_semantico/AnalizadorSemantico.php';
require_once __DIR__ . '/../compilador/3_ast/ConstructorAST.php';
require_once __DIR__ . '/../compilador/5_intermedio/GeneradorIntermedio.php';
require_once __DIR__ . '/../compilador/6_optimizacion/Optimizador.php';
require_once __DIR__ . '/../compilador/7_generador/GeneradorArduino.php';
require_once __DIR__ . '/../compilador/Compilador.php';


function Analizar(string $codigo): array
{
    $parser = new AnalizadorSintactico(
        new Tokenizador($codigo, new TablaLexica()),
        false
    );

    $valido = $parser->Analizar();

    return [$valido, $parser->getError()];
}


$ok = 0;
$fallos = 0;


/* ------------------------------------------------------------
 * 1. Programas completos de prueba
 *
 * Cubren todas las construcciones del lenguaje. Las secciones
 * 4 (AST) y 5 (generador) los vuelven a usar.
 * ------------------------------------------------------------
 */

const PROGRAMAS = [
    'estructura y acciones' => <<<'DOMUS'
// Varios pisos, espacios y todos los tipos de dispositivo
edificio Universidad {
    piso 1 {
        laboratorio L101 {
            puerta entrada;
            cámara vigilancia;
        }
    }
    piso 2 {
        salon A201 {
            luz principal;
            luz secundaria;
            ventilador v1;
        }
    }
    controlar {
        abrir entrada en L101;
        activar vigilancia en L101;
        encender principal en A201;
        encender v1 en A201;
        velocidad v1 = 3;
        estado entrada en L101;
        apagar luces en A201;
    }
}
DOMUS,

    'ubicacion con en y colectivos' => <<<'DOMUS'
edificio Universidad {
    piso 1 {
        aula A101 {
            luz principal;
        }
    }
    piso 2 {
        salon A201 {
            luz principal;
            ventilador v1;
        }
    }
    controlar {
        encender principal en A201;
        apagar principal en A101;
        velocidad v1 en A201 = 3;
        apagar todo en A201;
        apagar luces en piso2;
        estado todo;
    }
}
DOMUS,

    'si / sino encadenado' => <<<'DOMUS'
edificio Fabrica {
    piso 1 {
        taller T1 {
            sensor temperatura = 30;
            ventilador v1;
        }
    }
    controlar {
        si temperatura >= 35 {
            encender v1 en T1;
            velocidad v1 = 5;
        } sino si temperatura >= 28 {
            encender v1 en T1;
            velocidad v1 = 3;
        } sino {
            apagar v1 en T1;
        }
        estado v1 en T1;
    }
}
DOMUS,

    'condiciones compuestas' => <<<'DOMUS'
edificio Casa {
    piso 1 {
        sala {
            sensor temperatura = 33;
            sensor humedad = 75;
            ventilador v1;
            luz principal;
        }
    }
    controlar {
        si temperatura > 30 y (humedad < 40 o humedad > 70) {
            encender v1 en sala;
        }
        si temperatura > 35 o humedad < 20 {
            encender principal en sala;
        }
    }
}
DOMUS,

    'eventos cuando' => <<<'DOMUS'
# Los 'cuando' reaccionan cuando cambian los sensores
edificio Almacen {
    piso 1 {
        bodega B1 {
            sensor temperatura = 22;
            sensor movimiento = ninguno;
            ventilador v1;
            camara c1;
            luz principal;
            puerta p1;
        }
    }
    controlar {
        cuando temperatura >= 35 {
            encender v1 en B1;
            velocidad v1 = 5;
        }
        cuando movimiento == detectado {
            activar c1 en B1;
            encender principal en B1;
            cerrar p1 en B1;
        }
        temperatura = 38;
        movimiento = detectado;
        estado todo en B1;
    }
}
DOMUS,

    'sensor de texto con cadenas' => <<<'DOMUS'
/* comentario de
   varias lineas */
edificio Oficina {
    piso 3 {
        recepcion R1 {
            sensor puerta_principal = "cerrada";
            luz entrada;
        }
    }
    controlar {
        si puerta_principal != "cerrada" {
            encender entrada en R1;
        } sino {
            apagar entrada en R1;
        }
    }
}
DOMUS
];

foreach (PROGRAMAS as $nombrePrograma => $codigo) {

    [$valido, $error] = Analizar($codigo);

    if ($valido) {
        $ok++;
        echo "[ok]    $nombrePrograma\n";
    } else {
        $fallos++;
        echo "[FALLA] $nombrePrograma\n   ", $error['mensaje'], "\n";
    }
}


/* ------------------------------------------------------------
 * 2. Programas con errores:  nombre => [codigo, tipo de error]
 * ------------------------------------------------------------
 */

$errores = [
    'falta punto y coma'
        => ["edificio A { piso 1 { sala { luz x\n } } }", 'sintactico'],
    'falta cerrar llave'
        => ["edificio A {\n piso 1 {\n", 'sintactico'],
    'instruccion mal escrita'
        => ['edificio A { controlar { encendr x en y; } }', 'sintactico'],
    'igual en condicion'
        => ['edificio A { controlar { si t = 3 { } } }', 'sintactico'],
    'caracter invalido'
        => ['edificio A { @ }', 'lexico'],
    'cadena sin cerrar'
        => ['edificio A { controlar { t = "abc; } }', 'lexico'],
    'numero mal formado'
        => ['edificio A { controlar { t = 12.4.5; } }', 'lexico'],
    'casa ya no existe'
        => ['casa MiCasa { }', 'sintactico'],
    'regla ya no existe'
        => ['edificio A { controlar { regla r { } } }', 'sintactico'],
    'prioridad ya no existe'
        => ['edificio A { controlar { prioridad a > b; } }', 'sintactico'],
    'instruccion fuera de controlar'
        => ['edificio A { piso 1 { sala { luz x; } } encender x en sala; }', 'sintactico'],
    'instruccion afuera'
        => ['encender x en sala;', 'sintactico'],
    'espacio sin piso'
        => ['edificio A { sala { luz x; } }', 'sintactico'],
    'dispositivo sin espacio'
        => ['edificio A { piso 1 { luz x; } }', 'sintactico'],
    'dos controlar'
        => ['edificio A { controlar { } controlar { } }', 'sintactico'],
    'parentesis sin cerrar'
        => ['edificio A { controlar { si (a > 1 { } } }', 'sintactico'],
    'parentesis sin abrir'
        => ['edificio A { controlar { si a > 1) { } } }', 'sintactico'],
    'sino sin si'
        => ['edificio A { controlar { sino { } } }', 'sintactico'],
    'codigo despues del edificio'
        => ['edificio A { } luz x;', 'sintactico'],
    'programa vacio'
        => ['', 'sintactico'],
    "'ejecutar' ya no es palabra reservada"
        => ['edificio A { piso 1 { s { luz l; } } ejecutar { encender l en s; } }', 'sintactico'],
    'ruta con puntos (edificio.piso.espacio.dispositivo)'
        => ['edificio Universidad { controlar { encender Universidad.piso1.A101.principal; } }', 'lexico'],
    'ruta con puntos (espacio.dispositivo)'
        => ['edificio A { controlar { encender aula3.sala3.piso3.ventilador3; } }', 'lexico'],
    "punto despues de 'en'"
        => ['edificio A { controlar { apagar v1 en piso1.sala1; } }', 'lexico'],
    'punto en una condicion'
        => ['edificio A { controlar { si sala.t > 3 { } } }', 'lexico']
];

foreach ($errores as $nombre => [$codigo, $tipo]) {

    [$valido, $error] = Analizar($codigo);

    if (!$valido && $error['tipo'] === $tipo) {
        $ok++;
        echo "[ok]    error: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] error: $nombre\n";
    }
}


/* ------------------------------------------------------------
 * 3. Programas validos con casos especiales
 * ------------------------------------------------------------
 */

$validos = [
    "'y' y 'o' como nombres"
        => 'edificio 101 { piso 1 { salon y { luz o; } baño x { } } }',
    'tildes en palabras clave'
        => 'edificio A { piso 1 { sala { cámara c1; } } controlar { activar c1 en sala; } }',
    'condicion con parentesis anidados'
        => 'edificio A { controlar { si (a > 1 y (b < 2 o c == x)) o d != 3 { } } }',
    'sino si encadenado'
        => 'edificio A { controlar { si a > 1 { } sino si a > 0 { } sino { } } }',
    'cuando dentro de si'
        => 'edificio A { controlar { si a > 1 { cuando b > 2 { estado todo en x; } } } }',
    "nombres numericos con 'en'"
        => 'edificio A { controlar { encender 101 en 202; } }',
    'numero decimal (el punto decimal se conserva)'
        => 'edificio A { piso 1 { sala { sensor t = 2.5; } } controlar { t = 0.75; } }',
    'comentarios'
        => "// uno\n# dos\n/* tres */ edificio A { }",
    'numero negativo'
        => 'edificio A { piso 1 { sala { sensor t = -5; } } }',
    'dos edificios'
        => 'edificio A { } edificio B { }'
];

foreach ($validos as $nombre => $codigo) {

    [$valido, $error] = Analizar($codigo);

    if ($valido) {
        $ok++;
        echo "[ok]    valido: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] valido: $nombre\n   ", $error['mensaje'], "\n";
    }
}


/* ------------------------------------------------------------
 * 4. Analisis semantico
 *
 * Cada caso dice cuantas sentencias deben tener error y un
 * fragmento del mensaje de cada una, en orden.
 * ------------------------------------------------------------
 */

function ErroresSemanticos(string $codigo): array
{
    $semantico = new AnalizadorSemantico(0, 5);
    $semantico->Analizar((new ConstructorAST(new Tokenizador($codigo, new TablaLexica())))->Construir());

    return array_map(fn (array $e): array => ['linea' => $e['linea'], 'error' => $e['mensaje']], $semantico->getErrores());
}

function Campus(string $declaraciones, string $ordenes): string
{
    return "edificio Campus { piso 1 { salon Aula { $declaraciones } } controlar { $ordenes } }";
}

$base = 'luz foco; ventilador v; sensor t = 25; sensor modo = ninguno;';

$casosSemanticos = [
    ['ubicacion con en', Campus($base, 'encender foco en Aula; apagar v en Aula;'), []],
    ['ubicacion inexistente', Campus($base, 'encender foco en Cocina;'), ["Ubicación 'Cocina' no declarada"]],
    ['dispositivo fuera del espacio indicado', 'edificio A { piso 1 { sala X { luz a; } sala Y { luz b; } } controlar { encender a en Y; } }', ['no declarado en la ubicación']],
    ['colectivo en un piso', 'edificio A { piso 1 { sala X { luz a; } } piso 2 { sala Y { luz b; } } controlar { apagar todo en piso2; } }', []],
    ['alcance entre edificios', 'edificio A { piso 1 { salon Aula { luz foco; } } } edificio B { controlar { encender foco en Aula; } }', ['Ubicación']],
    ['sensor en otro edificio', 'edificio A { piso 1 { sala { sensor t; } } } edificio B { controlar { t = 2; } }', ['Sensor']],
    ['edificios duplicados no consecutivos', 'edificio A {} edificio B {} edificio A {}', ['Edificio duplicado']],
    ['duplicado conserva el tipo', Campus('luz foco; ventilador foco;', 'velocidad foco = 2;'), ['duplicado', 'no luz']],
    ['espacios homonimos en pisos distintos', 'edificio A { piso 1 { sala S { luz x; } } piso 2 { sala S { luz x; } } controlar { encender x en S; } }', ['ambiguo']],
    ['sensores homonimos', 'edificio A { piso 1 { sala X { sensor t; } sala Y { sensor t; } } controlar { si t > 2 {} } }', ['ambigua']],
    ['duplicado sin sustituir el contenido', 'edificio A { piso 1 { sala S { luz x; } sala S { puerta p; } } controlar { abrir p en S; } }', ['duplicado', 'no declarado']],
    ['declaraciones posteriores en el edificio', 'edificio A { controlar { estado x en S; } piso 1 { sala S { luz x; } } }', []],
    ['condicion sino si', Campus($base, 'si t > 30 {} sino si fantasma > 20 {}'), ['fantasma']],
    ['condicion compuesta y anidada', Campus($base, 'cuando (t > 2 y (modo == detectado o t <= 15)) {}'), []],
    ['condicion con luz', Campus($base, 'si foco > 30 {}'), ['es luz']],
    ['condicion entre tipos distintos', Campus($base, 'si t == modo {}'), ['Tipo incompatible']],
    ['orden sobre texto', Campus($base, 'si modo < "alto" {}'), ['Tipo incompatible']],
    ['asignacion incompatible', Campus($base, 't = "alto";'), ['Tipo incompatible']],
    ['comparacion con nombre desconocido', Campus($base, 'si t == desaparecido {}'), ['desaparecido']],
    ['accion incompatible', Campus($base, 'abrir foco en Aula;'), ['incompatible con luz']],
    ['colectivo incompatible', Campus($base, 'cerrar luces en Aula;'), ['incompatible']],
    ['colectivo vacio', Campus($base, 'abrir puertas en Aula;'), ['carece']],
    ['todo selecciona miembros compatibles', Campus($base, 'apagar todo en Aula;'), []],
    ['todo sin miembros compatibles', Campus('sensor t;', 'abrir todo en Aula;'), ['carece']],
    ['velocidad con texto', Campus($base, 'velocidad v = "alta";'), ['Tipo incompatible']],
    ['velocidad numerica y sensor numerico', Campus($base, 'velocidad v = 2.5; velocidad v = t;'), []],
    ['sensor textual como velocidad', Campus($base, 'velocidad v = modo;'), ['Tipo incompatible']],
    ['igualdad entre sensores sin inicializar', Campus('sensor t; sensor u;', 'si t == u {} t = 2; u = "bajo";'), ['Tipo incompatible']],
    ['asignacion entre sensores sin inicializar', Campus('sensor t; sensor u;', 't = u; u = "alto"; si t > 2 {}'), ['Tipo incompatible']],
    ['operando desconocido a ambos lados', Campus($base, 'si fuera == perdido {}'), ["Operando 'fuera' no declarado; Operando 'perdido' no declarado"]],
    ['velocidad entre 0 y 5', Campus($base, 'velocidad v = 0; velocidad v = 5; velocidad v = -1; velocidad v = 6;'), ['fuera del rango', 'fuera del rango']],
    ['identificadores contextuales y/o', Campus('sensor y = 3; sensor o = 2;', 'si y > 2 y o < 3 {}'), []]
];

foreach (PROGRAMAS as $nombrePrograma => $codigo) {
    $casosSemanticos[] = ["programa '$nombrePrograma'", $codigo, []];
}

foreach ($casosSemanticos as [$nombre, $codigo, $mensajes]) {
    [$valido, $error] = Analizar($codigo);

    if (!$valido) {
        $fallos++;
        echo "[FALLA] semantico: $nombre\n   ", $error['mensaje'], "\n";
        continue;
    }

    $errores = ErroresSemanticos($codigo);
    $correcto = count($errores) === count($mensajes);

    foreach ($mensajes as $i => $fragmento) {
        $correcto = $correcto && isset($errores[$i]) && str_contains($errores[$i]['error'], $fragmento);
    }

    if ($correcto) {
        $ok++;
        echo "[ok]    semantico: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] semantico: $nombre\n   ", json_encode($errores, JSON_UNESCAPED_UNICODE), "\n";
    }
}

/* ------------------------------------------------------------
 * 5. Arbol de sintaxis abstracta (AST)
 * ------------------------------------------------------------
 */

function ConstruirAST(string $codigo): NodoPrograma
{
    return (new ConstructorAST(new Tokenizador($codigo, new TablaLexica())))->Construir();
}

/* Primera instruccion del bloque 'controlar' del primer edificio. */
function PrimeraInstruccion(string $codigo): Nodo
{
    return ConstruirAST($codigo)->edificios[0]->controlar->instrucciones[0];
}

/* Condicion en una sola linea: (a > 1 y b < 2) */
function TextoCondicion(Nodo $nodo): string
{
    return match (true) {
        $nodo instanceof NodoLogico =>
            '(' . TextoCondicion($nodo->izquierda) . " {$nodo->operador} " . TextoCondicion($nodo->derecha) . ')',
        $nodo instanceof NodoComparacion =>
            TextoCondicion($nodo->izquierda) . " {$nodo->operador} " . TextoCondicion($nodo->derecha),
        $nodo instanceof NodoNombre => $nodo->nombre,
        $nodo instanceof NodoLiteral => $nodo->valor,
        default => '?'
    };
}

foreach (PROGRAMAS as $nombrePrograma => $codigo) {
    try {
        $ast = ConstruirAST($codigo);
        $correcto = count($ast->edificios) > 0;
        $detalle = '';
    } catch (Throwable $e) {
        $correcto = false;
        $detalle = $e->getMessage();
    }

    if ($correcto) {
        $ok++;
        echo "[ok]    ast: $nombrePrograma\n";
    } else {
        $fallos++;
        echo "[FALLA] ast: $nombrePrograma\n   ", $detalle, "\n";
    }
}

$casosAST = [
    'estructura edificio/piso/espacio/dispositivo' => function (): bool {
        $ast = ConstruirAST('edificio U { piso 2 { salon A201 { luz l1; sensor t = 28; } sala { } } }');
        $piso = $ast->edificios[0]->pisos[0];
        $salon = $piso->espacios[0];
        $sensor = $salon->dispositivos[1];
        return $ast->edificios[0]->nombre === 'U'
            && $ast->edificios[0]->controlar === null
            && $piso->nombre === '2'
            && $salon->tipo === 'salon' && $salon->nombre === 'A201'
            && $piso->espacios[1]->nombre === 'sala'
            && $salon->dispositivos[0]->tipo === LUZ
            && $sensor->tipo === SENSOR
            && $sensor->valorInicial->tipo === 'numero' && $sensor->valorInicial->valor === '28';
    },
    'accion con en' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { encender v1 en sala; } }');
        return $n instanceof NodoAccion && $n->accion === ENCENDER
            && $n->objetivo instanceof NodoNombre && $n->objetivo->nombre === 'v1' && $n->espacio->nombre === 'sala';
    },
    'accion con nombres numericos' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { encender 101 en 202; } }');
        return $n->objetivo instanceof NodoNombre && $n->objetivo->nombre === '101'
            && $n->espacio->nombre === '202';
    },
    'colectivo en un piso' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { apagar todo en piso2; } }');
        return $n->objetivo instanceof NodoColectivo && $n->espacio->nombre === 'piso2';
    },
    'accion colectiva' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { apagar luces en sala; } }');
        return $n->objetivo instanceof NodoColectivo && $n->objetivo->tipo === LUCES;
    },
    'velocidad y asignacion' => function (): bool {
        $ast = ConstruirAST('edificio A { controlar { velocidad v1 en s = 3; t = "alto"; } }');
        [$vel, $asig] = $ast->edificios[0]->controlar->instrucciones;
        return $vel instanceof NodoVelocidad && $vel->valor->valor === '3' && $vel->espacio->nombre === 's'
            && $asig instanceof NodoAsignacion && $asig->valor->tipo === 'cadena' && $asig->valor->valor === 'alto';
    },
    "'y' se agrupa antes que 'o'" => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { si a > 1 o b < 2 y c == 3 { } } }');
        return TextoCondicion($n->condicion) === '(a > 1 o (b < 2 y c == 3))';
    },
    'parentesis cambian la agrupacion' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { si (a > 1 o b < 2) y c == x { } } }');
        return TextoCondicion($n->condicion) === '((a > 1 o b < 2) y c == x)';
    },
    'parentesis anidados' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { si (a > 1 y (b < 2 o c == x)) o d != 3 { } } }');
        return TextoCondicion($n->condicion) === '((a > 1 y (b < 2 o c == x)) o d != 3)';
    },
    'sino si encadenado' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { si a > 1 { } sino si a > 0 { } sino { apagar x; } } }');
        return $n instanceof NodoSi
            && $n->sino instanceof NodoSi
            && $n->sino->sino instanceof NodoBloque
            && $n->sino->sino->instrucciones[0] instanceof NodoAccion;
    },
    'cuando dentro de si' => function (): bool {
        $n = PrimeraInstruccion('edificio A { controlar { si a > 1 { cuando b == detectado { estado todo; } } } }');
        $cuando = $n->entonces->instrucciones[0];
        return $n->sino === null
            && $cuando instanceof NodoCuando
            && $cuando->condicion->derecha instanceof NodoNombre
            && $cuando->cuerpo->instrucciones[0]->objetivo instanceof NodoColectivo;
    },
    "'y' y 'o' como nombres" => function (): bool {
        $ast = ConstruirAST('edificio 101 { piso 1 { salon y { luz o; } } controlar { si o == 1 y y > 2 { } } }');
        $salon = $ast->edificios[0]->pisos[0]->espacios[0];
        $si = $ast->edificios[0]->controlar->instrucciones[0];
        return $salon->nombre === 'y' && $salon->dispositivos[0]->nombre === 'o'
            && TextoCondicion($si->condicion) === '(o == 1 y y > 2)';
    },
    'dos edificios' => function (): bool {
        return count(ConstruirAST('edificio A { } ; edificio B { }')->edificios) === 2;
    },
    'lineas y columnas' => function (): bool {
        $n = PrimeraInstruccion("edificio A {\n  controlar {\n    apagar x;\n  }\n}");
        return $n->linea === 3 && $n->columna === 5;
    }
];

foreach ($casosAST as $nombre => $caso) {
    try {
        $correcto = $caso();
    } catch (Throwable $e) {
        $correcto = false;
    }

    if ($correcto) {
        $ok++;
        echo "[ok]    ast: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] ast: $nombre\n";
    }
}


/* ------------------------------------------------------------
 * 6. Generador de Arduino (.ino)
 * ------------------------------------------------------------
 */

/* Las fases 3 a 7: AST, semántico, intermedio, optimización y programa (.ino o .py). */
function GenerarIno(string $codigo, array $pines = [], bool $optimizar = true, string|array $placa = 'esp32'): string
{
    $arbol = ConstruirAST($codigo);
    $semantico = new AnalizadorSemantico(0, 5);

    if (!$semantico->Analizar($arbol)) {
        throw new DomainException('semantico: ' . implode(' | ', array_column($semantico->getErrores(), 'mensaje')));
    }

    $intermedio = (new GeneradorIntermedio())->Generar($arbol);

    if ($optimizar) {
        $intermedio = (new Optimizador())->Optimizar($intermedio);
    }

    return Generador::Crear($placa, $pines)->Generar($intermedio, $semantico->getTabla(), 'prueba.domus');
}

function Registrar(bool $correcto, string $nombre, string $detalle = ''): void
{
    global $ok, $fallos;

    if ($correcto) {
        $ok++;
        echo "[ok]    ino: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] ino: $nombre\n", $detalle !== '' ? "   $detalle\n" : '';
    }
}

$carpetaIno = sys_get_temp_dir() . '/domus_pruebas_' . getmypid();
@mkdir($carpetaIno, 0777, true);
$generados = [];

foreach (PROGRAMAS as $nombrePrograma => $codigo) {
    if (ErroresSemanticos($codigo) !== []) {
        Registrar(false, $nombrePrograma, 'el semantico rechaza el programa');
        continue;   // el generador solo recibe programas aceptados
    }

    try {
        $ino = GenerarIno($codigo);
        $ruta = $carpetaIno . '/' . preg_replace('/\W+/', '_', $nombrePrograma) . '.ino';
        file_put_contents($ruta, $ino);
        $generados[] = $ruta;
        Registrar(str_contains($ino, 'void setup()'), $nombrePrograma);
    } catch (Throwable $e) {
        Registrar(false, $nombrePrograma, $e->getMessage());
    }
}

/* nombre => [código, pines, texto que debe aparecer en el .ino] */
$casosIno = [
    'pines del archivo de configuracion' => [
        'edificio A { piso 1 { sala { luz l1; sensor t; } } }',
        ['l1' => 23, 'sala.t' => ['pin' => 35, 'rango' => [10, 40]]],
        ['Luz l1_sala = {"l1", "sala", 23, false};', 'SensorNumero t_sala = {"t", "sala", 35, 0, 10, 40};']
    ],
    'sino si se traduce a saltos (goto)' => [
        'edificio A { piso 1 { s { sensor t; luz l; } } controlar { si t > 3 { encender l; } sino si t > 1 { apagar l; } sino { estado l; } } }',
        [],
        ['float t1 = 0;', 't1 = t_s.valor;', 't2 = (t1 > 3);', 'if (!t2) goto L1;', 'goto L2;', "L1:;\n", 'if (!t4) goto L3;', 'estado(l_s);']
    ],
    'y / o con parentesis' => [
        'edificio A { piso 1 { s { sensor a; sensor b; luz l; } } controlar { si a > 1 y (b < 2 o b == 5) { encender l; } } }',
        [],
        ['t4 = (t3 < 2);', 't5 = (t3 == 5);', 't6 = t4 || t5;', 't7 = t2 && t6;', 'if (!t7) goto L1;']
    ],
    'sensor de texto y cuando' => [
        'edificio A { piso 1 { s { sensor m = ninguno; luz l; } } controlar { cuando m == detectado { encender l; } m = detectado; } }',
        [],
        ['SensorTexto m_s = {"m", "s", 13, "ninguno", "ninguno", "detectado"};', 'String t1;',
         't2 = (String(t1) == String("detectado"));', 'return t2;', 'asignar(m_s, "detectado");', 'cuando1Activo = true;',
         "void cuerpo_cuando1() {\n  // linea 1\n  encender(l_s);"]
    ],
    'colectivo solo con los tipos que admiten la accion' => [
        'edificio A { piso 1 { s { luz l; ventilador v; puerta p; } } controlar { apagar todo en s; } }',
        [],
        ['apagar(l_s);', 'apagar(v_s);']
    ],
    'varios edificios con nombres repetidos' => [
        'edificio A { piso 1 { s { luz l; } } controlar { encender l; } } edificio B { piso 1 { s { luz l; } } controlar { encender l en s; } }',
        [],
        ['Luz A_s_l = ', 'Luz B_s_l = ', "void controlar_A() {\n  // linea 1\n  encender(A_s_l);", "void controlar_B() {\n  // linea 1\n  encender(B_s_l);"]
    ],
    'colectivo en un piso' => [
        'edificio A { piso 1 { s { luz a; } } piso 2 { t { luz b; ventilador v; } } controlar { apagar todo en piso2; } }',
        [],
        ["void controlar_A() {\n  // linea 1\n  apagar(b_t);", "\n  apagar(v_t);"]
    ],
    'mismo nombre en dos espacios, elegido con en' => [
        'edificio A { piso 1 { s { luz l; } t { luz l; } } controlar { encender l en t; } }',
        [],
        ["void controlar_A() {\n  // linea 1\n  encender(l_t);"]
    ],
    'sensor sin conexion' => [
        'edificio A { piso 1 { s { sensor t = 5; } } }',
        ['t' => ['lectura' => 'ninguna']],
        ['SensorNumero t_s = {"t", "s", -1, 5, 0, 100};']
    ]
];

foreach ($casosIno as $nombre => [$codigo, $pines, $esperados]) {
    try {
        $ino = GenerarIno($codigo, $pines);
        $faltan = array_filter($esperados, fn (string $t): bool => !str_contains($ino, $t));
        Registrar($faltan === [], $nombre, 'falta: ' . implode(' | ', $faltan));
    } catch (Throwable $e) {
        Registrar(false, $nombre, $e->getMessage());
    }
}

/* nombre => [código, pines, parte del mensaje de error] */
$erroresIno = [
    'pin repetido' => [
        'edificio A { piso 1 { s { luz a; luz b; } } }', ['a' => 2, 'b' => 2], 'esta asignado'
    ],
    'pin solo de entrada para una salida' => [
        'edificio A { piso 1 { s { luz a; } } }', ['a' => 34], 'no sirve como salida digital'
    ],
    'sensor numerico comparado con texto' => [
        'edificio A { piso 1 { s { sensor t = 3; } } controlar { si t == alto { } } }', [], "semantico: Operando 'alto' no declarado"
    ],
    'texto comparado con >' => [
        'edificio A { piso 1 { s { sensor m = no; } } controlar { si m > si { } } }', [], ''
    ],
    'accion incompatible con colectivo' => [
        'edificio A { piso 1 { s { luz l; } } controlar { abrir luces; } }', [], "semantico: Acción 'abrir' incompatible con 'luces'"
    ],
    'nombre ambiguo' => [
        'edificio A { piso 1 { s { luz l; } t { luz l; } } controlar { encender l; } }', [], 'semantico: Referencia \'l\' ambigua'
    ],
    'lectura digital en sensor numerico' => [
        'edificio A { piso 1 { s { sensor t; } } controlar { si t > 3 { } } }', ['t' => ['lectura' => 'digital']], 'lo lee como digital'
    ]
];

foreach ($erroresIno as $nombre => [$codigo, $pines, $mensaje]) {
    try {
        GenerarIno($codigo, $pines);
        Registrar(false, "error: $nombre", 'no se detecto el error');
    } catch (ErrorGeneracion | DomainException $e) {
        /* Algunos errores los detecta antes el semántico (DomainException). */
        Registrar($mensaje === '' || str_contains($e->getMessage(), $mensaje), "error: $nombre", $e->getMessage());
    } catch (Throwable $e) {
        /* 'si' es palabra reservada: ese caso lo rechaza antes el sintactico. */
        Registrar($mensaje === '', "error: $nombre", $e->getMessage());
    }
}

/*
 * Ejecuta un programa sin pasar por la consola del sistema y con
 * un tiempo límite. Devuelve [código de salida, salida], o
 * [null, ''] si no se pudo iniciar o tardó demasiado.
 */
function Lanzar(array $comando, int $segundos = 120): array
{
    $proceso = @proc_open($comando, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tuberias);

    if (!is_resource($proceso)) {
        return [null, ''];
    }

    stream_set_blocking($tuberias[1], false);
    stream_set_blocking($tuberias[2], false);
    $salida = '';
    $limite = microtime(true) + $segundos;

    while (true) {
        $salida .= stream_get_contents($tuberias[1]) . stream_get_contents($tuberias[2]);
        $estado = proc_get_status($proceso);

        if (!$estado['running']) {
            $salida .= stream_get_contents($tuberias[1]) . stream_get_contents($tuberias[2]);
            proc_close($proceso);
            return [$estado['exitcode'], $salida];
        }

        if (microtime(true) > $limite) {
            proc_terminate($proceso);
            proc_close($proceso);
            return [null, ''];
        }

        usleep(20000);
    }
}

/* Compilar con g++ y simular (solo si g++ está instalado). */
$simulado = __DIR__ . '/arduino_simulado';
[$codigoSalida] = Lanzar(['g++', '--version'], 30);

if ($codigoSalida !== 0) {
    echo "[--]    ino: g++ no esta instalado (o no respondio); se omite la compilacion\n";
} else {
    [$codigoSalida, $salida] = Lanzar(array_merge(
        ['g++', '-std=c++17', '-Wall', '-Werror', '-fsyntax-only', '-I', $simulado, '-x', 'c++'],
        $generados
    ));
    Registrar(
        $codigoSalida === 0,
        'los ' . count($generados) . ' .ino compilan con g++',
        $codigoSalida === null ? 'g++ no termino a tiempo' : substr($salida, 0, 1500)
    );

    /* Simulación: el evento 'cuando' reacciona a los cambios de los sensores. */
    $ino = $carpetaIno . '/simulacion.ino';
    $exe = $carpetaIno . '/simulacion' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    file_put_contents($ino, GenerarIno(
        'edificio A { piso 1 { s { sensor t = 20; luz l; ventilador v; } } controlar {'
        . ' cuando t > 30 { encender l; velocidad v = 2; encender v; } } }',
        ['l' => 5, 'v' => 4, 't' => 34]
    ));
    [$codigoSalida, $salida] = Lanzar([
        'g++', '-std=c++17', '-I', $simulado, '-x', 'c++', $ino,
        '-x', 'none', "$simulado/simulador.cpp", '-o', $exe
    ]);

    if ($codigoSalida !== 0) {
        Registrar(false, 'simulacion', $codigoSalida === null ? 'g++ no termino a tiempo' : substr($salida, 0, 1500));
    } else {
        /* 34=0 -> t = 0 (no dispara); 34=4095 -> t = 100 (dispara). */
        [, $texto] = Lanzar([$exe, '34=0', '34=4095'], 30);
        $texto = str_replace("\r\n", "\n", $texto);
        $antes = strstr($texto, '--- pin 34 = 4095', true);
        Registrar(
            $antes !== false
            && !str_contains($antes, '[pin 5 -> HIGH]')
            && str_contains($texto, "[pin 5 -> HIGH]\nl (s): encendido")
            && str_contains($texto, '[pin 4 -> PWM 102]'),
            'simulacion: cuando reacciona al sensor',
            $texto
        );
    }
}

/* ------------------------------------------------------------
 * 6b. Generador de Python para Raspberry Pi (.py)
 *
 *     El MISMO codigo intermedio, otro destino. Si hay Python,
 *     los .py se compilan y se simulan con tests/raspberry_simulado.
 * ------------------------------------------------------------
 */

$generadosPy = [];

foreach (PROGRAMAS as $nombrePrograma => $codigo) {
    if (ErroresSemanticos($codigo) !== []) {
        continue;   // ya se informo en la seccion del .ino
    }

    try {
        $py = GenerarIno($codigo, [], true, 'raspberry');
        $ruta = $carpetaIno . '/' . preg_replace('/\W+/', '_', $nombrePrograma) . '.py';
        file_put_contents($ruta, $py);
        $generadosPy[] = $ruta;
    } catch (Throwable $e) {
        Probar(false, "py: $nombrePrograma", $e->getMessage());
    }
}

Probar(count($generadosPy) > 0, 'py: se genera un .py para cada programa aceptado (' . count($generadosPy) . ')');

/* nombre => [código, pines, texto que debe aparecer en el .py] */
$casosPy = [
    'pines GPIO y canales del MCP3008' => [
        'edificio A { piso 1 { sala { luz l1; sensor t; sensor m = no; } } controlar { si m == detectado { } } }',
        ['l1' => 26, 'sala.t' => ['pin' => 3, 'rango' => [10, 40]]],
        ['l1_sala = Luz("l1", "sala", 26)', 't_sala = SensorNumero("t", "sala", 3, 0, 10, 40)',
         'm_sala = SensorTexto("m", "sala", 23, "no", "no", "detectado")', 'from gpiozero import DigitalInputDevice, LED, MCP3008']
    ],
    'sino si se traduce a una maquina de bloques' => [
        'edificio A { piso 1 { s { sensor t; luz l; } } controlar { si t > 3 { encender l; } sino si t > 1 { apagar l; } sino { estado l; } } }',
        [],
        ['bloque = "inicio"', 'while True:', "if not t2:", 'bloque = "L1"', 'elif bloque == "L1":', 'l_s.estado()', "            break"]
    ],
    'cuando como objeto Evento' => [
        'edificio A { piso 1 { s { sensor m = ninguno; luz l; } } controlar { cuando m == detectado { encender l; } m = detectado; } }',
        [],
        ['cuando1 = Evento(condicion_cuando1, cuerpo_cuando1)', 'cuando1.activar()', 'm_s.asignar("detectado")',
         't2 = (t1 == "detectado")', "def revisar_eventos():\n    cuando1.revisar()"]
    ],
    'y / o en Python' => [
        'edificio A { piso 1 { s { sensor a; sensor b; luz l; } } controlar { si a > 1 y (b < 2 o b == 5) { encender l; } } }',
        [],
        ['t6 = t4 or t5', 't7 = t2 and t6']
    ],
    'sensor sin conexion' => [
        'edificio A { piso 1 { s { sensor t = 5; } } }',
        ['t' => ['lectura' => 'ninguna']],
        ['t_s = SensorNumero("t", "s", None, 5, 0, 100)']
    ]
];

foreach ($casosPy as $nombre => [$codigo, $pines, $esperados]) {
    try {
        $py = GenerarIno($codigo, $pines, true, 'raspberry');
        $faltan = array_filter($esperados, fn (string $t): bool => !str_contains($py, $t));
        Probar($faltan === [], "py: $nombre", 'falta: ' . implode(' | ', $faltan));
    } catch (Throwable $e) {
        Probar(false, "py: $nombre", $e->getMessage());
    }
}

/* nombre => [código, pines, parte del mensaje de error] */
$erroresPy = [
    'GPIO del bus SPI' => ['edificio A { piso 1 { s { luz a; } } }', ['a' => 10], 'lo usa el conversor MCP3008'],
    'GPIO fuera de rango' => ['edificio A { piso 1 { s { luz a; } } }', ['a' => 30], 'no existe en la placa Raspberry Pi'],
    'canal del MCP3008 inexistente' => ['edificio A { piso 1 { s { sensor t; } } }', ['t' => 9], 'canal de 0 a 7'],
    'GPIO repetido' => ['edificio A { piso 1 { s { luz a; luz b; } } }', ['a' => 17, 'b' => 17], 'esta asignado'],
    'canal y GPIO con el mismo numero no chocan' => ['edificio A { piso 1 { s { luz a; sensor t; } } }', ['a' => 5, 't' => 5], '']
];

foreach ($erroresPy as $nombre => [$codigo, $pines, $mensaje]) {
    try {
        GenerarIno($codigo, $pines, true, 'raspberry');
        Probar($mensaje === '', "py: error: $nombre", 'no se detecto el error');
    } catch (ErrorGeneracion $e) {
        Probar($mensaje !== '' && str_contains($e->getMessage(), $mensaje), "py: error: $nombre", $e->getMessage());
    }
}

/* Compilar con Python y simular (solo si Python está instalado). */
$python = __DIR__ . '/raspberry_simulado';
[$codigoSalida] = Lanzar(['python', '--version'], 30);

if ($codigoSalida !== 0) {
    echo "[--]    py: Python no esta instalado (o no respondio); se omite la compilacion\n";
} else {
    $fallidos = [];

    foreach ($generadosPy as $ruta) {
        [$codigoSalida, $salida] = Lanzar(['python', '-B', '-X', 'utf8', '-c', 'import sys; compile(open(sys.argv[1], encoding="utf-8").read(), sys.argv[1], "exec")', $ruta], 60);
        if ($codigoSalida !== 0) {
            $fallidos[] = basename($ruta) . ': ' . substr($salida, 0, 500);
        }
    }

    Probar($fallidos === [], 'py: los ' . count($generadosPy) . ' .py compilan con Python', implode("\n", $fallidos));

    /* Simulación: el mismo programa que el .ino, ahora en la Raspberry Pi. */
    $py = $carpetaIno . '/simulacion.py';
    file_put_contents($py, GenerarIno(
        'edificio A { piso 1 { s { sensor t = 20; luz l; ventilador v; } } controlar {'
        . ' cuando t > 30 { encender l; velocidad v = 2; encender v; } } }',
        ['l' => 5, 'v' => 6, 't' => 0],
        true,
        'raspberry'
    ));

    /* CH0=0 -> t = 0 (no dispara); CH0=1 -> t = 100 (dispara). */
    [, $texto] = Lanzar(['python', '-B', '-X', 'utf8', "$python/simulador.py", $py, 'CH0=0', 'CH0=1'], 60);
    $texto = str_replace("\r\n", "\n", $texto);
    $antes = strstr($texto, '--- CH0 = 1', true);
    Probar(
        $antes !== false
        && !str_contains($antes, '[GPIO5 -> on]')
        && str_contains($texto, "[GPIO5 -> on]\nl (s): encendido")
        && str_contains($texto, '[GPIO6 -> PWM 0.40]'),
        'py: simulacion: cuando reacciona al sensor',
        $texto
    );
}

/* El destino se elige en el compilador completo. */
$enPi = Compilador::Compilar(
    'edificio A { piso 1 { s { luz l; } } controlar { encender l; } }', [], 'casa.domus', true, 'raspberry'
);
Probar(
    $enPi['aceptado'] && $enPi['extension'] === 'py' && $enPi['placa'] === 'raspberry'
    && str_contains($enPi['codigo'], "def controlar_A():\n    # linea 1\n    l_s.encender()")
    && ($enPi['conexiones'][0]['pin'] ?? null) === 'GPIO17',
    'py: el compilador genera Python con destino raspberry'
);


/* ------------------------------------------------------------
 * 6c. Perfiles de placa (placas/*.json)
 *
 *     El hardware esta separado del programa: el mismo .domus
 *     se compila para cada placa cambiando solo el perfil.
 * ------------------------------------------------------------
 */

$disponibles = PerfilPlaca::Disponibles();
Probar(
    isset($disponibles['esp32'], $disponibles['raspberry'], $disponibles['uno']) && array_key_first($disponibles) === 'esp32',
    'placa: se cargan los perfiles de placas/ (' . implode(', ', array_keys($disponibles)) . ')'
);

$casaCompleta = 'edificio A { piso 1 { s { luz l; ventilador v; puerta p; sensor t = 20; sensor m = ninguno; } } controlar {'
    . ' cuando t > 30 { encender l; velocidad v = 2; encender v; } cuando m == detectado { abrir p; } } }';

$porPlaca = [];
foreach (array_keys($disponibles) as $id) {
    $r = Compilador::Compilar($casaCompleta, [], 'casa.domus', true, $id);
    $porPlaca[$id] = $r;
    Probar($r['aceptado'] && $r['placa'] === $id, "placa: el mismo programa compila para '$id'", $r['error']['mensaje'] ?? '');
}

/* Arduino Uno: mismo generador de C++, otro perfil. */
$uno = $porPlaca['uno']['codigo'] ?? '';
$pinesUno = array_column($porPlaca['uno']['conexiones'] ?? [], 'pin', 'nombre');
$esperados = ['#include <Servo.h>', 'pinMode(s.pin, INPUT); }', 'analogRead(s.pin) / 1023.0', 'Luz l_s = {"l", "s", 2, false};',
    'Ventilador v_s = {"v", "s", 3, false, 5};', 'Puerta p_s = {"p", "s", 9, false};', 'SensorNumero t_s = {"t", "s", 14, 20, 0, 100};'];
$faltan = array_filter($esperados, fn (string $t): bool => !str_contains($uno, $t));
Probar(
    $faltan === [] && ($pinesUno['t'] ?? null) === 'A0' && !str_contains($uno, 'ESP32'),
    'placa: Arduino Uno (Servo.h, entrada sin pulldown, ADC de 1023, PWM en 3, A0)',
    'falta: ' . implode(' | ', $faltan) . ' · pines: ' . json_encode($pinesUno)
);

/* Wokwi: el circuito (diagram.json) para probar sin la placa. */
$pinesWokwi = [
    'esp32' => ['3V3', '5V', 'GND.1', 'GND.2', 'GND.3', 'VP', 'VN', '0', '2', '4', '5', '12', '13', '14', '15', '16', '17', '18', '19',
        '21', '22', '23', '25', '26', '27', '32', '33', '34', '35'],
    'uno' => array_merge(array_map('strval', range(0, 13)), ['A0', 'A1', 'A2', 'A3', 'A4', 'A5', 'GND.1', 'GND.2', 'GND.3', '5V', 'VIN'])
];

foreach ($pinesWokwi as $id => $validos) {
    $w = $porPlaca[$id]['wokwi'] ?? null;
    $diagrama = json_decode($w['diagrama'] ?? '', true);
    $problemas = [];

    if (!is_array($diagrama)) {
        $problemas[] = 'diagram.json no es JSON';
    } else {
        $partes = array_column($diagrama['parts'], 'type', 'id');

        foreach ($diagrama['connections'] as [$desde, $hasta]) {
            foreach ([$desde, $hasta] as $punta) {
                [$parte, $pin] = explode(':', $punta, 2);
                if (!isset($partes[$parte])) $problemas[] = "parte inexistente: $punta";
                if ($parte === 'placa' && !in_array($pin, $validos, true)) $problemas[] = "pin que la placa no tiene: $punta";
            }
        }

        foreach (['wokwi-led', 'wokwi-resistor', 'wokwi-servo', 'wokwi-potentiometer', 'wokwi-slide-switch'] as $tipo) {
            if (!in_array($tipo, $partes, true)) $problemas[] = "falta $tipo";
        }
    }

    $biblioteca = $id === 'esp32' ? "ESP32Servo\n" : "Servo\n";
    Probar(
        $problemas === [] && ($w['bibliotecas'] ?? '') === $biblioteca && str_starts_with($w['proyecto'] ?? '', 'https://wokwi.com/'),
        "placa: Wokwi para '$id' (diagram.json con pines validos y libraries.txt)",
        implode(' | ', $problemas) . ' ' . json_encode($w['bibliotecas'] ?? null)
    );
}

Probar(array_key_exists('wokwi', $porPlaca['raspberry']) && $porPlaca['raspberry']['wokwi'] === null, 'placa: Wokwi no tiene la Raspberry Pi (sin diagrama)');

/* El IDE de Arduino escribe los prototipos antes de la primera función: los struct deben ir antes. */
foreach (['esp32', 'uno'] as $id) {
    $codigoIno = $porPlaca[$id]['codigo'] ?? '';
    preg_match_all('/^struct \w+/m', $codigoIno, $structs, PREG_OFFSET_CAPTURE);
    preg_match('/^\w[\w<>&* ]* \w+\([^;]*\{/m', $codigoIno, $primera, PREG_OFFSET_CAPTURE);
    $ultimoStruct = max(array_column($structs[0], 1) ?: [PHP_INT_MAX]);
    Probar(
        $structs[0] !== [] && isset($primera[0]) && $ultimoStruct < $primera[0][1],
        "placa: en el .ino de '$id' los struct van antes de la primera funcion (prototipos del IDE de Arduino)",
        'primera funcion: ' . ($primera[0][0] ?? '?')
    );
}

/* nombre => [placa, código, pines, parte del mensaje de error] */
$erroresPlaca = [
    'ventilador en un pin sin PWM (Uno)' => ['uno', 'edificio A { piso 1 { s { ventilador v; } } }', ['v' => 2], 'no sirve como salida PWM'],
    'pin reservado (Uno, TX/RX)' => ['uno', 'edificio A { piso 1 { s { luz l; } } }', ['l' => 0], 'esta reservado'],
    'pin que no existe (Uno)' => ['uno', 'edificio A { piso 1 { s { luz l; } } }', ['l' => 25], 'no existe'],
    'conversor externo con C++' => [
        ['nombre' => 'Placa con MCP3008', 'generador' => 'arduino', 'pines' => ['salida' => [2]], 'analogico' => ['conversor' => 'MCP3008', 'canales' => 8]],
        'edificio A { piso 1 { s { sensor t; } } controlar { si t > 3 { } } }', [], 'solo sabe usar analogRead'
    ],
    'Python sin conversor para un sensor numerico' => [
        ['nombre' => 'Placa sin ADC', 'generador' => 'python', 'pines' => ['salida' => [2], 'analogico' => [3]]],
        'edificio A { piso 1 { s { sensor t; } } controlar { si t > 3 { } } }', [], 'necesita un conversor'
    ],
    'perfil sin generador' => [['nombre' => 'X', 'pines' => []], 'edificio A { piso 1 { s { luz l; } } }', [], "falta el campo 'generador'"],
    'capacidad desconocida' => [
        ['nombre' => 'X', 'generador' => 'arduino', 'pines' => ['motor' => [2]]], 'edificio A { piso 1 { s { luz l; } } }', [], "capacidad 'motor' desconocida"
    ],
    'placa inexistente' => ['arduino_mega', 'edificio A { piso 1 { s { luz l; } } }', [], 'desconocida']
];

foreach ($erroresPlaca as $nombre => [$placa, $codigo, $pines, $mensaje]) {
    $r = Compilador::Compilar($codigo, $pines, 'casa.domus', true, $placa);
    Probar(
        !$r['aceptado'] && $r['fase'] === 'generacion' && str_contains($r['error']['mensaje'] ?? '', $mensaje),
        "placa: error: $nombre",
        $r['error']['mensaje'] ?? 'no se detecto el error'
    );
}

/* Un perfil propio minimo: solo un pin de salida. */
$miniPlaca = ['nombre' => 'Placa minima', 'generador' => 'arduino', 'pines' => ['salida' => [7]]];
$r = Compilador::Compilar('edificio A { piso 1 { s { luz l; } } }', [], 'casa.domus', true, $miniPlaca);
$r2 = Compilador::Compilar('edificio A { piso 1 { s { luz l; luz k; } } }', [], 'casa.domus', true, $miniPlaca);
Probar(
    $r['aceptado'] && ($r['conexiones'][0]['pin'] ?? null) === '7'
    && !$r2['aceptado'] && str_contains($r2['error']['mensaje'], 'no quedan pines libres'),
    'placa: perfil propio (un solo pin: se usa y se agota)',
    ($r['error']['mensaje'] ?? '') . ' / ' . ($r2['error']['mensaje'] ?? '')
);

/* El .ino del Uno compila con g++ y se simula (el sensor en A0 = pin 14, de 0 a 1023). */
[$codigoSalida] = Lanzar(['g++', '--version'], 30);

if ($codigoSalida !== 0) {
    echo "[--]    placa: g++ no esta instalado; se omite la simulacion del Arduino Uno\n";
} elseif ($uno !== '') {
    $ino = $carpetaIno . '/uno.ino';
    $exe = $carpetaIno . '/uno' . (PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
    file_put_contents($ino, $uno);
    [$codigoSalida, $salida] = Lanzar([
        'g++', '-std=c++17', '-Wall', '-Werror', '-I', $simulado, '-x', 'c++', $ino,
        '-x', 'none', "$simulado/simulador.cpp", '-o', $exe
    ]);

    if ($codigoSalida !== 0) {
        Probar(false, 'placa: Arduino Uno compila y se simula', $codigoSalida === null ? 'g++ no termino a tiempo' : substr($salida, 0, 1500));
    } else {
        [, $texto] = Lanzar([$exe, '14=0', '14=1023'], 30);
        $texto = str_replace("\r\n", "\n", $texto);
        Probar(
            str_contains($texto, "t (s): = 100") && str_contains($texto, "[pin 2 -> HIGH]\nl (s): encendido")
            && str_contains($texto, '[pin 3 -> PWM 102]'),
            'placa: Arduino Uno compila y se simula',
            $texto
        );
    }
}

array_map('unlink', glob("$carpetaIno/*") ?: []);
@rmdir($carpetaIno);


/* ------------------------------------------------------------
 * 7. Compilador completo (las 7 fases, como domus.php)
 *
 *    nombre => [codigo, fase esperada (null = aceptado)]
 * ------------------------------------------------------------
 */

$programaFinal = <<<'DOMUS'
edificio Universidad {
    piso 1 {
        aula A101 {
            luz principal;
            ventilador ventilador1;
            sensor temperatura = 22;
        }
    }
    piso 2 {
        sala sala1 {
            luz principal;
            puerta entrada;
            sensor movimiento = ninguno;
        }
    }
    controlar {
        encender principal en A101;
        apagar ventilador1 en A101;
        si temperatura > 30 {
            velocidad ventilador1 en A101 = 4;
        }
        cuando movimiento == detectado {
            encender principal en sala1;
            cerrar entrada en sala1;
        }
        apagar todo en piso2;
    }
}
DOMUS;

$casosCompilador = [
    "acepta 'controlar' y 'en'" => [$programaFinal, null],
    "rechaza 'ejecutar'" => [str_replace('controlar {', 'ejecutar {', $programaFinal), 'sintactico'],
    'rechaza rutas con punto' => [str_replace('encender principal en A101;', 'encender Universidad.piso1.A101.principal;', $programaFinal), 'lexico'],
    "rechaza puntos despues de 'en'" => [str_replace('cerrar entrada en sala1;', 'cerrar entrada en piso2.sala1;', $programaFinal), 'lexico'],
    "rechaza un espacio inexistente en 'en'" => [str_replace('cerrar entrada en sala1;', 'cerrar entrada en A101;', $programaFinal), 'semantico'],
    'rechaza una accion incompatible' => [str_replace('cerrar entrada en sala1;', 'encender entrada en sala1;', $programaFinal), 'semantico']
];

foreach ($casosCompilador as $nombre => [$codigo, $fase]) {
    $r = Compilador::Compilar($codigo, [], 'final.domus');
    $correcto = $fase === null
        ? $r['aceptado'] && $r['ast'] !== null && str_contains($r['codigo'], 'void controlar_Universidad() {')
            && str_contains($r['codigo'], 'encender(principal_A101);') && str_contains($r['codigo'], 'cerrar(entrada_sala1);')
        : !$r['aceptado'] && $r['fase'] === $fase;

    if ($correcto) {
        $ok++;
        echo "[ok]    compilador: $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] compilador: $nombre\n   ", $r['error']['mensaje'] ?? 'se esperaba un error', "\n";
    }
}

/* Optimización desactivada (-O0): el .ino sale del intermedio tal cual. */
$sinOptimizar = Compilador::Compilar($programaFinal, [], 'final.domus', false);
$correcto = $sinOptimizar['aceptado'] && $sinOptimizar['optimizaciones'] === []
    && $sinOptimizar['optimizado']['cantidad'] === $sinOptimizar['intermedio']['cantidad'];
Probar($correcto, 'compilador: sin optimizar (-O0)');


/* ------------------------------------------------------------
 * 8. Codigo intermedio (tres direcciones)
 *
 *    nombre => [codigo, lineas que deben aparecer en el texto]
 * ------------------------------------------------------------
 */

function Probar(bool $correcto, string $nombre, string $detalle = ''): void
{
    global $ok, $fallos;

    if ($correcto) {
        $ok++;
        echo "[ok]    $nombre\n";
    } else {
        $fallos++;
        echo "[FALLA] $nombre\n", $detalle !== '' ? '   ' . str_replace("\n", "\n   ", rtrim($detalle)) . "\n" : '';
    }
}

/* Devuelve [intermedio sin optimizar, optimizado, optimizador]. */
function Intermedio(string $codigo): array
{
    $arbol = ConstruirAST($codigo);
    $semantico = new AnalizadorSemantico(0, 5);

    if (!$semantico->Analizar($arbol)) {
        throw new DomainException(implode(' | ', array_column($semantico->getErrores(), 'mensaje')));
    }

    $intermedio = (new GeneradorIntermedio())->Generar($arbol);
    $optimizador = new Optimizador();

    return [$intermedio, $optimizador->Optimizar($intermedio), $optimizador];
}

/* Las instrucciones sin los espacios ni el comentario '; linea N'. */
function Instrucciones(ProgramaIntermedio $programa): array
{
    $lineas = [];

    foreach (explode("\n", $programa->Texto()) as $linea) {
        $linea = trim(preg_replace('/\s*; linea \d+$/', '', $linea));
        if ($linea !== '') {
            $lineas[] = $linea;
        }
    }

    return $lineas;
}

function Sala(string $declaraciones, string $ordenes): string
{
    return "edificio A { piso 1 { s { $declaraciones } } controlar { $ordenes } }";
}

$casosIntermedio = [
    'acciones en orden' => [
        Sala('luz l; ventilador v;', 'encender l; velocidad v = 3; apagar v;'),
        ['controlar_A:', 'encender l[s]', 'velocidad v[s] = 3', 'apagar v[s]']
    ],
    'si / sino con saltos' => [
        Sala('luz l; sensor t = 2;', 'si t > 3 { encender l; } sino { apagar l; }'),
        ['t1 = leer t[s]', 't2 = t1 > 3', 'si_falso t2 ir L1', 'encender l[s]', 'ir L2', 'L1:', 'apagar l[s]', 'L2:']
    ],
    'y / o en temporales' => [
        Sala('luz l; sensor a; sensor b;', 'si a > 1 o b < 2 y a != 0 { encender l; }'),
        ['t1 = leer a[s]', 't2 = t1 > 1', 't3 = leer b[s]', 't4 = t3 < 2', 't5 = leer a[s]', 't6 = t5 != 0', 't7 = t4 y t6', 't8 = t2 o t7', 'si_falso t8 ir L1']
    ],
    'cuando: evento con procedimientos propios' => [
        Sala('luz l; sensor m = ninguno;', 'cuando m == detectado { encender l; }'),
        ['activar_evento 1', 'condicion_cuando1:', 't1 = leer m[s]', 't2 = t1 == "detectado"', 'retornar t2', 'cuerpo_cuando1:', 'encender l[s]']
    ],
    'colectivo: una instruccion por dispositivo' => [
        Sala('luz a; luz b; puerta p;', 'apagar luces en s;'),
        ['apagar a[s]', 'apagar b[s]']
    ],
    'asignacion a un sensor' => [
        Sala('sensor t = 1; sensor m = ninguno;', 't = 25; m = detectado;'),
        ['t[s] = 25', 'm[s] = "detectado"']
    ]
];

foreach ($casosIntermedio as $nombre => [$codigo, $esperadas]) {
    try {
        [$intermedio] = Intermedio($codigo);
        $lineas = Instrucciones($intermedio);
        $faltan = array_diff($esperadas, $lineas);
        Probar($faltan === [], "intermedio: $nombre", 'faltan: ' . implode(' | ', $faltan) . "\n" . $intermedio->Texto());
    } catch (Throwable $e) {
        Probar(false, "intermedio: $nombre", $e->getMessage());
    }
}

/* El colectivo no incluye la puerta (no se puede 'apagar'). */
[$intermedio] = Intermedio(Sala('luz a; puerta p;', 'apagar todo en s;'));
Probar(!str_contains($intermedio->Texto(), 'p[s]'), 'intermedio: el colectivo omite los incompatibles');


/* ------------------------------------------------------------
 * 9. Optimizador
 *
 *    nombre => [codigo, deben quedar, no deben quedar, advertencia]
 * ------------------------------------------------------------
 */

$casosOptimizador = [
    'plegado: condicion siempre verdadera' => [
        Sala('luz l;', 'si 5 > 3 { encender l; } sino { apagar l; }'),
        ['encender l[s]'], ['apagar l[s]', 'si_falso'], "siempre es verdadera"
    ],
    'plegado: condicion siempre falsa' => [
        Sala('luz l;', 'si 1 > 2 { encender l; } apagar l;'),
        ['apagar l[s]'], ['encender l[s]', 'si_falso'], "siempre es falsa"
    ],
    'plegado de textos' => [
        Sala('luz l;', 'si "a" == "a" { encender l; }'),
        ['encender l[s]'], ['si_falso', 'comparar'], "siempre es verdadera"
    ],
    "propagacion: 'y' con una constante" => [
        Sala('luz l; sensor t;', 'si t > 1 y 2 > 1 { encender l; }'),
        ['t2 = t1 > 1', 'si_falso t2 ir L1'], [' y '], null
    ],
    "propagacion: 'o' con verdadero" => [
        Sala('luz l; sensor t;', 'si t > 1 o 2 > 1 { encender l; }'),
        ['encender l[s]'], ['leer', 'si_falso'], "siempre es verdadera"
    ],
    'lectura repetida del mismo sensor' => [
        Sala('luz l; sensor t;', 'si t > 1 y t < 5 { encender l; }'),
        ['t1 = leer t[s]', 't3 = t1 < 5'], ['t3 = leer t[s]'], null
    ],
    'accion repetida' => [
        Sala('luz l;', 'encender l; encender l;'),
        ['encender l[s]'], [], null
    ],
    'accion reemplazada por la siguiente' => [
        Sala('luz l; luz m;', 'encender l; encender m; apagar l;'),
        ['encender m[s]', 'apagar l[s]'], ['encender l[s]'], null
    ],
    'velocidad reemplazada' => [
        Sala('ventilador v;', 'velocidad v = 2; velocidad v = 4;'),
        ['velocidad v[s] = 4'], ['velocidad v[s] = 2'], null
    ],
    "'estado' corta la secuencia" => [
        Sala('luz l;', 'encender l; estado l; apagar l;'),
        ['encender l[s]', 'estado l[s]', 'apagar l[s]'], [], null
    ],
    'acciones de grupos distintos se conservan' => [
        Sala('ventilador v;', 'encender v; velocidad v = 3;'),
        ['encender v[s]', 'velocidad v[s] = 3'], [], null
    ],
    "cuando que nunca se cumple" => [
        Sala('luz l;', 'cuando 1 > 2 { encender l; }'),
        ['retornar falso'], [], "nunca se cumple"
    ]
];

foreach ($casosOptimizador as $nombre => [$codigo, $quedan, $noQuedan, $advertencia]) {
    try {
        [$intermedio, $optimizado, $optimizador] = Intermedio($codigo);
        $lineas = Instrucciones($optimizado);
        $texto = implode("\n", $lineas);
        $avisos = implode(' | ', array_column($optimizador->getAdvertencias(), 'mensaje'));

        /* Cada instrucción que debe quedar, exactamente una vez. */
        $correcto = array_reduce($quedan, fn (bool $c, string $q): bool =>
            $c && count(array_keys($lineas, $q)) === 1, true);
        $correcto = $correcto && array_reduce($noQuedan, fn (bool $c, string $q): bool =>
            $c && !str_contains($texto, $q), true);
        $correcto = $correcto && ($advertencia === null ? $avisos === '' : str_contains($avisos, $advertencia))
            /* El registro dice que hubo cambios solo si el código cambió. */
            && ($optimizador->getRegistro() !== []) === ($intermedio->Texto() !== $optimizado->Texto());

        Probar($correcto, "optimizador: $nombre", "$texto\nadvertencias: $avisos");
    } catch (Throwable $e) {
        Probar(false, "optimizador: $nombre", $e->getMessage());
    }
}

/* Sin nada que optimizar, el código queda igual. */
[$intermedio, $optimizado, $optimizador] = Intermedio(Sala('luz l; sensor t;', 'si t > 2 { encender l; } sino { apagar l; }'));
Probar(
    $intermedio->Texto() === $optimizado->Texto() && $optimizador->getRegistro() === [],
    'optimizador: sin cambios si no hay nada que mejorar',
    $optimizado->Texto()
);

/* El optimizador no modifica el código original (trabaja sobre una copia). */
[$intermedio] = Intermedio(Sala('luz l;', 'encender l; encender l;'));
$antes = $intermedio->Texto();
(new Optimizador())->Optimizar($intermedio);
Probar($intermedio->Texto() === $antes, 'optimizador: trabaja sobre una copia');


/* ------------------------------------------------------------
 * 10. Recuperacion de errores y advertencias
 * ------------------------------------------------------------
 */

/* Devuelve los errores como "linea:tipo". */
function ErroresSintacticos(string $codigo): array
{
    $parser = new AnalizadorSintactico(new Tokenizador($codigo, new TablaLexica()), false);
    $parser->Analizar();

    return array_map(fn (array $e): string => "{$e['linea']}:{$e['tipo']}", $parser->getErrores());
}

$casosRecuperacion = [
    'varios errores en un programa' => [
        "edificio A {\n  piso 1 {\n    sala {\n      luz l1\n      luz l2;\n    }\n  }\n  controlar {\n"
        . "    encender l1 en sala\n    si t = 3 { encender l1; }\n    apagar l2.x;\n    velocidad v = ;\n  }\n}\n",
        ['4:sintactico', '9:sintactico', '10:sintactico', '11:lexico', '12:sintactico']
    ],
    "falta ';' al final de una declaracion" => [
        "edificio A {\n  piso 1 {\n    sala {\n      luz a\n      luz b\n    }\n  }\n}",
        ['4:sintactico', '5:sintactico']
    ],
    'errores en dos edificios' => [
        "edificio A { piso 1 { sala { luz } } }\nedificio B { controlar { apagar ; } }",
        ['1:sintactico', '2:sintactico']
    ],
    'varios errores lexicos' => [
        "edificio A {\n  controlar {\n    encender a.b;\n    apagar c.d;\n  }\n}",
        ['3:lexico', '4:lexico']
    ],
    'llave de mas al final' => [
        'edificio A { controlar { encender x; } } }',
        ['1:sintactico']
    ],
    'final inesperado' => [
        'edificio A { controlar { encender x; ',
        ['1:sintactico']
    ],
    "error despues de '}' (no repite el error)" => [
        "edificio A {\n  piso 1 { }\n  algo\n}",
        ['3:sintactico']
    ],
    'bloque desconocido: se salta entero' => [
        "edificio A {\n  piso 1 { }\n  ejecutar {\n    encender x;\n    apagar y;\n  }\n  controlar { encender ; }\n}",
        ['3:sintactico', '7:sintactico']
    ]
];

/* Mensajes en lenguaje normal; lo técnico (estado del autómata) va en 'detalle'. */
$parser = new AnalizadorSintactico(new Tokenizador("edificio A {\n  controlar {\n    si t = 3 { }\n  }\n}", new TablaLexica()), false);
$parser->Analizar();
$error = $parser->getErrores()[0] ?? [];
Probar(
    str_contains($error['mensaje'] ?? '', "se encontro '='") && str_contains($error['mensaje'], "Quiso decir '=='")
    && !str_contains($error['mensaje'], 'estado') && str_contains($error['detalle'] ?? '', 'estado 38'),
    'recuperacion: mensaje claro con la nota tecnica aparte',
    json_encode($error, JSON_UNESCAPED_UNICODE)
);

foreach ($casosRecuperacion as $nombre => [$codigo, $esperados]) {
    $errores = ErroresSintacticos($codigo);
    Probar($errores === $esperados, "recuperacion: $nombre", 'obtenidos: ' . implode(', ', $errores));
}

$muchos = 'edificio A { controlar { ' . str_repeat('encender ; ', 60) . '} }';
$cantidad = count(ErroresSintacticos($muchos));
Probar($cantidad > 1 && $cantidad <= 25, 'recuperacion: se detiene a los 25 errores', "obtenidos: $cantidad");

/* Despues de recuperarse, el resto del programa se sigue analizando bien. */
[$valido] = Analizar("edificio A { piso 1 { sala { luz l; } } controlar { encender l en sala; } }");
Probar($valido, 'recuperacion: un programa correcto sigue siendo aceptado');

$r = Compilador::Compilar("edificio A {\n  piso 1 {\n    sala {\n      luz l1\n    }\n  }\n  controlar {\n    encender l1 en sala\n  }\n}\n");
Probar(
    !$r['aceptado'] && count($r['errores']) === 2 && $r['errores'][0]['linea'] === 4 && $r['errores'][1]['linea'] === 8,
    'recuperacion: el compilador devuelve todos los errores',
    json_encode($r['errores'], JSON_UNESCAPED_UNICODE)
);

/* Advertencias: no detienen la compilación. */
$casosAdvertencias = [
    'dispositivo declarado y sin usar' => [Sala('luz l; luz m;', 'encender l;'), "'m' (luz en s) se declara pero no se usa"],
    'edificio sin controlar' => ['edificio A { piso 1 { s { luz l; } } }', 'controlar'],
    'condicion siempre verdadera' => [Sala('luz l;', 'si 2 > 1 { encender l; }'), 'siempre es verdadera'],
    'sin advertencias' => [Sala('luz l;', 'encender l;'), null]
];

foreach ($casosAdvertencias as $nombre => [$codigo, $fragmento]) {
    $r = Compilador::Compilar($codigo);
    $avisos = implode(' | ', array_column($r['advertencias'], 'mensaje'));
    Probar(
        $r['aceptado'] && ($fragmento === null ? $avisos === '' : str_contains($avisos, $fragmento)),
        "advertencia: $nombre",
        $avisos ?: ($r['error']['mensaje'] ?? 'sin advertencias')
    );
}

/* Tabla de símbolos en el resultado del compilador. */
$r = Compilador::Compilar($programaFinal);
$porNombre = [];
foreach ($r['simbolos'] as $simbolo) {
    $porNombre[$simbolo['categoria'] . ':' . $simbolo['nombre'] . ':' . ($simbolo['espacio'] ?? '')] = $simbolo;
}
Probar(
    ($porNombre['dispositivo:temperatura:A101']['valor'] ?? null) === 'número'
    && ($porNombre['dispositivo:movimiento:sala1']['valor'] ?? null) === 'texto'
    && ($porNombre['dispositivo:principal:A101']['usos'] ?? null) === 1
    && ($porNombre['espacio:sala1:']['piso'] ?? null) === '2'
    && isset($porNombre['dispositivo:principal:sala1']['pin']),
    'simbolos: tipos, usos, ubicacion y pin',
    json_encode(array_keys($porNombre), JSON_UNESCAPED_UNICODE)
);

/* ------------------------------------------------------------
 * 11. Los ejemplos de la interfaz (interfaz/ejemplos.json)
 *     dan el resultado que explican: los correctos compilan,
 *     cada error aparece en la fase que dice.
 * ------------------------------------------------------------
 */

$ejemplosInterfaz = json_decode((string)file_get_contents(__DIR__ . '/../interfaz/ejemplos.json'), true);
Probar(is_array($ejemplosInterfaz) && count($ejemplosInterfaz) >= 15, 'ejemplos: interfaz/ejemplos.json se lee');

foreach ($ejemplosInterfaz ?: [] as $ejemplo) {
    $pinesEjemplo = json_decode($ejemplo['pines'] ?? '{}', true) ?: [];
    $r = Compilador::Compilar($ejemplo['codigo'], $pinesEjemplo, 'ejemplo.domus', true, $ejemplo['placa'] ?? 'esp32');
    $avisos = implode(' | ', array_column($r['advertencias'], 'mensaje'));
    $esperada = $ejemplo['espera']['fase'];
    Probar(
        $r['fase'] === $esperada && $r['aceptado'] === ($esperada === null)
        && (!isset($ejemplo['espera']['advertencia']) || str_contains($avisos, $ejemplo['espera']['advertencia']))
        && ($esperada === null || !isset($ejemplo['solucion']) || $ejemplo['solucion'] !== ''),
        "ejemplos: {$ejemplo['grupo']} - {$ejemplo['titulo']}",
        ($r['fase'] ?? 'aceptado') . ': ' . ($r['error']['mensaje'] ?? $avisos)
    );
}

$r = Compilador::Compilar('edificio A { piso 1 { s { sensor m = "a"; } } controlar { m = "noche; } }');
Probar(
    $r['fase'] === 'lexico' && str_contains($r['error']['mensaje'], '\'"noche; } }\'') && str_contains($r['error']['mensaje'], 'comilla de cierre'),
    'error lexico: texto sin cerrar muestra lo escrito y pide la comilla',
    $r['error']['mensaje'] ?? ''
);

$r = Compilador::Compilar('edificio A { piso 1 { s { sensor t = 2.5.1; } } controlar { estado t; } }');
Probar(
    $r['fase'] === 'lexico' && str_contains($r['error']['mensaje'], "'2.5.1'") && str_contains($r['error']['mensaje'], 'un punto decimal'),
    'error lexico: numero con dos puntos muestra el numero completo',
    $r['error']['mensaje'] ?? ''
);

$r = Compilador::Compilar("edificio A { piso 1 { s { luz l; } } /* sin cerrar\n controlar { encender l; } }");
Probar(
    $r['fase'] === 'lexico' && count($r['errores']) === 1 && str_contains($r['error']['mensaje'], 'falta */'),
    'error lexico: comentario de bloque sin cerrar se explica una sola vez',
    $r['error']['mensaje'] ?? ''
);

/* 'velocidad' enciende el ventilador (1..5) o lo apaga (0), igual en la placa y en el simulador. */
$fuenteVentilador = 'edificio A { piso 1 { s { ventilador v; } } controlar { velocidad v = 3; } }';
$ino = Compilador::Compilar($fuenteVentilador)['codigo'] ?? '';
$py = str_replace("\r\n", "\n", Compilador::Compilar($fuenteVentilador, [], 'v.domus', true, 'raspberry')['codigo'] ?? '');
Probar(
    str_contains($ino, 'if (v == 0) { apagar(d); return; }') && str_contains($ino, 'd.encendido = true;'),
    'velocidad: en C++ enciende el ventilador y velocidad 0 lo apaga'
);
Probar(
    str_contains($py, "if v == 0:\n            self.apagar()") && str_contains($py, 'self.encendido = True'),
    'velocidad: en Python enciende el ventilador y velocidad 0 lo apaga'
);
$js = file_get_contents(__DIR__ . '/../interfaz/app.js');
Probar(
    str_contains($js, "case 'velocidad': cambiarVelocidad(d, valor(i.b, m), i.linea)") && str_contains($js, 'd.encendido = true;'),
    'velocidad: el simulador usa la misma regla que la placa'
);

foreach ([
    'velocidad 0 reemplaza a encender' => ['encender v; velocidad v = 0;', ['velocidad v[s] = 0'], ['encender v[s]']],
    'velocidad 3 no anula un apagar anterior' => ['apagar v; velocidad v = 3;', ['apagar v[s]', 'velocidad v[s] = 3'], []],
] as $nombre => [$acciones, $quedan, $salen]) {
    $r = Compilador::Compilar("edificio A { piso 1 { s { ventilador v; } } controlar { $acciones } }");
    $texto = $r['optimizado']['texto'] ?? '';
    $bien = $r['aceptado'];
    foreach ($quedan as $q) $bien = $bien && str_contains($texto, $q);
    foreach ($salen as $s) $bien = $bien && !str_contains($texto, $s);
    Probar($bien, "optimizacion: $nombre", $texto);
}

echo "\n" . $ok . ' pruebas correctas, ' . $fallos . " fallidas.\n";

exit($fallos ? 1 : 0);
