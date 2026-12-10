/* Attachment Trash is part of the base workspace in standalone and embedded editions. */
window.ccsbMediaTrash = ({root, config, api, esc, icon, safeUrl, discard, selected, refresh}) => {
  const {__, _n, sprintf} = wp.i18n;
  const strings = text => __(text, 'ccs-browser');
  const tool = root.querySelector('[data-trash-selection]');
  const dialog = document.createElement('dialog');
  const notice = document.createElement('div');
  const files = new Map();
  const checked = new Set();
  let cursor = 0, busy = false, undo = null, opener, mount;
  dialog.className = 'ccsb-dialog ccsb-trash-dialog';
  dialog.setAttribute('aria-labelledby','ccsb-trash-heading');
  dialog.innerHTML = `
    <header class="ccsb-trash-header">
      <h2 id="ccsb-trash-heading">${esc(strings('Media Trash'))}</h2>
      <button type="button" data-trash-close aria-label="${esc(strings('Close Media Trash'))}">×</button>
    </header>
    <section data-trash-listing>
      <div class="ccsb-trash-actions">
        <button type="button" data-trash-select-all>${esc(strings('Select displayed'))}</button>
        <button type="button" data-trash-restore>${esc(strings('Restore selected'))}</button>
        <button type="button" data-trash-delete>${esc(strings('Delete selected permanently…'))}</button>
        <button type="button" data-trash-empty>${esc(strings('Empty Media Trash…'))}</button>
      </div>
      <p data-trash-count tabindex="-1" role="status"></p>
      <p data-trash-progress tabindex="-1" role="status"></p>
      <div data-trash-rows></div>
      <button type="button" data-trash-more hidden>${esc(strings('Load more'))}</button>
    </section>
    <section data-trash-review hidden>
      <h3 id="ccsb-trash-review-heading"></h3>
      <div data-trash-targets></div>
      <p id="ccsb-trash-review-warning">${esc(strings('Deletion is permanent and cannot be undone. Existing content that uses the selected media may break. Where Used checks supported content and may miss references.'))}</p>
      <div data-trash-advice role="status" aria-live="polite"></div>
      <p>${esc(strings('Files with unsafe paths or shared physical storage will remain in Trash.'))}</p>
      <label class="ccsb-trash-acknowledgment" hidden><input type="checkbox" data-trash-acknowledge>
        ${esc(strings('I understand that deletion is permanent and existing content may break.'))}</label>
      <div class="ccsb-trash-actions">
        <button type="button" data-trash-cancel-review>${esc(strings('Cancel'))}</button>
        <button type="button" class="ccsb-trash-destructive" data-trash-confirm>${esc(strings('Delete'))}</button>
      </div>
    </section>`;
  notice.className = 'ccsb-trash-notice';
  notice.hidden = true;
  notice.innerHTML = `<span role="status" aria-live="polite"></span><button type="button" data-trash-view hidden>${esc(strings('View Trash'))}</button><button type="button" data-trash-undo hidden>${esc(strings('Undo'))}</button>
    <button type="button" data-trash-dismiss aria-label="${esc(strings('Dismiss Trash notification'))}">×</button>`;
  root.append(dialog);
  root.querySelector('.ccsb-status').before(notice);
  const $ = selector => dialog.querySelector(selector);
  const listing = $('[data-trash-listing]');
  const review = $('[data-trash-review]');
  const acknowledgment = $('[data-trash-acknowledge]');
  const acknowledgmentLabel = acknowledgment.closest('label');
  const advice = $('[data-trash-advice]');
  const progress = $('[data-trash-progress]');
  const rows = $('[data-trash-rows]');
  let toDelete = [];
  let reviewReady = false, reviewTrigger;

  const plural = (one, many, count) => sprintf(_n(one, many, count, 'ccs-browser'), count);
  const fileLabel = file => file?.title || file?.name || strings('Untitled attachment');
  function sync() { tool.disabled = busy || !selected().length; }
  function updateActions() {
    const matching = test => [...checked].some(id=>test(files.get(id)));
    $('[data-trash-select-all]').disabled = busy || ![...files.values()].some(file=>file.editable || file.deletable);
    $('[data-trash-restore]').disabled = busy || !matching(file=>file?.editable);
    $('[data-trash-delete]').disabled = busy || !matching(file=>file?.deletable);
    $('[data-trash-empty]').disabled = busy || (!cursor && ![...files.values()].some(file=>file.deletable));
    $('[data-trash-more]').hidden = !cursor;
    dialog.querySelectorAll('[data-trash-more], [data-trash-close], [data-trash-cancel-review], [data-trash-file]').forEach(control=>{
      control.disabled = busy || (control.matches('[data-trash-file]') && files.get(Number(control.value))?.blocked);
    });
    acknowledgment.disabled = busy;
    $('[data-trash-confirm]').disabled = busy || !reviewReady || (!acknowledgmentLabel.hidden && !acknowledgment.checked);
    notice.querySelector('[data-trash-undo]').disabled = busy;
    notice.querySelector('[data-trash-view]').disabled = busy;
    const count=$('[data-trash-count]');
    count.textContent=files.size?(cursor?plural('%d item displayed','%d items displayed',files.size):
      plural('%d item','%d items',files.size)):'';
    if (checked.size) count.textContent+=' · '+plural('%d selected','%d selected',checked.size);
    sync();
  }
  function announce(message, batch = null, view = false) {
    undo = batch;
    notice.hidden = false;
    notice.querySelector('[role=status]').textContent = message;
    notice.querySelector('[data-trash-undo]').hidden = !undo;
    notice.querySelector('[data-trash-view]').hidden = !view;
  }
  function getPage(before) {
    const url = new URL(config.trashUrl);
    if (before) url.searchParams.set('before',String(before));
    return api(url);
  }
  function post(action, ids, options = {}, signal) {
    return api(config.trashUrl,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({action,ids,...options}),signal});
  }
  function issueSummary(failed) {
    if (!failed.length) return '';
    const first = failed[0];
    return ' ' + plural('%d item could not be changed.', '%d items could not be changed.', failed.length) + ' ' + first.message;
  }
  async function addPage(reset = false) {
    if (reset) {
      files.clear(); checked.clear(); cursor=0; rows.replaceChildren();
    }
    do {
      const page = await getPage(cursor);
      cursor = page.before;
      for (const file of page.files) {
        if (files.has(file.id)) continue;
        file.blocked = !file.editable && !file.deletable;
        files.set(file.id,file);
        const thumb=safeUrl(file.thumb);
        rows.insertAdjacentHTML('beforeend', `<label class="ccsb-trash-row"><input type="checkbox" data-trash-file value="${file.id}" ${file.blocked?'disabled':''}>
          ${thumb?`<img src="${thumb}" alt="" loading="lazy">`:`<span class="ccsb-trash-placeholder">${icon('document')}</span>`}
          <span class="ccsb-trash-filename">${esc(fileLabel(file))}</span></label>`);
      }
      if (page.files.length) break;
    } while (cursor);
    progress.textContent = files.size ? '' : strings('Media Trash is empty.');
  }
  async function run(work, error) {
    if (busy) return;
    busy = true; updateActions();
    try { await work(); }
    catch (failure) { await error(failure.message); }
    finally { busy = false; updateActions(); }
  }
  const showError = message => { progress.textContent=message; };
  function showListing() {
    review.hidden = true;
    listing.hidden = false;
    toDelete = [];
    reviewReady = false;
    dialog.setAttribute('aria-labelledby','ccsb-trash-heading');
    dialog.removeAttribute('aria-describedby');
  }
  function cancelReview() {
    showListing();
    reviewTrigger?.focus();
  }
  function startReview(targets, trigger) {
    if (!targets.length) return;
    const ids = targets.map(file=>file.id);
    toDelete = ids;
    reviewTrigger = trigger;
    reviewReady = false;
    listing.hidden = true;
    review.hidden = false;
    review.querySelector('h3').textContent=plural('Permanently delete %d item?', 'Permanently delete %d items?',ids.length);
    dialog.setAttribute('aria-labelledby','ccsb-trash-review-heading');
    dialog.setAttribute('aria-describedby','ccsb-trash-review-warning');
    const names=document.createElement('ul');
    for (const file of targets) {
      const name=document.createElement('li');
      name.textContent=fileLabel(file);
      names.append(name);
    }
    const identities=$('[data-trash-targets]');
    identities.replaceChildren();
    if (targets.length<=8) identities.append(names);
    else {
      const details=document.createElement('details'),summary=document.createElement('summary');
      summary.textContent=plural('Show %d item name','Show %d item names',targets.length);
      details.append(summary,names);
      identities.append(details);
    }
    acknowledgment.checked = false;
    acknowledgmentLabel.hidden = true;
    updateActions();
    advice.textContent = strings('Checking a sample of supported content for references…');
    const sample = ids.slice(0,8);
    const controller=new AbortController();
    const timeout=setTimeout(()=>controller.abort(),5000);
    post('review',sample,{},controller.signal).then(result=>{
      if (!dialog.open || toDelete !== ids) return;
      advice.replaceChildren();
      const messages = result.items.map(item=>{
        const detail = item.known ? strings('Known references were found. Existing content may break.')
          : item.possible ? strings('Possible references were found. Existing content may break.')
          : strings('No references were found in the checked content.');
        const limitation = item.incomplete ? ' ' + strings('Reference coverage is incomplete.') : '';
        const title = files.has(item.id) ? fileLabel(files.get(item.id)) : item.title;
        return (title ? title + ' — ' : '') + detail + limitation;
      });
      const unchecked = ids.length - sample.length + result.unreviewed;
      if (unchecked) messages.push(plural('No reference check was performed for %d item.', 'No reference check was performed for %d items.',unchecked));
      if (!messages.length) messages.push(strings('Reference information is unavailable.'));
      const list = document.createElement('ul');
      for (const message of messages) {
        const item = document.createElement('li');
        item.textContent = message;
        list.append(item);
      }
      advice.append(list);
      acknowledgmentLabel.hidden=unchecked===0 && result.items.length===sample.length &&
        result.items.every(item=>!item.known && !item.possible && !item.incomplete);
      reviewReady=true;
      updateActions();
    }).catch(()=>{
      if (dialog.open && toDelete === ids) {
        advice.textContent = strings('Reference information is unavailable. Existing content may still use these files.');
        acknowledgmentLabel.hidden=false;
        reviewReady=true;
        updateActions();
      }
    }).finally(()=>clearTimeout(timeout));
  }
  async function open(source, target) {
    opener = source;
    showListing();
    if (target) {
      mount=target;
      dialog.dataset.inline='';
      $('[data-trash-close]').hidden=true;
      target.append(dialog);
      dialog.show();
    } else dialog.showModal();
    progress.textContent = strings('Loading Media Trash…');
    await run(()=>addPage(true),showError);
  }
  function showIn(target) {
    if (mount===target) return;
    if (dialog.open) return;
    void open(null,target);
  }
  function unmount() {
    if (!mount) return;
    dialog.close();
    delete dialog.dataset.inline;
    root.append(dialog);
    $('[data-trash-close]').hidden=false;
    mount=null;
  }
  dialog.addEventListener('keydown',event=>{
    if (mount && event.key==='Escape' && !review.hidden && !busy) {
      event.preventDefault();
      cancelReview();
    }
  });
  async function move() {
    const ids = selected();
    if (!ids.length || busy || !discard()) return;
    await run(async()=>{
      const moved=[], failed=[], batches=[];
      for (let offset=0;offset<ids.length;offset+=200) {
        const data=await post('trash',ids.slice(offset,offset+200));
        moved.push(...data.ids); failed.push(...data.failed);
        if (data.undoIds.length && data.undo) batches.push({ids:data.undoIds,token:data.undo});
      }
      if (moved.length) await refresh(moved);
      announce((moved.length ? plural('%d item moved to Trash. Empty Media Trash to delete it permanently.',
        '%d items moved to Trash. Empty Media Trash to delete items permanently.',moved.length) : '') + issueSummary(failed),batches.length?batches:null,moved.length>0);
    },message=>announce(message));
  }
  async function restore(ids, batches = null) {
    await run(async()=>{
      const restored=[],failed=[];
      for (const group of batches || [{ids,token:''}]) {
        for (let offset=0;offset<group.ids.length;offset+=200) {
          const data=await post('restore',group.ids.slice(offset,offset+200),group.token?{undo:group.token}:{});
          restored.push(...data.ids); failed.push(...data.failed);
        }
      }
      if (restored.length) await refresh(restored);
      const message=(restored.length ? plural('%d item restored.', '%d items restored.',restored.length) : '') + issueSummary(failed);
      if (dialog.open) {
        await addPage(true);
        if (message) progress.textContent=message;
        progress.focus();
      }
      else announce(message);
    },dialog.open?showError:message=>announce(message));
  }
  dialog.addEventListener('cancel',event=>{
    if (busy || !review.hidden) event.preventDefault();
    if (!busy && !review.hidden) cancelReview();
  });
  dialog.addEventListener('close',()=>{ if (opener?.isConnected) opener.focus(); });
  dialog.addEventListener('change',event=>{
    if (event.target === acknowledgment) { updateActions(); return; }
    if (!event.target.matches('[data-trash-file]')) return;
    const id=Number(event.target.value);
    if (event.target.checked) checked.add(id); else checked.delete(id);
    updateActions();
  });
  dialog.addEventListener('click',async event=>{
    const button=event.target.closest('button');
    if (!button || busy) return;
    if (button.matches('[data-trash-close]')) dialog.close();
    if (button.matches('[data-trash-more]')) await run(()=>addPage(),showError);
    if (button.matches('[data-trash-select-all]')) {
      const boxes=[...rows.querySelectorAll('input:not(:disabled)')];
      const select=boxes.some(box=>!box.checked);
      for (const box of boxes) box.checked=select;
      checked.clear();
      if (select) for (const box of boxes) checked.add(Number(box.value));
      updateActions();
    }
    if (button.matches('[data-trash-restore]')) await restore([...checked].filter(id=>files.get(id)?.editable));
    if (button.matches('[data-trash-delete]')) {
      startReview([...checked].map(id=>files.get(id)).filter(file=>file?.deletable),button);
      $('[data-trash-cancel-review]').focus();
    }
    if (button.matches('[data-trash-empty]')) {
      await run(async()=>{
        // Review a fixed set of IDs before asking for irreversible confirmation.
        const targets=[];
        let before=0;
        do {
          const page=await getPage(before);
          targets.push(...page.files.filter(file=>file.deletable));
          before=page.before;
        } while(before);
        if (targets.length) startReview(targets,button);
        else progress.textContent=strings('There are no items you can permanently delete.');
      },showError);
      if (!review.hidden) $('[data-trash-cancel-review]').focus();
    }
    if (button.matches('[data-trash-cancel-review]')) {
      cancelReview();
    }
    if (button.matches('[data-trash-confirm]') && reviewReady && (acknowledgmentLabel.hidden || acknowledgment.checked)) {
      const ids=toDelete;
      const removed=[],failed=[];
      await run(async()=>{
        for (let offset=0;offset<ids.length;offset+=8) {
          const result=await post('delete',ids.slice(offset,offset+8),{confirm:true,acknowledge:true});
          removed.push(...result.ids); failed.push(...result.failed);
        }
        showListing();
        await addPage(true);
        const message=(removed.length ? plural('%d item permanently deleted.', '%d items permanently deleted.',removed.length) : '') + issueSummary(failed);
        if (message) progress.textContent=message;
        if (undo) {
          const remaining=undo.map(group=>({...group,ids:group.ids.filter(id=>!removed.includes(id))})).filter(group=>group.ids.length);
          notice.querySelector('[data-trash-undo]').hidden=!remaining.length;
          undo=remaining.length?remaining:null;
        }
      },async message=>{showListing(); try { await addPage(true); } finally { showError(message); }});
      (mount?progress:$('[data-trash-close]')).focus();
    }
  });
  root.addEventListener('click',event=>{
    const source=event.target.closest('[data-open-trash]');
    if (source && !busy && !dialog.open) open(source);
    if (event.target.closest('[data-trash-selection]')) move();
    const view=event.target.closest('[data-trash-view]');
    if (view && !busy && !dialog.open) {
      if (config.host==='ccs-workspace') root.dispatchEvent(new CustomEvent('ccsw:open-media-trash',{bubbles:true}));
      else open(view);
    }
    if (event.target.closest('[data-trash-undo]') && undo) restore([],undo);
    if (event.target.closest('[data-trash-dismiss]') && !busy) { notice.hidden=true; undo=null; }
  });
  return {sync,showIn,unmount,canLeave:()=>!busy};
};
