/* Organization controls shared by the four views. The app owns media selection and rendering. */
window.ccsbWorkspace = ({root, config, state, icon, esc, api, feedback, discard, refresh, open, lookup, prefs, savePrefs, extraActions, folderExtras, organization, properties}) => {
  const panel = root.querySelector('.ccsb-folder-tree');
  const dialog = root.querySelector('.ccsb-dialog');
  const menu = root.querySelector('.ccsb-context');
  let folders = [];
  let byId = new Map();
  let siblings = new Map();
  let busy = false;
  let drag = null;
  let menuTrigger = null;
  let treeRequest = 0;
  const expanded = new Set(prefs.expanded || []);
  const tree = {
    folder: id => byId.get(id),
    folders: () => [...folders],
    children: id => siblings.get(id) || [],
    path(id) {
      const result = [], visited = new Set();
      while (byId.has(id) && !visited.has(id)) {
        visited.add(id);
        const folder = byId.get(id);
        result.unshift(folder);
        id = folder.parent;
      }
      return result;
    },
    async read() {
      const request = ++treeRequest;
      const data = await api(config.foldersUrl);
      if (request !== treeRequest) return;
      folders = data.folders;
      byId = new Map(folders.map(folder => [folder.id, folder]));
      siblings = new Map();
      folders.forEach(folder => {
        if (!siblings.has(folder.parent)) siblings.set(folder.parent, []);
        siblings.get(folder.parent).push(folder);
      });
      renderTree();
    },
    disclose(id) {
      tree.path(id).slice(0, -1).forEach(folder => expanded.add(folder.id));
      persistTree();
      renderTree();
    },
    button(folder, active = false, context = 'browser') {
      const count = [folder.folderCount ? folder.folderCount + ' folders' : '', folder.mediaCount + ' media'].filter(Boolean).join(' · ');
      const color = organization?.folderAccent?.(folder) || '#52806a';
      return `<button type="button" class="ccsb-folder-row" data-folder="${folder.id}" data-drop-folder="${folder.id}" data-context="${context}" draggable="${config.canManage}" aria-pressed="${active}" title="${esc(folder.name)} · ${count}"><span class="ccsb-folder-icon" style="color:${color}">${icon('folder')}</span><span class="ccsb-folder-name">${esc(folder.name)}</span><span class="ccsb-folder-count" aria-label="${count}">${folder.folderCount + folder.mediaCount}</span>${context === 'column' ? icon('chevron') : ''}</button>`;
    },
    renderTree,
    moveFiles,
  };
  function persistTree() {
    prefs.expanded = [...expanded].filter(id => byId.has(id));
    savePrefs();
  }
  function renderTree() {
    const focus = panel.contains(document.activeElement) ? document.activeElement.dataset : {};
    const rows = [];
    const stack = tree.children(0).slice().reverse().map(folder => ({folder, depth:0}));
    const visited = new Set();
    while (stack.length) {
      const {folder, depth} = stack.pop();
      if (visited.has(folder.id)) continue;
      visited.add(folder.id);
      const isExpanded = expanded.has(folder.id);
      rows.push(`<div class="ccsb-tree-line" style="--ccsb-depth:${depth}">${folder.folderCount ? `<button type="button" class="ccsb-disclose" data-expand="${folder.id}" aria-label="${isExpanded ? 'Collapse' : 'Expand'} ${esc(folder.name)}" aria-expanded="${isExpanded}">${icon('chevron')}</button>` : '<span class="ccsb-disclose"></span>'}${tree.button(folder, state.folder === folder.id, 'tree')}${config.canManage ? `<button type="button" class="ccsb-more" data-folder-menu="${folder.id}" aria-label="Actions for folder ${esc(folder.name)}" aria-haspopup="menu">${icon('more')}</button>` : ''}</div>`);
      if (isExpanded) tree.children(folder.id).slice().reverse().forEach(child => stack.push({folder:child, depth:depth + 1}));
    }
    panel.innerHTML = rows.join('') || '<p class="ccsb-tree-empty">No folders yet</p>';
    if (focus.expand) panel.querySelector(`[data-expand="${focus.expand}"]`)?.focus({preventScroll:true});
    if (focus.folder) panel.querySelector(`[data-folder="${focus.folder}"]`)?.focus({preventScroll:true});
    if (focus.folderMenu) panel.querySelector(`[data-folder-menu="${focus.folderMenu}"]`)?.focus({preventScroll:true});
  }
  function endpoint(id) {
    const url = new URL(config.foldersUrl);
    if (url.searchParams.has('rest_route')) {
      url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + id);
    } else {
      url.pathname = url.pathname.replace(/\/$/, '') + '/' + id;
    }
    return url;
  }
  function send(url, method, data) {
    return api(url, {method, headers:{'Content-Type':'application/json'}, body:JSON.stringify(data)});
  }
  async function write(operation, message, invalidateMedia = true) {
    if (busy || !discard()) return false;
    busy = true;
    try {
      const result = await operation();
      // Reading the tree is separately retryable; a committed write is never repeated.
      try {
        await tree.read();
        refresh(result, invalidateMedia);
        feedback(message);
      } catch (error) {
        refresh(result, invalidateMedia);
        feedback(`${message} Folder refresh failed. ${error.message}`, true);
        const retry = document.createElement('button');
        retry.type = 'button';
        retry.dataset.retryTree = '1';
        retry.textContent = 'Retry folders';
        panel.append(retry);
      }
      return true;
    } catch (error) {
      feedback(error.message, true);
      return false;
    } finally {
      busy = false;
    }
  }
  function moveFiles(ids, folder) {
    if (ids.length > 200) {
      feedback('Select up to 200 files per operation.', true);
      return;
    }
    const destination = tree.folder(folder)?.name || 'Unorganized';
    return write(() => send(config.organizationUrl, 'POST', {ids, folder}), `Moved ${ids.length} ${ids.length === 1 ? 'file' : 'files'} to ${destination}.`);
  }
  function favorites(ids, favorite) {
    if (ids.length > 200) { feedback('Select up to 200 files per operation.', true); return; }
    return write(() => send(config.organizationUrl, 'POST', {ids, favorite}), favorite ? 'Added to Favorites.' : 'Removed from Favorites.');
  }
  function folderOptions(exclude) {
    const options = ['<option value="0">Top level / Unorganized</option>'];
    const stack = tree.children(0).slice().reverse().map(folder => [folder, 0]);
    while (stack.length) {
      const [folder, depth] = stack.pop();
      if (folder.id === exclude) continue;
      options.push(`<option value="${folder.id}">${'— '.repeat(depth)}${esc(folder.name)}</option>`);
      tree.children(folder.id).slice().reverse().forEach(child => stack.push([child, depth + 1]));
    }
    return options.join('');
  }
  function showDialog(title, fields, submit, action, danger = false, initial = {}) {
    if (!discard()) return;
    const origin = document.activeElement;
    dialog.innerHTML = `<form><h2 id="ccsb-dialog-heading">${esc(title)}</h2><div class="ccsb-dialog-fields">${fields}</div><p class="ccsb-dialog-error" role="alert"></p><div class="ccsb-dialog-buttons"><button type="button" data-dialog-cancel>Cancel</button><button type="submit" class="${danger ? 'ccsb-danger' : 'ccsb-primary'}">${submit}</button></div></form>`;
    const form = dialog.querySelector('form');
    Object.entries(initial).forEach(([key, value]) => {
      const field = form.elements.namedItem(key);
      if (field) field.value = value;
    });
    dialog.querySelector('[data-dialog-cancel]').onclick = () => dialog.close();
    dialog.onclose = () => { if (origin?.isConnected) origin.focus(); };
    form.onsubmit = async event => {
      event.preventDefault();
      const button = form.querySelector('[type=submit]');
      if (button.disabled) return;
      button.disabled = true;
      if (await action(Object.fromEntries(new FormData(form)))) dialog.close();
      else {
        button.disabled = false;
        dialog.querySelector('.ccsb-dialog-error').textContent = state.notice;
      }
    };
    dialog.showModal();
    if (danger) dialog.querySelector('[data-dialog-cancel]').focus();
  }
  const nameField = '<label>Folder name<input name="name" required maxlength="120" autofocus></label>';
  const extensionFields = organization?.folderFields || '';
  function create(parent) {
    showDialog('New folder', nameField + extensionFields, 'Create folder', data => write(
      async () => { const result = await send(config.foldersUrl, 'POST', {...data,parent}); if (parent) { expanded.add(parent); persistTree(); } return result; },
      'Folder created.', false
    ));
  }
  function patch(id, values, message) {
    return write(() => send(endpoint(id), 'PATCH', values), message, false);
  }
  function deleteFolder(folder) {
    showDialog(`Delete “${folder.name}”?`, '<p>Directly assigned files will appear in Unorganized. Immediate subfolders will move up to the parent, keeping their files and descendants. Every media file stays in WordPress.</p>', 'Delete folder',
      () => write(async () => ({...(await send(endpoint(folder.id), 'DELETE', {confirm:true})), removed:folder.id}), 'Folder deleted.', true), true);
  }
  function folderActions(folder) {
    if (!folder) return [];
    const entries = [['Open folder', () => open(folder.id)], ...(folderExtras?.(folder) || [])];
    if (!config.canManage) return entries;
    const group = tree.children(folder.parent);
    const index = group.findIndex(entry => entry.id === folder.id);
    return entries.concat([
      ['New subfolder', () => create(folder.id)],
      [organization?.folderEditLabel || 'Rename folder', () => showDialog('Edit folder', nameField + extensionFields, 'Save folder', values => patch(folder.id, values, 'Folder updated.'), false, folder)],
      ['Move folder…', () => showDialog('Move folder', `<label>Destination<select name="parent">${folderOptions(folder.id)}</select></label>`, 'Move folder',
        ({parent}) => patch(folder.id, {parent:Number(parent)}, 'Folder moved.'), false, folder)],
      ...(index > 0 ? [['Move up', () => patch(folder.id, {before:group[index - 1].id}, 'Folder reordered.')]] : []),
      ...(index < group.length - 1 ? [['Move down', () => patch(folder.id, {before:group[index + 2]?.id || 0}, 'Folder reordered.')]] : []),
      ['Delete folder…', () => deleteFolder(folder)],
    ]);
  }
  function chooseFolder(ids) {
    return showDialog(`Move ${ids.length===1?'1 file':ids.length+' files'}`,
      `<label>Destination<select name="folder">${folderOptions()}</select></label>`, 'Move media',
      ({folder})=>moveFiles(ids,Number(folder)));
  }
  tree.chooseFolder=chooseFolder;

  function fileActions(ids) {
    const files = ids.map(lookup).filter(Boolean);
    const editable = files.length === ids.length && files.every(file => file.editable);
    return [
      ...(editable ? [['Move to folder…',()=>chooseFolder(ids)],
      ['Remove from folders', () => moveFiles(ids, 0)]] : []),
      ...(extraActions?.(files) || []),
      ...(organization?.actions(files, ids, favorites) || []),
    ];
  }
  const sheet=document.createElement('dialog');
  sheet.className='ccsb-touch-actions';
  sheet.setAttribute('aria-labelledby','ccsb-touch-actions-title');
  sheet.innerHTML='<header class="ccsb-touch-dialog-head"><h2 id="ccsb-touch-actions-title">Actions</h2><button type="button" aria-label="Close actions">×</button></header>';
  root.append(sheet);
  sheet.querySelector('button').onclick=()=>hideMenu(true);
  sheet.addEventListener('close',()=>{if(!sheet.open){menu.hidden=true;root.append(menu);if(menuTrigger?.isConnected&&!root.querySelector('dialog[open]'))menuTrigger.focus({preventScroll:true});}});
  function hideMenu(refocus = false) {
    if(sheet.open) sheet.close();
    menu.hidden = true;
    if(menu.parentNode===sheet)root.append(menu);
    if (refocus && menuTrigger?.isConnected) menuTrigger.focus();
  }
  function showMenu(event, trigger, actions) {
    if (!actions.length) return;
    menuTrigger = trigger;
    menu.replaceChildren(...actions.map(([label, action]) => {
      const button = document.createElement('button');
      button.type = 'button';
      button.setAttribute('role', 'menuitem');
      button.textContent = label;
      button.onclick = () => { hideMenu(true); action(); };
      return button;
    }));
    menu.hidden = false;
    if(root.hasAttribute('data-ccsb-mobile')) {
      sheet.append(menu);
      if(!sheet.open)sheet.showModal();
      menu.firstElementChild.focus({preventScroll:true});
      return;
    }
    const bounds = trigger.getBoundingClientRect();
    const x = event.type === 'contextmenu' && event.clientX ? event.clientX : bounds.left;
    const y = event.type === 'contextmenu' && event.clientY ? event.clientY : bounds.bottom;
    menu.style.left = Math.max(5, Math.min(x, innerWidth - menu.offsetWidth - 8)) + 'px';
    menu.style.top = Math.max(5, Math.min(y, innerHeight - menu.offsetHeight - 8)) + 'px';
    menu.firstElementChild.focus();
  }
  function context(event, trigger) {
    const folder = trigger.dataset.folderMenu || trigger.dataset.folder;
    if (folder) showMenu(event, trigger, folderActions(tree.folder(Number(folder))));
    else {
      const id = Number(trigger.dataset.fileMenu || trigger.dataset.id);
      if (id) {
        const ids = state.selected.has(id) ? [...state.selected] : [id];
        const actions = fileActions(ids);
        if(root.hasAttribute('data-ccsb-mobile')) actions.unshift(['File properties',()=>properties?.(id,trigger)]);
        const file = lookup(id);
        if (file?.url && /^https?:\/\//i.test(file.url)) {
          actions.push(['Open original', () => window.open(file.url, '_blank', 'noopener,noreferrer')]);
        }
        showMenu(event, trigger, actions);
      } else if (state.selected.size) {
        const actions=fileActions([...state.selected]);
        const selectedItem=[...state.selected][0];
        if(state.selected.size===1 && root.hasAttribute('data-ccsb-mobile')) actions.unshift(['File properties',()=>properties?.(selectedItem,trigger)]);
        showMenu(event,trigger,actions);
      }
    }
  }
  root.addEventListener('click', event => {
    const trigger = event.target.closest('[data-folder-menu],[data-file-menu],[data-bulk]');
    if (trigger) context(event, trigger);
    else if (!sheet.contains(event.target) && !menu.contains(event.target)) hideMenu();
    const disclosure = event.target.closest('[data-expand]');
    if (disclosure) {
      const id = Number(disclosure.dataset.expand);
      expanded.has(id) ? expanded.delete(id) : expanded.add(id);
      persistTree();
      renderTree();
    }
    if (event.target.closest('[data-new-folder]')) create(state.folder);
  });
  root.addEventListener('contextmenu', event => {
    const trigger = event.target.closest('[data-folder],[data-id]');
    if (!trigger) return;
    event.preventDefault();
    context(event, trigger);
  });
  root.addEventListener('keydown', event => {
    if (menu.contains(event.target)) {
      const choices = [...menu.querySelectorAll('button')];
      const index = choices.indexOf(event.target);
      if (['Escape', 'Tab'].includes(event.key)) { event.preventDefault(); event.stopImmediatePropagation(); hideMenu(true); }
      if (['ArrowDown','ArrowUp','Home','End'].includes(event.key)) {
        event.preventDefault(); event.stopImmediatePropagation();
        const next = {ArrowDown:(index + 1) % choices.length, ArrowUp:(index + choices.length - 1) % choices.length, Home:0, End:choices.length - 1};
        choices[next[event.key]].focus();
      }
    } else if (event.key === 'ContextMenu' || (event.shiftKey && event.key === 'F10')) {
      const trigger = event.target.closest('[data-folder],[data-id]');
      if (trigger) { event.preventDefault(); context(event, trigger); }
    }
  });
  document.addEventListener('pointerdown', event => { if (!root.contains(event.target)) hideMenu(); });
  function dropTarget(event) {
    const target = event.target.closest('[data-drop-folder]');
    if (!target || !drag) return null;
    const id = Number(target.dataset.dropFolder);
    if (drag.folder === undefined) return {target, parent:id, mode:'inside'};
    if (id === drag.folder || tree.path(id).some(folder => folder.id === drag.folder)) return null;
    const folder = tree.folder(id);
    if (!folder) return {target, parent:0, before:0, mode:'inside'};
    const rect = target.getBoundingClientRect();
    const fraction = (event.clientY - rect.top) / rect.height;
    if (fraction > .24 && fraction < .76) return {target, parent:id, before:0, mode:'inside'};
    const group = tree.children(folder.parent).filter(entry => entry.id !== drag.folder);
    const index = group.findIndex(entry => entry.id === id);
    return {target, parent:folder.parent, before:group[index + (fraction >= .76 ? 1 : 0)]?.id || 0, mode:fraction < .24 ? 'before' : 'after'};
  }
  function clearDrop() {
    root.querySelector('[data-drop-mode]')?.removeAttribute('data-drop-mode');
  }
  root.addEventListener('dragstart', event => {
    const source = event.target.closest('[data-folder],[data-id]');
    if (!source) return;
    if (source.dataset.folder && config.canManage) drag = {folder:Number(source.dataset.folder)};
    if (source.dataset.id) {
      const id = Number(source.dataset.id);
      const ids = state.selected.has(id) ? [...state.selected] : [id];
      if (ids.every(id => lookup(id)?.editable)) drag = {ids};
    }
    if (!drag) { event.preventDefault(); return; }
    event.dataTransfer.setData('application/x-ccsb-organization', '1');
    event.dataTransfer.effectAllowed = 'move';
  });
  root.addEventListener('dragover', event => {
    const entry = dropTarget(event);
    clearDrop();
    if (!entry) return;
    event.preventDefault();
    event.dataTransfer.dropEffect = 'move';
    entry.target.dataset.dropMode = entry.mode;
  });
  root.addEventListener('drop', event => {
    const entry = dropTarget(event);
    clearDrop();
    if (!entry) return;
    event.preventDefault();
    if (drag.ids) moveFiles(drag.ids, entry.parent);
    else patch(drag.folder, {parent:entry.parent, before:entry.before}, 'Folder moved.');
    drag = null;
  });
  root.addEventListener('dragend', () => { drag = null; clearDrop(); });
  return tree;
};
