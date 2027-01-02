// Plantilla Base · comportamiento mínimo, sin dependencias
document.addEventListener('DOMContentLoaded', () => {
  // Menú lateral en móvil
  document.querySelectorAll('[data-sidebar-toggle]').forEach(b =>
    b.addEventListener('click', () => document.body.classList.toggle('sidebar-open')));
  document.querySelectorAll('[data-sidebar-close]').forEach(b =>
    b.addEventListener('click', () => document.body.classList.remove('sidebar-open')));

  // Confirmación antes de borrar
  document.querySelectorAll('form[data-confirm]').forEach(f =>
    f.addEventListener('submit', ev => { if (!confirm(f.dataset.confirm)) ev.preventDefault(); }));

  // Desplegable "Ver datos de": envía al cambiar
  document.querySelectorAll('[data-autosubmit]').forEach(s =>
    s.addEventListener('change', () => s.form.submit()));

  // Avisos: cerrar a mano y ocultar los de éxito a los 5 s
  document.querySelectorAll('[data-dismissable]').forEach(a => {
    a.querySelector('.alert-close')?.addEventListener('click', () => a.remove());
    if (a.classList.contains('alert-success')) {
      setTimeout(() => { a.style.opacity = '0'; setTimeout(() => a.remove(), 300); }, 5000);
    }
  });
});

/* =========================================================================
   Control horario: relojes, buscador de clientes/proyectos y autoguardado
   ========================================================================= */
(() => {
  const pad = n => String(n).padStart(2, '0');
  const hms = s => `${pad(Math.floor(s / 3600))}:${pad(Math.floor(s % 3600 / 60))}:${pad(s % 60)}`;
  const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const norm = s => String(s ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
  const debounce = (fn, ms) => { let t; return (...a) => { clearTimeout(t); t = setTimeout(() => fn(...a), ms); }; };
  const parseNum = v => { v = String(v).replace(/\s|€/g, ''); if (v.includes(',')) v = v.replace(/\./g, '').replace(',', '.'); const n = parseFloat(v); return isNaN(n) ? null : n; };
  const euros = n => n.toLocaleString('es-ES', { style: 'currency', currency: 'EUR' });

  /** Resalta en negrita la parte que coincide con lo escrito (sin tildes). */
  function highlight(text, q) {
    if (!q) return esc(text);
    const i = norm(text).indexOf(norm(q));
    if (i < 0) return esc(text);
    return esc(text.slice(0, i)) + '<mark>' + esc(text.slice(i, i + q.length)) + '</mark>' + esc(text.slice(i + q.length));
  }

  // ---------------------------------------------------------------- Relojes
  // El servidor da los segundos transcurridos; aquí solo se suma el tiempo
  // desde que cargó la página (no depende de que el reloj del PC esté en hora).
  function startClocks() {
    const clocks = [...document.querySelectorAll('[data-clock][data-running]')];
    if (!clocks.length) return;
    const t0 = performance.now();
    const baseTitle = document.title;
    const tick = () => {
      const extra = Math.floor((performance.now() - t0) / 1000);
      clocks.forEach(c => {
        const s = (+c.dataset.seconds || 0) + extra;
        c.textContent = hms(s);
        if (c.hasAttribute('data-title')) {
          document.title = '⏱ ' + hms(s) + ' · ' + baseTitle;
          updateImporte(s);
        }
      });
    };
    tick();
    setInterval(tick, 1000);
  }

  // Lo facturable va al bono o a la tarifa plana del cliente, si se ha detectado alguno
  const tipoReal = sel => sel?.value === 'facturable' ? (sel.dataset.destino || 'facturable') : sel?.value;

  function updateImporte(seconds) {
    const box = document.querySelector('[data-importe]');
    const input = document.getElementById('coste_hora');
    if (!box || !input) return;
    const coste = parseNum(input.value);
    const tipo = tipoReal(document.querySelector('[data-tipo]'));
    box.hidden = coste === null || (tipo && tipo !== 'facturable');
    if (box.hidden) return;
    // Misma regla que el servidor: mínimo, bloques y minutos de cortesía
    const [bloque, minimo, cortesia] = (box.dataset.tarifa || '30,30,5').split(',').map(Number);
    const fact = seconds <= 0 ? 0 : Math.max(minimo * 60, Math.ceil(Math.max(0, seconds - cortesia * 60) / (bloque * 60)) * bloque * 60);
    const h = (fact / 3600).toLocaleString('es-ES', { maximumFractionDigits: 2 });
    box.querySelector('[data-importe-valor]').textContent = `${h} h · ${euros(fact / 3600 * coste)}`;
  }

  // --------------------------------------------------------------- Combobox
  class Combo {
    constructor(root) {
      this.root = root;
      this.type = root.dataset.combo;
      this.endpoint = root.dataset.endpoint;
      this.input = root.querySelector('input[type=text], input:not([type])');
      this.hidden = root.querySelector('input[type=hidden]');
      this.list = root.querySelector('.combo-list');
      this.items = [];        // proyectos: lista local del cliente elegido
      this.shown = [];
      this.active = -1;
      this.selectedText = this.input.value;
      this.fm = 'fm' in root.dataset;       // busca también en FileMaker
      this.personal = false;                // busca solo en los clientes personales
      this.libre = false;                   // se ha elegido dar de alta un cliente que aún no está allí
      this.guardando = null;

      this.input.addEventListener('input', () => {
        if (this.input.value !== this.selectedText) { this.hidden.value = ''; this.libre = false; }
        this.input.setCustomValidity('');
        this.search();
      });
      this.input.addEventListener('focus', () => this.search());
      this.input.addEventListener('keydown', e => this.onKey(e));
      this.input.addEventListener('blur', () => setTimeout(() => this.close(), 150));
      this.list.addEventListener('mousedown', e => {
        const li = e.target.closest('li[data-i]');
        if (li) { e.preventDefault(); this.choose(+li.dataset.i); }
      });
      this.buscar = this.search.bind(this);
      this.search = debounce(this.buscar, this.type === 'clientes' ? 150 : 0);
      if (this.fm) this.input.form.addEventListener('submit', e => this.alEnviar(e), true);
    }

    // Un nombre escrito sin elegirlo de la lista quedaría sin vincular con FileMaker
    async alEnviar(e) {
      const q = this.input.value.trim();
      if (!this.fm || !q || this.hidden.value || this.libre) return;
      e.preventDefault();
      e.stopImmediatePropagation();
      const form = this.input.form, boton = e.submitter;
      if (!this.guardando) {
        this.input.focus();
        await this.buscar();
        const i = this.shown.findIndex(x => !x.nuevo && norm(x.nombre) === norm(q));
        if (i >= 0) this.choose(i);
      }
      await this.guardando;
      if (this.hidden.value) return form.requestSubmit(boton);
      if (!this.input.validationMessage) {
        this.input.setCustomValidity('Elige el cliente en la lista.');
        this.input.reportValidity();
      }
    }

    async search() {
      const q = this.input.value.trim();
      const personal = this.personal;
      let items = [];
      let title = '';
      if (this.type === 'clientes') {
        try {
          const r = await fetch(`${this.endpoint}${this.personal ? '&personal=1' : ''}&q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
          const data = await r.json();
          items = data.items;
          if (data.recientes && items.length) title = 'Usados recientemente';
        } catch { items = []; }
        if (q !== this.input.value.trim() || personal !== this.personal) return;          // llegó tarde: ya se escribió otra cosa
        if (this.fm && q.length > 1) {
          // Lo de la app sale al momento; FileMaker tarda algo más
          this.shown = items.map(i => ({ ...i, label: i.nombre }));
          this.render(q, '', 'Buscando en FileMaker…');
          let fm = { items: [], error: true };
          try {
            fm = await (await fetch(`api.php?accion=clientes_fm&q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } })).json();
          } catch { /* sin conexión: quedan los de la app */ }
          if (q !== this.input.value.trim() || this.hidden.value || personal !== this.personal) return;
          const ya = new Set(items.map(i => +i.id));
          const sueltos = new Set(fm.items.map(i => i.suelto_id).filter(Boolean));
          const marcado = this.shown[this.active];
          items = items.filter(i => !sueltos.has(+i.id)).concat(fm.items.filter(i => !i.id || !ya.has(+i.id)));
          this.completar(q, items);
          this.render(q, '', fm.error ? 'FileMaker no responde: solo salen los clientes ya guardados aquí' : '',
            marcado ? this.shown.findIndex(i => i.id && i.id === marcado.id) : -1);
          return;
        }
      } else {
        items = this.items.filter(p => !q || norm(p.nombre).includes(norm(q)));
        if (!q && items.length) title = 'Proyectos del cliente';
      }
      this.completar(q, items);
      this.render(q, title);
    }

    completar(q, items) {
      const exact = items.some(i => norm(i.nombre) === norm(q));
      this.shown = items.map(i => ({ ...i, label: i.nombre }));
      if (q && !exact) this.shown.push({ nuevo: true, label: q });
    }

    render(q, title, nota = '', activo = -1) {
      if ((!this.shown.length && !nota) || document.activeElement !== this.input) return this.close();
      this.active = activo >= 0 ? activo : this.shown.length && !this.shown[0].nuevo ? 0 : -1;
      this.list.innerHTML = (title ? `<li class="combo-title">${esc(title)}</li>` : '') + this.shown.map((it, i) => {
        if (it.nuevo) return `<li data-i="${i}" class="combo-new" role="option">${this.fm ? `+ Cliente nuevo «${esc(it.label)}» <small>aún no está en FileMaker</small>` : `+ Crear ${this.type === 'clientes' ? 'cliente' : 'proyecto'} «${esc(it.label)}»`}</li>`;
        const extra = this.type === 'clientes'
          ? (it.fm ? `<small>FileMaker n.º ${esc(it.fm)}</small>` : it.suelto ? '<small>falta en FileMaker</small>' : it.nif ? `<small>${esc(it.nif)}</small>` : '')
          : `<small>${it.segundos > 0 ? esc(it.total) : 'sin horas'}${it.coste ? ' · ' + esc(it.coste) + ' €/h' : ''}</small>`;
        return `<li data-i="${i}" role="option"><span>${highlight(it.label, q)}</span>${extra}</li>`;
      }).join('') + (nota ? `<li class="combo-nota" role="status">${esc(nota)}</li>` : '');
      this.list.hidden = false;
      this.input.setAttribute('aria-expanded', 'true');
      this.paint();
    }

    paint() {
      this.list.querySelectorAll('li[data-i]').forEach(li => li.classList.toggle('active', +li.dataset.i === this.active));
      this.list.querySelector('li.active')?.scrollIntoView({ block: 'nearest' });
    }

    onKey(e) {
      const open = !this.list.hidden;
      if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
        e.preventDefault();
        if (!open) return this.search();
        const n = this.shown.length;
        if (!n) return;
        this.active = (this.active + (e.key === 'ArrowDown' ? 1 : -1) + n) % n;
        this.paint();
      } else if (e.key === 'Enter' && open) {
        e.preventDefault();
        // Con FileMaker, Intro no da de alta un nombre suelto: hay que elegirlo con las flechas o el ratón
        if (this.active >= 0 || !this.fm) this.choose(this.active >= 0 ? this.active : this.shown.length - 1);
      } else if (e.key === 'Escape' && open) {
        e.preventDefault();
        this.close();
      }
    }

    choose(i) {
      const it = this.shown[i];
      if (!it) return;
      this.input.value = it.label;
      this.selectedText = it.label;
      this.libre = !!it.nuevo;
      this.input.setCustomValidity('');
      this.hidden.value = it.nuevo || it.fm ? '' : it.id;
      this.close();
      if (it.fm) { this.root.dispatchEvent(new CustomEvent('combo:guardando')); this.guardando = this.guardarFm(it).finally(() => { this.guardando = null; }); return; }
      this.root.dispatchEvent(new CustomEvent('combo:change', { bubbles: true, detail: it }));
    }

    // Cliente de FileMaker que aún no está en la app: se guarda con su número
    async guardarFm(it) {
      let error = 'No se ha podido guardar. Vuelve a elegirlo.';
      try {
        const body = new FormData();
        body.set('accion', 'cliente_fm');
        body.set('fm_id', it.fm);
        body.set('_csrf', this.input.form.querySelector('input[name=_csrf]').value);
        const d = await (await fetch('api.php', { method: 'POST', body, headers: { Accept: 'application/json' } })).json();
        if (this.input.value !== it.label) return;          // ya se está escribiendo otro
        if (d.item) {
          this.set(d.item.nombre, d.item.id);
          this.root.dispatchEvent(new CustomEvent('combo:change', { bubbles: true, detail: { ...d.item, label: d.item.nombre } }));
          return;
        }
        error = d.error || error;
      } catch { /* queda el mensaje */ }
      this.root.dispatchEvent(new CustomEvent('combo:fallo'));
      this.input.setCustomValidity(error);
      this.input.reportValidity();
    }

    set(value, id) {
      this.input.value = value; this.selectedText = value; this.hidden.value = id ?? '';
    }

    close() {
      this.list.hidden = true;
      this.input.setAttribute('aria-expanded', 'false');
    }
  }

  /** Enseña solo los campos del ámbito elegido. */
  function paintAmbito(form, personal) {
    form.querySelectorAll('[data-solo-laboral]').forEach(el => { el.hidden = personal; });
    form.querySelectorAll('[data-solo-personal]').forEach(el => { el.hidden = !personal; });
  }

  // ---------------------------------------------- Formulario del temporizador
  function setupTimerForm() {
    const form = document.getElementById('timer-form');
    if (!form) return;
    const cRoot = form.querySelector('[data-combo=clientes]');
    const pRoot = form.querySelector('[data-combo=proyectos]');
    if (!cRoot || !pRoot) return;
    const clientes = new Combo(cRoot);
    const proyectos = new Combo(pRoot);
    const totalBox = form.querySelector('[data-project-total]');
    const coste = form.querySelector('#coste_hora');

    const showTotal = p => {
      if (!totalBox) return;
      totalBox.hidden = !(p && p.segundos > 0);
      if (p && p.segundos > 0) totalBox.querySelector('[data-project-hours]').textContent = p.total;
    };

    async function loadProjects(clienteId) {
      proyectos.items = [];
      if (!clienteId) return;
      try {
        const r = await fetch(`${pRoot.dataset.endpoint}&cliente_id=${encodeURIComponent(clienteId)}`, { headers: { Accept: 'application/json' } });
        proyectos.items = (await r.json()).items;
      } catch { /* sin conexión: se podrá escribir el proyecto igualmente */ }
    }

    // Tipo de intervención: al elegir cliente se detecta si tiene bono o tarifa plana
    const tipo = form.querySelector('[data-tipo]');
    const saldo = form.querySelector('[data-saldo]');
    const paintTipo = () => form.querySelectorAll('[data-tipos]').forEach(el => {
      el.hidden = !el.dataset.tipos.split(' ').includes(clientes.personal ? 'facturable' : tipoReal(tipo));
    });
    const auto = tipo && 'destino' in tipo.dataset;
    let destinoTexto = tipo?.value === 'garantia' ? '' : saldo?.textContent ?? '';
    let enlace = '';        // para sincronizar un cliente que falta en FileMaker
    const paintDestino = () => {
      paintTipo();
      saldo.textContent = tipo.value === 'garantia' ? saldo.dataset.garantia : destinoTexto;
      saldo.hidden = !saldo.textContent;
      if (enlace && tipo.value !== 'garantia') {
        const a = Object.assign(document.createElement('a'), { href: enlace, target: '_blank', textContent: 'Sincronizar' });
        saldo.append(' ', a);
      }
    };
    const ponerDestino = (destino, texto, sincronizar) => {
      if (auto) tipo.dataset.destino = destino;
      destinoTexto = texto || '';
      enlace = sincronizar || '';
      paintDestino();
    };
    tipo?.addEventListener('change', paintDestino);

    // Lo guardado en la app puede estar atrasado: se mira en FileMaker sin bloquear el formulario
    let consulta = 0;
    const destinoNuevo = 'Cliente nuevo: el tiempo se cuenta desde ya. No se podrá facturar hasta crear su ficha en FileMaker y sincronizar.';
    async function detectar(id, destino, texto) {
      const n = ++consulta;
      if (!id && 'fm' in tipo.dataset) return ponerDestino(destino, destinoNuevo);
      if (!id || !('fm' in tipo.dataset)) return ponerDestino(destino, texto);
      ponerDestino(destino, 'Mirando en FileMaker si tiene bono o tarifa plana…');
      let r = { tipo: destino, texto: 'No se ha podido consultar FileMaker. Se volverá a mirar al cerrar la intervención.' };
      try {
        const res = await fetch(`api.php?accion=cobro&cliente_id=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' } });
        const d = await res.json();
        if (d.tipo) r = d;
      } catch { /* queda lo que ya se sabía */ }
      if (n === consulta) ponerDestino(r.tipo, r.texto, r.sincronizar);
    }

    // Mientras se guarda, que no quede a la vista el bono del cliente anterior
    cRoot.addEventListener('combo:guardando', () => { consulta++; if (tipo) ponerDestino('facturable', 'Mirando en FileMaker si tiene bono o tarifa plana…'); });
    cRoot.addEventListener('combo:fallo', () => { if (tipo) ponerDestino('facturable', ''); });
    cRoot.addEventListener('combo:change', async e => {
      const it = e.detail;
      if (tipo && !clientes.personal) {
        if (!auto) tipo.value = it.tipo || 'facturable';
        detectar(it.nuevo ? null : it.id, it.tipo || 'facturable', it.saldo);
      }
      proyectos.set('', '');
      showTotal(null);
      await loadProjects(it.nuevo ? null : it.id);
      const motivo = form.querySelector('#motivo');
      (motivo && !motivo.value.trim() && !clientes.personal ? motivo : proyectos.input).focus();
    });

    pRoot.addEventListener('combo:change', e => {
      const p = e.detail;
      showTotal(p.nuevo ? null : p);
      if (!p.nuevo && p.coste && coste && coste.value.trim() === '') coste.value = p.coste;
    });

    // Laboral o personal: lo personal no se busca ni se mira en FileMaker
    const conFm = clientes.fm;
    const ambito = () => {
      clientes.personal = form.querySelector('input[name=ambito]:checked')?.value === 'personal';
      clientes.fm = conFm && !clientes.personal;
      form.querySelectorAll('[data-obligatorio]').forEach(el => { el.required = !clientes.personal; });
      clientes.input.placeholder = clientes.personal ? 'Sin cliente' : 'Escribe para buscar…';
      paintAmbito(form, clientes.personal);
      paintTipo();
    };
    form.querySelectorAll('input[name=ambito]').forEach(r => r.addEventListener('change', () => {
      consulta++;
      clientes.set('', ''); clientes.libre = false; clientes.input.setCustomValidity('');
      proyectos.set('', ''); proyectos.items = [];
      showTotal(null);
      ambito();
      if (tipo) ponerDestino('facturable', '');
      clientes.input.focus();
    }));
    ambito();

    // Al cargar con un cliente ya elegido, traer sus proyectos
    const cid = cRoot.querySelector('input[type=hidden]').value;
    if (cid) loadProjects(cid);
    if (cid && auto && !clientes.personal && 'fm' in tipo.dataset) detectar(cid, tipo.dataset.destino, '');

    if (form.hasAttribute('data-autosave')) setupAutosave(form, [cRoot, pRoot]);
  }

  // ------------------------------------------------------------ Autoguardado
  function setupAutosave(form, combos) {
    const status = form.querySelector('[data-autosave-status]');
    let pending = false;
    const say = (txt, cls = '') => { if (status) { status.textContent = txt; status.className = 'autosave ' + cls; } };

    async function save() {
      const fd = new FormData(form);
      if (!String(fd.get('cliente_nombre') || '').trim() && fd.get('ambito') !== 'personal') return;
      fd.set('accion', 'guardar');
      fd.set('ajax', '1');
      say('Guardando…');
      try {
        const r = await fetch(form.action, { method: 'POST', body: fd, headers: { Accept: 'application/json' } });
        const data = await r.json();
        if (!data.ok) throw new Error(data.error || 'Error');
        // Si se creó un cliente/proyecto nuevo, fijar su id para no volver a crearlo
        form.querySelector('input[name=cliente_id]').value = data.cliente_id ?? '';
        form.querySelector('input[name=proyecto_id]').value = data.proyecto_id ?? '';
        pending = false;
        say('Guardado ' + data.hora, 'ok');
      } catch (err) {
        say(err.message && err.message !== 'Error' && !(err instanceof SyntaxError) ? err.message : 'No se pudo guardar (¿sesión caducada? recarga la página)', 'err');
      }
    }
    const later = debounce(save, 1200);
    const changed = () => { pending = true; say('Cambios sin guardar'); later(); };

    // Escribir el nombre del cliente/proyecto NO guarda (crearía clientes a medias):
    // solo se guarda al elegir una opción del buscador.
    form.querySelectorAll('textarea, #coste_hora, input[type=checkbox], [data-tipo]').forEach(el => el.addEventListener('input', changed));
    form.querySelectorAll('input[type=checkbox]').forEach(el => el.addEventListener('change', changed));
    combos.forEach(c => c.addEventListener('combo:change', changed));
    form.querySelectorAll('input[name=ambito]').forEach(r => r.addEventListener('change', changed));
    form.addEventListener('submit', () => { pending = false; });
    window.addEventListener('beforeunload', e => { if (pending) { e.preventDefault(); e.returnValue = ''; } });

    // Mantiene la sesión viva mientras el temporizador está abierto
    setInterval(() => fetch('api.php?accion=ping', { headers: { Accept: 'application/json' } }).catch(() => {}), 5 * 60 * 1000);
  }

  // -------------------------------- Aviso al terminar la conexión de AnyDesk
  // Muestra u oculta el aviso sin recargar, para no perder lo que se esté escribiendo.
  function setupConexion() {
    const box = document.querySelector('[data-conexion-fin]');
    if (!box) return;
    setInterval(async () => {
      if (document.hidden) return;
      try {
        const r = await fetch(`api.php?accion=conexion&${box.dataset.conexionFin}`, { headers: { Accept: 'application/json' } });
        const { fin } = await r.json();
        box.hidden = !fin;
        if (fin) box.querySelector('[data-conexion-hora]').textContent = fin;
      } catch { /* sin conexión o sesión caducada: se reintenta */ }
    }, 10000);
  }

  // --------------------------------------------- Selección múltiple en tablas
  function setupBulk() {
    const all = document.querySelector('[data-check-all]');
    const bar = document.querySelector('[data-bulk-bar]');
    if (!all || !bar) return;
    const boxes = [...document.querySelectorAll('[data-check]')];
    const update = () => {
      const n = boxes.filter(b => b.checked).length;
      bar.hidden = n === 0;
      bar.querySelector('[data-bulk-count]').textContent = n === 1 ? '1 seleccionado' : `${n} seleccionados`;
      all.checked = n === boxes.length;
      all.indeterminate = n > 0 && n < boxes.length;
    };
    all.addEventListener('change', () => { boxes.forEach(b => { b.checked = all.checked; }); update(); });
    boxes.forEach(b => b.addEventListener('change', update));
  }

  // ------------------------- Cierre: muestra solo lo que aplica al tipo elegido
  // Los campos ocultos se desactivan: no se envían ni bloquean la validación.
  function setupCierre() {
    const form = document.getElementById('cierre-form');
    if (!form) return;
    const paint = () => {
      const tipo = form.querySelector('input[name=tipo]:checked')?.value;
      const decision = form.querySelector('input[name=decision]:checked')?.value;
      const lugar = form.querySelector('input[name=lugar]:checked')?.value;
      const conParte = tipo !== 'garantia' || form.querySelector('input[name=con_parte]:checked')?.value === '1';
      form.querySelectorAll('[data-panel]').forEach(p => {
        const on = p.dataset.panel.split(' ').includes(tipo) && (tipo !== 'bono' || !p.dataset.decision || p.dataset.decision === decision)
          && (!('parte' in p.dataset) || conParte) && (!p.dataset.lugar || p.dataset.lugar === lugar);
        p.hidden = !on;
        p.disabled = !on;
      });
    };
    form.addEventListener('change', paint);
    paint();
    // Lo escrito aquí aún no está guardado
    let escrito = false;
    form.addEventListener('input', e => { escrito ||= e.target.tagName === 'TEXTAREA'; });
    form.addEventListener('submit', () => { escrito = false; });
    window.addEventListener('beforeunload', e => { if (escrito) { e.preventDefault(); e.returnValue = ''; } });
  }

  // ------------------------------------------------- Nombre del archivo subido
  function setupFileInputs() {
    document.querySelectorAll('[data-file-name]').forEach(inp => inp.addEventListener('change', () => {
      const label = inp.closest('label')?.querySelector('[data-file-label]');
      if (label) label.textContent = inp.files[0]?.name ?? '';
    }));
  }

  document.addEventListener('DOMContentLoaded', () => {
    startClocks();
    setupTimerForm();
    document.querySelectorAll('[data-combo-form] [data-combo]').forEach(r => new Combo(r));
    setupConexion();
    setupBulk();
    document.querySelectorAll('form:not(#timer-form) input[name=ambito]').forEach(r => r.addEventListener('change', () => paintAmbito(r.form, r.value === 'personal')));
    setupCierre();
    setupFileInputs();
    document.querySelector('[data-print]')?.addEventListener('click', () => window.print());
  });
})();
