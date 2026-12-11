<?php

/* ============================================================
 * API DE LA INTERFAZ WEB
 *
 *   POST api.php   {codigo, pines, nombre, optimizar, destino}  ->  resultado de cada fase (JSON)
 *
 *   destino: 'esp32' (C++, .ino) o 'raspberry' (Python, .py)
 *
 * Todo el trabajo lo hace compilador/Compilador.php; este
 * archivo solo recibe el programa y devuelve el resultado.
 * ============================================================
 */

require_once __DIR__ . '/../compilador/Compilador.php';

const TAMANO_MAXIMO = 200000;

header('Content-Type: application/json; charset=utf-8');


function Responder(array $datos, int $estado = 200): never
{
    http_response_code($estado);
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}


if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Responder(['error' => 'Use POST'], 405);
}

$entrada = json_decode((string)file_get_contents('php://input'), true);
$codigo = $entrada['codigo'] ?? null;

if (!is_string($codigo) || strlen($codigo) > TAMANO_MAXIMO) {
    Responder(['error' => 'Codigo vacio o demasiado grande'], 400);
}

$nombre = preg_replace('/[^A-Za-z0-9_\-]/', '_', (string)($entrada['nombre'] ?? 'programa')) ?: 'programa';
$textoPines = trim((string)($entrada['pines'] ?? ''));
$pines = [];

if ($textoPines !== '') {
    $pines = json_decode($textoPines, true);

    if (!is_array($pines)) {
        $error = [
            'tipo' => 'pines',
            'linea' => 0,
            'columna' => 0,
            'mensaje' => 'La configuracion de pines no es un JSON valido: ' . json_last_error_msg()
        ];
        Responder(['aceptado' => false, 'fase' => 'pines', 'error' => $error, 'errores' => [$error], 'advertencias' => []]);
    }
}

$destino = (string)($entrada['destino'] ?? 'esp32');

if (!isset(Generador::DESTINOS[$destino])) {
    Responder(['error' => "Destino desconocido: $destino"], 400);
}

$inicio = microtime(true);
$resultado = Compilador::Compilar($codigo, $pines, "$nombre.domus", ($entrada['optimizar'] ?? true) !== false, $destino);
$resultado['milisegundos'] = round((microtime(true) - $inicio) * 1000, 1);

unset($resultado['programa']);   // objetos PHP: solo para la consola

Responder($resultado);
