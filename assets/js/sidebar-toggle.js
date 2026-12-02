(function () {
  const sidebar = document.querySelector('.sidebar, .res-sidebar');
  if (!sidebar) return;
  const app = document.querySelector('#appRoot, .res-layout, .app') || document.body;
  const main = document.querySelector('.main, .res-main');
  if (!main) return;

  const mobile = () => window.innerWidth <= (sidebar.classList.contains('leader-sidebar') ? 900 : 768);
  const menuIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>';
  const closeIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"/></svg>';

  let button = document.getElementById('resHamBtn') || document.getElementById('mobToggle');
  if (button && button.id === 'resHamBtn') return; // Resident dashboard manages its own menu button.
  if (!button) {
    button = document.createElement('button');
    button.type = 'button';
    button.className = 'sidebar-layout-toggle';
  }

  button.setAttribute('aria-controls', sidebar.id || 'sidebar');
  const brand = sidebar.querySelector('.sidebar-brand');
  const topbar = main.querySelector('.topbar');
  let tools = main.querySelector('.sidebar-layout-tools');
  if (!tools && !topbar) {
    tools = document.createElement('div');
    tools.className = 'sidebar-layout-tools';
    main.insertBefore(tools, main.firstChild);
  }
  const moveOutside = () => {
    const host = topbar || tools;
    if (host) host.insertBefore(button, host.firstChild);
  };
  const moveInside = () => { if (brand) brand.appendChild(button); };
  const updateButton = (open) => {
    const isMobile = mobile();
    button.innerHTML = isMobile && open ? closeIcon : menuIcon;
    button.setAttribute('aria-expanded', String(open));
    button.setAttribute('aria-label', isMobile ? (open ? 'Close navigation menu' : 'Open navigation menu') : (open ? 'Hide sidebar' : 'Show sidebar'));
    button.title = isMobile ? (open ? 'Close menu' : 'Open menu') : (open ? 'Hide sidebar' : 'Show sidebar');
  };

  if (mobile() || app.classList.contains('sidebar-collapsed')) moveOutside(); else moveInside();

  let overlay = document.querySelector('.sidebar-layout-overlay');
  if (!overlay) {
    overlay = document.createElement('div');
    overlay.className = 'mob-overlay sidebar-layout-overlay';
    document.body.appendChild(overlay);
  }
  const open = () => {
    sidebar.classList.add('open');
    overlay.classList.add('active');
    moveInside();
    updateButton(true);
  };
  const close = () => {
    sidebar.classList.remove('open');
    overlay.classList.remove('active');
    moveOutside();
    updateButton(false);
  };

  button.addEventListener('click', function (event) {
    event.preventDefault();
    if (mobile()) {
      sidebar.classList.contains('open') ? close() : open();
      return;
    }
    const hidden = app.classList.toggle('sidebar-collapsed');
    hidden ? moveOutside() : moveInside();
    updateButton(!hidden);
  });
  overlay.addEventListener('click', close);
  document.addEventListener('keydown', event => { if (event.key === 'Escape') close(); });
  window.addEventListener('resize', () => {
    if (mobile()) {
      if (sidebar.classList.contains('open')) moveInside(); else moveOutside();
      updateButton(sidebar.classList.contains('open'));
      return;
    }
    sidebar.classList.remove('open');
    overlay.classList.remove('active');
    if (app.classList.contains('sidebar-collapsed')) moveOutside(); else moveInside();
    updateButton(!app.classList.contains('sidebar-collapsed'));
  });
  updateButton(mobile() ? sidebar.classList.contains('open') : !app.classList.contains('sidebar-collapsed'));
})();
