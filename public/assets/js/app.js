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

      this.input.addEventListener('input', () => {
        if (this.input.value !== this.selectedText) this.hidden.value = '';
        this.search();
      });
      this.input.addEventListener('focus', () => this.search());
      this.input.addEventListener('keydown', e => this.onKey(e));
      this.input.addEventListener('blur', () => setTimeout(() => this.close(), 150));
      this.list.addEventListener('mousedown', e => {
        const li = e.target.closest('li[data-i]');
        if (li) { e.preventDefault(); this.choose(+li.dataset.i); }
      });
      this.search = debounce(this.search.bind(this), this.type === 'clientes' ? 150 : 0);
    }

    async search() {
      const q = this.input.value.trim();
      let items = [];
      let title = '';
      if (this.type === 'clientes') {
        try {
          const r = await fetch(`${this.endpoint}&q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
          const data = await r.json();
          items = data.items;
          if (data.recientes && items.length) title = 'Usados recientemente';
        } catch { items = []; }
        if (q !== this.input.value.trim()) return;          // llegó tarde: ya se escribió otra cosa
      } else {
        items = this.items.filter(p => !q || norm(p.nombre).includes(norm(q)));
        if (!q && items.length) title = 'Proyectos del cliente';
      }
      const exact = items.some(i => norm(i.nombre) === norm(q));
      this.shown = items.map(i => ({ ...i, label: i.nombre }));
      if (q && !exact) this.shown.push({ nuevo: true, label: q });
      this.render(q, title);
    }

    render(q, title) {
      if (!this.shown.length || document.activeElement !== this.input) return this.close();
      this.active = this.shown.length && !this.shown[0].nuevo ? 0 : -1;
      this.list.innerHTML = (title ? `<li class="combo-title">${esc(title)}</li>` : '') + this.shown.map((it, i) => {
        if (it.nuevo) return `<li data-i="${i}" class="combo-new" role="option">+ Crear ${this.type === 'clientes' ? 'cliente' : 'proyecto'} «${esc(it.label)}»</li>`;
        const extra = this.type === 'clientes'
          ? (it.nif ? `<small>${esc(it.nif)}</small>` : '')
          : `<small>${it.segundos > 0 ? esc(it.total) : 'sin horas'}${it.coste ? ' · ' + esc(it.coste) + ' €/h' : ''}</small>`;
        return `<li data-i="${i}" role="option"><span>${highlight(it.label, q)}</span>${extra}</li>`;
      }).join('');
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
        this.active = (this.active + (e.key === 'ArrowDown' ? 1 : -1) + n) % n;
        this.paint();
      } else if (e.key === 'Enter' && open) {
        e.preventDefault();
        this.choose(this.active >= 0 ? this.active : this.shown.length - 1);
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
      this.hidden.value = it.nuevo ? '' : it.id;
      this.close();
      this.root.dispatchEvent(new CustomEvent('combo:change', { bubbles: true, detail: it }));
    }

    set(value, id) {
      this.input.value = value; this.selectedText = value; this.hidden.value = id ?? '';
    }

    close() {
      this.list.hidden = true;
      this.input.setAttribute('aria-expanded', 'false');
    }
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
      el.hidden = !el.dataset.tipos.split(' ').includes(tipoReal(tipo));
    });
    const auto = tipo && 'destino' in tipo.dataset;
    let destinoTexto = tipo?.value === 'garantia' ? '' : saldo?.textContent ?? '';
    const paintDestino = () => {
      paintTipo();
      saldo.textContent = tipo.value === 'garantia' ? saldo.dataset.garantia : destinoTexto;
      saldo.hidden = !saldo.textContent;
    };
    const ponerDestino = (destino, texto) => {
      if (auto) tipo.dataset.destino = destino;
      destinoTexto = texto || '';
      paintDestino();
    };
    tipo?.addEventListener('change', paintDestino);

    // Lo guardado en la app puede estar atrasado: se mira en FileMaker sin bloquear el formulario
    let consulta = 0;
    async function detectar(id, destino, texto) {
      const n = ++consulta;
      if (!id || !('fm' in tipo.dataset)) return ponerDestino(destino, texto);
      ponerDestino(destino, 'Mirando en FileMaker si tiene bono o tarifa plana…');
      let r = { tipo: destino, texto: 'No se ha podido consultar FileMaker. Se volverá a mirar al cerrar la intervención.' };
      try {
        const res = await fetch(`api.php?accion=cobro&cliente_id=${encodeURIComponent(id)}`, { headers: { Accept: 'application/json' } });
        const d = await res.json();
        if (d.tipo) r = d;
      } catch { /* queda lo que ya se sabía */ }
      if (n === consulta) ponerDestino(r.tipo, r.texto);
    }

    cRoot.addEventListener('combo:change', async e => {
      const it = e.detail;
      if (tipo) {
        if (!auto) tipo.value = it.tipo || 'facturable';
        detectar(it.nuevo ? null : it.id, it.tipo || 'facturable', it.saldo);
      }
      proyectos.set('', '');
      showTotal(null);
      await loadProjects(it.nuevo ? null : it.id);
      const motivo = form.querySelector('#motivo');
      (motivo && !motivo.value.trim() ? motivo : proyectos.input).focus();
    });

    pRoot.addEventListener('combo:change', e => {
      const p = e.detail;
      showTotal(p.nuevo ? null : p);
      if (!p.nuevo && p.coste && coste && coste.value.trim() === '') coste.value = p.coste;
    });

    // Al cargar con un cliente ya elegido, traer sus proyectos
    const cid = cRoot.querySelector('input[type=hidden]').value;
    if (cid) loadProjects(cid);
    if (cid && auto && 'fm' in tipo.dataset) detectar(cid, tipo.dataset.destino, '');

    if (form.hasAttribute('data-autosave')) setupAutosave(form, [cRoot, pRoot]);
  }

  // ------------------------------------------------------------ Autoguardado
  function setupAutosave(form, combos) {
    const status = form.querySelector('[data-autosave-status]');
    let pending = false;
    const say = (txt, cls = '') => { if (status) { status.textContent = txt; status.className = 'autosave ' + cls; } };

    async function save() {
      const fd = new FormData(form);
      if (!String(fd.get('cliente_nombre') || '').trim()) return;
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
    setupCierre();
    setupFileInputs();
    document.querySelector('[data-print]')?.addEventListener('click', () => window.print());
  });
})();
