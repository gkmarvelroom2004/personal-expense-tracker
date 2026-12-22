document.addEventListener('DOMContentLoaded', () => {
  const menu = document.getElementById('menuToggle'), sidebar = document.getElementById('sidebar');
  if (menu && sidebar) menu.addEventListener('click', () => sidebar.classList.toggle('open'));
  const theme = document.getElementById('themeToggle');
  const saved = localStorage.getItem('birrwise-theme');
  if (saved === 'dark') document.body.classList.add('dark');
  if (theme) theme.addEventListener('click', () => { document.body.classList.toggle('dark'); localStorage.setItem('birrwise-theme', document.body.classList.contains('dark') ? 'dark' : 'light'); });
  document.querySelectorAll('form[novalidate]').forEach(form => {
    form.addEventListener('submit', ev => {
      const fields = [...form.querySelectorAll('input[required],select[required],textarea[required]')];
      let first = null;
      fields.forEach(field => {
        field.classList.remove('invalid');
        if (!field.checkValidity()) { field.classList.add('invalid'); if (!first) first = field; }
      });
      const pass = form.querySelector('[name=password]'), confirm = form.querySelector('[name=confirm_password]');
      if (pass && confirm && pass.value !== confirm.value) { confirm.setCustomValidity('Passwords do not match.'); confirm.classList.add('invalid'); first = first || confirm; } else if (confirm) confirm.setCustomValidity('');
      if (first) { ev.preventDefault(); first.focus(); first.reportValidity(); }
    });
  });
  document.querySelectorAll('input,select,textarea').forEach(el => el.addEventListener('input', () => el.classList.remove('invalid')));
});
