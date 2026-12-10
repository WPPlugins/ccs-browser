/* CCSBrowser: dependency-free admin application. Attachment metadata uses WordPress core REST. */
(() => {
  'use strict';
  const root = document.getElementById('ccs-browser');
  const config = window.ccsBrowserConfig;
  if (!root || !config) return;
  const icons = {
    grid: '<rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/>',
    inspector: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M14 4v16m3-11h1m-1 4h1"/>',
    column: '<rect x="3" y="4" width="18" height="16" rx="2"/><path d="M9 4v16M15 4v16"/>',
    chevron: '<path d="m9 5 7 7-7 7"/>',
    more: '<path d="M5 12h.1m6.9 0h.1m6.9 0h.1" stroke-width="3"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    list: '<path d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"/>',
    document: '<path d="M14 2H5v20h14V7ZM14 2v5h5M8 12h8M8 16h6"/>',
    arrow: '<path d="M7 17 17 7M7 7h10v10"/>',
  };
  const coreIcons = {recent:'clock',image:'format-image',video:'format-video',audio:'format-audio',
    document:'media-document',smart:'saved',tag:'tag',duplicates:'admin-page',trash:'trash',filter:'filter',upload:'upload',search:'search',folder:'portfolio',star:'star-filled'};
  const icon = name => coreIcons[name]
    ? `<span class="dashicons dashicons-${coreIcons[name]}" aria-hidden="true"></span>`
    : `<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round">${icons[name] || icons.document}</svg>`;
  const esc = value => String(value ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const safeUrl = value => { if (!value) return ''; try { const url = new URL(value, location.href); return ['http:', 'https:'].includes(url.protocol) ? esc(url.href) : ''; } catch { return ''; } };
  const kind = item => ['image', 'video', 'audio'].find(type => item.mime.startsWith(type + '/')) || 'document';
  const bytes = value => value === null ? 'Unavailable' : value < 1024 ? `${value} B` : value < 1048576 ? `${(value / 1024).toFixed(1)} KB` : `${(value / 1048576).toFixed(1)} MB`;
  const date = value => new Intl.DateTimeFormat(undefined, {month:'short', day:'numeric', year:'numeric'}).format(new Date(value));
  const categories = [['all','All Media','grid'], ['recent','Recent Uploads','recent'], ['image','Images','image'], ['video','Videos','video'], ['audio','Audio','audio'], ['document','Documents','document']];
  const extension = window.ccsbWorkspaceExtension;
  delete window.ccsbWorkspaceExtension;
  Object.assign(icons, extension?.icons);
  const views = [['grid','Grid'], ['list','List'], ['column','Column'], ...(extension?.views || [])];
  const {masthead,prefs,savePrefs,routeItem,api,bindAppearance} = window.ccsbWorkspaceServices({config,esc,safeUrl});
  delete window.ccsbWorkspaceServices;
  const clamp = (number, min, max) => Math.min(max, Math.max(min, Number(number) || min));
  const state = {items:[], selected:new Set(), category:'all', folder:0, search:'', sort:'newest',
    filters:{}, match:'all', scope:'current', smart:0, savedScope:{},
    focusedMedia:0, view:views.some(([id]) => id === prefs.view) ? prefs.view : 'grid', page:1, pages:0, total:0,
    loading:false, dirty:false, saving:false, uploading:false, anchor:null, preview:null, controller:null,
    error:'', retryAppend:false, notice:'', metricsPending:false};
  let mobile;
  const columns = new Map();
  const columnRequests = new Map();
  let horizontalScroll = 0;
  let revealColumn = false;
  const browsingLandmark = config.embedded ? 'section' : 'main';
  root.innerHTML = `
    ${masthead}
    <div class="ccsb-toolbar" role="toolbar" aria-label="Media controls">
      <label class="ccsb-search">${icon('search')}<input type="search" aria-label="Search media" placeholder="Search your media…" maxlength="200" autocomplete="off"></label>
      ${extension?.markup.toolbar(icon) || ''}
      <div class="ccsb-toolbar-tools"></div>
      <button type="button" class="ccs-control ccsb-trash-tool" data-trash-selection aria-label="Move selected media to Trash" title="Move selected media to Trash" disabled>${icon('trash')}</button>
      <button class="ccsb-upload ccsb-primary ccs-control ccs-control-primary" type="button">${icon('upload')} <span data-upload-label>Upload media</span></button>
      <input id="ccsb-file-input" type="file" multiple hidden aria-label="Choose media to upload">
    </div>
    <div class="ccsb-workspace">
      <button type="button" class="ccsb-sidebar-tab" data-sidebar-tab aria-controls="ccsb-sidebar" aria-expanded="true" aria-label="Retract navigation">${icon('chevron')}</button>
      <nav class="ccsb-sidebar" id="ccsb-sidebar" aria-label="Media categories">
        <div class="ccsb-nav-label">LIBRARY</div>
        ${categories.map(([value,label,symbol]) => `<button type="button" data-category="${value}" ${value === 'all' ? 'aria-current="page"' : ''}>${icon(symbol)}<span>${label}</span></button>`).join('')}
        <div class="ccsb-organize"><div class="ccsb-nav-label">YOUR WORKSPACE</div>
          ${extension?.markup.favorites(icon) || ''}
          <button type="button" data-category="unorganized" data-drop-folder="0">${icon('folder')} Unorganized</button>
          ${extension?.markup.beforeTree(icon) || ''}
          <div class="ccsb-tree-heading"><span>FOLDERS</span>${config.canManage ? `<button type="button" data-new-folder aria-label="New folder" title="New folder">${icon('plus')}</button>` : ''}</div>
          <div class="ccsb-folder-tree" aria-label="Folder tree"></div>
          ${extension?.markup.afterTree(icon) || ''}
          <button type="button" data-open-trash>${icon('trash')}<span>Media Trash</span></button>
        </div>
        <a class="ccsb-native" href="${safeUrl(config.libraryUrl)}">WordPress Media Library ${icon('arrow')}</a>
      </nav>
      <${browsingLandmark} class="ccsb-main" aria-label="Media browser">
        <div class="ccsb-browse-header">
          <div class="ccsb-browser-toolbar"><h1>All Media</h1><span class="ccsb-subtitle"></span><button type="button" data-clear-focus hidden>Show all media here</button><div class="ccsb-display-controls"><label><span class="ccsb-sr">Sort media</span><select aria-label="Sort media"><option value="newest">Newest first</option><option value="oldest">Oldest first</option><option value="title_asc">Title: A–Z</option><option value="title_desc">Title: Z–A</option><option value="name_asc">Name: A–Z</option><option value="name_desc">Name: Z–A</option><option value="type_asc">Type: A–Z</option><option value="type_desc">Type: Z–A</option><option value="size_asc">Smallest first</option><option value="size_desc">Largest first</option></select></label><div class="ccsb-view" role="group" aria-label="Media view">${views.map(([id,name]) => `<button type="button" data-view="${id}" aria-label="${name} view" title="${name} view">${icon(id)}</button>`).join('')}</div><button type="button" class="ccsb-inspector-toggle" data-inspector-toggle aria-controls="ccsb-inspector" aria-expanded="true" aria-label="Hide inspector">${icon('inspector')}<span>Inspector</span></button></div></div>
          <div class="ccsb-browse-context">
            <nav class="ccsb-breadcrumb" aria-label="Folder path" hidden></nav>
            <div class="ccsb-selection-bar">
          <label><input type="checkbox" id="ccsb-select-all"> Select displayed</label>
          <button type="button" data-bulk aria-haspopup="menu" hidden>Organize selection ${icon('more')}</button>
          <label class="ccsb-thumb-control">Thumbnail size <input type="range" min="110" max="240" step="5" value="${clamp(prefs.thumbnail || 145,110,240)}" aria-label="Thumbnail size"></label>
            </div>
          </div>
          ${extension?.markup.criteria || ''}
        </div>
        <div class="ccsb-metrics-status" role="status" hidden>${esc(wp.i18n.__( 'Indexing size and dimensions. Results may change.', 'ccs-browser' ))} <button type="button" data-recheck-index>${esc(wp.i18n.__( 'Check again', 'ccs-browser' ))}</button></div>
        <div class="ccsb-scroll"><div class="ccsb-items" role="list" aria-label="Media files"></div><div class="ccsb-load-area"><button type="button" class="ccsb-load">Load more</button></div></div>
      </${browsingLandmark}>
      <button type="button" class="ccsb-inspector-tab" data-inspector-tab aria-controls="ccsb-inspector" aria-expanded="true" aria-label="Retract inspector">${icon('chevron')}</button>
      <aside class="ccsb-inspector" id="ccsb-inspector" aria-label="Media inspector">
        <button type="button" class="ccsb-inspector-resize" data-inspector-resize aria-label="Resize inspector" title="Drag to resize or use Left and Right">⋮</button>
        <div class="ccsb-panel-heading">Inspector <button type="button" data-inspector-close aria-label="Collapse inspector">×</button></div><div class="ccsb-inspector-content"></div>
      </aside>
    </div>
    <footer class="ccsb-status"><span class="ccsb-count"></span><span class="ccsb-feedback ccs-notice" role="status" aria-live="polite"></span><span class="ccsb-footer-brand"><span class="ccsb-local">WordPress media</span><span class="ccs-brand-signature">Ephesians 2:10</span></span></footer><div class="ccsb-context" role="menu" aria-label="Actions" hidden></div><dialog class="ccsb-dialog" aria-labelledby="ccsb-dialog-heading"></dialog>
    ${extension?.markup.dialogs || ''}`;
  bindAppearance(root);
  const $ = selector => root.querySelector(selector);
  $('.ccsb-toolbar-tools').append($('.ccsb-display-controls'));
  const itemsNode = $('.ccsb-items');
  const tools = extension?.connect({
    root, state, prefs, savePrefs, config, api, routeItem, esc, icon, safeUrl, kind, bytes, date, feedback,
    renderItems, load, searchReload, openSmart, discard, select, emptyView, folderShelf, card,
    folders:()=>workspace.folders(), path:id=>workspace.path(id),
    refresh:async () => {
      if (state.dirty || state.saving) return;
      inspector.invalidate();
      try { await workspace.read(); } catch (error) { feedback(error.message, true); }
      columnRequests.forEach(controller => controller.abort()); columnRequests.clear(); columns.clear();
      await load(false, true);
    },
  });
  const inspector = tools?.inspector || window.ccsbBasicInspector({root, state, prefs, config, api, routeItem,
    esc, icon, safeUrl, kind, bytes, date, feedback, renderItems});
  delete window.ccsbBasicInspector;
  const advanced = tools?.advanced || {
    active:()=>false, render() {}, clear() { state.search = ''; $('.ccsb-search input').value = ''; },
  };
  const workspace = window.ccsbWorkspace({root, config, state, icon, esc, api, feedback, discard,
    refresh: organizationChanged, open:openFolder, prefs, savePrefs, lookup:lookupMedia,
    properties:(id,origin)=>mobile?.properties(id,origin),
    extraActions:tools?.extraActions, folderExtras:tools?.folderExtras, organization:extension?.organization});
  if (!tools) window.ccsbStandardUpload({root, state, config, api, discard, feedback, reload:()=>load(false,true)});
  delete window.ccsbStandardUpload;
  delete window.ccsbWorkspace;
  const mediaTrash=window.ccsbMediaTrash({root, config, api, esc, icon, safeUrl, discard,
    selected:()=>[...state.selected].filter(id=>lookupMedia(id)?.deletable),
    refresh:async ids=>{
      if (state.dirty || state.saving) return;
      ids.forEach(id=>state.selected.delete(id));
      if (ids.includes(state.focusedMedia)) state.focusedMedia=0;
      if (ids.includes(state.preview)) state.preview=null;
      inspector.invalidate?.();
      columnRequests.forEach(controller=>controller.abort());
      columnRequests.clear(); columns.clear();
      try { await workspace.read(); } catch (error) { feedback(error.message,true); }
      await load(false,true);
    },
  });
  delete window.ccsbMediaTrash;
  const drawers=window.ccsbDrawers({root,prefs,savePrefs,inspector:{
    busy:()=>state.saving, reveal:()=>inspector.render(), preview:()=>inspector.render(false,true),
  }});
  delete window.ccsbDrawers;
  mobile=window.ccsbMobileWorkspace({root,config,prefs,state,workspace,itemsNode,esc,icon,kind,bytes,date,safeUrl,
    drawers,renderItems,renderInspector,load,openFolder,openCategory,searchReload,discard,status});
  root.style.setProperty('--ccsb-thumb-size', clamp(prefs.thumbnail || 145,110,240) + 'px');
  function feedback(message, error = false) {
    state.notice = message;
    $('.ccsb-feedback').textContent = message;
    $('.ccsb-feedback').classList.toggle('ccsb-error', error);
    $('.ccsb-feedback').classList.toggle('ccs-notice-error', error);
  }
  function status() {
    const currentFolder = workspace.folder(state.folder);
    const count = currentFolder ? currentFolder.folderCount + ' folders · ' + currentFolder.mediaCount + ' media' : state.total + ' media';
    const searchContext = advanced.active() ? ' · ' + state.resultLabel + ' · ' + state.scopeLabel
      : state.category === 'recent' ? ' · Last 30 days' : '';
    $('.ccsb-subtitle').textContent = count + searchContext;
    $('[data-clear-focus]').hidden = !state.focusedMedia;
    $('.ccsb-metrics-status').hidden = !state.metricsPending;
    $('[data-recheck-index]').disabled = state.loading;
    $('.ccsb-count').textContent = `${state.items.length} of ${state.total} items · ${state.selected.size} selected`;
    const all = $('#ccsb-select-all');
    all.checked = state.items.length > 0 && state.selected.size === state.items.length;
    all.indeterminate = state.selected.size > 0 && state.selected.size < state.items.length;
    all.disabled = !state.items.length || state.loading;
    $('.ccsb-load-area').hidden = (state.view === 'column' && !mobile?.active() || tools?.view?.id === state.view);
    $('.ccsb-load').hidden = state.error ? !state.items.length : state.page >= state.pages;
    $('.ccsb-thumb-control').hidden = state.view !== 'grid';
    $('[data-bulk]').hidden = !state.selected.size;
    $('.ccsb-load').disabled = state.loading;
    $('.ccsb-load').textContent = state.loading ? 'Loading…' : state.error ? 'Retry loading' : `Load more (${state.total - state.items.length} remaining)`;
    root.querySelectorAll('[data-view]').forEach(button => button.setAttribute('aria-pressed', String(button.dataset.view === state.view)));
    mobile?.sync();
    mediaTrash.sync();
  }
  function discard() {
    if (state.saving) { feedback('Please wait for the metadata save to finish.'); return false; }
    if (state.dirty && !window.confirm('Discard unsaved metadata changes?')) return false;
    state.dirty = false;
    return true;
  }
  function collection(folder, page, signal, ancestor = false) {
    const url = new URL(config.collectionUrl);
    const active = !ancestor && advanced.active();
    const criteria = active ? advanced.criteria() : null;
    const category = folder ? 'all' : ancestor ? 'unorganized' : active ? 'all' : state.category;
    const search = ancestor ? '' : state.search;
    const folderParam = !active && folder ? {folder} : {};
    Object.entries({page, per_page:48, category, search, sort:state.sort, ...folderParam,
      ...(criteria ? {criteria:JSON.stringify(criteria)} : {}), ...(!ancestor && state.focusedMedia ? {include:state.focusedMedia} : {})})
      .forEach(([key,value]) => url.searchParams.set(key,value));
    return api(url, {signal});
  }
  function rememberActive() {
    if (state.loading || state.error || advanced.active() || state.focusedMedia || state.category !== 'all' || !state.folder) return;
    columns.set(state.folder, {items:state.items, total:state.total, pages:state.pages, page:state.page});
    if (columns.size > 48) {
      const ancestors = new Set(workspace.path(state.folder).map(folder => folder.id));
      for (const id of columns.keys()) {
        if (!ancestors.has(id) && id !== 0) { columns.delete(id); break; }
      }
    }
  }
  function saveNavigation() {
    prefs.folder = state.folder;
    prefs.category = state.category;
    savePrefs();
  }
  function updateNavigation() {
    const path = workspace.path(state.folder);
    const category = categories.find(([id]) => id === state.category)?.[1] ||
      ({favorites:'Favorites',unorganized:'Unorganized'})[state.category] || 'All Media';
    const title = $('.ccsb-main h1');
    title.textContent = state.smart ? advanced.smartName(state.smart) : path.at(-1)?.name || category;
    title.title = title.textContent;
    if (advanced.active()) {
      const scope = advanced.criteria().scope;
      state.resultLabel = state.smart ? 'Smart Folder results' : 'Search results';
      state.scopeLabel = scope.folder ? (workspace.folder(scope.folder)?.name || 'Deleted folder') :
        scope.category ? (categories.find(([id])=>id===scope.category)?.[1] || scope.category) : 'Entire library';
    }
    advanced.render();
    root.querySelectorAll('[data-category]').forEach(button => {
      if (!state.smart && !state.folder && button.dataset.category === state.category) button.setAttribute('aria-current','page');
      else button.removeAttribute('aria-current');
    });
    const crumb = $('.ccsb-breadcrumb');
    crumb.hidden = !path.length;
    crumb.innerHTML = path.length ? '<button type="button" data-root data-drop-folder="0">Library</button>' + path.map(folder =>
      `${icon('chevron')}<button type="button" data-folder="${folder.id}" data-drop-folder="${folder.id}" title="${esc(folder.name)}" ${folder.id === state.folder ? 'aria-current="page"' : ''}>${esc(folder.name)}</button>`).join('') : '';
    if (path.length) crumb.scrollLeft = crumb.scrollWidth;
    workspace.renderTree();
  }
  function organizationChanged(result, reloadMedia) {
    if (result?.removed) columns.delete(result.removed);
    if (result?.removed === state.folder) state.folder = result.parent;
    if (state.folder && !workspace.folder(state.folder)) state.folder = 0;
    if (reloadMedia) {
      columnRequests.forEach(controller => controller.abort());
      columnRequests.clear(); columns.clear();
      if (!state.dirty && !state.saving) load(false, true);
      else { updateNavigation(); renderItems(); }
    } else {
      updateNavigation(); renderItems(); warmColumns();
    }
    saveNavigation();
  }
  function openFolder(id, focusColumn = false) {
    if (!workspace.folder(id) || !discard()) return;
    if (state.folder === id && !advanced.active() && !state.focusedMedia) {
      if (focusColumn) focusColumnStart(workspace.path(id).length);
      return;
    }
    mobile?.beforeNavigate();
    rememberActive();
    state.folder = id; state.category = 'all'; state.notice = ''; state.focusedMedia = 0;
    advanced.clear();
    if (!mobile?.keep()) state.selected.clear();
    state.anchor = null; state.preview = null;
    mobile?.afterNavigate();
    workspace.disclose(id);
    saveNavigation();
    revealColumn = true;
    if (!state.search && !advanced.active() && columns.get(id)?.items && !columns.get(id).error && !columns.get(id).loading) {
      state.controller?.abort();
      Object.assign(state, columns.get(id), {loading:false,error:''});
      updateNavigation(); renderItems(); renderInspector(); warmColumns();
      if (focusColumn) focusColumnStart(workspace.path(id).length);
      return;
    }
    load().then(() => { if (focusColumn && state.folder === id) focusColumnStart(workspace.path(id).length); });
  }
  async function load(append = false, preserve = false) {
    state.controller?.abort();
    const controller = new AbortController();
    state.controller = controller;
    const requestedFolder = state.folder;
    state.loading = true; state.error = ''; state.metricsPending = false; state.retryAppend = append;
    const keepSelection=mobile?.keep();
    const previous = preserve ? new Set(state.selected) : new Set();
    if (!append) {
      state.items = [];
      if (!keepSelection) state.selected.clear();
      state.anchor = null;
      if (!preserve) state.preview = null;
      state.total = 0; state.pages = 0; state.page = 1;
      renderInspector();
    }
    updateNavigation(); renderItems(); warmColumns();
    try {
      const data = await collection(requestedFolder, append ? state.page + 1 : 1, controller.signal);
      if (controller.signal.aborted) return;
      const known = new Set(state.items.map(item => item.id));
      state.items = append ? [...state.items, ...data.items.filter(item => !known.has(item.id))] : data.items;
      state.metricsPending = Boolean(data.metricsPending);
      state.total = data.total; state.pages = data.pages; state.page = data.page;
      if (state.focusedMedia && !data.items.length) {
        state.focusedMedia = 0;
        await load();
        feedback('This CCSBrowser destination is unavailable.', true);
        return;
      }
      if (state.focusedMedia && data.items.some(item=>item.id === state.focusedMedia)) {
        state.selected = new Set([state.focusedMedia]);
        state.anchor = state.preview = state.focusedMedia;
        renderInspector();
      } else if (preserve && !keepSelection) {
        state.selected = new Set(state.items.filter(item => previous.has(item.id)).map(item => item.id));
        renderInspector();
      }
      if (!state.notice || !preserve && !state.notice.startsWith('Uploaded')) feedback(`${data.total} ${data.total === 1 ? 'item' : 'items'} in this view`);
    } catch (error) {
      if (error.name === 'AbortError') return;
      if (error.status === 404 && requestedFolder) {
        try { await workspace.read(); } catch {}
        if (controller.signal.aborted) return;
        state.folder = 0; saveNavigation(); load(); return;
      }
      state.error = error.message; feedback(error.message, true);
    } finally {
      if (state.controller === controller) {
        state.loading = false; rememberActive(); renderItems();
      }
    }
  }
  async function loadAncestor(id, append = false) {
    const current = columns.get(id);
    if (columnRequests.has(id) || (current && !current.error && !append)) return;
    const controller = new AbortController();
    columnRequests.set(id, controller);
    columns.set(id, {...current, loading:true, error:''});
    if (append) renderItems();
    try {
      const data = await collection(id, append ? current.page + 1 : 1, controller.signal, true);
      if (controller.signal.aborted) return;
      if (append) data.items = [...current.items, ...data.items.filter(item => !current.items.some(existing => existing.id === item.id))];
      columns.set(id, data);
    } catch (error) {
      if (controller.signal.aborted) return;
      columns.set(id, {...current, error:error.message});
    } finally {
      if (columnRequests.get(id) === controller) {
        columnRequests.delete(id);
        if (state.view === 'column' && (advanced.active() || state.folder && id !== state.folder)) renderItems();
      }
    }
  }
  function warmColumns() {
    if (mobile?.active() || state.view !== 'column' || (!state.folder && !advanced.active())) return;
    const container = itemsNode.querySelector('.ccsb-columns');
    if (!container) return;
    const bounds = container.getBoundingClientRect();
    for (const column of container.children) {
      const id = Number(column.dataset.columnFolder);
      const rect = column.getBoundingClientRect();
      if (!column.hasAttribute('data-search-results') && (id !== state.folder || advanced.active()) && !columns.has(id) && rect.right > bounds.left && rect.left < bounds.right) {
        loadAncestor(id);
      }
    }
  }
  function thumbnail(item) {
    return `<span class="ccsb-thumb ccsb-kind-${kind(item)}">${item.thumbnail ? `<img src="${safeUrl(item.thumbnail)}" alt="" loading="lazy" decoding="async">` : `${icon(kind(item))}<span>${esc(item.filename.split('.').pop().toUpperCase())}</span>`}</span>`;
  }
  function card(item, active = true) {
    const selected = active && state.selected.has(item.id);
    return `<div role="listitem" class="ccsb-item ${selected ? 'is-selected' : ''}"><button type="button" class="ccsb-card" data-id="${item.id}" draggable="${item.editable}" aria-pressed="${selected}" aria-label="Inspect ${esc(item.filename)}">${thumbnail(item)}<span class="ccsb-file-name" title="${esc(item.filename)}">${esc(item.filename)}${item.favorite ? `<span class="ccsb-favorite-indicator" title="Favorite">${icon('star')}</span>` : ''}</span><span class="ccsb-file-type">${esc(item.mime.split('/').pop().toUpperCase())}</span><span class="ccsb-file-size">${bytes(item.size)}</span><span class="ccsb-file-date">${esc(date(item.date))}</span></button>${active ? `<input class="ccsb-check" type="checkbox" data-select="${item.id}" aria-label="Select ${esc(item.filename)}" ${selected ? 'checked' : ''}><button type="button" class="ccsb-more" data-file-menu="${item.id}" aria-label="Actions for ${esc(item.filename)}" aria-haspopup="menu">${icon('more')}</button>` : `<button type="button" class="ccsb-more" data-file-menu="${item.id}" aria-label="Actions for ${esc(item.filename)}" aria-haspopup="menu">${icon('more')}</button>`}</div>`;
  }
  function emptyView() {
    if (state.loading) return '<div class="ccsb-empty"><span class="ccsb-spinner"></span><h2>Gathering your media…</h2></div>';
    if (state.error) return `<div class="ccsb-empty">${icon('document')}<h2>Couldn’t load your library</h2><p>${esc(state.error)}</p><button type="button" data-retry>Try again</button></div>`;
    return `<div class="ccsb-empty">${icon(state.folder ? 'folder' : 'search')}<h2>${advanced.active() ? 'No matching media' : state.folder ? 'This folder is empty' : state.category === 'favorites' ? 'No favorites yet' : 'A little room for creativity'}</h2><p>${advanced.active() ? 'Adjust your search criteria or reset the search.' : state.folder ? 'Move media here or create a subfolder.' : state.category === 'favorites' ? 'Add favorites from a file’s actions menu.' : 'Upload files or choose another category to get started.'}</p></div>`;
  }
  function folderShelf() {
    if (advanced.active() || state.category !== 'all') return '';
    const children = workspace.children(state.folder);
    return children.length ? `<div class="ccsb-folder-shelf" aria-label="Folders">${children.map(folder=>mobile?.active()?
      `<div class="ccsb-touch-folder-tile">${workspace.button(folder)}<button type="button" data-folder-menu="${folder.id}" aria-label="Actions for ${esc(folder.name)}" aria-haspopup="menu">${icon('more')}</button></div>`:
      workspace.button(folder)).join('')}</div>` : '';
  }
  const sortHeaders = [['Name','name_asc','name_desc'],['Type','type_asc','type_desc'],['Size','size_asc','size_desc'],['Uploaded','newest','oldest']];
  function listHeader() {
    return `<div class="ccsb-list-head">${sortHeaders.map(([label,first,second]) => {
      const active = [first,second].includes(state.sort);
      const ascending = state.sort === first && first !== 'newest' || state.sort === 'oldest';
      return `<button type="button" data-sort="${state.sort === first ? second : first}" aria-label="Sort by ${label}${active ? (ascending ? ', ascending' : ', descending') : ''}">${label} ${active ? (ascending ? '↑' : '↓') : ''}</button>`;
    }).join('')}</div>`;
  }
  function lookupMedia(id) {
    return state.items.find(item => item.id === id) || mobile?.lookup(id) ||
      [...columns.values()].flatMap(level => level.items || []).find(item => item.id === id);
  }
  function activeData() {
    const {items, page, pages, loading, error} = state;
    return {items, page, pages, loading, error};
  }
  function renderColumns() {
    const path = workspace.path(state.folder);
    const levels = [0, ...path.map(folder => folder.id)];
    const searching = advanced.active();
    if (searching) levels.push(-1);
    const label = state.folder || searching ? 'Library' : $('.ccsb-main h1').textContent;
    return `<div class="ccsb-columns" aria-label="Folder columns">${levels.map((id, index) => {
      const active = index === levels.length - 1;
      const level = active ? activeData() : columns.get(id) || {loading:true};
      const children = id === -1 ? [] : id || searching || state.category === 'all' || state.category === 'unorganized' ? workspace.children(id) : [];
      const width = clamp(prefs.widths?.[index] || 222, 155, 470);
      const name = id === -1 ? state.resultLabel || 'Search results' : id ? workspace.folder(id)?.name || 'Folder' : label;
      const rows = level.items || [];
      return `<section class="ccsb-column" data-column="${index}" data-column-folder="${id}" ${id === -1 ? 'data-search-results' : ''} aria-label="${esc(name)} column" style="--ccsb-column-width:${width}px">
        <header><span title="${esc(name)}">${esc(name)}</span><button type="button" class="ccsb-column-size" data-resize="${index}" aria-label="Resize column ${esc(name)}" title="Drag to resize or use Left and Right">⋮</button></header>
        <div class="ccsb-column-scroll">
        ${children.length || rows.length ? `<div role="list">${children.map(folder => `<div role="listitem">${workspace.button(folder, levels[index+1] === folder.id, 'column')}</div>`).join('')}
        ${rows.map(item => card(item, active)).join('')}</div>` : ''}
        ${level.loading && !rows.length ? '<p class="ccsb-column-note" role="status">Loading media…</p>' : ''}
        ${!children.length && !rows.length && !level.loading && !level.error ? `<p class="ccsb-column-note">${id === -1 ? 'No matching media' : 'No items here'}</p>` : ''}
        ${level.error ? `<p class="ccsb-column-note" role="status">${esc(level.error)}</p>` : ''}
        ${level.error || level.page < level.pages ? `<button type="button" class="ccsb-column-load" data-column-more="${index}" ${level.loading ? 'disabled' : ''}>${level.error ? 'Try again' : 'Load more'}</button>` : ''}</div>
      </section>`;
    }).join('')}</div>`;
  }
  function focusColumnStart(index) {
    const column = itemsNode.querySelector(`[data-column="${index}"]`);
    (column?.querySelector('[data-folder],[data-id]') || column?.querySelector('[data-resize]'))?.focus();
  }
  function renderItems(focusId) {
    const viewChanged = !itemsNode.classList.contains('ccsb-' + state.view);
    const hadFocus = itemsNode.contains(document.activeElement);
    const active = hadFocus ? document.activeElement : null;
    const focusedFile = active?.dataset.id;
    const focusedFolder = active?.dataset.folder;
    const focusedDescription = active?.getAttribute('aria-label');
    const focusedColumn = active?.closest('[data-column]')?.dataset.column;
    const oldColumns = itemsNode.querySelector('.ccsb-columns');
    const columnScrolls = new Map([...itemsNode.querySelectorAll('[data-column-folder]')].map(node => [node.dataset.columnFolder, node.querySelector('.ccsb-column-scroll').scrollTop]));
    if (oldColumns) horizontalScroll = oldColumns.scrollLeft;
    const viewScroll = tools?.view?.scroll(itemsNode);
    const sequential=state.view==='column' && mobile?.active();
    itemsNode.className = `ccsb-items ccsb-${state.view}${sequential?' ccsb-touch-hierarchy ccsb-list':''}`;
    $('.ccsb-main').dataset.viewMode = sequential?'list':state.view;
    if (viewChanged) $('.ccsb-scroll').scrollTop = 0;
    itemsNode.setAttribute('aria-busy', String(state.loading));
    itemsNode.setAttribute('role', 'region');
    if (state.view === 'column' && !sequential) {
      itemsNode.innerHTML = renderColumns();
      const container = itemsNode.querySelector('.ccsb-columns');
      container.scrollLeft = horizontalScroll;
      container.querySelectorAll('[data-column-folder]').forEach(node => {
        node.querySelector('.ccsb-column-scroll').scrollTop = columnScrolls.get(node.dataset.columnFolder) || 0;
      });
      container.addEventListener('scroll', warmColumns, {passive:true});
      if (revealColumn || viewChanged) {
        container.scrollLeft = container.scrollWidth;
        revealColumn = false;
      }
    } else if (state.view === tools?.view?.id) {
      tools.view.render(itemsNode, viewScroll);
    } else {
      const folders = folderShelf();
      itemsNode.innerHTML = folders + (state.items.length
        ? (state.view === 'list' ? listHeader() : '') +
          `<div class="ccsb-file-entries" role="list" aria-label="Files">${state.items.map(item => card(item)).join('')}</div>`
        : folders && !state.loading && !state.error ? '' : emptyView());
    }
    status();
    warmColumns();
    const scope = focusedColumn === undefined ? itemsNode : itemsNode.querySelector(`[data-column="${focusedColumn}"]`) || itemsNode;
    const target = focusId ? [...itemsNode.querySelectorAll(`[data-id="${focusId}"]`)].at(-1)
      : focusedFile ? scope.querySelector(`[data-id="${focusedFile}"]`)
      : focusedFolder ? scope.querySelector(`[data-folder="${focusedFolder}"]`)
      : focusedDescription && [...scope.querySelectorAll('[aria-label]')].find(node => node.getAttribute('aria-label') === focusedDescription);
    target?.focus({preventScroll:true});
    if (focusId && state.view === tools?.view?.id) tools.view.reveal(target);
  }
  function select(id, multi = false, range = false) {
    if (!discard()) { renderItems(id); return; }
    state.preview = id;
    if (range && state.anchor !== null && state.items.some(item => item.id === state.anchor)) {
      const from = state.items.findIndex(item => item.id === state.anchor);
      const to = state.items.findIndex(item => item.id === id);
      if (!multi) state.selected.clear();
      state.items.slice(Math.min(from,to), Math.max(from,to)+1).forEach(item => state.selected.add(item.id));
    } else if (multi) {
      state.selected.has(id) ? state.selected.delete(id) : state.selected.add(id);
      state.anchor = id;
    } else { state.selected = new Set([id]); state.anchor = id; }
    renderItems(id); renderInspector();
  }
  function renderInspector(force=false,preview=false) { inspector.render(force,preview); }
  function openCategory(category) {
    if (!discard()) return;
    if (mobile?.active() && !state.folder && state.category===category) {
      if (!root.classList.contains('ccsb-sidebar-hidden')) $('[data-sidebar-tab]').click();
      if (state.search || advanced.active()) {advanced.clear();searchReload(true);}
      return;
    }
    mobile?.beforeNavigate();
    rememberActive();
    state.folder = 0; state.category = category; state.notice = ''; state.focusedMedia = 0;
    advanced.clear();
    mobile?.afterNavigate();
    if (state.view === 'column') revealColumn = true;
    saveNavigation(); load();
  }
  function searchReload(preserve = false) {
    state.focusedMedia = 0;
    revealColumn = true;
    state.notice = '';
    if (preserve) {
      columnRequests.forEach(controller=>controller.abort());
      columnRequests.clear(); columns.clear();
    }
    return load(false,preserve);
  }
  function openSmart(entry) {
    rememberActive();
    advanced.applySaved(entry);
    return searchReload();
  }
  function setSort(sort) {
    const control = $('.ccsb-display-controls select');
    if (!discard()) { control.value = state.sort; return; }
    rememberActive();
    state.sort = sort; control.value = sort; state.notice = '';
    columnRequests.forEach(controller => controller.abort()); columnRequests.clear(); columns.clear();
    load(false, true);
  }
  async function pickColumnFile(button, multi, range) {
    const mediaId = Number(button.dataset.id);
    const column = button.closest('[data-column-folder]');
    const id = Number(column?.dataset.columnFolder || 0);
    if (!column || column.hasAttribute('data-search-results') || (id === state.folder && !advanced.active())) { select(mediaId, multi, range); return; }
    if (!discard()) return;
    const level = columns.get(id);
    if (!level?.items?.some(item => item.id === mediaId)) return;
    rememberActive();
    state.controller?.abort();
    state.folder = id; state.category = id ? 'all' : 'unorganized'; state.focusedMedia = 0;
    advanced.clear();
    Object.assign(state, level, {loading:false,error:'',selected:new Set(),anchor:null,preview:null});
    workspace.disclose(id); saveNavigation(); updateNavigation(); select(mediaId);
  }
  root.addEventListener('click', event => {
    const nav = event.target.closest('[data-category]');
    if (nav) openCategory(nav.dataset.category);
    if (event.target.closest('[data-root]')) openCategory('all');
    const folder = event.target.closest('[data-folder]');
    if (folder) openFolder(Number(folder.dataset.folder));
    const view = event.target.closest('[data-view]');
    if (view && state.view !== view.dataset.view) {
      state.view = prefs.view = view.dataset.view;
      savePrefs(); renderItems(); warmColumns();
    }
    const sort = event.target.closest('[data-sort]');
    if (sort) setSort(sort.dataset.sort);
    const card = event.target.closest('[data-id]');
    if (card) {
      if(mobile?.active()) mobile.activate(Number(card.dataset.id),card);
      else pickColumnFile(card, event.metaKey || event.ctrlKey, event.shiftKey);
    }
    if (event.target.closest('[data-retry]')) load(state.retryAppend);
    const more = event.target.closest('[data-column-more]');
    if (more) {
      const id = Number(more.closest('[data-column-folder]').dataset.columnFolder);
      if (id === -1 || id === state.folder && !advanced.active()) load(state.error ? state.retryAppend : true);
      else loadAncestor(id, !!columns.get(id)?.items?.length);
    }
    if (event.target.closest('[data-retry-tree]')) workspace.read().then(() => {
      organizationChanged(null, false); feedback('Folders refreshed.');
    }).catch(error => feedback(error.message, true));
  });
  $('.ccsb-thumb-control input').addEventListener('input', event => {
    prefs.thumbnail = Number(event.target.value);
    root.style.setProperty('--ccsb-thumb-size', prefs.thumbnail + 'px'); savePrefs();
  });
  function resizeColumn(index, width) {
    const column = itemsNode.querySelector(`[data-column="${index}"]`);
    if (!column) return;
    prefs.widths ||= {};
    prefs.widths[index] = clamp(width,155,470);
    const container = column.parentElement;
    const atEnd = container.scrollWidth - container.scrollLeft - container.clientWidth < 3;
    column.style.setProperty('--ccsb-column-width', prefs.widths[index] + 'px');
    if (atEnd) container.scrollLeft = container.scrollWidth;
  }
  itemsNode.addEventListener('pointerdown', event => {
    const handle = event.target.closest('[data-resize]');
    if (!handle || event.button !== 0) return;
    const index = Number(handle.dataset.resize), startX = event.clientX;
    const width = handle.closest('[data-column]').getBoundingClientRect().width;
    handle.setPointerCapture(event.pointerId);
    const move = next => resizeColumn(index, width + next.clientX - startX);
    function finish() { handle.removeEventListener('pointermove', move); savePrefs(); }
    handle.addEventListener('pointermove', move);
    handle.addEventListener('pointerup', finish, {once:true});
    handle.addEventListener('lostpointercapture', finish, {once:true});
  });
  itemsNode.addEventListener('change', event => {
    if (event.target.matches('[data-select]')) select(Number(event.target.dataset.select), true);
  });
  function selectAll() {
    if (!discard()) { status(); return; }
    state.selected = state.selected.size === state.items.length ? new Set() : new Set(state.items.map(item => item.id));
    renderItems(); renderInspector();
  }
  $('#ccsb-select-all').addEventListener('change', selectAll);
  let searchTimer;
  $('.ccsb-search input').addEventListener('input', event => {
    clearTimeout(searchTimer);
    searchTimer = setTimeout(() => {
      if (!discard()) { event.target.value = state.search; return; }
      rememberActive();
      state.search = event.target.value.trim();
      searchReload();
    }, 300);
  });
  $('.ccsb-display-controls select').addEventListener('change', event => setSort(event.target.value));
  $('.ccsb-load').addEventListener('click', () => load(true));
  root.addEventListener('keydown', event => {
    if (event.defaultPrevented || event.target.closest('input,textarea,select,dialog,video,audio,object')) return;
    if (mobile?.active() && event.code==='Space' && event.target.matches('[data-id]')) {
      event.preventDefault();mobile.activate(Number(event.target.dataset.id),event.target);return;
    }
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'a' && event.target.closest('[data-id]')) {
      if (mobile?.active()) {
        if (!mobile.keep()) return;
        $('[data-touch-all]').click();
      } else selectAll();
      event.preventDefault(); return;
    }
    if (event.key === 'Escape' && itemsNode.contains(event.target) && discard()) {
      state.selected.clear(); state.preview = null; state.anchor = null; renderItems(); renderInspector(); return;
    }
    if (!['ArrowLeft','ArrowRight','ArrowUp','ArrowDown','Home','End'].includes(event.key) || event.metaKey || event.ctrlKey || event.altKey) return;
    const handle = event.target.closest('[data-resize]');
    if (handle && ['ArrowLeft','ArrowRight'].includes(event.key)) {
      event.preventDefault();
      resizeColumn(Number(handle.dataset.resize), handle.closest('[data-column]').getBoundingClientRect().width + (event.key === 'ArrowRight' ? 16 : -16));
      savePrefs(); return;
    }
    const card = event.target.closest('[data-id]');
    const folder = event.target.closest('[data-folder]');
    if (!itemsNode.contains(event.target) || (!card && !folder)) return;
    event.preventDefault();
    const column = event.target.closest('[data-column]');
    if (column && event.key === 'ArrowLeft') {
      const previous = column.previousElementSibling;
      const parent = previous?.querySelector('[data-folder][aria-pressed="true"]') ||
        previous?.querySelector('[data-folder],[data-id],[data-resize]');
      parent?.focus();
      return;
    }
    if (column && event.key === 'ArrowRight') {
      if (folder) openFolder(Number(folder.dataset.folder), true);
      return;
    }
    if (state.view === tools?.view?.id && tools.view.arrow(event)) return;
    const targets = [...(column || itemsNode).querySelectorAll(card && !column ? '[data-id]' : '[data-folder],[data-id]')];
    const index = targets.indexOf(event.target);
    const entries = itemsNode.querySelector('.ccsb-file-entries');
    const gridWidth = state.view === 'grid' && entries ? Math.max(1, getComputedStyle(entries).gridTemplateColumns.split(' ').length) : 1;
    const delta = {ArrowLeft:-1,ArrowRight:1,ArrowUp:-gridWidth,ArrowDown:gridWidth};
    const next = event.key === 'Home' ? 0 : event.key === 'End' ? targets.length - 1 : clamp(index + delta[event.key],0,targets.length - 1);
    const target = targets[next];
    if (event.shiftKey && target?.dataset.id && (!column || column.hasAttribute('data-search-results') || (!advanced.active() && Number(column.dataset.columnFolder) === state.folder))) {
      if (state.anchor === null && card) state.anchor = Number(card.dataset.id);
      select(Number(target.dataset.id), false, true);
    } else target?.focus();
  });
  $('[data-recheck-index]').addEventListener('click', () => load(false,true));
  $('[data-clear-focus]').addEventListener('click', () => {
    if (!discard()) return;
    state.focusedMedia = 0;
    load(false,true);
  });
  window.addEventListener('beforeunload', event => {
    if (state.dirty || state.saving || state.uploading) { event.preventDefault(); event.returnValue = ''; }
  });
  async function initialize() {
    renderInspector();
    const lists = advanced.load?.();
    const target = config.destination;
    const savedFolder = Number(prefs.folder) || 0;
    const knownCategories = [...categories.map(([id]) => id), ...(extension?.categories || []), 'unorganized'];
    let initialLoad;
    if ((!target || target.type === 'workspace') && !savedFolder && !config.launchError) {
      state.category = knownCategories.includes(prefs.category) ? prefs.category : 'all';
      initialLoad = load();
    } else {
      state.loading = true; renderItems();
    }
    try {
      await workspace.read();
      if (state.controller) { updateNavigation(); renderItems(); return; }
      let linkError = config.launchError;
      if (tools && target?.type === 'smart-folder') {
        await lists;
        if (state.controller) return;
        const smart = advanced.smartFolder(target.id);
        if (smart) {
          state.folder = workspace.folder(smart.criteria.scope?.folder)?.id || 0;
          advanced.applySaved(smart);
        } else linkError = 'This CCSBrowser destination is unavailable.';
      } else if (target?.type === 'folder') {
        state.folder = workspace.folder(target.id)?.id || 0;
        if (!state.folder) linkError = 'This CCSBrowser destination is unavailable.';
      } else if (target?.type === 'attachment') {
        state.folder = workspace.folder(target.folder)?.id || 0;
        state.focusedMedia = target.id;
      } else if (target?.type === 'collection') {
        state.category = target.collection;
      } else if (savedFolder && workspace.folder(savedFolder)) {
        state.folder = savedFolder;
      }
      if (state.folder) workspace.disclose(state.folder);
      revealColumn = Boolean(state.folder || state.smart);
      await load();
      if (linkError) feedback(linkError,true);
    } catch (error) {
      $('.ccsb-folder-tree').innerHTML = '<button type="button" data-retry-tree>Retry folders</button>';
      if (!state.controller) await load();
      else await initialLoad;
      feedback(error.message, true);
    }
  }
  initialize();
})();
