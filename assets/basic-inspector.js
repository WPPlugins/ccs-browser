window.ccsbBasicInspector = context => {
  const {root, state, prefs, config, api, routeItem, esc, icon, safeUrl, kind, bytes, date, feedback} = context;
  const content = root.querySelector('.ccsb-inspector-content');
  const {metadataForm, bindSingle} = window.ccsbMetadata({...context, content, render});
  let current = null;

  function render(force = false, drawerPreview = false) {
    if (!prefs.inspectorVisible && !drawerPreview && !state.mobileDetail) return;
    const item = state.mobileDetail ? state.items.find(entry=>entry.id===state.mobileDetail) : state.selected.size === 1 ? state.items.find(entry => state.selected.has(entry.id)) : null;
    if (!force && item && current === item.id && state.dirty && content.querySelector('form')) return;
    current = item?.id;
    if (!item) {
      content.innerHTML = '<div class="ccsb-inspector-empty"><h2>Attachment details</h2><p>Select one file to see its details and edit metadata.</p></div>';
      return;
    }
    const preview = kind(item) === 'image' && item.preview
      ? `<img src="${safeUrl(item.preview)}" alt="${esc(item.alt)}">`
      : icon(kind(item));
    content.innerHTML = `
      <div class="ccsb-preview-widget"><div class="ccsb-media-stage">${preview}</div></div>
      <div class="ccsb-detail-body">
        <h2>${esc(item.filename)}</h2>
        <p>${esc(item.mime)} · ${esc(bytes(item.size))}${item.width && item.height ? ' · '+Number(item.width)+' × '+Number(item.height) : ''}${item.date ? ' · ' + esc(date(item.date)) : ''}</p>
        <label class="ccsb-url">Public media URL<input readonly value="${esc(item.url)}" aria-label="Attachment URL"></label>
        <div class="ccsb-inspector-actions">
          <a href="${safeUrl(item.url)}" target="_blank" rel="noopener noreferrer">Open original</a>
          <button type="button" data-download-original>Download original</button>
        </div>
        <div class="ccsb-inspector-section">${metadataForm(item)}</div>
      </div>`;
    bindSingle(item);
    content.querySelector('[data-download-original]').addEventListener('click', async event => {
      const button = event.currentTarget;
      button.disabled = true;
      try {
        const {download, localDownload} = await api(routeItem(config.inspectorUrl, item.id));
        const url = new URL(download);
        if (!['http:', 'https:'].includes(url.protocol)) throw new Error('The original download is unavailable.');
        if (localDownload) location.assign(url);
        else {
          const link = document.createElement('a');
          link.href = url.href; link.download = item.filename; link.target = '_blank'; link.rel = 'noopener noreferrer';
          link.click();
        }
      } catch (error) { feedback(error.message, true); }
      finally { button.disabled = false; }
    });
  }
  return {render};
};
