/* ============================================================
 * INTERFAZ DEL COMPILADOR DOMUS
 *
 * El navegador solo muestra: el análisis lo hace PHP
 * (api.php -> compilador/Compilador.php), que devuelve el
 * resultado de cada fase en JSON.
 *
 * Secciones: utilidades · resaltado · editor · compilación ·
 * resultados (resumen, conexiones, tokens, sintáctico, AST,
 * símbolos, intermedio, simulación, código, pines) · referencia ·
 * archivos · inicio.
 * ============================================================
 */

const $ = (id) => document.getElementById(id);

const editor = $('codigo');
const resaltado = $('resaltado');
const numeros = $('numeros');
const textoPines = $('pines');

/*
 * Placas: salen de los perfiles placas/*.json (api.php?placas).
 * El perfil dice qué lenguaje se genera, para qué sirve cada pin
 * y cómo se dibuja la placa.
 */
const LENGUAJES = {
  arduino: {
    lenguaje: 'C++ (Arduino)', lineas: 'líneas de C++',
    ayudaCodigo: 'En el Arduino IDE el archivo debe ir en una carpeta con su mismo nombre.'
  },
  python: {
    lenguaje: 'Python', lineas: 'líneas de Python',
    ayudaCodigo: 'En la placa se ejecuta con <code>python3 archivo.py</code> (gpiozero viene con Raspberry Pi OS).'
  }
};

/* Mientras no responde el servidor: solo la placa por defecto. */
let placas = { esp32: { id: 'esp32', nombre: 'ESP32', corto: 'ESP32', generador: 'arduino', extension: 'ino', descripcion: '', leyenda: '', dibujo: null } };

let placa = localStorage.getItem('domus.placa') || localStorage.getItem('domus.destino') || 'esp32';

/* Cada placa guarda su propia configuración de pines. */
const clavePines = () => placa === 'esp32' ? 'domus.pines' : `domus.pines.${placa}`;

async function cargarPlacas() {
  try {
    const lista = await (await fetch('api.php?placas')).json();
    if (Array.isArray(lista) && lista.length) placas = Object.fromEntries(lista.map((p) => [p.id, p]));
  } catch { /* sin servidor: queda la placa por defecto */ }

  if (!placas[placa]) placa = Object.keys(placas)[0];
  $('destino').innerHTML = Object.values(placas).map((p) =>
    `<option value="${escapar(p.id)}">${escapar(p.corto)} · ${p.generador === 'python' ? 'Python' : 'C++'}</option>`).join('');
}

function aplicarPlaca() {
  const p = placas[placa];
  const lenguaje = LENGUAJES[p.generador] || LENGUAJES.arduino;
  $('destino').value = placa;
  document.querySelectorAll('[data-texto-codigo]').forEach((e) => { e.textContent = `${e.dataset.textoCodigo} .${p.extension}`; });
  $('lenguaje-salida').textContent = `DOMUS → ${lenguaje.lenguaje} · ${p.corto}`;
  $('ayuda-codigo').innerHTML = lenguaje.ayudaCodigo;
  $('ayuda-conexiones').innerHTML = p.descripcion || 'Qué conectar en cada pin de la placa.';
  $('leyenda-pines').textContent = p.leyenda;
}

const ALTO_LINEA = 21;
const MARGEN = 12;
const SANGRIA = '    ';

const PROGRAMA_NUEVO = `edificio MiCasa {
    piso 1 {
        sala {
            luz principal;
        }
    }
    controlar {
        encender principal en sala;
    }
}
`;

let nombre = 'programa';
let ultimo = null;          // último resultado del compilador
let numeroPeticion = 0;
let temporizador = null;
let lineaSimulada = 0;      // línea que ejecuta el simulador (0 = ninguna)


/* ============================================================
 * UTILIDADES
 * ============================================================
 */

function escapar(texto) {
  return String(texto ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function descargar(nombreArchivo, contenido) {
  const enlace = document.createElement('a');
  enlace.href = URL.createObjectURL(new Blob([contenido], { type: 'text/plain;charset=utf-8' }));
  enlace.download = nombreArchivo;
  enlace.click();
  setTimeout(() => URL.revokeObjectURL(enlace.href), 1000);
}

function aviso(texto, tipo = 'ok') {
  const elemento = document.createElement('div');
  elemento.className = 'aviso ' + tipo;
  elemento.textContent = texto;
  $('avisos').append(elemento);
  setTimeout(() => elemento.remove(), 2600);
}

function plural(n, uno, varios) {
  return `${n} ${n === 1 ? uno : varios}`;
}

function guardarLocal() {
  localStorage.setItem('domus.codigo', editor.value);
  localStorage.setItem('domus.nombre', nombre);
  localStorage.setItem(clavePines(), textoPines.value);
}

function marcarModificado(valor) {
  $('modificado').hidden = !valor;
  localStorage.setItem('domus.modificado', valor ? '1' : '');
}

function ponerNombre(nuevo) {
  nombre = String(nuevo).replace(/\.(domus|txt)$/i, '').replace(/[^\w\-]/g, '_').slice(0, 60) || 'programa';
  $('nombre').value = nombre;
  $('nombre').style.width = `calc(${Math.max(4, nombre.length + 1)}ch + 14px)`;
}

const ICONOS = {
  luz: '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-4 10.5c.8.8 1 1.5 1 2.5h6c0-1 .2-1.7 1-2.5A6 6 0 0 0 12 3z"/>',
  ventilador: '<circle cx="12" cy="12" r="2"/><path d="M12 10c0-4 1-7 4-7 2 0 3 2 1 4l-3 3M14 12c4 0 7 1 7 4 0 2-2 3-4 1l-3-3M12 14c0 4-1 7-4 7-2 0-3-2-1-4l3-3M10 12c-4 0-7-1-7-4 0-2 2-3 4-1l3 3"/>',
  camara: '<path d="M23 7l-7 5 7 5z"/><rect x="1" y="5" width="15" height="14" rx="2"/>',
  puerta: '<path d="M5 21V3h11v18M3 21h18M13 12h.01"/>',
  sensor: '<path d="M22 12h-4l-3 9L9 3l-3 9H2"/>',
  casa: '<path d="M3 11.5 12 4l9 7.5"/><path d="M5.5 9.5V20h13V9.5"/><path d="M10 20v-5h4v5"/>',
  vacio: '<path d="M14 3H6a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"/><path d="M14 3v6h6"/>'
};

const icono = (nombreIcono) => `<svg viewBox="0 0 24 24">${ICONOS[nombreIcono] || ICONOS.vacio}</svg>`;


/* ============================================================
 * RESALTADO DE DOMUS
 * ============================================================
 */

const CLASES = {
  edificio: 'palabra', piso: 'palabra', controlar: 'palabra',
  luz: 'dispositivo', ventilador: 'dispositivo', camara: 'dispositivo', puerta: 'dispositivo', sensor: 'dispositivo',
  todo: 'dispositivo', luces: 'dispositivo', ventiladores: 'dispositivo', camaras: 'dispositivo',
  puertas: 'dispositivo', sensores: 'dispositivo',
  encender: 'accion', apagar: 'accion', activar: 'accion', desactivar: 'accion', abrir: 'accion',
  cerrar: 'accion', estado: 'accion', velocidad: 'accion', en: 'accion',
  si: 'control', sino: 'control', cuando: 'control'
};

const PATRON_DOMUS = /(\/\*[\s\S]*?(?:\*\/|$))|(\/\/[^\n]*|#[^\n]*)|("[^"\n]*"?)|(-?\d+(?:\.\d+)?)|([\p{L}_][\p{L}\p{N}_]*)|([{}()=;,.<>!]+)/gu;

const sinTildes = (palabra) => palabra.normalize('NFD').replace(/[̀-ͯ]/g, '');

function resaltarDomus(codigo) {
  let html = '';
  let ultimoIndice = 0;

  for (const m of codigo.matchAll(PATRON_DOMUS)) {
    html += escapar(codigo.slice(ultimoIndice, m.index));
    ultimoIndice = m.index + m[0].length;

    let clase = null;
    if (m[1] || m[2]) clase = 'comentario';
    else if (m[3]) clase = 'cadena';
    else if (m[4]) clase = 'numero';
    else if (m[5]) clase = CLASES[sinTildes(m[5])] ?? null;
    else if (m[6]) clase = 'simbolo';

    html += clase ? `<span class="t-${clase}">${escapar(m[0])}</span>` : escapar(m[0]);
  }

  return html + escapar(codigo.slice(ultimoIndice));
}


/* ============================================================
 * EDITOR
 * ============================================================
 */

function lineaDelCursor() {
  return editor.value.slice(0, editor.selectionStart).split('\n').length;
}

/* Redibuja el resaltado, la marca de error y los números de línea. */
function actualizarEditor() {
  const codigo = editor.value;
  const lineasError = new Set((ultimo?.errores || []).map((e) => e.linea).filter((l) => l > 0));
  const lineasAviso = new Set((ultimo?.advertencias || []).map((a) => a.linea).filter((l) => !lineasError.has(l)));
  const total = codigo.split('\n').length;

  resaltado.innerHTML = resaltarDomus(codigo) + '\n ';

  const actual = document.createElement('div');
  actual.className = 'linea-actual';
  actual.id = 'linea-actual';
  resaltado.prepend(actual);

  const marcar = (linea, clase, id) => {
    const marca = document.createElement('div');
    marca.className = clase;
    if (id) marca.id = id;
    marca.style.top = (MARGEN + (linea - 1) * ALTO_LINEA) + 'px';
    resaltado.prepend(marca);
  };

  lineasError.forEach((linea) => marcar(linea, 'marca-error'));
  lineasAviso.forEach((linea) => marcar(linea, 'marca-aviso'));
  if (lineaSimulada > 0) marcar(lineaSimulada, 'marca-sim', 'marca-sim');

  let html = '';
  for (let i = 1; i <= total; i++) {
    const clase = lineasError.has(i) ? 'marcada' : lineasAviso.has(i) ? 'avisada' : '';
    html += `<div${clase ? ` class="${clase}"` : ''}>${i}</div>`;
  }
  numeros.innerHTML = html + `<div style="height:${MARGEN + 20}px"></div>`;

  $('lineas').textContent = plural(total, 'línea', 'líneas');
  actualizarCursor();
}

/* Mueve el resaltado de la línea actual y la posición de la barra de estado. */
function actualizarCursor() {
  const linea = lineaDelCursor();
  const inicioLinea = editor.value.lastIndexOf('\n', editor.selectionStart - 1) + 1;
  const columna = editor.selectionStart - inicioLinea + 1;

  const marca = $('linea-actual');
  if (marca) marca.style.top = (MARGEN + (linea - 1) * ALTO_LINEA) + 'px';

  numeros.querySelector('.actual')?.classList.remove('actual');
  numeros.children[linea - 1]?.classList.add('actual');

  $('posicion').textContent = `Lín ${linea}, Col ${columna}`;
  sincronizarScroll();
}

function sincronizarScroll() {
  resaltado.scrollTop = editor.scrollTop;
  resaltado.scrollLeft = editor.scrollLeft;
  numeros.scrollTop = editor.scrollTop;
}

function irALinea(linea, columna = 1) {
  if (!linea) return;

  const lineas = editor.value.split('\n');
  let posicion = 0;
  for (let i = 0; i < Math.min(linea - 1, lineas.length); i++) posicion += lineas[i].length + 1;
  posicion += Math.max(0, Math.min(columna - 1, (lineas[linea - 1] ?? '').length));

  editor.focus();
  editor.setSelectionRange(posicion, posicion);
  editor.scrollTop = Math.max(0, (linea - 1) * ALTO_LINEA - editor.clientHeight / 3);
  actualizarCursor();
}

function insertarEnEditor(texto, alFinal = false) {
  const posicion = alFinal ? editor.value.length : editor.selectionStart;
  const prefijo = alFinal && editor.value && !editor.value.endsWith('\n') ? '\n' : '';
  editor.focus();
  editor.setRangeText(prefijo + texto, posicion, alFinal ? posicion : editor.selectionEnd, 'end');
  editor.dispatchEvent(new Event('input'));
}

function cargarCodigo(codigo, nuevoNombre) {
  editor.value = codigo.replace(/\r\n/g, '\n');
  ponerNombre(nuevoNombre);
  marcarModificado(false);
  editor.scrollTop = 0;
  editor.setSelectionRange(0, 0);
  ultimo = null;
  actualizarEditor();
  guardarLocal();
  compilar();
}

function puedeReemplazar() {
  return $('modificado').hidden || confirm('Hay cambios sin guardar en el programa actual. ¿Descartarlos?');
}

editor.addEventListener('input', () => {
  marcarModificado(true);
  actualizarEditor();
  guardarLocal();
  if ($('auto').checked) programarCompilacion();
});

editor.addEventListener('scroll', sincronizarScroll);
['click', 'keyup', 'select'].forEach((evento) => editor.addEventListener(evento, actualizarCursor));

editor.addEventListener('keydown', (e) => {
  /* Tab: sangría de 4 espacios. */
  if (e.key === 'Tab' && !e.ctrlKey && !e.altKey) {
    e.preventDefault();
    editor.setRangeText(SANGRIA, editor.selectionStart, editor.selectionEnd, 'end');
    editor.dispatchEvent(new Event('input'));
    return;
  }

  /* Enter: mantiene la sangría y la aumenta después de '{'. */
  if (e.key === 'Enter' && !e.ctrlKey && !e.metaKey) {
    e.preventDefault();
    const inicio = editor.value.lastIndexOf('\n', editor.selectionStart - 1) + 1;
    const lineaAnterior = editor.value.slice(inicio, editor.selectionStart);
    let sangria = lineaAnterior.match(/^\s*/)[0];
    if (lineaAnterior.trimEnd().endsWith('{')) sangria += SANGRIA;
    editor.setRangeText('\n' + sangria, editor.selectionStart, editor.selectionEnd, 'end');
    editor.dispatchEvent(new Event('input'));
    return;
  }

  /* '}' al principio de una línea: quita un nivel de sangría. */
  if (e.key === '}') {
    const inicio = editor.value.lastIndexOf('\n', editor.selectionStart - 1) + 1;
    const antes = editor.value.slice(inicio, editor.selectionStart);
    if (/^\s+$/.test(antes) && antes.length >= SANGRIA.length && editor.selectionStart === editor.selectionEnd) {
      e.preventDefault();
      editor.setRangeText(antes.slice(SANGRIA.length) + '}', inicio, editor.selectionStart, 'end');
      editor.dispatchEvent(new Event('input'));
    }
  }
});

document.addEventListener('keydown', (e) => {
  const control = e.ctrlKey || e.metaKey;
  if (control && e.key === 'Enter') { e.preventDefault(); compilar(true); }
  else if (control && e.key.toLowerCase() === 's') { e.preventDefault(); $('guardar').click(); }
  else if (control && e.key.toLowerCase() === 'o') { e.preventDefault(); $('abrir').click(); }
});


/* ============================================================
 * COMPILACIÓN
 * ============================================================
 */

function programarCompilacion() {
  clearTimeout(temporizador);
  temporizador = setTimeout(compilar, 450);
}

async function compilar(manual = false) {
  clearTimeout(temporizador);
  const peticion = ++numeroPeticion;
  $('compilar').classList.add('trabajando');

  let resultado;
  try {
    const respuesta = await fetch('api.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ codigo: editor.value, pines: textoPines.value, nombre, optimizar: $('optimizar').checked, placa })
    });
    resultado = await respuesta.json();
    if (typeof resultado.error === 'string') throw new Error(resultado.error);
  } catch (error) {
    if (peticion === numeroPeticion) {
      $('compilar').classList.remove('trabajando');
      mostrarSinServidor(error.message);
    }
    return;
  }

  if (peticion !== numeroPeticion) return;   // llegó una respuesta más nueva

  $('compilar').classList.remove('trabajando');
  ultimo = resultado;
  mostrarResultado(resultado);

  if (manual) {
    const n = resultado.errores?.length || 1;
    aviso(resultado.aceptado ? 'Compilado sin errores' : `El programa tiene ${plural(n, 'error', 'errores')}`, resultado.aceptado ? 'ok' : 'error');
  }
}

function mostrarSinServidor(detalle) {
  $('problemas').innerHTML = `<div class="problema"><span class="icono">!</span>
    <span class="texto">No hay conexión con el compilador. Abra la interfaz con interfaz.bat
    (o: php -S localhost:8080 -t interfaz). ${escapar(detalle)}</span></div>`;
}


/* ============================================================
 * RESULTADOS
 * ============================================================
 */

const ORDEN_FASES = ['lexico', 'sintactico', 'ast', 'semantico', 'intermedio', 'optimizacion', 'generacion'];

const NOMBRES_FASE = {
  lexico: 'Léxico',
  sintactico: 'Sintáctico',
  semantico: 'Semántico',
  optimizacion: 'Optimización',
  generacion: 'Generación',
  pines: 'Pines'
};

function contarNodos(nodo) {
  if (!nodo) return 0;
  return (nodo.grupo ? 0 : 1) + nodo.hijos.reduce((suma, hijo) => suma + contarNodos(hijo), 0);
}

function mostrarResultado(r) {
  actualizarEditor();

  /* Pasos: en verde los superados, en rojo el que falló (un error léxico, en Léxico). */
  const fallo = r.fase === 'pines' ? 'generacion' : r.fase;
  const indiceFallo = r.aceptado ? ORDEN_FASES.length : ORDEN_FASES.indexOf(fallo);
  const errores = r.errores?.length ? r.errores : (r.error ? [r.error] : []);
  const advertencias = r.advertencias || [];
  const datos = {
    lexico: plural(r.tokens?.length ?? 0, 'token', 'tokens'),
    sintactico: plural(r.seguimiento?.length ?? 0, 'paso', 'pasos'),
    ast: plural(contarNodos(r.ast), 'nodo', 'nodos'),
    semantico: plural(r.simbolos?.length ?? 0, 'símbolo', 'símbolos'),
    intermedio: plural(r.intermedio?.cantidad ?? 0, 'instrucción', 'instrucciones'),
    optimizacion: r.intermedio && r.optimizado
      ? (r.optimizaciones?.length ? `${r.intermedio.cantidad} → ${r.optimizado.cantidad}` : 'sin cambios')
      : '',
    generacion: r.codigo ? plural(r.codigo.split('\n').length, 'línea', 'líneas') : ''
  };

  document.querySelectorAll('.fase').forEach((elemento) => {
    const fase = elemento.dataset.fase;
    const i = ORDEN_FASES.indexOf(fase);
    elemento.classList.toggle('ok', i < indiceFallo);
    elemento.classList.toggle('error', i === indiceFallo);
    elemento.querySelector('[data-dato]').textContent =
      i < indiceFallo ? datos[fase]
        : i === indiceFallo ? (errores.length > 1 ? plural(errores.length, 'error', 'errores') : r.error?.linea ? `error en línea ${r.error.linea}` : 'error')
          : 'pendiente';
  });

  /* Lista de problemas: todos los errores y las advertencias. */
  const filaProblema = (p, clase, fase) => {
    const lugar = p.linea ? (p.columna ? `Lín ${p.linea}, Col ${p.columna}` : `Lín ${p.linea}`) : '';
    return `<div class="problema ${clase}" data-linea="${p.linea || 0}" data-columna="${p.columna || 1}">
      <span class="icono">${clase === 'advertencia' ? '!' : '✕'}</span><span class="fase-chip">${NOMBRES_FASE[fase] || fase}</span>
      <span class="texto">${escapar(p.mensaje)}${p.detalle ? `<small class="detalle">nota: ${escapar(p.detalle)}</small>` : ''}</span><span class="lugar">${lugar}</span></div>`;
  };

  $('problemas').innerHTML = (r.aceptado ? [] : errores).map((e) => filaProblema(e, 'error', e.tipo || r.fase)).join('')
    + advertencias.map((a) => filaProblema(a, 'advertencia', a.fase)).join('');

  const textoAvisos = advertencias.length ? ` · ⚠ ${plural(advertencias.length, 'advertencia', 'advertencias')}` : '';
  if (r.aceptado) {
    $('estado-resultado').className = 'resultado ok';
    $('estado-resultado').textContent = `✓ Compilado en ${r.milisegundos} ms${textoAvisos}`;
  } else {
    $('estado-resultado').className = 'resultado error';
    $('estado-resultado').textContent = '✕ ' + plural(errores.length, 'error', 'errores') + textoAvisos;
  }

  $('descargar').disabled = !r.codigo;

  mostrarResumen(r);
  mostrarConexiones(r.conexiones || [], placas[r.placa]);
  mostrarWokwi(r.wokwi);
  mostrarTokens(r.tokens || []);
  mostrarSeguimiento(r.seguimiento || []);
  mostrarArbol(r.ast);
  mostrarSimbolos(r.simbolos || []);
  mostrarIntermedio(r);
  mostrarCodigo(r.codigo, r.extension);
  ponerContadores(r);
  Simulador.cargar(r);
}

$('problemas').addEventListener('click', (e) => {
  const fila = e.target.closest('.problema[data-linea]');
  if (fila && +fila.dataset.linea) irALinea(+fila.dataset.linea, +fila.dataset.columna);
});

function ponerContadores(r) {
  const valores = {
    conexiones: r.conexiones?.length,
    tokens: r.tokens?.length,
    sintactico: r.seguimiento?.length,
    simbolos: r.simbolos?.length,
    intermedio: r.optimizado?.cantidad
  };
  document.querySelectorAll('.pestanas button').forEach((boton) => {
    boton.querySelector('.contador')?.remove();
    const valor = valores[boton.dataset.pestana];
    if (valor) boton.insertAdjacentHTML('beforeend', `<span class="contador">${valor}</span>`);
  });
}

function vacio(texto) {
  return `<div class="vacio">${icono('vacio')}<div>${texto}</div></div>`;
}


/* ---------------- resumen ---------------- */

const TITULOS_ERROR = {
  lexico: 'Error léxico',
  sintactico: 'Error sintáctico',
  semantico: 'Error semántico',
  generacion: 'Error de generación',
  pines: 'Error en los pines'
};

function mostrarResumen(r) {
  let html;

  if (!editor.value.trim()) {
    html = vacio('Escriba un programa DOMUS o abra un archivo .domus.<br>Pulse <b>Ejemplos</b> para cargar uno.');
  } else if (r.aceptado) {
    const eventos = (r.codigo.match(/^(void cuando\d+\(\) \{|cuando\d+ = Evento\()/gm) || []).length;
    const datosPlaca = placas[r.placa] || placas.esp32;
    const lenguaje = LENGUAJES[datosPlaca?.generador] || LENGUAJES.arduino;
    html = `
      <div class="heroe ok">
        <div class="circulo">✓</div>
        <div><h2>Listo para ${escapar(datosPlaca?.corto || 'la placa')}</h2><p>El programa pasó las 7 fases del compilador${
          r.advertencias?.length ? `, con ${plural(r.advertencias.length, 'advertencia', 'advertencias')}` : ''}.</p></div>
        <div class="botones-chicos">
          <button class="chico" data-ir="simulacion">Simular</button>
          <button class="chico" data-ir="conexiones">Ver conexiones</button>
        </div>
      </div>
      <div class="metricas">
        <div class="metrica"><b>${r.tokens.length}</b><span>tokens</span></div>
        <div class="metrica"><b>${contarNodos(r.ast)}</b><span>nodos del AST</span></div>
        <div class="metrica"><b>${r.simbolos.length}</b><span>símbolos</span></div>
        <div class="metrica"><b>${r.intermedio.cantidad} → ${r.optimizado.cantidad}</b><span>instrucciones (optimizadas)</span></div>
        <div class="metrica"><b>${eventos}</b><span>eventos (cuando)</span></div>
        <div class="metrica"><b>${r.codigo.split('\n').length}</b><span>${lenguaje.lineas}</span></div>
      </div>
      ${r.advertencias?.length ? `<h3>Advertencias</h3><ul class="lista-avisos">${r.advertencias.map((a) =>
        `<li data-linea="${a.linea}"><span class="lugar">línea ${a.linea}</span> ${escapar(a.mensaje)}</li>`).join('')}</ul>` : ''}
      <h3>Dispositivos</h3>
      ${tarjetasDispositivos(r.conexiones)}`;
  } else {
    const errores = r.errores?.length ? r.errores : [r.error];
    const lugar = errores.length > 1
      ? `: ${plural(errores.length, 'error', 'errores')} (se recupera y sigue analizando)`
      : r.error.linea ? ` · línea ${r.error.linea}, columna ${r.error.columna}` : '';
    html = `
      <div class="heroe error">
        <div class="circulo">✕</div>
        <div><h2>${TITULOS_ERROR[r.fase] || 'Error'}</h2><p>El compilador se detuvo en esta fase${lugar}.</p></div>
        ${r.error.linea ? '<div class="botones-chicos"><button class="chico" data-ir-error>Ir al primero</button></div>' : ''}
      </div>
      ${errores.map((e) => `<pre class="mensaje-error clic" data-linea="${e.linea}">${escapar(e.mensaje)}${e.detalle ? `<small class="detalle">nota: ${escapar(e.detalle)}</small>` : ''}</pre>`).join('')}
      ${r.fase === 'generacion' || r.fase === 'pines' ? '<p class="ayuda">Si el error es de un pin, pulse <b>Nuevo</b> o cargue otro ejemplo: los pines vuelven a asignarse solos.</p>' : ''}`;
  }

  $('pagina-resumen').innerHTML = html;
}

function tarjetasDispositivos(conexiones) {
  if (!conexiones.length) return '<p class="ayuda">El programa no declara dispositivos.</p>';

  return '<div class="dispositivos">' + conexiones.map((c) => `
    <div class="dispositivo" style="--color: var(--d-${c.tipo})">
      <div class="icono-tipo">${icono(c.tipo)}</div>
      <div><b>${escapar(c.nombre)}</b><span>${c.tipo} · ${escapar(c.espacio)}</span></div>
      <span class="pin-chip">${c.pin === '-' ? 'sin pin' : 'pin ' + c.pin}</span>
    </div>`).join('') + '</div>';
}

$('pagina-resumen').addEventListener('click', (e) => {
  if (e.target.closest('[data-ir]')) abrirPestana(e.target.closest('[data-ir]').dataset.ir);
  if (e.target.closest('[data-ir-error]')) irALinea(ultimo.error.linea, ultimo.error.columna);
  const conLinea = e.target.closest('[data-linea]');
  if (conLinea && +conLinea.dataset.linea) irALinea(+conLinea.dataset.linea);
});


/* ---------------- conexiones (placa) ---------------- */

/*
 * El dibujo sale del perfil de la placa: sus pines de arriba hacia
 * abajo, a cada lado; ["D34", 34] es un pin con su número y "GND"
 * uno de alimentación.
 */
function dibujarPlaca(conexiones, placa) {
  const porPin = {};
  conexiones.forEach((c) => { if (c.gpio !== null && c.gpio !== undefined) porPin[c.gpio] = c; });

  const ancho = 660, xPlaca = 250, anchoPlaca = 160, yPines = 132, fila = 24;
  const alto = yPines + placa.izquierda.length * fila + 52;
  let svg = `<svg viewBox="0 0 ${ancho} ${alto}" role="img" aria-label="Placa ${escapar(placa.titulo)} con las conexiones">`;

  /* placa, módulo y USB */
  svg += `<rect x="${xPlaca}" y="10" width="${anchoPlaca}" height="${alto - 30}" rx="10" fill="${placa.color}" stroke="${placa.borde}"/>`;
  svg += `<rect x="${xPlaca + 22}" y="24" width="${anchoPlaca - 44}" height="88" rx="4" fill="#1b2533" stroke="#3a4a5e"/>`;
  svg += `<text x="${xPlaca + anchoPlaca / 2}" y="64" text-anchor="middle" fill="#c9d4e2" font-size="14" font-weight="700">${escapar(placa.titulo)}</text>`;
  svg += `<text x="${xPlaca + anchoPlaca / 2}" y="84" text-anchor="middle" fill="#6b7c92" font-size="10">${escapar(placa.subtitulo || '')}</text>`;
  svg += `<rect x="${xPlaca + anchoPlaca / 2 - 22}" y="${alto - 36}" width="44" height="22" rx="3" fill="#8a96a6"/>`;
  svg += `<text x="${xPlaca + anchoPlaca / 2}" y="${alto - 21}" text-anchor="middle" fill="#1b2533" font-size="9" font-weight="700">USB</text>`;

  const lado = (etiquetas, izquierda) => {
    etiquetas.forEach((elemento, i) => {
      const y = yPines + i * fila;
      const [etiqueta, pin] = Array.isArray(elemento) ? elemento : [elemento, null];
      const c = pin !== null ? porPin[pin] : null;
      const xPunto = izquierda ? xPlaca + 12 : xPlaca + anchoPlaca - 12;
      const color = c ? `var(--d-${c.tipo})` : '#3a4a5e';

      svg += `<circle cx="${xPunto}" cy="${y}" r="5" fill="${c ? color : '#0a0e14'}" stroke="${color}" stroke-width="1.5"/>`;
      svg += `<text x="${izquierda ? xPunto + 11 : xPunto - 11}" y="${y + 4}" text-anchor="${izquierda ? 'start' : 'end'}"
               fill="${c ? '#e6edf5' : '#6b7c92'}" font-size="11">${escapar(etiqueta)}</text>`;

      if (c) {
        const xBorde = izquierda ? xPlaca : xPlaca + anchoPlaca;
        const xLinea = izquierda ? xBorde - 26 : xBorde + 26;
        let texto = `${c.tipo} ${c.nombre}`;
        if (texto.length > 26) texto = texto.slice(0, 25) + '…';
        svg += `<line x1="${xPunto}" y1="${y}" x2="${xLinea}" y2="${y}" stroke="${color}" stroke-width="1.5"/>`;
        svg += `<text x="${izquierda ? xLinea - 6 : xLinea + 6}" y="${y + 4}" text-anchor="${izquierda ? 'end' : 'start'}"
                 fill="${color}" font-size="12" font-weight="600">${escapar(texto)}</text>`;
      }
    });
  };

  lado(placa.izquierda, true);
  lado(placa.derecha, false);

  return svg + '</svg>';
}

function mostrarConexiones(conexiones, datosPlaca) {
  if (!conexiones.length) {
    $('placa').innerHTML = vacio('Las conexiones aparecen cuando el programa compila sin errores.');
    $('tabla-conexiones').innerHTML = '';
    return;
  }

  /* Una placa sin dibujo en su perfil se muestra solo con la tabla. */
  $('placa').innerHTML = datosPlaca?.dibujo ? dibujarPlaca(conexiones, datosPlaca.dibujo) : '';

  const filas = conexiones.map((c) => `
    <tr><td><span style="color: var(--d-${c.tipo})">●</span> ${escapar(c.dispositivo)}</td>
      <td><span class="pin-chip">${escapar(c.pin)}</span></td><td class="normal">${escapar(c.conexion)}</td></tr>`).join('');

  $('tabla-conexiones').innerHTML = `<div class="tabla-contenedor"><table>
    <thead><tr><th>Dispositivo</th><th>Pin</th><th>Cómo conectarlo</th></tr></thead>
    <tbody>${filas}</tbody></table></div>`;
}


/* ---------------- tokens y recorrido sintáctico ---------------- */

const CATEGORIA_TOKEN = {
  EDIFICIO: 'palabra', PISO: 'palabra', CONTROLAR: 'palabra',
  LUZ: 'dispositivo', VENTILADOR: 'dispositivo', CAMARA: 'dispositivo', PUERTA: 'dispositivo', SENSOR: 'dispositivo',
  TODO: 'dispositivo', LUCES: 'dispositivo', VENTILADORES: 'dispositivo', CAMARAS: 'dispositivo', PUERTAS: 'dispositivo', SENSORES: 'dispositivo',
  ENCENDER: 'accion', APAGAR: 'accion', ACTIVAR: 'accion', DESACTIVAR: 'accion', ABRIR: 'accion', CERRAR: 'accion',
  ESTADO: 'accion', VELOCIDAD: 'accion', EN: 'accion',
  SI: 'control', SINO: 'control', CUANDO: 'control', Y: 'control', O: 'control',
  ID: 'valor', NUM: 'valor', CADENA: 'valor', ERROR: 'error'
};

const chipToken = (nombreToken) =>
  `<span class="token ${CATEGORIA_TOKEN[nombreToken] || 'simbolo'}">${nombreToken}</span>`;

function mostrarTokens(tokens) {
  const filas = tokens.map((t, i) => `
    <tr class="clic ${t.token === 'ERROR' ? 'fila-error' : ''}" data-linea="${t.linea}" data-columna="${t.columna}"
        data-buscar="${escapar((t.token + ' ' + (t.lexema ?? '')).toLowerCase())}">
      <td>${i + 1}</td><td>${chipToken(t.token)}</td><td>${t.lexema === null ? '—' : escapar(t.lexema)}</td>
      <td>${t.linea}:${t.columna}</td></tr>`).join('');

  $('tabla-tokens').innerHTML = `<thead><tr><th>#</th><th>Token</th><th>Lexema</th><th>Lín:Col</th></tr></thead>
    <tbody>${filas}</tbody>`;
  filtrarTokens();
}

function filtrarTokens() {
  const texto = $('filtro-tokens').value.trim().toLowerCase();
  document.querySelectorAll('#tabla-tokens tbody tr').forEach((fila) => {
    fila.hidden = texto !== '' && !fila.dataset.buscar.includes(texto);
  });
}

$('filtro-tokens').addEventListener('input', filtrarTokens);

$('tabla-tokens').addEventListener('click', (e) => {
  const fila = e.target.closest('tr[data-linea]');
  if (fila) irALinea(+fila.dataset.linea, +fila.dataset.columna);
});

function mostrarSeguimiento(pasos) {
  const filas = pasos.map((p) => `
    <tr class="${p.siguiente === null ? 'fila-error' : ''}">
      <td>${p.paso}</td><td>${p.estado}</td><td>${chipToken(p.token)}</td>
      <td>${p.lexema === null ? '—' : escapar(p.lexema)}</td>
      <td>${p.siguiente === null ? 'ERROR' : '→ ' + p.siguiente}</td><td>[${p.pila.join(', ')}]</td></tr>`).join('');

  $('tabla-sintactico').innerHTML = `<thead><tr><th>Paso</th><th>Estado</th><th>Token</th><th>Lexema</th>
    <th>Siguiente</th><th>Pila</th></tr></thead><tbody>${filas}</tbody>`;
}


/* ---------------- AST ---------------- */

const CLASE_NODO = {
  Programa: 'estructura', Edificio: 'estructura', Piso: 'estructura', Espacio: 'estructura', Dispositivo: 'estructura',
  Bloque: 'instruccion', Accion: 'instruccion', Velocidad: 'instruccion', Asignacion: 'instruccion',
  Si: 'control', Cuando: 'control',
  Logico: 'condicion', Comparacion: 'condicion',
  Nombre: 'hoja', Colectivo: 'hoja', Literal: 'hoja'
};

function mostrarArbol(arbol) {
  $('arbol').innerHTML = arbol
    ? '<ul>' + nodoHtml(arbol) + '</ul>'
    : vacio('El árbol se construye cuando el análisis sintáctico acepta el programa.');
}

function nodoHtml(nodo) {
  const tieneHijos = nodo.hijos.length > 0;
  const [tipo, ...resto] = nodo.etiqueta.split(' ');

  const etiqueta = nodo.grupo
    ? `<span class="grupo">${escapar(nodo.etiqueta)}</span>`
    : `<span class="clase ${CLASE_NODO[tipo] || 'hoja'}">${escapar(tipo)}</span>${escapar(resto.join(' '))}`;

  return `<li>
    <span class="flecha">${tieneHijos ? '▾' : ''}</span><span class="nodo"${nodo.linea ? ` data-linea="${nodo.linea}"` : ''}>${
      nodo.relacion ? `<span class="relacion">${escapar(nodo.relacion)}:</span>` : ''}${etiqueta}${
      nodo.simbolo ? `<span class="simbolo-nodo" title="Símbolo de la tabla (lo agrega el semántico)">→ ${escapar(nodo.simbolo)}</span>` : ''}${
      nodo.linea ? `<span class="linea-nodo">L${nodo.linea}</span>` : ''}</span>
    ${tieneHijos ? '<ul>' + nodo.hijos.map(nodoHtml).join('') + '</ul>' : ''}
  </li>`;
}

$('arbol').addEventListener('click', (e) => {
  const flecha = e.target.closest('.flecha');
  if (flecha && flecha.textContent) {
    const li = flecha.parentElement;
    li.classList.toggle('cerrado');
    flecha.textContent = li.classList.contains('cerrado') ? '▸' : '▾';
    return;
  }
  const nodo = e.target.closest('.nodo[data-linea]');
  if (nodo) irALinea(+nodo.dataset.linea);
});

function plegarArbol(cerrar) {
  document.querySelectorAll('#arbol li').forEach((li, i) => {
    const flecha = li.querySelector(':scope > .flecha');
    if (!flecha.textContent) return;
    const cerrado = cerrar && i > 0;   // la raíz queda abierta
    li.classList.toggle('cerrado', cerrado);
    flecha.textContent = cerrado ? '▸' : '▾';
  });
}

$('expandir').addEventListener('click', () => plegarArbol(false));
$('contraer').addEventListener('click', () => plegarArbol(true));


/* ---------------- tabla de símbolos ---------------- */

function mostrarSimbolos(simbolos) {
  if (!simbolos.length) {
    $('tabla-simbolos').innerHTML = `<tbody><tr><td class="normal">${
      vacio('La tabla se llena en el análisis semántico, cuando la sintaxis es correcta.')}</td></tr></tbody>`;
    return;
  }

  const filas = simbolos.map((s) => {
    const lugar = [s.piso !== null && s.categoria !== 'piso' ? 'piso ' + s.piso : null, s.espacio].filter(Boolean).join(' · ');
    const color = s.categoria === 'dispositivo' ? `style="color: var(--d-${s.tipo})"` : '';
    return `<tr class="clic" data-linea="${s.linea}" data-columna="${s.columna}"
        data-buscar="${escapar([s.nombre, s.tipo, s.categoria, s.espacio, s.edificio].join(' ').toLowerCase())}">
      <td>${s.id}</td><td><span class="token ${s.categoria === 'dispositivo' ? 'dispositivo' : 'palabra'}">${s.categoria}</span></td>
      <td><b ${color}>${escapar(s.nombre)}</b></td><td>${escapar(s.tipo)}</td><td>${escapar(s.edificio)}</td>
      <td>${escapar(lugar) || '—'}</td><td>${s.valor ? escapar(s.valor) : '—'}${s.inicial !== null && s.inicial !== undefined ? ` = ${escapar(s.inicial)}` : ''}</td>
      <td>${s.usos ?? '—'}</td><td>${s.pin ?? '—'}</td><td>${s.linea}:${s.columna}</td></tr>`;
  }).join('');

  $('tabla-simbolos').innerHTML = `<thead><tr><th>Id</th><th>Categoría</th><th>Nombre</th><th>Tipo</th><th>Edificio</th>
    <th>Ubicación</th><th>Valor</th><th>Usos</th><th>Pin</th><th>Lín:Col</th></tr></thead><tbody>${filas}</tbody>`;
  filtrarSimbolos();
}

function filtrarSimbolos() {
  const texto = $('filtro-simbolos').value.trim().toLowerCase();
  document.querySelectorAll('#tabla-simbolos tbody tr[data-buscar]').forEach((fila) => {
    fila.hidden = texto !== '' && !fila.dataset.buscar.includes(texto);
  });
}

$('filtro-simbolos').addEventListener('input', filtrarSimbolos);
$('tabla-simbolos').addEventListener('click', (e) => {
  const fila = e.target.closest('tr[data-linea]');
  if (fila) irALinea(+fila.dataset.linea, +fila.dataset.columna);
});


/* ---------------- código intermedio y optimización ---------------- */

const PATRON_IR = /("(?:[^"\\]|\\.)*")|\b(t\d+)\b|\b(L\d+)\b|\b(leer|si_falso|ir|retornar|activar_evento|velocidad|encender|apagar|activar|desactivar|abrir|cerrar|estado|y|o|verdadero|falso)\b|(-?\d+(?:\.\d+)?)/g;

function resaltarIR(texto) {
  let html = '';
  let ultimoIndice = 0;
  for (const m of texto.matchAll(PATRON_IR)) {
    html += escapar(texto.slice(ultimoIndice, m.index));
    ultimoIndice = m.index + m[0].length;
    const clase = m[1] ? 'cadena' : m[2] ? 'temporal' : m[3] ? 'etiqueta' : m[4] ? 'palabra' : 'numero';
    html += `<span class="ir-${clase}">${escapar(m[0])}</span>`;
  }
  return html + escapar(texto.slice(ultimoIndice));
}

function htmlIntermedio(programa) {
  if (!programa) return vacio('El código intermedio se genera cuando el análisis semántico no encuentra errores.');
  if (!programa.procedimientos.length) return vacio('El programa no tiene instrucciones.');

  return programa.procedimientos.map((p) => `
    <div class="ir-proc"><div class="ir-nombre">${escapar(p.nombre)}:</div>${
      p.instrucciones.map((i) => i.op === 'etiqueta'
        ? `<div class="ir-fila ir-etiqueta-fila">${escapar(i.extra)}:</div>`
        : `<div class="ir-fila clic" data-linea="${i.linea}"><span>${resaltarIR(i.texto)}</span><span class="ir-linea">L${i.linea}</span></div>`
      ).join('') || '<div class="ir-fila ir-vacio">(vacío)</div>'}</div>`).join('');
}

const NOMBRES_OPTIMIZACION = {
  plegado: 'constantes',
  lectura: 'lectura repetida',
  salto: 'saltos',
  inalcanzable: 'inalcanzable',
  redundante: 'redundante',
  muerto: 'código muerto'
};

function mostrarIntermedio(r) {
  $('ir-original').innerHTML = htmlIntermedio(r.intermedio);
  $('ir-optimizado').innerHTML = htmlIntermedio($('optimizar').checked ? r.optimizado : null);
  $('titulo-intermedio').textContent = 'Sin optimizar' + (r.intermedio ? ` · ${plural(r.intermedio.cantidad, 'instrucción', 'instrucciones')}` : '');
  $('titulo-optimizado').textContent = $('optimizar').checked
    ? 'Optimizado' + (r.optimizado ? ` · ${plural(r.optimizado.cantidad, 'instrucción', 'instrucciones')}` : '')
    : 'Optimizado (desactivado)';

  const lista = r.optimizaciones || [];
  $('lista-optimizaciones').innerHTML = !r.optimizado
    ? ''
    : !lista.length
      ? `<p class="ayuda">${$('optimizar').checked ? 'No había nada que optimizar.' : 'La optimización está desactivada: el programa generado y la simulación usan el código sin optimizar.'}</p>`
      : `<div class="tabla-contenedor"><table><thead><tr><th>Lín</th><th>Tipo</th><th>Cambio</th></tr></thead><tbody>${
        lista.map((o) => `<tr class="clic" data-linea="${o.linea}"><td>${o.linea}</td>
          <td><span class="token control">${NOMBRES_OPTIMIZACION[o.tipo] || o.tipo}</span></td>
          <td class="normal">${escapar(o.descripcion)}</td></tr>`).join('')}</tbody></table></div>`;
}

$('pagina-intermedio').addEventListener('click', (e) => {
  const fila = e.target.closest('[data-linea]');
  if (fila) irALinea(+fila.dataset.linea);
});

$('optimizar').addEventListener('change', () => {
  localStorage.setItem('domus.optimizar', $('optimizar').checked ? '1' : '0');
  compilar();
});


/* ============================================================
 * SIMULADOR: PLANO DE LA CASA
 *
 * Una máquina virtual que ejecuta el código intermedio (el
 * mismo del que sale el programa de la placa) instrucción por instrucción:
 *
 *   pila de marcos  cada procedimiento en curso (controlar,
 *                   condicion_cuandoN, cuerpo_cuandoN) con su
 *                   contador de instrucción y sus temporales
 *   eventos         activo / valor anterior de cada 'cuando'
 *   dispositivos    estado de cada luz, ventilador, etc.
 *
 * Igual que en el ESP32: 'controlar' se ejecuta una vez; los
 * 'cuando' se disparan cuando su condición pasa de falsa a
 * verdadera (al mover un sensor o al asignarle un valor).
 * ============================================================
 */

const Simulador = (() => {
  const RITMOS = [1000, 550, 260, 110, 25];
  const MAXIMO_PASOS = 20000;

  let programa = null;        // código intermedio que se ejecuta
  let simbolos = [];
  let procedimientos = {};    // nombre -> {instrucciones, etiquetas}
  let dispositivos = {};      // id del símbolo -> estado
  let eventos = {};           // número -> {activo, antes, linea}
  let pila = [];
  let corriendo = false;
  let iniciado = false;
  let pasos = 0;
  let temporizadorSim = null;
  let firma = null;
  let origen = 'programa.domus';

  /* Otras vistas (el edificio en 3D) escuchan los cambios: fn(tipo, dispositivo). */
  const oyentes = [];
  const notificar = (tipo, d = null) => oyentes.forEach((fn) => fn(tipo, d));

  /* ---------- carga y estado inicial ---------- */

  function cargar(r) {
    const nueva = r.aceptado
      ? JSON.stringify([r.optimizado.texto, r.simbolos.map((s) => [s.id, s.nombre, s.inicial, s.valor]), r.conexiones.map((c) => c.valores)])
      : null;

    if (nueva !== null && nueva === firma) return;   // mismo programa: se conserva la simulación
    firma = nueva;
    detener();

    if (!r.aceptado) {
      programa = null;
      ponerLinea(0);
      $('plano').innerHTML = vacio('La simulación usa el código intermedio: compile el programa sin errores.');
      $('sim-log').innerHTML = '';
      $('sim-memoria').innerHTML = '';
      $('sim-actual').innerHTML = '';
      estado('sin programa');
      botones();
      notificar('vacio');
      return;
    }

    programa = r.optimizado;
    simbolos = r.simbolos;
    origen = nombre + '.domus';
    procedimientos = {};

    for (const p of programa.procedimientos) {
      const etiquetas = {};
      p.instrucciones.forEach((i, n) => { if (i.op === 'etiqueta') etiquetas[i.extra] = n; });
      procedimientos[p.nombre] = { ...p, etiquetas };
    }

    const porId = Object.fromEntries(r.conexiones.map((c) => [c.id, c]));
    dispositivos = {};
    for (const s of simbolos) {
      if (s.categoria === 'dispositivo') dispositivos[s.id] = { simbolo: s, conexion: porId[s.id] };
    }

    reiniciar();
  }

  function reiniciar() {
    detener();
    if (!programa) return;

    for (const d of Object.values(dispositivos)) {
      const s = d.simbolo;
      Object.assign(d, { encendido: false, velocidad: 5, abierta: false, activa: false });
      if (s.tipo === 'sensor') {
        const valores = d.conexion?.valores;
        if (s.valor === 'texto') d.valor = s.inicial ?? valores?.[0] ?? 'ninguno';
        else d.valor = s.inicial !== null && s.inicial !== undefined && !isNaN(+s.inicial) ? +s.inicial : 0;
      }
    }

    eventos = {};
    for (const [n, e] of Object.entries(programa.eventos)) eventos[n] = { activo: false, antes: false, linea: e.linea };

    /* setup(): ejecuta cada 'controlar', en orden. */
    pila = programa.procedimientos.filter((p) => p.tipo === 'controlar').reverse().map((p) => marco(p.nombre, null));
    iniciado = false;
    pasos = 0;

    $('sim-log').innerHTML = '';
    escribir(`DOMUS: ${origen}`, 'sistema');
    $('sim-actual').innerHTML = '<span class="ayuda">Pulse <b>Ejecutar</b> o <b>Paso</b>. Mueva los sensores para disparar los <b>cuando</b>.</span>';
    ponerLinea(0);
    dibujarPlano();
    mostrarMemoria(null);
    estado('listo');
    botones();
    notificar('reinicio');
  }

  function marco(nombreProc, destino) {
    return { clase: 'proc', proc: procedimientos[nombreProc], pc: 0, temps: {}, destino };
  }

  /* ---------- ejecución ---------- */

  /* Ejecuta UNA instrucción del código intermedio. Devuelve false si no queda nada. */
  function paso() {
    while (pila.length) {
      if (pila.length > 200) {
        escribir('Demasiados eventos anidados: se detiene la simulación', 'error');
        pila = [];
        break;
      }

      const m = pila[pila.length - 1];

      if (m.clase === 'evento') {
        const ev = eventos[m.n];
        if (m.fase === 0) {
          if (!ev.activo) { pila.pop(); continue; }
          m.fase = 1;
          pila.push(marco('condicion_cuando' + m.n, m));
          continue;
        }
        pila.pop();
        if (m.obsoleto) continue;   // el sensor cambió mientras se evaluaba: vale la revisión nueva
        const ahora = !!m.resultado;
        const disparar = ahora && !ev.antes;
        ev.antes = ahora;
        if (disparar) {
          escribir(`→ se dispara el cuando de la línea ${ev.linea}`, 'evento', ev.linea);
          pila.push(marco('cuerpo_cuando' + m.n, null));
        }
        continue;
      }

      if (m.pc >= m.proc.instrucciones.length) {
        pila.pop();
        if (m.destino && m.destino.resultado === undefined) m.destino.resultado = false;
        continue;
      }

      const i = m.proc.instrucciones[m.pc++];
      if (i.op === 'etiqueta') continue;

      iniciado = true;
      pasos++;
      ejecutar(i, m);
      mostrarActual(i, m);
      return true;
    }

    terminar();
    return false;
  }

  function valor(o, m) {
    switch (o.clase) {
      case 'temporal': return m.temps[o.valor];
      case 'numero': return +o.valor;
      case 'texto': return String(o.valor);
      case 'booleano': return !!o.valor;
      case 'sensor': return dispositivos[o.valor].valor;
      default: return null;
    }
  }

  function comparar(a, b, operador) {
    if (typeof a !== 'number' || typeof b !== 'number') { a = String(a); b = String(b); }
    switch (operador) {
      case '>': return a > b;
      case '<': return a < b;
      case '>=': return a >= b;
      case '<=': return a <= b;
      case '==': return a === b;
      default: return a !== b;
    }
  }

  function ejecutar(i, m) {
    const d = i.a && (i.a.clase === 'dispositivo' || i.a.clase === 'sensor') ? dispositivos[i.a.valor] : null;

    switch (i.op) {
      case 'leer': m.temps[i.r.valor] = valor(i.a, m); break;
      case 'comparar': m.temps[i.r.valor] = comparar(valor(i.a, m), valor(i.b, m), i.extra); break;
      case 'y': m.temps[i.r.valor] = !!(valor(i.a, m) && valor(i.b, m)); break;
      case 'o': m.temps[i.r.valor] = !!(valor(i.a, m) || valor(i.b, m)); break;
      case 'si_falso': if (!valor(i.a, m)) m.pc = m.proc.etiquetas[i.extra]; break;
      case 'ir': m.pc = m.proc.etiquetas[i.extra]; break;
      case 'accion': accion(d, i.extra, i.linea); break;
      case 'velocidad': cambiarVelocidad(d, valor(i.b, m), i.linea); break;
      case 'asignar': {
        const v = valor(i.b, m);
        d.valor = d.simbolo.valor === 'texto' ? String(v) : +v;
        avisar(d, '= ' + d.valor, i.linea);
        revisarEventos();
        break;
      }
      case 'evento': {
        const ev = eventos[i.extra];
        ev.activo = true;
        ev.antes = false;
        escribir(`cuando de la línea ${ev.linea} registrado`, 'sistema', i.linea);
        pila.push({ clase: 'evento', n: i.extra, fase: 0 });
        break;
      }
      case 'retornar':
        pila.pop();
        if (m.destino) m.destino.resultado = !!valor(i.a, m);
        break;
    }

    if (d) actualizarAparato(d, true);
  }

  function accion(d, nombreAccion, linea) {
    switch (nombreAccion) {
      case 'encender': d.encendido = true; break;
      case 'apagar': d.encendido = false; break;
      case 'activar': d.activa = true; break;
      case 'desactivar': d.activa = false; break;
      case 'abrir': d.abierta = true; break;
      case 'cerrar': d.abierta = false; break;
      case 'estado': avisar(d, 'estado: ' + describir(d), linea); return;
    }
    avisar(d, describir(d), linea);
  }

  function describir(d) {
    switch (d.simbolo.tipo) {
      case 'luz': return d.encendido ? 'encendido' : 'apagado';
      case 'ventilador': return d.encendido ? `encendido, velocidad ${d.velocidad}` : 'apagado';
      case 'camara': return d.activa ? 'activado' : 'desactivado';
      case 'puerta': return d.abierta ? 'abierto' : 'cerrado';
      default: return String(d.valor);
    }
  }

  /* loop(): revisa todos los eventos registrados (en orden).
   * Un evento que ya espera su revisión (fase 0) no se vuelve a apilar: al
   * revisarse leerá el valor más reciente del sensor. Así, arrastrar un
   * deslizador (decenas de cambios por segundo) no llena la pila ni
   * dispara un 'cuando' con un valor que ya cambió. */
  function revisarEventos() {
    /* Una revisión a medio evaluar ya leyó el valor anterior: se descarta. */
    pila.forEach((m) => { if (m.clase === 'evento' && m.fase === 1) m.obsoleto = true; });
    const pendientes = new Set(pila.filter((m) => m.clase === 'evento' && m.fase === 0).map((m) => m.n));
    Object.keys(eventos).map(Number).sort((a, b) => b - a)
      .forEach((n) => { if (eventos[n].activo && !pendientes.has(n)) pila.push({ clase: 'evento', n, fase: 0 }); });
  }

  function ejecutarTodo() {
    if (!programa) return;
    if (corriendo) { detener(); estado('en pausa'); botones(); return; }
    if (!pila.length) {
      if (iniciado) { reiniciar(); }
    }
    corriendo = true;
    botones();
    estado('ejecutando');
    avanzar();
  }

  function avanzar() {
    if (!corriendo) return;
    const ritmo = RITMOS[+$('sim-ritmo').value] ?? 260;
    let seguir = paso();

    /* En la velocidad máxima se ejecutan varias instrucciones por cuadro. */
    for (let n = 0; seguir && ritmo < 50 && n < 15; n++) seguir = paso();

    if (pasos > MAXIMO_PASOS) {
      escribir('Se alcanzó el límite de pasos de la simulación', 'error');
      pila = [];
      seguir = false;
    }

    if (seguir) temporizadorSim = setTimeout(avanzar, ritmo);
  }

  function pasoManual() {
    if (!programa) return;
    detener();
    if (!pila.length && iniciado) {
      estado('esperando sensores');
      return;
    }
    if (paso()) estado('en pausa');
    botones();
  }

  function detener() {
    corriendo = false;
    clearTimeout(temporizadorSim);
  }

  function terminar() {
    detener();
    ponerLinea(0);
    const hayEventos = Object.values(eventos).some((e) => e.activo);
    estado(hayEventos ? 'esperando sensores' : 'terminado');
    $('sim-actual').innerHTML = hayEventos
      ? '<span class="ayuda">El programa espera: mueva un sensor para disparar los <b>cuando</b>.</span>'
      : '<span class="ayuda">El programa terminó.</span>';
    mostrarMemoria(null);
    botones();
  }

  /* El usuario cambia un sensor en el plano (lo que hace leer() en el ESP32). */
  function cambiarSensor(id, nuevo) {
    const d = dispositivos[id];
    if (!d || d.valor === nuevo) return;
    d.valor = nuevo;
    avisar(d, '= ' + nuevo, null);
    actualizarAparato(d, true);

    if (!iniciado) return;   // antes de ejecutar 'controlar' solo cambia el valor inicial
    revisarEventos();
    if (!corriendo) {
      corriendo = true;
      estado('ejecutando');
      botones();
      avanzar();
    }
  }

  /* ---------- dibujo ---------- */

  function estado(texto) {
    $('sim-estado').textContent = texto;
    $('sim-estado').dataset.estado = texto;
  }

  function botones() {
    $('sim-ejecutar').textContent = corriendo ? '⏸ Pausa' : '▶ Ejecutar';
    $('sim-ejecutar').disabled = !programa;
    $('sim-paso').disabled = !programa;
    $('sim-reiniciar').disabled = !programa;
  }

  function ponerLinea(linea) {
    lineaSimulada = linea;
    const marca = $('marca-sim');
    if (!linea) { marca?.remove(); return; }
    if (!marca) { actualizarEditor(); return; }
    marca.style.top = (MARGEN + (linea - 1) * ALTO_LINEA) + 'px';
  }

  function mostrarActual(i, m) {
    ponerLinea(i.linea);

    /* Que la línea quede a la vista en el editor. */
    const arriba = (i.linea - 1) * ALTO_LINEA;
    if (arriba < editor.scrollTop || arriba > editor.scrollTop + editor.clientHeight - 2 * ALTO_LINEA) {
      editor.scrollTop = Math.max(0, arriba - editor.clientHeight / 3);
      sincronizarScroll();
    }

    $('sim-actual').innerHTML = `<span class="sim-proc">${escapar(m.proc.nombre)}</span>
      <code>${resaltarIR(i.texto)}</code><span class="ir-linea">línea ${i.linea}</span>`;
    mostrarMemoria(m);
  }

  function mostrarMemoria(m) {
    const temps = m ? Object.entries(m.temps) : [];
    const textoValor = (v) => typeof v === 'string' ? `"${escapar(v)}"` : typeof v === 'boolean' ? (v ? 'verdadero' : 'falso') : escapar(v);
    const filasEventos = Object.entries(eventos).map(([n, e]) => `<tr><td>cuando ${n}</td><td>línea ${e.linea}</td>
      <td>${e.activo ? '<span class="token accion">registrado</span>' : '—'}</td><td>${e.activo ? (e.antes ? 'verdadera' : 'falsa') : ''}</td></tr>`).join('');

    $('sim-memoria').innerHTML = `
      ${temps.length ? `<div class="sim-temps">${temps.map(([t, v]) => `<span><b>t${t}</b> = ${textoValor(v)}</span>`).join('')}</div>`
        : '<p class="ayuda">Sin temporales en uso.</p>'}
      ${filasEventos ? `<table class="sim-eventos"><thead><tr><th>Evento</th><th></th><th>Estado</th><th>Condición</th></tr></thead><tbody>${filasEventos}</tbody></table>` : ''}
      <p class="ayuda">Instrucciones ejecutadas: ${pasos} · pila: ${pila.filter((x) => x.clase === 'proc').map((x) => escapar(x.proc.nombre)).join(' › ') || '—'}</p>`;
  }

  function escribir(texto, clase = '', linea = null) {
    const log = $('sim-log');
    log.insertAdjacentHTML('beforeend', `<div class="log-linea ${clase}">${linea ? `<span class="ir-linea">L${linea}</span>` : ''}${escapar(texto)}</div>`);
    while (log.children.length > 300) log.firstElementChild.remove();
    log.scrollTop = log.scrollHeight;
  }

  function avisar(d, texto, linea) {
    escribir(`${d.simbolo.nombre} (${d.simbolo.espacio}): ${texto}`, 'accion-log', linea);
  }

  function dibujarPlano() {
    const edificios = simbolos.filter((s) => s.categoria === 'edificio');
    let html = '';

    for (const e of edificios) {
      const pisos = simbolos.filter((s) => s.categoria === 'piso' && s.edificio === e.nombre).reverse();
      html += `<div class="edificio-plano"><div class="edificio-titulo">${icono('casa')} ${escapar(e.nombre)}</div>`;

      for (const p of pisos) {
        const espacios = simbolos.filter((s) => s.categoria === 'espacio' && s.edificio === e.nombre && s.piso === p.nombre);
        html += `<div class="piso-plano"><div class="piso-etiqueta">Piso ${escapar(p.nombre)}</div><div class="habitaciones">`;

        for (const h of espacios) {
          const aparatos = Object.values(dispositivos).filter((d) =>
            d.simbolo.edificio === e.nombre && d.simbolo.piso === p.nombre && d.simbolo.espacio === h.nombre);
          html += `<div class="habitacion" data-espacio="${escapar(e.nombre + '|' + p.nombre + '|' + h.nombre)}">
            <div class="habitacion-nombre">${escapar(h.nombre)}</div><div class="aparatos">${
            aparatos.map(htmlAparato).join('') || '<span class="ayuda">sin dispositivos</span>'}</div></div>`;
        }
        html += '</div></div>';
      }
      html += '</div>';
    }

    $('plano').innerHTML = html || vacio('El programa no declara pisos ni espacios.');

    /* En la vista 3D, los sensores también se cambian desde esta barra (o con clic en el edificio). */
    const sensores = Object.values(dispositivos).filter((d) => d.simbolo.tipo === 'sensor');
    $('sensores3d').innerHTML = sensores.length
      ? `<div class="sensores3d-titulo">Sensores <span class="ayuda">(muévalos aquí o haga clic en el sensor dentro del edificio)</span></div>
         <div class="aparatos">${sensores.map(htmlAparato).join('')}</div>`
      : '';

    Object.values(dispositivos).forEach((d) => actualizarAparato(d, false));
  }

  function htmlAparato(d) {
    const s = d.simbolo;
    let control = '';

    if (s.tipo === 'sensor') {
      if (s.valor === 'texto') {
        control = `<button class="chico sensor-alternar" data-alternar="${s.id}" title="Cambia el valor del sensor"></button>`;
      } else {
        const [minimo, maximo] = d.conexion?.rango || [0, 100];
        control = `<input type="range" class="sensor-deslizador" data-sensor="${s.id}" min="${Math.min(minimo, d.valor)}"
          max="${Math.max(maximo, d.valor)}" step="1" value="${d.valor}" aria-label="Valor de ${escapar(s.nombre)}">`;
      }
    }

    const dibujo = s.tipo === 'puerta'
      ? '<svg viewBox="0 0 24 24" class="dibujo-puerta"><path d="M3 21h18M5 21V3h14v18"/><rect class="hoja" x="5" y="3" width="14" height="18" rx="1"/><circle class="pomo" cx="16" cy="12" r="1"/></svg>'
      : icono(s.tipo);

    return `<div class="aparato ${s.tipo}" data-id="${s.id}" style="--color: var(--d-${s.tipo})" title="${escapar(s.tipo + ' ' + s.nombre)}">
      <div class="aparato-icono">${dibujo}</div>
      <div class="aparato-texto"><b>${escapar(s.nombre)}</b><span class="aparato-estado"></span></div>${control}</div>`;
  }

  function actualizarAparato(d, resaltar) {
    notificar('cambio', d);
    /* Un sensor aparece dos veces: en el plano y en la barra de sensores de la vista 3D. */
    document.querySelectorAll(`.aparato[data-id="${d.simbolo.id}"]`).forEach((elemento) => dibujarAparato(d, elemento, resaltar));
  }

  function dibujarAparato(d, elemento, resaltar) {
    const s = d.simbolo;
    const activo = s.tipo === 'camara' ? d.activa : s.tipo === 'puerta' ? d.abierta : d.encendido;

    elemento.classList.toggle('on', !!activo);
    elemento.style.setProperty('--vuelta', d.velocidad > 0 ? (1.8 / d.velocidad).toFixed(2) + 's' : '0s');
    elemento.classList.toggle('quieto', s.tipo === 'ventilador' && d.velocidad === 0);
    elemento.querySelector('.aparato-estado').textContent = s.tipo === 'sensor'
      ? (s.valor === 'texto' ? d.valor : d.valor)
      : describir(d);

    const alternar = elemento.querySelector('[data-alternar]');
    if (alternar) alternar.textContent = '⇄ ' + otroValor(d);
    const deslizador = elemento.querySelector('[data-sensor]');
    if (deslizador && +deslizador.value !== d.valor) deslizador.value = d.valor;

    /* La habitación se ilumina si alguna de sus luces está encendida. */
    const habitacion = elemento.closest('.habitacion');
    habitacion?.classList.toggle('iluminada', [...habitacion.querySelectorAll('.aparato.luz')].some((a) => a.classList.contains('on')));

    if (resaltar) {
      elemento.classList.remove('cambio');
      void elemento.offsetWidth;   // reinicia la animación
      elemento.classList.add('cambio');
    }
  }

  /* Valor al que pasa un sensor de texto al pulsarlo: alterna entre sus dos valores. */
  function otroValor(d) {
    const [bajo, alto] = d.conexion?.valores || ['ninguno', 'activo'];
    return d.valor === alto ? bajo : alto;
  }

  for (const contenedor of [$('plano'), $('sensores3d')]) {
    contenedor.addEventListener('input', (e) => {
      const deslizador = e.target.closest('[data-sensor]');
      if (deslizador) cambiarSensor(+deslizador.dataset.sensor, +deslizador.value);
    });

    contenedor.addEventListener('click', (e) => {
      const boton = e.target.closest('[data-alternar]');
      if (boton) {
        const d = dispositivos[+boton.dataset.alternar];
        cambiarSensor(d.simbolo.id, otroValor(d));
      }
    });
  }

  $('sim-ejecutar').addEventListener('click', ejecutarTodo);
  $('sim-paso').addEventListener('click', pasoManual);
  $('sim-reiniciar').addEventListener('click', reiniciar);
  $('sim-log').addEventListener('click', (e) => {
    const linea = e.target.closest('.log-linea')?.querySelector('.ir-linea');
    if (linea) irALinea(+linea.textContent.slice(1));
  });

  /*
   * Control manual, como un interruptor en la pared: cambia el dispositivo
   * sin pasar por el programa (el ESP32 tampoco se entera).
   */
  /* Igual que en la placa: velocidad 1..5 enciende a esa velocidad; 0 apaga
   * y guarda la velocidad anterior para el próximo 'encender'. */
  function cambiarVelocidad(d, nuevo, linea) {
    const v = Math.min(5, Math.max(0, Math.round(nuevo)));
    if (v === 0) {
      accion(d, 'apagar', linea);
      return;
    }
    d.velocidad = v;
    d.encendido = true;
    avisar(d, `encendido, velocidad ${v}`, linea);
  }

  function accionManual(id, nombreAccion, valorVelocidad = null) {
    const d = dispositivos[id];
    if (!d) return;
    if (nombreAccion === 'velocidad') {
      cambiarVelocidad(d, valorVelocidad, null);
      escribir('  ↳ cambio manual', 'sistema');
    } else {
      accion(d, nombreAccion, null);
      escribir('  ↳ cambio manual', 'sistema');
    }
    actualizarAparato(d, true);
  }

  return {
    cargar,
    cambiarSensor,
    accionManual,
    otroValor,
    describir,
    suscribir: (fn) => oyentes.push(fn),
    datos: () => ({ programa, simbolos, dispositivos, iniciado, corriendo })
  };
})();


/* ---------------- código generado (.ino o .py) ---------------- */

const PATRON_CPP = /(\/\/.*)|("(?:[^"\\]|\\.)*")|(#include|\b(?:void|bool|int|long|float|const|char|struct|return|if|else|true|false|template|typename|String|Servo)\b)|\b(\d+(?:\.\d+)?)\b|\b([A-Za-z_]\w*)(?=\()/g;
const PATRON_PY = /(#.*)|((?:f?"(?:[^"\\]|\\.)*"))|(\b(?:def|class|return|if|elif|else|while|for|in|not|and|or|is|True|False|None|import|from|try|except|continue|break|pass|self|super)\b)|\b(\d+(?:\.\d+)?)\b|\b([A-Za-z_]\w*)(?=\()/g;

function resaltarLinea(linea, patron) {
  let html = '';
  let ultimoIndice = 0;
  for (const m of linea.matchAll(patron)) {
    html += escapar(linea.slice(ultimoIndice, m.index));
    ultimoIndice = m.index + m[0].length;
    const clase = m[1] ? 'comentario' : m[2] ? 'cadena' : m[3] ? 'palabra' : m[4] ? 'numero' : 'funcion';
    html += `<span class="c-${clase}">${escapar(m[0])}</span>`;
  }
  return html + escapar(linea.slice(ultimoIndice));
}

function mostrarCodigo(codigo, extension) {
  if (!codigo) {
    $('ino').innerHTML = vacio('El código se genera cuando el programa pasa todas las fases.');
    return;
  }

  const python = extension === 'py';

  // Comentarios de varias líneas (barra-asterisco en C++, comillas triples en Python): se siguen línea por línea.
  let enComentario = false;
  const filas = codigo.replace(/\n$/, '').split('\n').map((linea, i) => {
    let html;
    const inicio = python ? linea.trimStart().startsWith('"""') : linea.trimStart().startsWith('/*');
    if (enComentario || inicio) {
      html = `<span class="c-comentario">${escapar(linea)}</span>`;
      enComentario = python
        ? (enComentario ? !linea.includes('"""') : (linea.match(/"""/g) || []).length === 1)
        : !linea.includes('*/');
    } else {
      html = resaltarLinea(linea, python ? PATRON_PY : PATRON_CPP);
    }
    return `<tr><td class="n">${i + 1}</td><td>${html}</td></tr>`;
  });

  $('ino').innerHTML = `<table>${filas.join('')}</table>`;
}

/* ---------------- Wokwi (simulador en línea) ---------------- */

function mostrarWokwi(wokwi) {
  $('wokwi').hidden = !wokwi;
  if (!wokwi) return;
  $('wokwi-abrir').href = wokwi.proyecto;
  $('wokwi-bibliotecas').hidden = !wokwi.bibliotecas;
  $('wokwi-nota-bibliotecas').hidden = !wokwi.bibliotecas;
}

document.querySelectorAll('[data-wokwi]').forEach((boton) => boton.addEventListener('click', async () => {
  const texto = boton.dataset.wokwi === 'codigo' ? ultimo?.codigo : ultimo?.wokwi?.[boton.dataset.wokwi];
  if (!texto) return aviso('Compile el programa sin errores primero', 'error');
  await navigator.clipboard.writeText(texto);
  aviso(`${boton.textContent.replace(/^\d\. Copiar /, '')} copiado`);
}));

$('copiar').addEventListener('click', async () => {
  if (!ultimo?.codigo) return aviso('Todavía no hay código generado', 'error');
  await navigator.clipboard.writeText(ultimo.codigo);
  aviso('Código copiado');
});

function descargarIno() {
  if (!ultimo?.codigo) return aviso('Compile el programa sin errores primero', 'error');
  const archivo = `${nombre}.${ultimo.extension}`;
  descargar(archivo, ultimo.codigo);
  aviso(`Descargado ${archivo}`);
}

$('descargar').addEventListener('click', descargarIno);
$('descargar-2').addEventListener('click', descargarIno);


/* ---------------- pines ---------------- */

function validarPines() {
  const texto = textoPines.value.trim();
  const marca = $('validez');
  if (!texto) { marca.className = 'validez'; marca.textContent = ''; return; }
  try {
    const valor = JSON.parse(texto);
    if (typeof valor !== 'object' || Array.isArray(valor) || valor === null) throw new Error();
    marca.className = 'validez ok';
    marca.textContent = '✓ JSON válido';
  } catch {
    marca.className = 'validez error';
    marca.textContent = '✕ JSON inválido';
  }
}

textoPines.addEventListener('input', () => {
  validarPines();
  guardarLocal();
  if ($('auto').checked) programarCompilacion();
});

/* Escribe la asignación actual, un dispositivo por línea, para editarla. */
$('pines-generar').addEventListener('click', () => {
  const conexiones = ultimo?.conexiones || [];
  if (!conexiones.length) return aviso('Compile un programa con dispositivos primero', 'error');

  const lineas = conexiones.map((c) => {
    let valor;
    const pin = +String(c.pin).replace(/\D/g, '');   // '34', 'GPIO17' o 'CH0'
    if (c.tipo !== 'sensor') valor = pin;
    else if (c.lectura === 'ninguna') valor = { lectura: 'ninguna' };
    else if (c.lectura === 'analogico') valor = { pin, lectura: 'analogico', rango: c.rango };
    else valor = { pin, lectura: 'digital', valores: c.valores };
    return `  ${JSON.stringify(c.clave)}: ${JSON.stringify(valor).replace(/,(?=")/g, ', ').replace(/":/g, '": ')}`;
  });

  textoPines.value = '{\n' + lineas.join(',\n') + '\n}\n';
  textoPines.dispatchEvent(new Event('input'));
  aviso('Pines generados: cámbielos y se recompila solo');
});

$('pines-vaciar').addEventListener('click', () => {
  textoPines.value = '';
  textoPines.dispatchEvent(new Event('input'));
});

$('destino').addEventListener('change', () => {
  placa = $('destino').value;
  localStorage.setItem('domus.placa', placa);
  textoPines.value = localStorage.getItem(clavePines()) ?? '';
  validarPines();
  aplicarPlaca();
  compilar();
});


/* ============================================================
 * PESTAÑAS
 * ============================================================
 */

function abrirPestana(nombrePestana) {
  /* Las pestañas ocultas (Símbolos, Intermedio, Pines) no se abren: se vuelve a Resumen. */
  if (document.querySelector(`.pestanas button[data-pestana="${nombrePestana}"]`)?.hidden) nombrePestana = 'resumen';
  document.querySelectorAll('.pestanas button').forEach((b) => b.classList.toggle('activa', b.dataset.pestana === nombrePestana));
  document.querySelectorAll('.pagina').forEach((p) => p.classList.toggle('activa', p.id === 'pagina-' + nombrePestana));
  localStorage.setItem('domus.pestana', nombrePestana);
}

document.querySelector('.pestanas').addEventListener('click', (e) => {
  const boton = e.target.closest('button[data-pestana]');
  if (boton) abrirPestana(boton.dataset.pestana);
});


/* ============================================================
 * REFERENCIA DEL LENGUAJE
 * ============================================================
 */

const REFERENCIA = [
  {
    titulo: 'Estructura',
    texto: 'Un programa tiene uno o más edificios. Cada edificio tiene pisos, cada piso espacios, y cada espacio sus dispositivos. El bloque controlar va dentro del edificio.',
    codigo: `edificio MiCasa {
    piso 1 {
        sala {
            luz principal;
        }
        cocina C1 {
            ventilador extractor;
        }
    }
    controlar {
        encender principal en sala;
    }
}`
  },
  {
    titulo: 'Dispositivos',
    texto: 'Se declaran dentro de un espacio. Un sensor puede tener valor inicial (número, texto o nombre).',
    codigo: `luz principal;
ventilador v1;
camara c1;
puerta entrada;
sensor temperatura = 22;
sensor movimiento = ninguno;`,
    tabla: [
      ['luz', 'encender, apagar, estado'],
      ['ventilador', 'encender, apagar, estado, velocidad (0 a 5)'],
      ['camara', 'activar, desactivar, estado'],
      ['puerta', 'abrir, cerrar, estado'],
      ['sensor', 'estado, asignar un valor (x = 5;)']
    ]
  },
  {
    titulo: 'Acciones',
    texto: 'Sobre un dispositivo, o sobre uno de un espacio con en. Los grupos (todo, luces, ventiladores, camaras, puertas, sensores) aceptan un espacio o un piso (en piso2). La ubicación siempre se indica con en: no se usan puntos.',
    codigo: `encender v1;
encender v1 en sala;
apagar todo en sala;
apagar luces en piso1;
estado luces;
velocidad v1 = 3;
temperatura = 30;`
  },
  {
    titulo: 'Decisiones: si / sino',
    texto: 'Se evalúa una sola vez, cuando la ejecución llega a esa línea. Operadores: > < >= <= == != · conectores y, o · paréntesis.',
    codigo: `si temperatura > 30 y (humedad < 40 o humedad > 70) {
    encender v1 en sala;
} sino si temperatura > 25 {
    velocidad v1 = 2;
} sino {
    apagar v1 en sala;
}`
  },
  {
    titulo: 'Eventos: cuando',
    texto: 'Reacciona cada vez que la condición pasa de falsa a verdadera (por ejemplo, al leer un sensor del ESP32). Úselo para automatizar.',
    codigo: `cuando movimiento == detectado {
    encender principal en sala;
    activar c1 en sala;
}`
  },
  {
    titulo: 'Comentarios',
    texto: 'De una línea con // o #, y de varias líneas entre /* y */.',
    codigo: `// comentario
# también comentario
/* varias
   líneas */`
  }
];

function construirReferencia() {
  $('contenido-referencia').innerHTML = REFERENCIA.map((s, i) => `
    <section class="seccion-ref">
      <h4>${s.titulo}</h4>
      <p>${escapar(s.texto)}</p>
      <div class="fragmento">
        <pre>${resaltarDomus(s.codigo)}</pre>
        <button class="chico" data-insertar="${i}">Insertar</button>
      </div>
      ${s.tabla ? `<table class="tabla-ref" style="margin-top:8px"><tbody>${
        s.tabla.map(([a, b]) => `<tr><td>${a}</td><td>${b}</td></tr>`).join('')}</tbody></table>` : ''}
    </section>`).join('') + `
    <section class="seccion-ref">
      <h4>Cómo se ejecuta en el ESP32</h4>
      <p>Al encender, se ejecuta el bloque <code>controlar</code> una vez, en orden. Después, el ESP32 lee los sensores
      cada 100 ms y dispara los <code>cuando</code> cuyas condiciones se vuelvan verdaderas. Cada acción se muestra en
      el monitor serie (115200 baudios).</p>
    </section>`;
}

function abrirReferencia() {
  if (!$('contenido-referencia').innerHTML) construirReferencia();
  $('dialogo-referencia').showModal();
}

$('referencia').addEventListener('click', abrirReferencia);
$('cerrar-referencia').addEventListener('click', () => $('dialogo-referencia').close());
$('dialogo-referencia').addEventListener('click', (e) => {
  if (e.target === e.currentTarget) e.currentTarget.close();   // clic fuera del cuadro
  const boton = e.target.closest('[data-insertar]');
  if (boton) {
    $('dialogo-referencia').close();
    insertarEnEditor(REFERENCIA[+boton.dataset.insertar].codigo + '\n');
    aviso('Fragmento insertado');
  }
});


/* ============================================================
 * EJEMPLOS (interfaz/ejemplos.json): correctos y con errores
 * ============================================================
 */

const COLOR_GRUPO = {
  'Correctos': 'ok', 'Errores léxicos': 'lexico', 'Errores sintácticos': 'sintactico',
  'Errores semánticos': 'semantico', 'Errores de la placa': 'placa'
};
let ejemplos = [];

async function abrirEjemplos() {
  if (!ejemplos.length) {
    try { ejemplos = await (await fetch('ejemplos.json?v=18')).json(); } catch { return aviso('No se pudieron cargar los ejemplos', 'error'); }
    const grupos = [...new Set(ejemplos.map((e) => e.grupo))];
    $('lista-ejemplos').innerHTML = `<p class="ayuda">Al abrir un ejemplo se reemplaza el programa del editor. Arriba del editor
      queda una nota con qué pasa y cómo se soluciona.</p>` + grupos.map((g) => `
      <section class="grupo-ejemplos">
        <h4><span class="marca-ejemplo ${COLOR_GRUPO[g] || ''}"></span>${escapar(g)}</h4>
        <div class="tarjetas-ejemplos">${ejemplos.map((e, i) => e.grupo !== g ? '' : `
          <button class="tarjeta-ejemplo" data-ejemplo="${i}">
            <b>${escapar(e.titulo)}</b>
            <span>${escapar(e.explicacion)}</span>
            ${e.placa ? `<small>Placa: ${escapar(placas[e.placa]?.corto || e.placa)}</small>` : ''}
          </button>`).join('')}
        </div>
      </section>`).join('');
  }
  $('dialogo-ejemplos').showModal();
}

function cargarEjemplo(e) {
  if (!puedeReemplazar()) return;
  $('dialogo-ejemplos').close();

  /* La placa y los pines del ejemplo (los demás ejemplos usan los pines automáticos). */
  if (e.placa && placas[e.placa] && e.placa !== placa) {
    placa = e.placa;
    localStorage.setItem('domus.placa', placa);
    aplicarPlaca();
  }
  textoPines.value = e.pines || '';
  localStorage.setItem(clavePines(), textoPines.value);
  validarPines();

  cargarCodigo(e.codigo, e.titulo.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, ''));

  $('nota-titulo').textContent = `${e.grupo}: ${e.titulo}`;
  $('nota-texto').textContent = e.explicacion;
  $('nota-solucion').textContent = e.solucion ? `Solución: ${e.solucion}` : '';
  $('nota-solucion').hidden = !e.solucion;
  $('nota-ejemplo').className = `nota-ejemplo ${COLOR_GRUPO[e.grupo] || ''}`;
  $('nota-ejemplo').hidden = false;
  aviso(`Ejemplo: ${e.titulo}`);
}

$('ejemplos').addEventListener('click', abrirEjemplos);
$('cerrar-ejemplos').addEventListener('click', () => $('dialogo-ejemplos').close());
$('dialogo-ejemplos').addEventListener('click', (ev) => {
  if (ev.target === ev.currentTarget) ev.currentTarget.close();
  const boton = ev.target.closest('[data-ejemplo]');
  if (boton) cargarEjemplo(ejemplos[+boton.dataset.ejemplo]);
});
$('cerrar-nota').addEventListener('click', () => { $('nota-ejemplo').hidden = true; });


/* ============================================================
 * MANUAL DE USUARIO
 * ============================================================
 */

function abrirManual() {
  if (!$('manual-indice').innerHTML) {
    $('manual-indice').innerHTML = [...document.querySelectorAll('#manual-texto section')].map((s) =>
      `<a href="#${s.id}" data-ir="${s.id}">${escapar(s.querySelector('h3').textContent)}</a>`).join('');
  }
  $('dialogo-manual').showModal();
}

$('manual').addEventListener('click', abrirManual);
$('cerrar-manual').addEventListener('click', () => $('dialogo-manual').close());
$('dialogo-manual').addEventListener('click', (ev) => {
  if (ev.target === ev.currentTarget) ev.currentTarget.close();
  const enlace = ev.target.closest('[data-ir]');
  if (enlace) {
    ev.preventDefault();
    document.getElementById(enlace.dataset.ir).scrollIntoView({ behavior: 'smooth', block: 'start' });
  }
});


/* ============================================================
 * ARCHIVOS
 * ============================================================
 */

$('nuevo').addEventListener('click', () => {
  if (puedeReemplazar()) {
    textoPines.value = '';
    localStorage.setItem(clavePines(), '');
    validarPines();
    cargarCodigo(PROGRAMA_NUEVO, 'programa');
    aviso('Programa nuevo');
  }
});

$('abrir').addEventListener('click', () => $('archivo').click());

async function abrirArchivo(archivo) {
  if (!archivo || !puedeReemplazar()) return;
  cargarCodigo(await archivo.text(), archivo.name);
  aviso(`Abierto ${archivo.name}`);
}

$('archivo').addEventListener('change', async () => {
  const archivo = $('archivo').files[0];
  $('archivo').value = '';
  await abrirArchivo(archivo);
});

$('guardar').addEventListener('click', () => {
  descargar(nombre + '.domus', editor.value);
  marcarModificado(false);
  aviso(`Guardado ${nombre}.domus`);
});

$('nombre').addEventListener('input', () => {
  $('nombre').style.width = `calc(${Math.max(4, $('nombre').value.length + 1)}ch + 14px)`;
});
$('nombre').addEventListener('change', () => {
  ponerNombre($('nombre').value);
  guardarLocal();
});
$('nombre').addEventListener('keydown', (e) => { if (e.key === 'Enter') editor.focus(); });

/* Arrastrar y soltar un archivo sobre el editor. */
const zonaEditor = document.querySelector('.editor');
['dragenter', 'dragover'].forEach((evento) => zonaEditor.addEventListener(evento, (e) => {
  e.preventDefault();
  zonaEditor.classList.add('arrastrando');
}));
['dragleave', 'drop'].forEach((evento) => zonaEditor.addEventListener(evento, (e) => {
  e.preventDefault();
  zonaEditor.classList.remove('arrastrando');
}));
zonaEditor.addEventListener('drop', (e) => abrirArchivo(e.dataTransfer.files[0]));

$('compilar').addEventListener('click', () => compilar(true));


/* ============================================================
 * INICIO
 * ============================================================
 */

async function iniciar() {
  await cargarPlacas();
  textoPines.value = localStorage.getItem(clavePines()) ?? '';
  aplicarPlaca();
  $('optimizar').checked = localStorage.getItem('domus.optimizar') !== '0';
  validarPines();

  const guardado = localStorage.getItem('domus.codigo');
  editor.value = guardado ?? PROGRAMA_NUEVO;
  ponerNombre(localStorage.getItem('domus.nombre') || 'programa');
  marcarModificado(!!localStorage.getItem('domus.modificado'));

  abrirPestana(localStorage.getItem('domus.pestana') || 'resumen');
  actualizarEditor();
  compilar();
}

iniciar();
