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
