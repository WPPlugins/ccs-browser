/* Both workspace edges share pointer, keyboard, and preference behavior. */
window.ccsbDrawers = ({root, prefs, savePrefs, inspector}) => {
  const workspace = root.querySelector('.ccsb-workspace');
  const rightToggle = root.querySelector('[data-inspector-toggle]');
  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const drawers = [
    {side:'left', key:'sidebar', name:'navigation', min:155, max:350, defaultWidth:190, direction:1,
      tab:root.querySelector('[data-sidebar-tab]'), panel:root.querySelector('.ccsb-sidebar')},
    {side:'right', key:'inspector', name:'inspector', min:290, max:600, defaultWidth:360, direction:-1,
      tab:root.querySelector('[data-inspector-tab]'), panel:root.querySelector('.ccsb-inspector'),
      handle:root.querySelector('[data-inspector-resize]'), blocked:inspector.busy,
      onReveal:inspector.reveal, onPreview:inspector.preview},
  ];
  let compact = false;
  let compactLeft = false;
  const visible = drawer => compact ? drawer.side === 'left' && compactLeft : prefs[drawer.key + 'Visible'] !== false;
  const desired = drawer => clamp(Number(prefs[drawer.key + 'Width']) || drawer.defaultWidth, drawer.min, drawer.max);
  const css = (drawer, property) => '--ccsb-' + drawer.key + '-' + property;
  const overlay = () => root.clientWidth < 960;

  function limits(drawer, siblingSize = 0) {
    const width = root.clientWidth;
    const local = overlay() ? Math.min(width - 32, Math.max(drawer.min, Math.floor(width * .76))) : width - 270 - siblingSize;
    const max = Math.max(48, Math.min(drawer.max, local));
    return [Math.min(drawer.min, max), max];
  }
  function layout() {
    root.classList.toggle('ccsb-workspace-overlays', overlay());
    const [left, right] = drawers;
    left.width = clamp(desired(left), ...limits(left, visible(right) ? right.min : 0));
    right.width = clamp(desired(right), ...limits(right, visible(left) ? left.width : 0));
    for (const drawer of drawers) root.style.setProperty(css(drawer, 'width'), drawer.width + 'px');
  }

  const positions = () => [...root.querySelectorAll('.ccsb-scroll,.ccsb-columns,.ccsb-column-scroll,.ccsb-filmstrip')]
    .map(node => [node,node.scrollLeft,node.scrollTop]);
  function show(drawer, open, scrollSnapshot = null) {
    const wasOpen = visible(drawer);
    if (!open && wasOpen) drawer.scroll = scrollSnapshot || positions();
    if (!open && drawer.panel.contains(document.activeElement)) (compact ? root.querySelector('[data-touch-library]') : drawer.tab)?.focus({preventScroll:true});
    const restore = open && !wasOpen ? (drawer.scroll || []).filter(([node,x,y]) => node.isConnected
      && Math.abs(node.scrollLeft - Math.min(x,node.scrollWidth-node.clientWidth)) < 2
      && Math.abs(node.scrollTop - Math.min(y,node.scrollHeight-node.clientHeight)) < 2) : [];
    if (!compact) prefs[drawer.key + 'Visible'] = open;
    else if (drawer.side === 'left') compactLeft = open;
    root.classList.toggle('ccsb-' + drawer.key + '-hidden', !open);
    drawer.panel.inert = !open;
    drawer.panel.setAttribute('aria-hidden', String(!open));
    drawer.tab.setAttribute('aria-expanded', String(open));
    const label = (open ? 'Retract ' : 'Reveal ') + drawer.name;
    drawer.tab.setAttribute('aria-label', label);
    drawer.tab.title = label + ' · Drag or use Left and Right to resize';
    if (drawer.side === 'right') {
      const toolbarLabel = open ? 'Hide inspector' : 'Show inspector';
      rightToggle.setAttribute('aria-expanded', String(open));
      rightToggle.setAttribute('aria-label', toolbarLabel);
      rightToggle.title = toolbarLabel;
    }
    if (open && !wasOpen) {
      workspace.dataset.frontDrawer = drawer.side;
      drawer.onReveal?.();
    }
    layout();
    if (!compact) savePrefs();
    if (restore.length) requestAnimationFrame(async () => {
      await Promise.allSettled(workspace.getAnimations().map(animation => animation.finished));
      if (visible(drawer)) for (const [node,x,y] of restore) {
        if (node.isConnected) node.scrollTo(x,y);
      }
    });
  }

  function wire(drawer, sibling) {
    const available = () => limits(drawer, visible(sibling) ? sibling.width : 0);
    const toggle = () => { if (!drawer.blocked?.()) show(drawer, !visible(drawer)); };
    const resize = amount => {
      prefs[drawer.key + 'Width'] = clamp(amount, drawer.min, drawer.max);
      layout();
      savePrefs();
    };
    let gesture = null;
    let suppressClick = false;
    drawer.tab.addEventListener('click', event => {
      if (!suppressClick || event.detail === 0) toggle();
      suppressClick = false;
    });
    const bringForward = () => { workspace.dataset.frontDrawer = drawer.side; };
    drawer.panel.addEventListener('focusin', bringForward);
    drawer.panel.addEventListener('pointerdown', bringForward);
    drawer.panel.addEventListener('keydown', event => {
      if (event.key !== 'Escape' || event.defaultPrevented || !overlay() || drawer.blocked?.()) return;
      event.preventDefault();
      show(drawer,false);
    });
    for (const control of [drawer.tab, drawer.handle].filter(Boolean)) {
      control.addEventListener('dragstart', event => event.preventDefault());
      control.addEventListener('pointerdown', event => {
        if (event.button !== 0 || gesture || workspace.dataset.dragDrawer || drawer.blocked?.()) return;
        event.preventDefault();
        control.focus({preventScroll:true});
        if (control === drawer.tab) suppressClick = false;
        const start = event.clientX;
        const initial = visible(drawer) ? drawer.width : 0;
        const scroll = positions();
        const [min, max] = available();
        let reveal = initial;
        let dragged = false;
        gesture = event.pointerId;
        control.setPointerCapture(event.pointerId);
        function move(next) {
          if (next.pointerId !== gesture) return;
          const delta = (next.clientX - start) * drawer.direction;
          if (!dragged && Math.abs(delta) < 5) return;
          if (!dragged && !visible(drawer)) drawer.onPreview?.();
          dragged = true;
          bringForward();
          workspace.dataset.dragDrawer = drawer.side;
          reveal = clamp(initial + delta, 0, max);
          root.style.setProperty(css(drawer, 'drag'), reveal + 'px');
          root.style.setProperty(css(drawer, 'width'), Math.max(min, reveal) + 'px');
        }
        const ends = ['pointerup','pointercancel','lostpointercapture'];
        function finish(end) {
          if (end.pointerId !== gesture) return;
          gesture = null;
          ends.forEach(type => control.removeEventListener(type,finish));
          control.removeEventListener('pointermove',move);
          if (!dragged) return;
          suppressClick = control === drawer.tab;
          if (end.type === 'pointerup') {
            const open = reveal >= Math.round(min * .44);
            if (open) resize(clamp(reveal,min,max));
            show(drawer,open,scroll);
          }
          layout();
          delete workspace.dataset.dragDrawer;
          root.style.removeProperty(css(drawer, 'drag'));
        }
        control.addEventListener('pointermove',move);
        ends.forEach(type => control.addEventListener(type,finish));
      });
      control.addEventListener('keydown', event => {
        if (!['ArrowLeft','ArrowRight'].includes(event.key) || event.altKey || event.ctrlKey || event.metaKey || drawer.blocked?.()) return;
        event.preventDefault();
        const widening = (event.key === 'ArrowRight' ? 1 : -1) === drawer.direction;
        if (!visible(drawer)) {
          if (widening) toggle();
        } else if (control === drawer.tab && !widening && drawer.width <= available()[0]) {
          show(drawer,false);
        } else {
          resize(clamp(drawer.width + (widening ? 20 : -20), ...available()));
        }
      });
    }
    show(drawer,visible(drawer));
    return toggle;
  }

  const [left,right] = drawers;
  wire(left,right);
  rightToggle.addEventListener('click',wire(right,left));
  root.querySelector('[data-inspector-close]').addEventListener('click', () => {
    if (!right.blocked()) show(right,false);
  });
  let observerFrame = 0;
  new ResizeObserver(() => {
    if (observerFrame) return;
    observerFrame = requestAnimationFrame(() => {
      observerFrame = 0;
      layout();
    });
  }).observe(root);
  return {
    setCompact(value) {
      compact = value;
      compactLeft = false;
      for (const drawer of drawers) show(drawer, visible(drawer));
    },
  };
};
