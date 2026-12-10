/* Single-attachment metadata editing shared by both inspectors. */
window.ccsbMetadata = ({content, state, config, kind, esc, api, routeItem, render, renderItems, feedback, invalidate = () => {}}) => {
  function metadataForm(item) {
    const alt = kind(item) === 'image' ? `<label>Alternative text<textarea name="alt_text" aria-label="Alternative text" rows="2" maxlength="4096">${esc(item.alt)}</textarea></label>` : '';
    return `<form class="ccsb-metadata"><fieldset ${item.editable ? '' : 'disabled'}>
      <label>Attachment title<input name="title" aria-label="Title" maxlength="4096" value="${esc(item.title)}"><small>The display title is separate from the filename.</small></label>
      ${alt}<label>Caption<textarea name="caption" aria-label="Caption" rows="2" maxlength="65535">${esc(item.caption)}</textarea></label>
      <label>Description<textarea name="description" aria-label="Description" rows="3" maxlength="65535">${esc(item.description)}</textarea></label>
      <div class="ccsb-save-row"><button type="submit" class="ccsb-primary" disabled>Save changes</button><span class="ccsb-save-state" role="status">${item.editable ? 'Up to date' : 'Read only'}</span></div>
      </fieldset></form>`;
  }
  function send(item, changes) {
    return api(routeItem(config.mediaUrl,item.id), {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify(changes)});
  }
  function reflect(item, saved) {
    item.title = saved.title.raw;
    item.caption = saved.caption.raw;
    item.description = saved.description.raw;
    item.alt = saved.alt_text || '';
    invalidate(item);
  }
  function bindSingle(item) {
    const form = content.querySelector('form');
    const button = form.querySelector('[type="submit"]');
    const status = form.querySelector('.ccsb-save-state');
    const original = Object.fromEntries(new FormData(form));
    function changes() {
      return Object.fromEntries([...new FormData(form)].filter(([name,value]) => original[name] !== value));
    }
    form.addEventListener('input', () => {
      state.dirty = Object.keys(changes()).length > 0;
      button.disabled = !state.dirty;
      status.textContent = state.dirty ? 'Unsaved changes' : 'Up to date';
    });
    form.addEventListener('submit', async event => {
      event.preventDefault();
      if (!state.dirty || state.saving) return;
      const updated = changes();
      state.saving = true; form.querySelector('fieldset').disabled = true; status.textContent = 'Saving…';
      try {
        reflect(item, await send(item,updated));
        state.dirty = false;
        render(true);
        renderItems();
        content.querySelector('.ccsb-save-state').textContent = 'Saved';
        feedback(`Saved metadata for ${item.filename}`);
        content.querySelector('[name="title"]').focus({preventScroll:true});
      } catch (error) {
        form.querySelector('fieldset').disabled = false;
        status.textContent = 'Save failed — retry';
        feedback(error.message,true);
      } finally { state.saving = false; }
    });
  }
  return {metadataForm, bindSingle, send, reflect};
};
