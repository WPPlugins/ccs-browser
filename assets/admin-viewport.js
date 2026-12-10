/* Keep WordPress flyouts aligned with the trigger in the independently scrolling admin menu. */
(() => {
  const adminBar = document.getElementById('wpadminbar');
  const groups = [...adminBar?.querySelectorAll('#wp-toolbar > ul') ?? []];
  if (groups.length) {
    // Plugins can wrap the native account menu below WordPress's nominal bar height.
    const root = document.documentElement;
    const fitAdminBar = () => {
      const top = adminBar.getBoundingClientRect().top;
      const nominal = parseFloat(getComputedStyle(root).getPropertyValue('--wp-admin--admin-bar--height')) || 32;
      const height = `${Math.max(nominal, ...groups.map(group => Math.ceil(group.getBoundingClientRect().bottom - top)))}px`;
      if (root.style.getPropertyValue('--ccsb-measured-admin-height') !== height) {
        root.style.setProperty('--ccsb-measured-admin-height', height);
      }
    };
    let frame = 0;
    const scheduleFit = () => {
      if (frame) return;
      frame = requestAnimationFrame(() => {
        frame = 0;
        fitAdminBar();
      });
    };
    const observer = new ResizeObserver(scheduleFit);
    groups.forEach(group => observer.observe(group));
    window.addEventListener('resize', scheduleFit, {passive: true});
    fitAdminBar();
  }

  const app = document.getElementById('ccs-browser');
  const version = app?.querySelector('.ccs-masthead-version');
  const notices = app?.parentElement.querySelectorAll(':scope > :is(.notice,.updated,.error,.update-nag)');
  if (version && notices?.length) {
    const label = wp.i18n.__('WordPress notices', 'ccs-browser');
    const actions = document.createElement('div');
    const trigger = document.createElement('button');
    const dialog = document.createElement('dialog');
    const header = document.createElement('header');
    const title = document.createElement('h2');
    const close = document.createElement('button');
    const alerts = document.createElement('div');
    actions.className = 'ccsb-admin-header-actions';
    trigger.type = 'button';
    trigger.className = 'ccsb-admin-notices-trigger';
    trigger.setAttribute('aria-haspopup', 'dialog');
    trigger.setAttribute('aria-label', label);
    trigger.title = label;
    trigger.innerHTML = '<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>';
    title.id = 'ccsb-admin-notice-title';
    title.textContent = label;
    dialog.className = 'ccsb-admin-notices';
    dialog.setAttribute('aria-labelledby', title.id);
    close.type = 'button';
    close.className = 'button';
    close.textContent = wp.i18n.__('Close', 'ccs-browser');
    alerts.tabIndex = 0;
    trigger.addEventListener('click', () => dialog.showModal());
    close.addEventListener('click', () => dialog.close());
    version.before(actions);
    actions.append(trigger, version);
    app.after(dialog);
    dialog.append(header, alerts);
    header.append(title, close);
    alerts.append(...notices);
    new MutationObserver(() => { trigger.hidden = !alerts.childElementCount; }).observe(alerts, {childList: true});
  }

  const menu = document.getElementById('adminmenu');
  const scroller = document.getElementById('adminmenuwrap');
  if (!menu || !scroller) return;
  const desktop = matchMedia('(min-width: 783px)');

  function position(item) {
    if (!desktop.matches || !item) return;
    const submenu = item.querySelector(':scope > .wp-submenu');
    if (!submenu || getComputedStyle(submenu).position === 'relative') return;

    const trigger = item.getBoundingClientRect();
    const frame = scroller.getBoundingClientRect();
    const top = Math.max(frame.top, Math.min(trigger.top, window.innerHeight - submenu.offsetHeight));
    submenu.style.setProperty('--ccsb-submenu-top', `${top}px`);
    submenu.style.setProperty('--ccsb-submenu-left', `${trigger.right}px`);
    submenu.style.setProperty('--ccsb-submenu-right', `${document.documentElement.clientWidth - trigger.left}px`);
    submenu.setAttribute('data-ccsb-viewport-menu', '');
  }

  for (const event of ['pointerover', 'focusin']) {
    menu.addEventListener(event, ({target}) => position(target.closest('#adminmenu > li')));
  }
  const update = () => menu.querySelectorAll(':scope > li:is(.opensub,:focus-within)').forEach(position);
  scroller.addEventListener('scroll', update, {passive: true});
  window.addEventListener('resize', update, {passive: true});
})();
