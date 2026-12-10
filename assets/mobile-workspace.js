/* Compact presentation for the existing collection, operations, and inspectors. */
window.ccsbMobileWorkspace = ({root,config,prefs,state,workspace,itemsNode,esc,icon,kind,bytes,date,safeUrl,
  drawers,renderItems,renderInspector,load,openFolder,openCategory,searchReload,discard,status}) => {
  const $=q=>root.querySelector(q);
  const scroller=$('.ccsb-scroll');
  const browseHeader=$('.ccsb-browse-header');
  const metrics=$('.ccsb-metrics-status');
  const toolbar=$('.ccsb-toolbar');
  const side=$('.ccsb-sidebar');
  const inspector=$('.ccsb-inspector-content');
  const home=inspector.parentNode;
  const narrow=matchMedia('(max-width: 740px), (max-width: 1100px) and (pointer: coarse)');
  const shortViewport=matchMedia('(max-height: 450px)');
  let compact=false, selection=false, sweep=false, opener=null, previewPosition=null;
  let incoming=null, hold, drag, skipClick=0, scheduled=0;
  const known=new Map(), locations=new Map();
  const historyKey=history.state?.ccsbTrail?.token || Math.random().toString(36).slice(2);
  let trailBusy=false;
  const locationId=()=>state.folder?'folder:'+state.folder:'category:'+state.category;
  const trail=()=>({token:historyKey,folder:state.folder,category:state.category});
  const storeTrail=(method)=>history[method]({...history.state,ccsbTrail:trail()},'');
  const usingHistory=()=>compact && root.getClientRects().length && (!config.host || root.closest('#cw-media-library')?.hidden===false);

  function sheet(className,title,content='') {
    const dialog=document.createElement('dialog');
    dialog.className='ccsb-touch-sheet '+className;
    const key=className+'-name';
    dialog.setAttribute('aria-labelledby',key);
    dialog.innerHTML=`<header class="ccsb-touch-dialog-head"><h2 id="${key}">${title}</h2><button type="button" data-touch-sheet-close aria-label="Close ${title}">×</button></header><div class="ccsb-touch-sheet-body">${content}</div>`;
    root.append(dialog);
    dialog.querySelector('[data-touch-sheet-close]').onclick=()=>closeSheet(dialog);
    return dialog;
  }
  const props=sheet('ccsb-touch-properties','File properties');
  const options=sheet('ccsb-touch-options','View and sort','<div class="ccsb-touch-view-slot"></div>');
  const bar=document.createElement('div');
  bar.className='ccsb-touch-bar';
  bar.innerHTML=`<button type="button" data-touch-library aria-controls="ccsb-sidebar" title="Library navigation">${icon('folder')}<span>Library</span></button>
    <button type="button" data-touch-select>Select</button><button type="button" data-touch-options aria-label="View and sort" title="View and sort">${icon('more')}</button>`;
  toolbar.prepend(bar);
  const clearSearch=document.createElement('button');
  clearSearch.className='ccsb-touch-clear-search';clearSearch.type='button';clearSearch.textContent='Clear';
  clearSearch.setAttribute('aria-label','Clear media search');
  toolbar.append(clearSearch);
  const shortcuts=document.createElement('div');
  shortcuts.className='ccsb-touch-shortcuts';
  shortcuts.innerHTML=`<button type="button" data-touch-category="all">All files</button><button type="button" data-touch-folders>Folders</button>
    <button type="button" data-touch-category="recent">Recent</button>${config.pro?'<button type="button" data-touch-category="favorites">Favorites</button>':''}`;
  $('.ccsb-browse-header').prepend(shortcuts);
  const location=document.createElement('div');location.className='ccsb-touch-location';
  $('.ccsb-browse-header').append(location);
  const selectTools=document.createElement('div');selectTools.className='ccsb-touch-select-tools';
  selectTools.innerHTML='<button type="button" data-touch-all>Select displayed</button><button type="button" data-touch-sweep aria-pressed="false">Sweep</button>';
  $('.ccsb-browse-header').append(selectTools);
  const tray=document.createElement('div');tray.className='ccsb-touch-tray';tray.hidden=true;
  const bulk=$('[data-bulk]'), bulkPlace=document.createComment('Desktop selection action');
  bulk.before(bulkPlace);
  bulk.setAttribute('aria-label','Organize selection');
  const moveButton=document.createElement('button');moveButton.type='button';moveButton.textContent='Move';
  moveButton.onclick=()=>workspace.chooseFolder([...state.selected]);
  const selectionCount=()=>compact && selection?state.selected.size:0;
  let paintTray;
  const labels={group:'Media selection actions',clear:'Clear selection',count:n=>{
    const visible=new Set(state.items.map(item=>item.id));
    const elsewhere=[...state.selected].filter(id=>!visible.has(id)).length;
    return n+' selected'+(elsewhere?' · '+elsewhere+' outside this view':'');
  }};
  if (window.ccswMobile) {
    paintTray=window.ccswMobile.selectionTray(tray,{count:selectionCount,labels,actions:[moveButton],onClear:clearSelection});
  } else {
    tray.innerHTML='<span role="status" class="cw-selection-count"></span><button type="button" data-touch-clear>Clear selection</button>';
    tray.setAttribute('role','group');tray.setAttribute('aria-label',labels.group);
    tray.lastElementChild.before(moveButton);
    tray.lastElementChild.onclick=clearSelection;
    paintTray=()=>{tray.hidden=!selectionCount();tray.firstElementChild.textContent=labels.count(selectionCount());};
  }
  root.querySelector('.ccsb-status').before(tray);
  function closeSheet(dialog) {
    if (dialog===props && !discard()) return;
    dialog.close();
  }
  function focusSource(node) {
    const id=node?.dataset.id;
    (node?.isConnected?node:id?itemsNode.querySelector(`[data-id="${id}"]`):bar.querySelector('[data-touch-library]'))?.focus({preventScroll:true});
  }
  function openProperties(id,source) {
    const item=state.items.find(file=>file.id===id);
    if (!item || !discard() || root.querySelector('dialog[open]')) return false;
    opener=source || document.activeElement;
    state.mobileDetail=id;
    props.querySelector('.ccsb-touch-sheet-body').append(inspector);
    props.showModal();renderInspector(true,true);
    props.querySelector('[data-touch-sheet-close]').focus();
    return true;
  }
  props.addEventListener('cancel',e=>{e.preventDefault();closeSheet(props);});
  props.addEventListener('close',()=>{
    if (props.open) return;
    state.mobileDetail=0;home.append(inspector);restorePreviewPosition();focusSource(opener);opener=null;
  });
  // Existing Pro dialogs continue to own their operations and confirmations.
  props.addEventListener('click',event=>{
    if (event.target.closest('[data-edit-image],[data-inspector-tags]')) {
      if (discard()) props.close();
      else {event.preventDefault();event.stopPropagation();}
    }
  },true);
  function restorePreviewPosition() {
    if(previewPosition!==null) scroller.scrollTop=previewPosition;
    previewPosition=null;
  }
  const preview=window.ccsbMobilePreview({root,state,esc,safeUrl,kind,bytes,date,load,
    properties(id,source) {return openProperties(id,source);},
    close(origin) {restorePreviewPosition();focusSource(origin);}});
  function captureFiles() {
    for (const id of known.keys()) if (!state.selected.has(id)) known.delete(id);
    for (const item of state.items) if (state.selected.has(item.id)) known.set(item.id,item);
  }
  function repaintSelection() {
    captureFiles();
    itemsNode.querySelectorAll('[data-id],[data-select]').forEach(node=>{
      const selected=state.selected.has(Number(node.dataset.id || node.dataset.select));
      if (node.hasAttribute('data-id')) {
        node.setAttribute('aria-pressed',String(selected));
        node.closest('[role=listitem]')?.classList.toggle('is-selected',selected);
      } else node.checked=selected;
    });
    status();renderInspector();
  }
  function apply(id,add) {
    if (add && !state.selected.has(id) && state.selected.size>=200) return;
    if(add) state.selected.add(id);else state.selected.delete(id);
  }
  function clearSelection() {state.selected.clear();state.anchor=null;state.preview=null;renderItems();renderInspector();}
  function setMode(value) {
    if (!discard()) return;
    selection=value;
    if(!value){sweep=false;clearSelection();}
    else sync();
  }
  function activate(id,node) {
    if (state.loading && !state.items.length) return;
    if (selection) {
      if (!discard()) return;
      apply(id,!state.selected.has(id));repaintSelection();
    } else {
      previewPosition=scroller.scrollTop;
      preview(id,node);
    }
  }
  function sync() {
    if (!compact) return;
    captureFiles();
    root.toggleAttribute('data-ccsb-selecting',selection);
    root.toggleAttribute('data-ccsb-sweep',selection&&sweep);
    const at=bar.querySelector('[data-touch-select]');
    at.textContent=selection?'Done':'Select';
    at.setAttribute('aria-pressed',String(selection));
    selectTools.hidden=!selection;
    selectTools.querySelector('[data-touch-sweep]').setAttribute('aria-pressed',String(sweep));
    const all=selectTools.querySelector('[data-touch-all]');
    all.textContent=state.items.length && state.items.every(item=>state.selected.has(item.id))?'Deselect displayed':'Select displayed';
    all.disabled=!state.items.length;
    moveButton.hidden=!state.selected.size || ![...state.selected].every(id=>known.get(id)?.editable);
    paintTray();
    clearSearch.hidden=!state.search || Boolean($('[data-reset-search]:not([hidden])'));
    bar.querySelector('[data-touch-library]').setAttribute('aria-expanded',String(!root.classList.contains('ccsb-sidebar-hidden')));
    shortcuts.querySelectorAll('button').forEach(button=>{
      const active=button.hasAttribute('data-touch-folders')?state.view==='column' && state.category==='all':
        state.category===button.dataset.touchCategory && !state.folder && (state.view!=='column'||state.category!=='all');
      button.setAttribute('aria-pressed',String(active));
    });
    const ancestors=workspace.path(state.folder), folder=ancestors.at(-1);
    const parent=ancestors.at(-2);
    const markup=folder?`<button type="button" data-touch-parent="${parent?.id||0}" aria-label="Back to ${esc(parent?.name||'Library')}">← <span>${esc(parent?.name||'Library')}</span></button>`
      : '<span>Media library</span>';
    const actions=config.canManage?`<button type="button" data-new-folder aria-label="New folder" title="New folder">${icon('plus')}</button>
      ${folder?`<button type="button" data-folder-menu="${folder.id}" aria-label="Folder actions">${icon('more')}</button>`:''}`:'';
    if (location._folder!==state.folder) {
      location._folder=state.folder;location.innerHTML=markup+actions;
    }
    if(incoming!==null && !state.loading) {
      const top=incoming;incoming=null;scroller.scrollTop=top;
      requestAnimationFrame(()=>{if(!state.loading)scroller.scrollTop=top;});
    }
  }
  function resize() {
    if (!root.clientWidth) return;
    const next=root.clientWidth<=760 || (narrow.matches && root.clientWidth<=1080);
    if (!config.embedded) {
      const headerScrolls=next && shortViewport.matches;
      if (headerScrolls && browseHeader.parentElement!==scroller) scroller.prepend(browseHeader);
      else if (!headerScrolls && browseHeader.parentElement===scroller) metrics.before(browseHeader);
    }
    if(next===compact) return;
    compact=next;
    root.toggleAttribute('data-ccsb-mobile',compact);
    const controls=$('.ccsb-display-controls');
    $('.ccsb-search input').placeholder=compact?'Search media…':'Search your media…';
    drawers.setCompact(compact);
    if(compact) {
      if(usingHistory() && history.state?.ccsbTrail?.token!==historyKey)storeTrail('replaceState');
      options.querySelector('.ccsb-touch-view-slot').append(controls);
      tray.lastElementChild.before(bulk);
    } else {
      $('.ccsb-toolbar-tools').append(controls);bulkPlace.after(bulk);tray.hidden=true;sweep=false;selection=false;
      root.removeAttribute('data-ccsb-selecting');root.removeAttribute('data-ccsb-sweep');

    }
    renderItems();
  }
  function beforeNavigate() {
    if(!compact) return;
    captureFiles();
    locations.set(locationId(),{scroll:scroller.scrollTop,search:state.search,scope:state.scope,match:state.match,smart:state.smart,
      filters:structuredClone(state.filters),savedScope:structuredClone(state.savedScope)});
    if(locations.size>24) locations.delete(locations.keys().next().value);
  }
  function afterNavigate() {
    if(!compact) return;
    const memory=locations.get(locationId());
    if(memory) {
      const {scroll,...query}=memory;
      Object.assign(state,query);$('.ccsb-search input').value=state.search;incoming=scroll;
    } else {incoming=0;}
    if(usingHistory()&&!trailBusy)storeTrail('pushState');
    if (!root.classList.contains('ccsb-sidebar-hidden')) $('[data-sidebar-tab]').click();
  }
  window.addEventListener('popstate',event=>{
    const target=event.state?.ccsbTrail;
    if (!usingHistory()||target?.token!==historyKey||target.folder===state.folder && target.category===state.category) return;
    trailBusy=true;
    try {
      if(target.folder)openFolder(target.folder);else openCategory(target.category);
      if(target.folder!==state.folder || target.category!==state.category)storeTrail('replaceState');
    } finally {trailBusy=false;}
  });
  function startSweep(event,node) {
    const id=Number(node.dataset.id);
    drag={pointer:event.pointerId,x:event.clientX,y:event.clientY,startX:event.clientX,startY:event.clientY,add:!state.selected.has(id),id,
      applied:new Set(),original:new Set(state.selected),active:false};
  }
  function sweepFrame() {
    scheduled=0;
    if(!drag?.active)return;
    const rect=scroller.getBoundingClientRect();
    const velocity=drag.y<rect.top+34?-8:drag.y>rect.bottom-34?8:0;
    const previous=scroller.scrollTop;
    if(velocity) scroller.scrollTop+=velocity;
    const target=document.elementFromPoint(drag.x,Math.max(rect.top+2,Math.min(rect.bottom-2,drag.y)))?.closest('[data-id]');
    let changed=false;
    for(const id of [drag.id,Number(target?.dataset.id)].filter(Boolean)){
      if(drag.applied.has(id))continue;
      drag.applied.add(id);apply(id,drag.add);changed=true;
    }
    if(changed)repaintSelection();
    if(velocity&&scroller.scrollTop!==previous)scheduled=requestAnimationFrame(sweepFrame);
  }
  root.addEventListener('pointerdown',event=>{
    if(!compact || !event.isPrimary) return;
    skipClick=0;
    if(event.pointerType!=='touch') return;
    const node=event.target.closest('.ccsb-items [data-id],.ccsb-items [data-folder]');
    if(!node)return;
    const start={x:event.clientX,y:event.clientY,id:event.pointerId};
    if(selection&&sweep&&node.dataset.id) {
      if(discard()) startSweep(event,node);
      return;
    }
    hold={...start,node,timer:setTimeout(()=>{
      skipClick=Date.now()+750;
      node.dispatchEvent(new MouseEvent('contextmenu',{bubbles:true,cancelable:true,clientX:start.x,clientY:start.y}));
    },470)};
  });
  function cancelHold(){clearTimeout(hold?.timer);hold=null;}
  root.addEventListener('pointermove',event=>{
    if(hold?.id===event.pointerId&&Math.hypot(event.clientX-hold.x,event.clientY-hold.y)>9)cancelHold();
    if(drag?.pointer!==event.pointerId)return;
    drag.x=event.clientX;drag.y=event.clientY;
    if(!drag.active && Math.hypot(drag.x-drag.startX,drag.y-drag.startY)>8){
      drag.active=true;itemsNode.setPointerCapture(event.pointerId);
    }
    if(drag.active&&!scheduled)scheduled=requestAnimationFrame(sweepFrame);
  });
  for(const type of ['pointerup','pointercancel','lostpointercapture']) root.addEventListener(type,event=>{
    if(hold?.id===event.pointerId)cancelHold();
    if(drag?.pointer!==event.pointerId || (type==='lostpointercapture' && event.target!==itemsNode))return;
    if(drag.active){
      skipClick=Date.now()+450;
      if(type!=='pointerup') {state.selected=drag.original;repaintSelection();}
      else sweepFrame();
    }
    if(scheduled) cancelAnimationFrame(scheduled);
    scheduled=0;drag=null;
  });
  scroller.addEventListener('scroll',cancelHold,{passive:true});
  root.addEventListener('click',event=>{
    if(compact&&Date.now()<skipClick&&event.detail>0){
      event.preventDefault();event.stopImmediatePropagation();
    }
  },true);
  root.addEventListener('click',event=>{
    if(!compact)return;
    const control=event.target.closest('button');
    if(!control)return;
    if(control.hasAttribute('data-touch-library'))$('[data-sidebar-tab]').click();
    if(control.hasAttribute('data-touch-select'))setMode(!selection);
    if(control.hasAttribute('data-touch-options')){options.showModal();options.querySelector('[data-touch-sheet-close]').focus();}
    if(control.dataset.view&&options.open)options.close();
    if(control.hasAttribute('data-touch-folders')){
      if(state.category!=='all') openCategory('all');
      $('[data-view=column]').click();
    }
    if(control.dataset.touchCategory)openCategory(control.dataset.touchCategory);
    if(control.dataset.touchParent!==undefined){
      const parent=Number(control.dataset.touchParent);
      if(parent)openFolder(parent);else openCategory('all');
    }
    if(control.hasAttribute('data-touch-sweep')){sweep=!sweep;sync();}
    if(control.hasAttribute('data-touch-all')&&discard()){
      const select=!state.items.every(item=>state.selected.has(item.id));
      state.items.forEach(item=>apply(item.id,select));repaintSelection();
    }
    if(control===clearSearch&&discard()){
      state.search='';$('.ccsb-search input').value='';searchReload(true);
    }
  });
  options.addEventListener('close',()=>bar.querySelector('[data-touch-options]').focus({preventScroll:true}));
  new MutationObserver(sync).observe(root,{attributes:true,attributeFilter:['class']});
  let observerFrame = 0;
  new ResizeObserver(() => {
    if (observerFrame) return;
    observerFrame = requestAnimationFrame(() => {
      observerFrame = 0;
      resize();
    });
  }).observe(root);
  narrow.addEventListener('change',resize);
  if (!config.embedded) shortViewport.addEventListener('change',resize);
  function viewport() {
    const frame=window.visualViewport, focus=document.activeElement;
    const working=compact && root.contains(focus) && focus.matches('textarea,input:not([type=checkbox],[type=range],[type=file])');
    if(working && frame && frame.scale<=1.01 && innerHeight-frame.height>100) {
      root.style.setProperty('--ccsb-visual-height',Math.round(frame.height)+'px');
      root.style.setProperty('--ccsb-visual-top',Math.round(frame.offsetTop)+'px');
      root.setAttribute('data-ccsb-keyboard','');
      if(focus.getBoundingClientRect().bottom>frame.offsetTop+frame.height-28) focus.scrollIntoView({block:'nearest'});
    } else root.removeAttribute('data-ccsb-keyboard');
  }
  window.visualViewport?.addEventListener('resize',viewport);
  root.addEventListener('focusin',viewport);
  root.addEventListener('focusout',()=>requestAnimationFrame(viewport));
  if (!config.host) window.ccsbMobileHistory(root,dialog=>dialog?.matches('.cw-dialog-appearance')
    ? root.hasAttribute('data-ccsb-appearance-compact') : compact);
  return {active:()=>compact,keep:()=>compact && selection,activate,preview,properties:openProperties,lookup:id=>known.get(id),beforeNavigate,afterNavigate,sync};
};
