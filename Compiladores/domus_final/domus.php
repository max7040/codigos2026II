<?php

/* ============================================================
 * DOMUS: COMPILADOR POR CONSOLA
 *
 *   php domus.php programa.domus                 genera generado/programa/programa.ino
 *   php domus.php programa.domus -o salida.ino   genera salida.ino
 *   php domus.php programa.domus --verificar     solo revisa errores
 *   php domus.php programa.domus --placa raspberry     genera Python para Raspberry Pi
 *   php domus.php programa.domus --placa mi_placa.json con un perfil de placa propio
 *   php domus.php --ayuda                        todas las opciones
 *
 *   php domus.php programa.domus --intermedio    muestra el código intermedio
 *
 * Código de salida: 0 compilado, 1 el programa tiene errores,
 * 2 problema con los argumentos o los archivos.
 * ============================================================
 */

require_once __DIR__ . '/compilador/Compilador.php';


const AYUDA = <<<'TXT'
DOMUS - compilador de DOMUS para casas inteligentes (ESP32, Arduino Uno, Raspberry Pi)

Uso:
  php domus.php <programa.domus> [opciones]

Opciones:
  -o <archivo>            donde guardar el programa generado
                          (por defecto: generado/<nombre>/<nombre>.ino o .py)
  --placa <placa>         perfil de la placa (carpeta placas/):
                            esp32      ESP32 DevKit, C++ (por defecto)
                            uno        Arduino Uno, C++
                            raspberry  Raspberry Pi, Python (gpiozero)
                          o la ruta de un perfil propio (.json)
  --placas                muestra las placas disponibles y sus pines
  --wokwi                 tambien genera diagram.json y libraries.txt para probar
                          el programa en el simulador Wokwi (ESP32 o Arduino Uno)
  --pines <archivo.json>  pin de cada dispositivo (los que falten se asignan solos)
  --verificar             solo analiza el programa, no genera codigo
  --tokens                muestra los tokens (fase lexica)
  --sintactico            muestra el recorrido del automata (fase sintactica)
  --ast                   muestra el arbol de sintaxis abstracta
  --simbolos              muestra la tabla de simbolos (fase semantica)
  --intermedio            muestra el codigo intermedio (tres direcciones)
  --optimizado            muestra el codigo intermedio optimizado y los cambios
  -O0                     no optimiza (el programa sale del intermedio sin optimizar)
  -h, --ayuda             muestra esta ayuda

Interfaz grafica: doble clic en interfaz.bat

TXT;


function Salir(string $mensaje, int $codigo): never
{
    fwrite($codigo === 0 ? STDOUT : STDERR, $mensaje . "\n");
    exit($codigo);
}


function LeerArgumentos(array $argumentos): array
{
    $opciones = [
        'archivo' => null,
        'salida' => null,
        'pines' => null,
        'verificar' => false,
        'wokwi' => false,
        'tokens' => false,
        'sintactico' => false,
        'ast' => false,
        'simbolos' => false,
        'intermedio' => false,
        'optimizado' => false,
        'optimizar' => true,
        'placa' => 'esp32'
    ];

    for ($i = 0; $i < count($argumentos); $i++) {
        $a = $argumentos[$i];

        switch ($a) {
            case '-h':
            case '--ayuda':
                Salir(rtrim(AYUDA), 0);

            case '-o':
            case '--pines':
                $valor = $argumentos[++$i] ?? null;
                if ($valor === null) {
                    Salir("Falta el archivo despues de $a. Use --ayuda.", 2);
                }
                $opciones[$a === '-o' ? 'salida' : 'pines'] = $valor;
                break;

            case '--placa':
                $valor = $argumentos[++$i] ?? null;
                if ($valor === null) {
                    Salir('Falta la placa despues de --placa. Use --placas para verlas.', 2);
                }
                try {
                    PerfilPlaca::Cargar($valor);
                } catch (InvalidArgumentException $e) {
                    Salir(ucfirst($e->getMessage()), 2);
                }
                $opciones['placa'] = $valor;
                break;

            case '--placas':
                foreach (PerfilPlaca::Disponibles() as $id => $perfil) {
                    $datos = $perfil->ComoArreglo();
                    echo str_pad($id, 11), "{$datos['nombre']} -> {$datos['extension']}, {$datos['voltaje']} V\n";
                    echo '           ', str_replace(' · ', "\n           ", $datos['leyenda']), "\n\n";
                }
                exit(0);

            case '--verificar':
            case '--wokwi':
            case '--tokens':
            case '--sintactico':
            case '--ast':
            case '--simbolos':
            case '--intermedio':
            case '--optimizado':
                $opciones[substr($a, 2)] = true;
                break;

            case '-O0':
                $opciones['optimizar'] = false;
                break;

            default:
                if (str_starts_with($a, '-')) {
                    Salir("Opcion desconocida: $a. Use --ayuda.", 2);
                }
                if ($opciones['archivo'] !== null) {
                    Salir('Solo se compila un archivo a la vez.', 2);
                }
                $opciones['archivo'] = $a;
        }
    }

    if ($opciones['archivo'] === null) {
        Salir(rtrim(AYUDA), 2);
    }

    return $opciones;
}


/*
 * Muestra el error al estilo de gcc:
 *
 *   programa.domus:10:13: error sintactico
 *      10 |     camara c1;
 *         |     ^
 *   Error sintactico en linea 10, columna 13: ...
 */
function MostrarError(array $error, string $archivo, string $codigo, string $clase = 'error'): void
{
    $columna = $error['columna'] > 0 ? "{$error['columna']}:" : '';
    echo "$archivo:{$error['linea']}:$columna $clase {$error['tipo']}\n";

    $lineas = explode("\n", str_replace("\r\n", "\n", $codigo));
    $texto = $lineas[$error['linea'] - 1] ?? null;

    if ($error['linea'] > 0 && $texto !== null) {
        $numero = str_pad((string)$error['linea'], 5, ' ', STR_PAD_LEFT);
        $antes = mb_substr($texto, 0, max(0, $error['columna'] - 1));
        $sangria = preg_replace('/[^\t]/u', ' ', $antes);
        echo "$numero | " . rtrim($texto) . "\n";
        if ($error['columna'] > 0) {
            echo '      | ' . $sangria . "^\n";
        }
    }

    echo $error['mensaje'], "\n";

    /* Lo técnico (estado del autómata), como las notas de gcc. */
    if (!empty($error['detalle'])) {
        echo "  nota: {$error['detalle']}\n";
    }
    echo "\n";
}


function Titulo(string $texto): void
{
    echo "\n$texto\n", str_repeat('-', 60), "\n";
}


/* ---------------- programa principal ---------------- */

if (PHP_SAPI !== 'cli') {
    exit('Use la interfaz web (carpeta interfaz/) o ejecute este archivo desde la consola.');
}

$opciones = LeerArgumentos(array_slice($argv, 1));
$archivo = $opciones['archivo'];

if (!is_file($archivo)) {
    Salir("No se encontro el archivo: $archivo", 2);
}

$codigo = file_get_contents($archivo);
$nombre = pathinfo($archivo, PATHINFO_FILENAME);
$pines = [];

if ($opciones['pines'] !== null) {
    $json = is_file($opciones['pines']) ? file_get_contents($opciones['pines']) : false;
    $pines = $json === false ? null : json_decode($json, true);

    if (!is_array($pines)) {
        Salir("No se pudo leer el archivo de pines (debe ser JSON): {$opciones['pines']}", 2);
    }
}

$r = Compilador::Compilar($codigo, $pines, basename($archivo), $opciones['optimizar'], $opciones['placa']);

if ($opciones['tokens']) {
    Titulo('TOKENS (fase lexica)');
    printf("%-5s %-14s %-20s %s\n", '#', 'Token', 'Lexema', 'Linea:Columna');
    foreach ($r['tokens'] as $i => $t) {
        printf("%-5d %-14s %-20s %d:%d\n", $i + 1, $t['token'], $t['lexema'] ?? '-', $t['linea'], $t['columna']);
    }
}

if ($opciones['sintactico']) {
    Titulo('RECORRIDO DEL AUTOMATA (fase sintactica)');
    printf("%-5s %-7s %-14s %-18s %-10s %s\n", 'Paso', 'Estado', 'Token', 'Lexema', 'Siguiente', 'Pila');
    foreach ($r['seguimiento'] as $p) {
        printf(
            "%-5d %-7d %-14s %-18s %-10s [%s]\n",
            $p['paso'],
            $p['estado'],
            $p['token'],
            $p['lexema'] ?? '-',
            $p['siguiente'] ?? 'ERROR',
            implode(',', $p['pila'])
        );
    }
}

if ($opciones['ast'] && $r['programa'] !== null) {
    Titulo('ARBOL DE SINTAXIS ABSTRACTA');
    echo ImpresorAST::Texto($r['programa']);
}

if ($opciones['simbolos'] && $r['simbolos'] !== []) {
    Titulo('TABLA DE SIMBOLOS');
    printf("%-4s %-12s %-16s %-11s %-14s %-6s %-10s %-9s %-5s %s\n", 'Id', 'Categoria', 'Nombre', 'Tipo', 'Edificio', 'Piso', 'Espacio', 'Valor', 'Usos', 'Linea');
    foreach ($r['simbolos'] as $s) {
        printf(
            "%-4d %-12s %s %-11s %s %-6s %s %s %-5s %d\n",
            $s['id'], $s['categoria'], mb_str_pad($s['nombre'], 16), $s['tipo'], mb_str_pad($s['edificio'], 14),
            $s['piso'] ?? '-', mb_str_pad($s['espacio'] ?? '-', 10), mb_str_pad($s['valor'] ?? '-', 9),
            $s['usos'] ?? '-', $s['linea']
        );
    }
}

if ($opciones['intermedio'] && $r['intermedio'] !== null) {
    Titulo("CODIGO INTERMEDIO ({$r['intermedio']['cantidad']} instrucciones)");
    echo $r['intermedio']['texto'];
}

if ($opciones['optimizado'] && $r['optimizado'] !== null) {
    Titulo("CODIGO OPTIMIZADO ({$r['optimizado']['cantidad']} instrucciones)");
    echo $r['optimizado']['texto'];
    echo "Optimizaciones:\n";
    foreach ($r['optimizaciones'] as $o) {
        echo "  linea {$o['linea']}: {$o['descripcion']}\n";
    }
    if ($r['optimizaciones'] === []) {
        echo "  (ninguna)\n";
    }
}

if ($opciones['tokens'] || $opciones['sintactico'] || $opciones['ast'] || $opciones['simbolos']
    || $opciones['intermedio'] || $opciones['optimizado']) {
    echo "\n";
}

foreach ($r['advertencias'] as $a) {
    MostrarError(['tipo' => $a['fase']] + $a, $archivo, $codigo, 'advertencia');
}

/* Un error de generación (pines, tipos) no impide decir que el análisis pasó si solo se verifica. */
if (!$r['aceptado'] && !($opciones['verificar'] && $r['fase'] === 'generacion')) {
    foreach ($r['errores'] as $error) {
        MostrarError($error, $archivo, $codigo);
    }
    $n = count($r['errores']);
    fwrite(STDERR, "$n " . ($n === 1 ? 'error' : 'errores') . ".\n");
    exit(1);
}

if ($opciones['verificar']) {
    echo "$archivo: sin errores (" . count($r['tokens']) . " tokens).\n";
    exit(0);
}

if ($opciones['wokwi'] && $r['wokwi'] === null) {
    Salir('Wokwi no tiene la placa ' . PerfilPlaca::Cargar($opciones['placa'])->Nombre() . '; --wokwi sirve para esp32 y uno.', 2);
}

$salida = $opciones['salida'] ?? __DIR__ . "/generado/$nombre/$nombre.{$r['extension']}";
$carpeta = dirname($salida);

if (!is_dir($carpeta) && !mkdir($carpeta, 0777, true)) {
    Salir("No se pudo crear la carpeta: $carpeta", 2);
}

if (file_put_contents($salida, $r['codigo']) === false) {
    Salir("No se pudo escribir: $salida", 2);
}

/* Proyecto para Wokwi: el circuito y las bibliotecas, junto al programa. */
$wokwi = null;

if ($opciones['wokwi']) {
    file_put_contents("$carpeta/diagram.json", $r['wokwi']['diagrama']);
    file_put_contents("$carpeta/libraries.txt", $r['wokwi']['bibliotecas']);
    $wokwi = $r['wokwi']['proyecto'];
}

$placa = PerfilPlaca::Cargar($opciones['placa'])->Nombre();
echo "$archivo: compilado para $placa.\n\n";
printf("  %-34s %-7s %s\n", 'Dispositivo', 'Pin', 'Conexion');
foreach ($r['conexiones'] as $c) {
    printf("  %-34s %-7s %s\n", $c['dispositivo'], $c['pin'], $c['conexion']);
}
echo "\nGenerado: ", realpath($salida) ?: $salida, "\n";

if ($wokwi !== null) {
    echo "Wokwi:    diagram.json y libraries.txt en la misma carpeta.\n";
    echo "          Abra $wokwi y copie en sus pestanas sketch.ino (el programa),\n";
    echo "          diagram.json y libraries.txt.\n";
}
