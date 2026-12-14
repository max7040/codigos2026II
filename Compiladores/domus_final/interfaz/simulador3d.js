/* ============================================================
 * SIMULADOR 3D DEL EDIFICIO Y MODELO DEL AMBIENTE
 *
 * Dibuja el edificio en 3D (con CSS 3D, sin bibliotecas):
 * cada piso es una planta, cada espacio un cuarto con paredes,
 * y cada dispositivo un objeto animado: las luces iluminan el
 * suelo, los ventiladores giran, las puertas se abren, las
 * cámaras muestran su campo de visión y los sensores su valor.
 *
 * No ejecuta el programa: escucha al Simulador de app.js (la
 * máquina virtual del código intermedio) y muestra su estado.
 * Los cambios manuales y los del ambiente vuelven a él.
 *
 * El AMBIENTE es un modelo físico sencillo que mueve los
 * sensores según su nombre:
 *
 *   temp…, calor, termo…        temperatura del cuarto: tiende a
 *                               la del exterior; la suben el sol,
 *                               las personas y las luces; la bajan
 *                               los ventiladores encendidos
 *   mov…, presen…, pir, ocup…   hay una persona en el cuarto
 *   lum…, ilum…, lux, claridad  luz del día (según la hora) más
 *                               las luces encendidas del cuarto
 *
 * Los demás sensores se cambian a mano.
 * ============================================================
 */

(() => {
  const CELDA_X = 260;      // ancho de un cuarto
  const CELDA_Y = 200;      // fondo de un cuarto
  const ALTO_PISO = 150;    // distancia entre plantas
  const MURO = 112;         // alto de las paredes
  const SEPARACION = 140;   // espacio extra con "separar pisos"
  const MARGEN_CUARTO = 8;

  const contenedor = $('vista3d');
  const panel = $('ambiente');

  const camara = { ax: 58, az: -30, zoom: 0.85, inicial: true };
  let separados = false;
  let pisoVisible = 'todos';
  let centro = { x: 0, y: 0, z: 0 };
  let pisosTotales = 1;

  /* Cuartos: {clave, edificio, piso, nombre, temperatura, persona} */
  let cuartos = [];
  let porClave = new Map();

  /* id del sensor -> {fenomeno, clave del cuarto} */
  let enlaces = {};

  /* id del sensor -> valores con los que lo compara el programa (umbrales) */
  let umbrales = {};

  const ambiente = { activo: false, exterior: 28, hora: 12, ritmo: 1, calor: false, avanzarHora: true };
  let temporizador = null;
  let historia = [];        // [{t, valores: {id: valor}}]
  const MAXIMO_HISTORIA = 240;

  const normalizar = (texto) => String(texto).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const claveDe = (s) => `${s.edificio}|${s.piso}|${s.espacio ?? s.nombre}`;
  const px = (n) => `${Math.round(n)}px`;


  /* ============================================================
   * CONSTRUCCIÓN DE LA ESCENA
   * ============================================================
   */

  function construir() {
    const { simbolos, dispositivos } = Simulador.datos();

    if (!simbolos?.length || !Simulador.datos().programa) {
      contenedor.innerHTML = vacio('El edificio en 3D aparece cuando el programa compila sin errores.');
      panel.innerHTML = '';
      detenerAmbiente();
      return;
    }

    /* Se conservan la temperatura y las personas de cada cuarto entre reinicios. */
    const previos = porClave;
    cuartos = [];
    porClave = new Map();

    const edificios = simbolos.filter((s) => s.categoria === 'edificio');
    let escena = '';
    let desplazamiento = 0;
    let anchoTotal = 0;
    let fondoMaximo = 0;
    pisosTotales = 1;

    for (const e of edificios) {
      const pisos = simbolos.filter((s) => s.categoria === 'piso' && s.edificio === e.nombre);
      const espaciosPorPiso = pisos.map((p) =>
        simbolos.filter((s) => s.categoria === 'espacio' && s.edificio === e.nombre && s.piso === p.nombre));
      const masCuartos = Math.max(1, ...espaciosPorPiso.map((l) => l.length));
      const columnas = Math.min(masCuartos, Math.max(1, Math.ceil(Math.sqrt(masCuartos * 1.6))));
      const filas = Math.ceil(masCuartos / columnas);
      const ancho = columnas * CELDA_X;
      const fondo = filas * CELDA_Y;
      pisosTotales = Math.max(pisosTotales, pisos.length);

      escena += `<div class="grupo3d" style="--x:${px(desplazamiento)}">`;
      escena += `<div class="p3 terreno" style="--x:${px(-60)};--y:${px(-60)};--z:-6px;width:${px(ancho + 120)};height:${px(fondo + 120)}"></div>`;

      pisos.forEach((p, i) => {
        escena += `<div class="grupo3d piso3d" data-piso="${i}" data-edificio="${escapar(e.nombre)}" style="--i:${i}">`;
        escena += `<div class="p3 losa" style="--x:${px(-10)};--y:${px(-10)};--z:-2px;width:${px(ancho + 20)};height:${px(fondo + 20)}"></div>`;
        escena += cartel(-10, fondo + 10, 6, `<span class="cartel-piso">Piso ${escapar(p.nombre)}</span>`);

        espaciosPorPiso[i].forEach((h, k) => {
          const x = (k % columnas) * CELDA_X;
          const y = Math.floor(k / columnas) * CELDA_Y;
          const clave = claveDe(h);
          const anterior = previos.get(clave);
          const cuarto = {
            clave,
            edificio: e.nombre,
            piso: p.nombre,
            nombre: h.nombre,
            temperatura: anterior?.temperatura ?? null,
            persona: anterior?.persona ?? false
          };
          cuartos.push(cuarto);
          porClave.set(clave, cuarto);

          const aparatos = Object.values(dispositivos).filter((d) => claveDe(d.simbolo) === clave);
          escena += htmlCuarto(cuarto, x, y, aparatos);
        });

        escena += '</div>';
      });

      escena += cartel(ancho / 2, -20, pisos.length * ALTO_PISO + 10, `<span class="cartel-edificio">${icono('casa')} ${escapar(e.nombre)}</span>`);
      escena += '</div>';

      anchoTotal = desplazamiento + ancho;
      fondoMaximo = Math.max(fondoMaximo, fondo);
      desplazamiento += ancho + 220;
    }

    centro = { x: anchoTotal / 2, y: fondoMaximo / 2, z: (pisosTotales * ALTO_PISO) / 2 };

    contenedor.innerHTML = `
      <div class="escena3d" id="escena3d" tabindex="0" aria-label="Edificio en 3D: arrastre para girar, rueda para acercar">
        <div class="camara3d" id="camara3d">${escena}</div>
        <div class="herramientas3d">
          <button class="chico" data-camara="izquierda" title="Girar a la izquierda">⟲</button>
          <button class="chico" data-camara="derecha" title="Girar a la derecha">⟳</button>
          <button class="chico" data-camara="arriba" title="Ver desde arriba">⊤</button>
          <button class="chico" data-camara="inicio" title="Vista inicial">⌂</button>
          <button class="chico ${separados ? 'activo' : ''}" data-camara="separar" title="Separa las plantas para ver dentro">Separar pisos</button>
          <select class="chico" id="pisos3d" aria-label="Pisos visibles">
            <option value="todos">Todos los pisos</option>
            ${Array.from({ length: pisosTotales }, (_, i) => `<option value="${i}">Hasta el piso ${i + 1}</option>`).join('')}
          </select>
        </div>
        <div class="reloj3d" id="reloj3d"></div>
        <div class="ayuda3d">Arrastre para girar · rueda para acercar · clic en un dispositivo para controlarlo · clic en el suelo de un cuarto para poner o quitar una persona</div>
        <div class="control3d" id="control3d" hidden></div>
      </div>`;

    $('pisos3d').value = pisoVisible === 'todos' || +pisoVisible < pisosTotales ? pisoVisible : 'todos';

    enlazarSensores();
    calcularUmbrales();
    iniciarTemperaturas();
    construirPanel();

    aplicarCamara();
    aplicarPisos();
    aplicarAmbienteVisual();
    Object.values(dispositivos).forEach((d) => actualizar(d));
    cuartos.forEach(actualizarCuarto);
    historia = [];
    dibujarGrafica();
  }

  /* Un cartel que siempre mira a la cámara. */
  function cartel(x, y, z, contenido, extra = '') {
    return `<div class="cartel3d" ${extra} style="--x:${px(x)};--y:${px(y)};--z:${px(z)}">${contenido}</div>`;
  }

  function htmlCuarto(cuarto, x, y, aparatos) {
    const ancho = CELDA_X - 2 * MARGEN_CUARTO;
    const fondo = CELDA_Y - 2 * MARGEN_CUARTO;
    const x0 = x + MARGEN_CUARTO;
    const y0 = y + MARGEN_CUARTO;
    const clave = escapar(cuarto.clave);

    let html = `<div class="cuarto3d" data-cuarto="${clave}">`;
    html += `<div class="p3 suelo3d" data-suelo="${clave}" style="--x:${px(x0)};--y:${px(y0)};--z:0px;width:${px(ancho)};height:${px(fondo)}"></div>`;

    /* Paredes: fondo, izquierda, derecha y frente (translúcidas). */
    html += `<div class="p3 pared" style="--x:${px(x0)};--y:${px(y0)};--z:0px;width:${px(ancho)};height:${px(MURO)};--r:rotateX(90deg)"></div>`;
    html += `<div class="p3 pared" style="--x:${px(x0)};--y:${px(y0)};--z:0px;width:${px(fondo)};height:${px(MURO)};--r:rotateZ(90deg) rotateX(90deg)"></div>`;
    html += `<div class="p3 pared" style="--x:${px(x0 + ancho)};--y:${px(y0)};--z:0px;width:${px(fondo)};height:${px(MURO)};--r:rotateZ(90deg) rotateX(90deg)"></div>`;
    html += `<div class="p3 pared frente" style="--x:${px(x0)};--y:${px(y0 + fondo)};--z:0px;width:${px(ancho)};height:${px(MURO * 0.35)};--r:rotateX(90deg)"></div>`;

    html += cartel(x0 + ancho / 2, y0 + 4, MURO + 6, `<span class="cartel-cuarto">${escapar(cuarto.nombre)}<b data-temp-cuarto="${clave}"></b></span>`);
    html += cartel(x0 + ancho / 2, y0 + fondo / 2 + 20, 0, '<span class="persona3d" aria-label="Persona">🧍</span>', `data-persona="${clave}" hidden`);

    /* Las puertas van en la pared del frente; los demás, repartidos en el cuarto. */
    const puertas = aparatos.filter((d) => d.simbolo.tipo === 'puerta');
    const otros = aparatos.filter((d) => d.simbolo.tipo !== 'puerta');

    puertas.forEach((d, k) => {
      const xp = x0 + 24 + k * 62;
      html += `<div class="p3 marco3d" style="--x:${px(xp)};--y:${px(y0 + fondo)};--z:0px;--r:rotateX(90deg)">
        <div class="hoja3d" data-id="${d.simbolo.id}" title="puerta ${escapar(d.simbolo.nombre)}"></div></div>`;
      html += cartel(xp + 22, y0 + fondo, 96, `<span class="etiqueta3d" data-etiqueta="${d.simbolo.id}"></span>`);
    });

    const columnas = otros.length > 4 ? 3 : 2;
    const filas = Math.max(1, Math.ceil(otros.length / columnas));

    otros.forEach((d, k) => {
      const xa = x0 + (ancho / columnas) * ((k % columnas) + 0.5);
      const ya = y0 + 18 + ((fondo - 30) / filas) * (Math.floor(k / columnas) + 0.5);
      html += htmlAparato(d, xa, ya, x0 + ancho / 2, y0 + fondo / 2);
    });

    return html + '</div>';
  }

  function htmlAparato(d, x, y, cx, cy) {
    const s = d.simbolo;
    const id = s.id;
    const titulo = `title="${escapar(s.tipo + ' ' + s.nombre)}"`;

    switch (s.tipo) {
      case 'luz':
        return `<div class="p3 charco" data-luz="${id}" style="--x:${px(x - 100)};--y:${px(y - 100)};--z:1px"></div>`
          + cartel(x, y, MURO - 4, `<span class="foco3d" data-id="${id}" ${titulo}></span>`)
          + cartel(x, y, MURO - 30, `<span class="etiqueta3d" data-etiqueta="${id}"></span>`);

      case 'ventilador':
        return `<div class="p3 brisa" data-brisa="${id}" style="--x:${px(x - 80)};--y:${px(y - 80)};--z:1px"></div>`
          + `<div class="p3 aspas3d" data-id="${id}" ${titulo} style="--x:${px(x - 40)};--y:${px(y - 40)};--z:${px(MURO - 14)}"><div class="giro3d"></div></div>`
          + cartel(x, y, MURO - 22, `<span class="etiqueta3d" data-etiqueta="${id}"></span>`);

      case 'camara': {
        /* El campo de visión apunta al centro del cuarto. */
        const angulo = Math.atan2(cy - y, cx - x) * 180 / Math.PI - 90;
        return `<div class="p3 cono3d" data-cono="${id}" style="--x:${px(x)};--y:${px(y)};--z:2px;--r:rotate(${angulo.toFixed(0)}deg)"></div>`
          + cartel(x, y, MURO - 12, `<span class="camara-3d" data-id="${id}" ${titulo}><i></i></span>`)
          + cartel(x, y, MURO - 34, `<span class="etiqueta3d" data-etiqueta="${id}"></span>`);
      }

      default:
        return `<div class="p3 base-sensor" style="--x:${px(x - 14)};--y:${px(y - 14)};--z:1px"></div>`
          + cartel(x, y, 2, `<span class="sensor-3d" data-id="${id}" ${titulo}><span data-etiqueta="${id}"></span></span>`);
    }
  }


  /* ============================================================
   * ESTADO DE LOS DISPOSITIVOS
   * ============================================================
   */

  function actualizar(d) {
    if (!contenedor.querySelector('.camara3d')) return;
    const s = d.simbolo;
    const id = s.id;
    const activo = s.tipo === 'camara' ? d.activa : s.tipo === 'puerta' ? d.abierta : d.encendido;

    contenedor.querySelectorAll(`[data-id="${id}"], [data-luz="${id}"], [data-brisa="${id}"], [data-cono="${id}"]`)
      .forEach((el) => {
        el.classList.toggle('on', !!activo);
        el.style.setProperty('--vuelta', d.velocidad > 0 ? (1.6 / d.velocidad).toFixed(2) + 's' : '0s');
        el.classList.toggle('quieto', s.tipo === 'ventilador' && d.velocidad === 0);
        el.style.setProperty('--fuerza', String((d.velocidad || 0) / 5));
      });

    const etiqueta = contenedor.querySelector(`[data-etiqueta="${id}"]`);
    if (etiqueta) {
      etiqueta.textContent = s.tipo === 'sensor'
        ? `${iconoSensor(id)} ${s.nombre}: ${d.valor}${unidad(id)}`
        : `${s.nombre}${s.tipo === 'ventilador' && d.encendido ? ' · ' + d.velocidad : ''}`;
      etiqueta.classList.toggle('on', !!activo);
    }

    /* Destello en el objeto que cambió. */
    const objeto = contenedor.querySelector(`[data-id="${id}"]`);
    if (objeto) {
      objeto.classList.remove('destello');
      void objeto.offsetWidth;
      objeto.classList.add('destello');
    }

    const cuarto = porClave.get(claveDe(s));
    if (cuarto) actualizarCuarto(cuarto);
    if (!$('control3d')?.hidden && +$('control3d').dataset.control === id) abrirControl(id);
  }

  function iconoSensor(id) {
    return { temperatura: '🌡', presencia: '👁', luminosidad: '☀' }[enlaces[id]?.fenomeno] ?? '📟';
  }

  function unidad(id) {
    return { temperatura: ' °C', luminosidad: ' %' }[enlaces[id]?.fenomeno] ?? '';
  }

  function actualizarCuarto(cuarto) {
    const clave = CSS.escape(cuarto.clave);
    const suelo = contenedor.querySelector(`[data-suelo="${clave}"]`);
    if (!suelo) return;

    const { dispositivos } = Simulador.datos();
    const encendidas = Object.values(dispositivos).some((d) =>
      d.simbolo.tipo === 'luz' && d.encendido && claveDe(d.simbolo) === cuarto.clave);
    suelo.classList.toggle('iluminado', encendidas);

    /* Mapa de calor: azul (frío) → rojo (calor). */
    if (ambiente.calor && cuarto.temperatura !== null) {
      const t = Math.min(1, Math.max(0, (cuarto.temperatura - 12) / 28));
      suelo.style.setProperty('--calor', `hsla(${Math.round(220 - 220 * t)}, 80%, 50%, .55)`);
    } else {
      suelo.style.removeProperty('--calor');
    }
    suelo.classList.toggle('con-calor', ambiente.calor);

    const persona = contenedor.querySelector(`[data-persona="${clave}"]`);
    if (persona) persona.hidden = !cuarto.persona;

    const temp = contenedor.querySelector(`[data-temp-cuarto="${clave}"]`);
    if (temp) temp.textContent = cuarto.temperatura === null ? '' : ` · ${cuarto.temperatura.toFixed(1)} °C`;
  }


  /* ============================================================
   * CÁMARA Y PISOS
   * ============================================================
   */

  function aplicarCamara() {
    const vista = $('camara3d');
    if (!vista) return;

    /* La primera vez, el zoom se ajusta al tamaño del edificio. */
    const escena = $('escena3d');
    if (camara.inicial && escena.clientWidth > 0) {   // con la pestaña oculta aún no tiene tamaño
      const tamano = Math.max(centro.x * 2.2, centro.y * 2.2, pisosTotales * ALTO_PISO * 1.6);
      camara.zoom = Math.min(1.6, Math.max(0.3, Math.min(escena.clientWidth * 0.7, escena.clientHeight * 0.9) / tamano));
      camara.inicial = false;
    }

    vista.style.setProperty('--ax', camara.ax + 'deg');
    vista.style.setProperty('--az', camara.az + 'deg');
    vista.style.setProperty('--sep', (separados ? SEPARACION : 0) + 'px');
    vista.style.transform = `scale(${camara.zoom}) rotateX(${camara.ax}deg) rotateZ(${camara.az}deg) `
      + `translate3d(${px(-centro.x)}, ${px(-centro.y)}, ${px(-centro.z - (separados ? SEPARACION * (pisosTotales - 1) / 2 : 0))})`;
  }

  function aplicarPisos() {
    contenedor.querySelectorAll('.piso3d').forEach((el) => {
      el.classList.toggle('oculto', pisoVisible !== 'todos' && +el.dataset.piso > +pisoVisible);
    });
  }

  function accionCamara(nombreAccion) {
    switch (nombreAccion) {
      case 'izquierda': camara.az -= 45; break;
      case 'derecha': camara.az += 45; break;
      case 'arriba': camara.ax = 5; camara.az = 0; break;
      case 'inicio': Object.assign(camara, { ax: 58, az: -30, inicial: true }); break;
      case 'separar':
        separados = !separados;
        contenedor.querySelector('[data-camara="separar"]')?.classList.toggle('activo', separados);
        break;
    }
    aplicarCamara();
  }

  /* Arrastrar para girar; un clic sin arrastrar actúa sobre lo que se tocó. */
  let arrastre = null;

  contenedor.addEventListener('pointerdown', (e) => {
    if (!e.target.closest('.escena3d') || e.target.closest('.herramientas3d, .control3d')) return;
    arrastre = { x: e.clientX, y: e.clientY, ax: camara.ax, az: camara.az, movido: false, objetivo: e.target };
    $('escena3d').setPointerCapture(e.pointerId);
  });

  contenedor.addEventListener('pointermove', (e) => {
    if (!arrastre) return;
    const dx = e.clientX - arrastre.x;
    const dy = e.clientY - arrastre.y;
    if (Math.abs(dx) + Math.abs(dy) > 4) arrastre.movido = true;
    if (!arrastre.movido) return;
    camara.az = arrastre.az + dx * 0.4;
    camara.ax = Math.min(88, Math.max(0, arrastre.ax + dy * 0.3));
    $('escena3d').classList.add('girando');
    aplicarCamara();
  });

  contenedor.addEventListener('pointerup', (e) => {
    if (!arrastre) return;
    const { movido, objetivo } = arrastre;
    arrastre = null;
    $('escena3d')?.classList.remove('girando');
    if (!movido) clicEscena(objetivo, e);
  });

  contenedor.addEventListener('wheel', (e) => {
    if (!e.target.closest('.escena3d') || e.target.closest('.control3d')) return;
    e.preventDefault();
    camara.zoom = Math.min(2.5, Math.max(0.2, camara.zoom * (e.deltaY < 0 ? 1.1 : 0.9)));
    aplicarCamara();
  }, { passive: false });

  contenedor.addEventListener('click', (e) => {
    const boton = e.target.closest('[data-camara]');
    if (boton) accionCamara(boton.dataset.camara);
  });

  contenedor.addEventListener('change', (e) => {
    if (e.target.id === 'pisos3d') {
      pisoVisible = e.target.value;
      aplicarPisos();
    }
  });

  function clicEscena(objetivo, e) {
    const aparato = objetivo.closest('[data-id]');
    if (aparato) {
      abrirControl(+aparato.dataset.id, e);
      return;
    }

    $('control3d').hidden = true;
    const suelo = objetivo.closest('[data-suelo], [data-persona]');
    if (suelo) alternarPersona(suelo.dataset.suelo ?? suelo.dataset.persona);
  }


  /* ============================================================
   * CONTROL MANUAL DE UN DISPOSITIVO
   * ============================================================
   */

  function abrirControl(id, evento = null) {
    const { dispositivos } = Simulador.datos();
    const d = dispositivos[id];
    const caja = $('control3d');
    if (!d || !caja) return;
    const s = d.simbolo;

    let controles = '';
    switch (s.tipo) {
      case 'luz':
        controles = `<button class="chico" data-manual="${d.encendido ? 'apagar' : 'encender'}">${d.encendido ? 'Apagar' : 'Encender'}</button>`;
        break;
      case 'ventilador':
        controles = `<button class="chico" data-manual="${d.encendido ? 'apagar' : 'encender'}">${d.encendido ? 'Apagar' : 'Encender'}</button>
          <label class="fila-control">Velocidad <input type="range" min="0" max="5" step="1" value="${d.velocidad}" data-velocidad> <b>${d.velocidad}</b></label>`;
        break;
      case 'camara':
        controles = `<button class="chico" data-manual="${d.activa ? 'desactivar' : 'activar'}">${d.activa ? 'Desactivar' : 'Activar'}</button>`;
        break;
      case 'puerta':
        controles = `<button class="chico" data-manual="${d.abierta ? 'cerrar' : 'abrir'}">${d.abierta ? 'Cerrar' : 'Abrir'}</button>`;
        break;
      default: {
        const enlace = enlaces[id];
        const nota = enlace && ambiente.activo
          ? `<p class="ayuda">Lo mueve el ambiente (${enlace.fenomeno}). Páuselo para fijarlo a mano.</p>` : '';
        if (s.valor === 'texto') {
          controles = `<button class="chico" data-sensor-texto>Cambiar a «${escapar(Simulador.otroValor(d))}»</button>${nota}`;
        } else {
          const [minimo, maximo] = d.conexion?.rango || [0, 100];
          controles = `<label class="fila-control"><input type="range" min="${Math.min(minimo, d.valor)}" max="${Math.max(maximo, d.valor)}"
            step="1" value="${d.valor}" data-sensor-numero> <b>${d.valor}</b></label>${nota}`;
        }
      }
    }

    caja.dataset.control = id;
    caja.innerHTML = `
      <div class="control3d-cabecera"><span style="color: var(--d-${s.tipo})">${icono(s.tipo)}</span>
        <b>${escapar(s.nombre)}</b><small>${s.tipo} · ${escapar(s.espacio)}</small>
        <button class="cerrar" data-cerrar aria-label="Cerrar">✕</button></div>
      <div class="control3d-estado">${escapar(s.tipo === 'sensor' ? String(d.valor) : Simulador.describir(d))}</div>
      <div class="control3d-botones">${controles}</div>
      ${s.tipo !== 'sensor' ? '<p class="ayuda">Cambio manual, como un interruptor: el programa no se entera.</p>' : ''}`;

    if (evento) {
      const marco = $('escena3d').getBoundingClientRect();
      caja.style.left = Math.min(marco.width - 250, Math.max(8, evento.clientX - marco.left + 12)) + 'px';
      caja.style.top = Math.min(marco.height - 170, Math.max(8, evento.clientY - marco.top - 20)) + 'px';
    }
    caja.hidden = false;
  }

  contenedor.addEventListener('click', (e) => {
    const caja = e.target.closest('.control3d');
    if (!caja) return;
    const id = +caja.dataset.control;
    const d = Simulador.datos().dispositivos[id];

    if (e.target.closest('[data-cerrar]')) caja.hidden = true;
    const manual = e.target.closest('[data-manual]');
    if (manual) Simulador.accionManual(id, manual.dataset.manual);
    if (e.target.closest('[data-sensor-texto]')) Simulador.cambiarSensor(id, Simulador.otroValor(d));
  });

  contenedor.addEventListener('input', (e) => {
    const caja = e.target.closest('.control3d');
    if (!caja) return;
    const id = +caja.dataset.control;
    if (e.target.matches('[data-velocidad]')) Simulador.accionManual(id, 'velocidad', +e.target.value);
    if (e.target.matches('[data-sensor-numero]')) Simulador.cambiarSensor(id, +e.target.value);
  });


  /* ============================================================
   * AMBIENTE: SENSORES ENLAZADOS A FENÓMENOS
   * ============================================================
   */

  function enlazarSensores() {
    enlaces = {};
    const { dispositivos } = Simulador.datos();

    for (const d of Object.values(dispositivos)) {
      const s = d.simbolo;
      if (s.tipo !== 'sensor') continue;
      const nombreSensor = normalizar(s.nombre);
      let fenomeno = null;

      if (/temp|calor|termo/.test(nombreSensor) && s.valor !== 'texto') fenomeno = 'temperatura';
      else if (/mov|presen|pir|ocup|persona/.test(nombreSensor)) fenomeno = 'presencia';
      else if (/lum|ilum|lux|clari|brillo/.test(nombreSensor) && s.valor !== 'texto') fenomeno = 'luminosidad';

      if (fenomeno) enlaces[s.id] = { fenomeno, clave: claveDe(s) };
    }
  }

  /* Con qué números compara el programa cada sensor (para dibujarlos en la gráfica). */
  function calcularUmbrales() {
    umbrales = {};
    const { programa } = Simulador.datos();

    for (const p of programa?.procedimientos ?? []) {
      const lectura = {};
      for (const i of p.instrucciones) {
        if (i.op === 'leer') lectura[i.r.valor] = i.a.valor;
        if (i.op !== 'comparar') continue;
        for (const [x, y] of [[i.a, i.b], [i.b, i.a]]) {
          if (x.clase === 'temporal' && lectura[x.valor] !== undefined && y.clase === 'numero') {
            (umbrales[lectura[x.valor]] ??= new Set()).add(+y.valor);
          }
        }
      }
    }
  }

  /* Temperatura inicial de cada cuarto: la de su sensor, o la del exterior. */
  function iniciarTemperaturas() {
    const { dispositivos } = Simulador.datos();
    for (const c of cuartos) {
      if (c.temperatura !== null) continue;
      const sensor = Object.values(dispositivos).find((d) =>
        enlaces[d.simbolo.id]?.fenomeno === 'temperatura' && enlaces[d.simbolo.id].clave === c.clave);
      c.temperatura = sensor && typeof sensor.valor === 'number' ? sensor.valor : ambiente.exterior;
    }
  }

  const sol = () => Math.max(0, Math.sin(Math.PI * (ambiente.hora - 6) / 12));

  /* Un paso del modelo (cada 250 ms). */
  function pasoAmbiente() {
    const { dispositivos } = Simulador.datos();
    const lista = Object.values(dispositivos);
    const dt = ambiente.ritmo;

    if (ambiente.avanzarHora) ambiente.hora = (ambiente.hora + dt / 60) % 24;   // 1 minuto simulado por paso (un día en 6 minutos)
    const exterior = ambiente.exterior + 4 * sol() - 2;

    for (const c of cuartos) {
      const aqui = lista.filter((d) => claveDe(d.simbolo) === c.clave);
      const luces = aqui.filter((d) => d.simbolo.tipo === 'luz' && d.encendido).length;
      const enfriamiento = aqui
        .filter((d) => d.simbolo.tipo === 'ventilador' && d.encendido)
        .reduce((suma, d) => suma + d.velocidad * 1.8, 0);
      const puertaAbierta = aqui.some((d) => d.simbolo.tipo === 'puerta' && d.abierta);

      /* La temperatura tiende a un equilibrio; la puerta abierta la acerca más rápido al exterior. */
      const objetivo = exterior + 3 * sol() + (c.persona ? 1.5 : 0) + luces * 0.8 - enfriamiento;
      const rapidez = Math.min(1, (0.035 + (puertaAbierta ? 0.03 : 0)) * dt);
      c.temperatura += (objetivo - c.temperatura) * rapidez;
    }

    /* Los sensores enlazados leen el ambiente (como leer() en el ESP32). */
    for (const [id, enlace] of Object.entries(enlaces)) {
      const d = dispositivos[id];
      const c = porClave.get(enlace.clave);
      if (!d || !c) continue;
      let nuevo;

      if (enlace.fenomeno === 'temperatura') {
        nuevo = Math.round(c.temperatura);
      } else if (enlace.fenomeno === 'luminosidad') {
        const luces = lista.filter((x) => x.simbolo.tipo === 'luz' && x.encendido && claveDe(x.simbolo) === c.clave).length;
        nuevo = Math.min(100, Math.round(sol() * 70 + luces * 35));
      } else {
        const [bajo, alto] = d.conexion?.valores || ['ninguno', 'detectado'];
        nuevo = d.simbolo.valor === 'texto' ? (c.persona ? alto : bajo) : (c.persona ? 1 : 0);
      }

      if (typeof d.valor === 'number' && d.conexion?.rango) {
        const [minimo, maximo] = d.conexion.rango;
        if (typeof nuevo === 'number') nuevo = Math.min(maximo, Math.max(minimo, nuevo));
      }
      if (nuevo !== d.valor) Simulador.cambiarSensor(+id, nuevo);
    }

    registrarHistoria();
    aplicarAmbienteVisual();
    cuartos.forEach(actualizarCuarto);
    actualizarPanel();
  }

  function alternarPersona(clave) {
    const c = porClave.get(clave);
    if (!c) return;
    c.persona = !c.persona;
    actualizarCuarto(c);
    actualizarPanel();

    /* La presencia se nota enseguida aunque el ambiente esté en pausa. */
    const { dispositivos } = Simulador.datos();
    for (const [id, enlace] of Object.entries(enlaces)) {
      if (enlace.fenomeno !== 'presencia' || enlace.clave !== clave) continue;
      const d = dispositivos[id];
      const [bajo, alto] = d.conexion?.valores || ['ninguno', 'detectado'];
      Simulador.cambiarSensor(+id, d.simbolo.valor === 'texto' ? (c.persona ? alto : bajo) : (c.persona ? 1 : 0));
    }
  }

  function iniciarAmbiente() {
    ambiente.activo = true;
    clearInterval(temporizador);
    temporizador = setInterval(pasoAmbiente, 250);
    actualizarPanel();
  }

  function detenerAmbiente() {
    ambiente.activo = false;
    clearInterval(temporizador);
    actualizarPanel();
  }

  /* Cielo, luz del día y reloj. */
  function aplicarAmbienteVisual() {
    const escena = $('escena3d');
    if (!escena) return;
    const dia = sol();
    escena.style.setProperty('--dia', dia.toFixed(2));
    const mezcla = (a, b) => a.map((v, i) => Math.round(v + (b[i] - v) * dia));
    const arriba = mezcla([4, 7, 16], [58, 110, 165]);
    const abajo = mezcla([10, 14, 24], [150, 190, 220]);
    escena.style.background = `linear-gradient(rgb(${arriba}), rgb(${abajo}))`;

    const horas = Math.floor(ambiente.hora);
    const minutos = Math.floor((ambiente.hora - horas) * 60);
    $('reloj3d').innerHTML = `<span>${dia > 0.05 ? '☀' : '☾'} ${String(horas).padStart(2, '0')}:${String(minutos).padStart(2, '0')}</span>
      <span>🌡 exterior ${(ambiente.exterior + 4 * dia - 2).toFixed(1)} °C</span>`;
  }


  /* ============================================================
   * PANEL DEL AMBIENTE Y GRÁFICA
   * ============================================================
   */

  function construirPanel() {
    const nombresFenomeno = { temperatura: 'temperatura del cuarto', presencia: 'persona en el cuarto', luminosidad: 'luz del día + lámparas' };
    const { dispositivos } = Simulador.datos();
    const listaEnlaces = Object.entries(enlaces).map(([id, e]) => {
      const s = dispositivos[id].simbolo;
      return `<li><b>${escapar(s.nombre)}</b> (${escapar(s.espacio)}) ← ${nombresFenomeno[e.fenomeno]}</li>`;
    }).join('');

    panel.innerHTML = `
      <div class="ambiente-cabecera">
        <h4>Ambiente</h4>
        <button class="chico sim-boton" id="ambiente-activar"></button>
        <label class="fila-control">Temperatura exterior <input type="range" id="ambiente-exterior" min="0" max="45" step="1" value="${ambiente.exterior}"> <b id="ambiente-exterior-valor"></b></label>
        <label class="fila-control">Hora <input type="range" id="ambiente-hora" min="0" max="23.9" step="0.1" value="${ambiente.hora}"> <b id="ambiente-hora-valor"></b></label>
        <label class="fila-control">Tiempo <select class="chico" id="ambiente-ritmo">
          <option value="1">×1</option><option value="3">×3</option><option value="8">×8</option></select></label>
        <label class="fila-control"><input type="checkbox" id="ambiente-avanzar" ${ambiente.avanzarHora ? 'checked' : ''}> avanzar la hora</label>
        <label class="fila-control"><input type="checkbox" id="ambiente-calor" ${ambiente.calor ? 'checked' : ''}> mapa de calor</label>
      </div>
      <div class="ambiente-cuerpo">
        <div>
          <div class="cuartos-lista" id="cuartos-lista"></div>
          ${listaEnlaces
            ? `<p class="ayuda">Sensores que mueve el ambiente:</p><ul class="enlaces-lista">${listaEnlaces}</ul>`
            : '<p class="ayuda">Ningún sensor se llama como un fenómeno (temp…, mov…, presencia, lum…): se cambian a mano.</p>'}
        </div>
        <div class="grafica-caja">
          <canvas id="grafica" height="170"></canvas>
          <div class="grafica-leyenda" id="grafica-leyenda"></div>
        </div>
      </div>`;

    $('ambiente-ritmo').value = String(ambiente.ritmo);
    actualizarPanel();
  }

  function actualizarPanel() {
    if (!$('ambiente-activar')) return;
    $('ambiente-activar').textContent = ambiente.activo ? '⏸ Pausar ambiente' : '▶ Iniciar ambiente';
    $('ambiente-exterior-valor').textContent = ambiente.exterior + ' °C';
    const horas = Math.floor(ambiente.hora);
    $('ambiente-hora-valor').textContent = `${String(horas).padStart(2, '0')}:${String(Math.floor((ambiente.hora - horas) * 60)).padStart(2, '0')}`;
    if (document.activeElement !== $('ambiente-hora')) $('ambiente-hora').value = ambiente.hora.toFixed(1);

    $('cuartos-lista').innerHTML = cuartos.map((c) => `
      <div class="cuarto-fila">
        <span>${escapar(c.nombre)} <small>piso ${escapar(c.piso)}</small></span>
        <b>${c.temperatura === null ? '—' : c.temperatura.toFixed(1) + ' °C'}</b>
        <button class="chico ${c.persona ? 'activo' : ''}" data-persona-boton="${escapar(c.clave)}"
          title="Poner o quitar una persona">${c.persona ? '🧍 hay alguien' : '＋ persona'}</button>
      </div>`).join('');
  }

  panel.addEventListener('click', (e) => {
    if (e.target.id === 'ambiente-activar') ambiente.activo ? detenerAmbiente() : iniciarAmbiente();
    const persona = e.target.closest('[data-persona-boton]');
    if (persona) alternarPersona(persona.dataset.personaBoton);
  });

  panel.addEventListener('input', (e) => {
    if (e.target.id === 'ambiente-exterior') ambiente.exterior = +e.target.value;
    if (e.target.id === 'ambiente-hora') ambiente.hora = +e.target.value;
    if (e.target.id === 'ambiente-ritmo') ambiente.ritmo = +e.target.value;
    if (e.target.id === 'ambiente-avanzar') ambiente.avanzarHora = e.target.checked;
    if (e.target.id === 'ambiente-calor') {
      ambiente.calor = e.target.checked;
      cuartos.forEach(actualizarCuarto);
    }
    aplicarAmbienteVisual();
    actualizarPanel();
  });

  const COLORES = ['#38bdf8', '#f97316', '#a78bfa', '#34d399', '#f472b6', '#fbbf24', '#60a5fa', '#fb7185'];

  /* Sensores numéricos que se grafican. */
  function sensoresGraficados() {
    const { dispositivos } = Simulador.datos();
    return Object.values(dispositivos)
      .filter((d) => d.simbolo.tipo === 'sensor' && typeof d.valor === 'number')
      .slice(0, COLORES.length);
  }

  function registrarHistoria() {
    const valores = {};
    sensoresGraficados().forEach((d) => { valores[d.simbolo.id] = d.valor; });
    historia.push({ valores, exterior: ambiente.exterior + 4 * sol() - 2 });
    if (historia.length > MAXIMO_HISTORIA) historia.shift();
    dibujarGrafica();
  }

  function dibujarGrafica() {
    const lienzo = $('grafica');
    if (!lienzo) return;
    const sensores = sensoresGraficados();
    const ancho = lienzo.clientWidth || 400;
    const alto = 170;
    const escala = window.devicePixelRatio || 1;
    lienzo.width = ancho * escala;
    lienzo.height = alto * escala;
    const g = lienzo.getContext('2d');
    g.scale(escala, escala);
    g.clearRect(0, 0, ancho, alto);

    const leyenda = sensores.map((d, i) =>
      `<span><i style="background:${COLORES[i]}"></i>${escapar(d.simbolo.nombre)} (${escapar(d.simbolo.espacio)})</span>`).join('')
      + '<span><i class="punteada"></i>exterior</span><span><i class="umbral"></i>umbral del programa</span>';
    $('grafica-leyenda').innerHTML = sensores.length ? leyenda : '';

    if (!sensores.length) {
      g.fillStyle = '#5b6b80';
      g.font = '12px Segoe UI, sans-serif';
      g.fillText('No hay sensores numéricos para graficar.', 12, 24);
      return;
    }
    if (historia.length < 2) {
      g.fillStyle = '#5b6b80';
      g.font = '12px Segoe UI, sans-serif';
      g.fillText('Inicie el ambiente para ver cómo cambian los sensores con el tiempo.', 12, 24);
      return;
    }

    /* Rango vertical: valores, exterior y umbrales. */
    const todos = historia.flatMap((h) => [...Object.values(h.valores), h.exterior]);
    sensores.forEach((d) => (umbrales[d.simbolo.id] ?? []).forEach((u) => todos.push(u)));
    let minimo = Math.min(...todos);
    let maximo = Math.max(...todos);
    if (maximo - minimo < 10) { const medio = (maximo + minimo) / 2; minimo = medio - 5; maximo = medio + 5; }
    const izquierda = 34;
    const y = (v) => 8 + (alto - 22) * (1 - (v - minimo) / (maximo - minimo));
    const x = (i) => izquierda + (ancho - izquierda - 8) * (i / (MAXIMO_HISTORIA - 1));

    g.font = '11px Segoe UI, sans-serif';
    g.strokeStyle = 'rgba(255,255,255,.07)';
    g.fillStyle = '#5b6b80';
    for (let k = 0; k <= 4; k++) {
      const v = minimo + (maximo - minimo) * k / 4;
      g.beginPath(); g.moveTo(izquierda, y(v)); g.lineTo(ancho - 8, y(v)); g.stroke();
      g.fillText(v.toFixed(0), 4, y(v) + 4);
    }

    /* Umbrales: las constantes con que el programa compara cada sensor. */
    sensores.forEach((d, i) => {
      for (const u of umbrales[d.simbolo.id] ?? []) {
        g.strokeStyle = COLORES[i];
        g.globalAlpha = 0.45;
        g.setLineDash([2, 4]);
        g.beginPath(); g.moveTo(izquierda, y(u)); g.lineTo(ancho - 8, y(u)); g.stroke();
        g.globalAlpha = 1;
        g.fillStyle = COLORES[i];
        g.fillText(`${u}`, ancho - 30, y(u) - 3);
      }
    });
    g.setLineDash([]);

    const linea = (valor, color, punteada = false) => {
      g.strokeStyle = color;
      g.lineWidth = punteada ? 1 : 2;
      g.setLineDash(punteada ? [5, 4] : []);
      g.beginPath();
      historia.forEach((h, i) => {
        const v = valor(h);
        if (v === undefined) return;
        const xi = x(i + MAXIMO_HISTORIA - historia.length);
        i === 0 ? g.moveTo(xi, y(v)) : g.lineTo(xi, y(v));
      });
      g.stroke();
      g.setLineDash([]);
      g.lineWidth = 1;
    };

    linea((h) => h.exterior, '#8a9ab0', true);
    sensores.forEach((d, i) => linea((h) => h.valores[d.simbolo.id], COLORES[i]));
  }

  window.addEventListener('resize', () => { dibujarGrafica(); });


  /* ============================================================
   * VISTA: 3D O PLANO
   * ============================================================
   */

  function elegirVista(vista) {
    document.querySelectorAll('[data-vista]').forEach((b) => b.classList.toggle('activo', b.dataset.vista === vista));
    $('vista3d').hidden = vista !== '3d';
    $('plano').hidden = vista !== 'plano';
    $('sensores3d').hidden = vista !== '3d';
    localStorage.setItem('domus.vista', vista);
    if (vista === '3d' && camara.inicial) aplicarCamara();
    dibujarGrafica();
  }

  document.querySelector('.segmentado').addEventListener('click', (e) => {
    const boton = e.target.closest('[data-vista]');
    if (boton) elegirVista(boton.dataset.vista);
  });

  /* Al abrir la pestaña, la escena ya tiene tamaño: se ajusta el zoom y la gráfica. */
  document.querySelector('.pestanas').addEventListener('click', (e) => {
    if (e.target.closest('[data-pestana="simulacion"]')) {
      requestAnimationFrame(() => {
        if (camara.inicial) aplicarCamara();
        dibujarGrafica();
      });
    }
  });

  elegirVista(localStorage.getItem('domus.vista') || '3d');


  /* ============================================================
   * CONEXIÓN CON EL SIMULADOR
   * ============================================================
   */

  Simulador.suscribir((tipo, d) => {
    if (tipo === 'cambio') actualizar(d);
    else construir();
  });

  /* Si el simulador ya tenía un programa cargado, se dibuja ahora. */
  if (Simulador.datos().programa) construir();
  else contenedor.innerHTML = vacio('El edificio en 3D aparece cuando el programa compila sin errores.');
})();
