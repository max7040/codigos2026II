<?php

/* ============================================================
 * TOKENS DEL LENGUAJE DOMUS
 * ============================================================
 */

/* Estructura del edificio */
const EDIFICIO     = 0;
const PISO         = 1;
const CONTROLAR     = 2;

/* Dispositivos */
const LUZ          = 3;
const VENTILADOR   = 4;
const CAMARA       = 5;
const PUERTA       = 6;
const SENSOR       = 7;

/* Acciones */
const ENCENDER     = 8;
const APAGAR       = 9;
const ACTIVAR      = 10;
const DESACTIVAR   = 11;
const ABRIR        = 12;
const CERRAR       = 13;
const ESTADO       = 14;

/* Propiedad, ubicacion y estructuras de control */
const VELOCIDAD    = 15;
const EN           = 16;
const SI           = 17;
const SINO         = 18;
const CUANDO       = 19;

/* Objetivos colectivos */
const TODO         = 20;
const LUCES        = 21;
const VENTILADORES = 22;
const CAMARAS      = 23;
const PUERTAS      = 24;
const SENSORES     = 25;

/* Conectores logicos (solo dentro de una condicion) */
const Y            = 26;
const O            = 27;

/* Simbolos, operadores y separadores */
const ALLAVE       = 28;
const CLLAVE       = 29;
const APAR         = 30;
const CPAR         = 31;
const IGUAL        = 32;
const PCOMA        = 33;
const COMA         = 34;

/* Operadores de comparacion */
const MAYOR        = 36;
const MENOR        = 37;
const MAYORIGUAL   = 38;
const MENORIGUAL   = 39;
const IGUALIGUAL   = 40;
const DIFERENTE    = 41;

/* Lexemas variables */
const ID           = 42;
const NUM          = 43;
const CADENA       = 44;

const FIN          = 666;
const ERROR        = 999;
