<?php

/*
 * ============================================================
 *  DIAGRAMA PARA WOKWI
 * ============================================================
 *
 *  Wokwi (wokwi.com) simula en el navegador un ESP32 o un Arduino
 *  Uno con componentes: sirve para probar el programa generado sin
 *  tener la placa. Un proyecto de Wokwi tiene tres archivos:
 *
 *    sketch.ino      el programa que genera DOMUS
 *    diagram.json    la placa, los componentes y los cables
 *    libraries.txt   las bibliotecas que usa (el servo)
 *
 *  Esta clase arma diagram.json a partir de la tabla de conexiones
 *  del generador y de los datos "wokwi" del perfil de la placa:
 *
 *    luz, camara        LED + resistencia de 220 ohm
 *    ventilador         LED azul + resistencia (brillo = velocidad)
 *    puerta             servomotor
 *    sensor numerico    potenciometro (girarlo cambia el valor)
 *    sensor de texto    interruptor deslizante (izquierda = bajo,
 *                       derecha = alto)
 * ============================================================
 */

final class DiagramaWokwi
{
    /* Separación vertical entre componentes, en píxeles de Wokwi. */
    private const FILA = 110;

    private array $partes = [];
    private array $cables = [];
    private int $filas = 0;

    private function __construct(private readonly array $wokwi, private readonly PerfilPlaca $perfil)
    {
    }

    /* Archivos del proyecto de Wokwi, o null si la placa no está en Wokwi. */
    public static function Crear(array $conexiones, PerfilPlaca $perfil): ?array
    {
        $wokwi = $perfil->Wokwi();

        if ($wokwi === null || $perfil->Generador() !== 'arduino') {
            return null;
        }

        $diagrama = new self($wokwi, $perfil);
        $servo = false;

        foreach ($conexiones as $c) {
            if ($c['gpio'] !== null) {
                $diagrama->Agregar($c);
                $servo = $servo || $c['tipo'] === 'puerta';
            }
        }

        return [
            'proyecto' => $wokwi['proyecto'] ?? 'https://wokwi.com',
            'diagrama' => $diagrama->Json(),
            'bibliotecas' => $servo ? $perfil->BibliotecaServo() . "\n" : ''
        ];
    }

    /* Nombre del pin en el dibujo de Wokwi ("34", "VP", "A0"). */
    private function Pin(int $pin): string
    {
        return 'placa:' . ($this->wokwi['nombres'][(string)$pin] ?? $this->perfil->TextoPin($pin));
    }

    private function Parte(string $tipo, string $id, int $arriba, int $izquierda, array $atributos = []): void
    {
        $this->partes[] = [
            'type' => $tipo,
            'id' => $id,
            'top' => $arriba,
            'left' => $izquierda,
            'attrs' => (object)$atributos
        ];
    }

    private function Cable(string $desde, string $hasta, string $color): void
    {
        $this->cables[] = [$desde, $hasta, $color, []];
    }

    private function Agregar(array $c): void
    {
        $id = preg_replace('/[^A-Za-z0-9_]/', '_', "{$c['tipo']}_{$c['nombre']}_{$c['espacio']}");
        $arriba = $this->filas++ * self::FILA - 40;
        $izquierda = ($this->wokwi['ancho'] ?? 150) + 80;
        $pin = $this->Pin($c['gpio']);
        $gnd = 'placa:' . $this->wokwi['gnd'];
        $vcc = 'placa:' . $this->wokwi['vcc'];

        switch ($c['tipo']) {
            case 'puerta':
                $this->Parte('wokwi-servo', $id, $arriba, $izquierda);
                $this->Cable($pin, "$id:PWM", 'orange');
                $this->Cable('placa:' . ($this->wokwi['v5'] ?? $this->wokwi['vcc']), "$id:V+", 'red');
                $this->Cable($gnd, "$id:GND", 'black');
                return;

            case 'sensor':
                if ($c['lectura'] === 'analogico') {
                    /* El valor inicial del sensor, llevado a la posición del potenciómetro (0..1023). */
                    [$minimo, $maximo] = $c['rango'] ?? [0, 100];
                    $inicial = is_numeric($c['inicial']) ? (float)$c['inicial'] : $minimo;
                    $posicion = $maximo > $minimo ? (int)round(($inicial - $minimo) / ($maximo - $minimo) * 1023) : 0;

                    $this->Parte('wokwi-potentiometer', $id, $arriba, $izquierda, ['value' => (string)max(0, min(1023, $posicion))]);
                    $this->Cable($pin, "$id:SIG", 'green');
                    $this->Cable($vcc, "$id:VCC", 'red');
                    $this->Cable($gnd, "$id:GND", 'black');
                } else {
                    /* Interruptor: el pin queda siempre a GND (bajo) o al voltaje (alto). */
                    $alto = ($c['valores'][1] ?? null) !== null && $c['inicial'] === $c['valores'][1];
                    $this->Parte('wokwi-slide-switch', $id, $arriba, $izquierda, ['value' => $alto ? '1' : '', 'bounce' => '0']);
                    $this->Cable($pin, "$id:2", 'green');
                    $this->Cable($gnd, "$id:1", 'black');
                    $this->Cable($vcc, "$id:3", 'red');
                }
                return;

            default:
                /* luz, camara, ventilador: LED con su resistencia hacia GND. */
                $color = ['luz' => 'yellow', 'camara' => 'red', 'ventilador' => 'blue'][$c['tipo']] ?? 'red';
                $this->Parte('wokwi-led', $id, $arriba, $izquierda, ['color' => $color]);
                $this->Parte('wokwi-resistor', "{$id}_r", $arriba + 62, $izquierda + 60, ['value' => '220']);
                $this->Cable($pin, "$id:A", 'green');
                $this->Cable("$id:C", "{$id}_r:1", 'black');
                $this->Cable("{$id}_r:2", $gnd, 'black');
        }
    }

    private function Json(): string
    {
        /* Un cable por línea, como los escribe el editor de Wokwi. */
        $cables = array_map(fn (array $c): string => '        ' . json_encode($c, JSON_UNESCAPED_SLASHES), $this->cables);

        $json = json_encode([
            'version' => 1,
            'author' => 'DOMUS',
            'editor' => 'wokwi',
            'parts' => array_merge(
                [['type' => $this->wokwi['parte'], 'id' => 'placa', 'top' => 0, 'left' => 0, 'attrs' => (object)[]]],
                $this->partes
            ),
            'connections' => 'CABLES',
            'dependencies' => (object)[]
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return str_replace('"CABLES"', "[\n" . implode(",\n", $cables) . "\n    ]", $json) . "\n";
    }
}
