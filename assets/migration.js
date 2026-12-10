(() => {
  const config = window.ccsbMigration;
  const root = document.getElementById('ccsb-migration');
  if (!config || !root) return;
  const { __, sprintf } = wp.i18n;
  const t = text => __(text, 'ccs-browser');
  const $ = selector => root.querySelector(selector);
  const status = $('[data-status]');
  const error = $('[data-error]');
  const panel = $('[data-job]');
  let current, running = false, stop = false, working = false;

  function node(tag, content, className) {
    const element = document.createElement(tag);
    if (content !== undefined) element.textContent = content;
    if (className) element.className = className;
    return element;
  }
  function button(label, action, primary = false) {
    const value = node('button', label, primary ? 'button button-primary' : 'button');
    value.type = 'button';
    value.addEventListener('click', action);
    return value;
  }
  function clearError() { error.hidden = true; error.textContent = ''; }
  function failed(reason) { error.hidden = false; error.textContent = reason.message || String(reason); }
  async function request(path, body, params = {}) {
    const url = new URL(config.api);
    if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + path);
    else url.pathname = url.pathname.replace(/\/$/, '') + '/' + path;
    Object.entries(params).forEach(([key, value]) => url.searchParams.set(key,value));
    const response = await fetch(url, {
      credentials:'same-origin',
      method:body?'POST':'GET',
      headers:{'X-WP-Nonce':config.nonce,...body && {'Content-Type':'application/json'}},
      body:body?JSON.stringify(body):undefined
    });
    const data = await response.json().catch(()=>null);
    if (!response.ok || data === null) throw new Error(data?.message || t('The request did not finish. Your last committed batch was retained.'));
    return data;
  }
  function jobRequest(command, details = {}) {
    return request('jobs/' + current.id, {command,...details});
  }
  const reasons = {
    'missing-attachment':t('Attachment is missing or unavailable'),
    'missing-target':t('Folder or tag is unavailable'),
    'ambiguous-match':t('More than one file matched'),
    'unverified-identity':t('A cross-site match requires a verified SHA-256 digest'),
    'no-verified-match':t('No file matched the SHA-256 digest'),
    'attachment-changed':t('The attachment changed after the preview'),
    'source-assignment-changed':t('FileBird moved or removed this assignment after it was read'),
    'nontransactional-target':t('WordPress storage cannot safely roll back this change'),
    'placement-in-use':t('An existing placement or an earlier source placement takes precedence'),
    'tag-unavailable':t('The tag could not be created or assigned'),
    'smart-limit':t('The account already has 100 Smart Folders'),
    'smart-unavailable':t('The Smart Folder could not be created'),
    'private-excluded':t('The optional private record was excluded'),
    'later-edit':t('A later edit or independent organization was preserved')
  };
  const states = {
    upload:t('Waiting for the organization file'), stage:t('Reading source assignments'), check:t('Checking attachment matches'),
    preview:t('Ready to review'), apply:t('Importing organization'), done:t('Import complete'),
    undo:t('Undoing imported changes'), undone:t('Undo complete'), discarded:t('Preview discarded')
  };
  const automatic = ['stage','check','apply','undo'];
  const number = value => Number(value || 0).toLocaleString();

  function appendIssues(job, destination) {
    for (const item of job.issues) {
      const identifier = item.path || (item.attachment ? '#' + item.attachment : '#' + item.target);
      destination.append(node('li', identifier + ' · ' + (reasons[item.reason] || item.reason)));
    }
  }
  function summary(label, value, list) {
    const item = node('div');
    item.append(node('dt',label),node('dd',number(value)));
    list.append(item);
  }

  function render(job, focus = false) {
    current=job;
    panel.hidden=false;
    panel.replaceChildren();
    const data=job.data;
    const title=node('h2',data.label || t('CCSBrowser organization'));
    title.id='ccsb-migration-job-title';
    title.tabIndex=-1;
    panel.append(title,node('p', states[job.state] || job.state,'ccsb-migration-state'));
    if (automatic.includes(job.state) || job.state==='upload') {
      const value=job.state==='apply'?Object.values(data.progress || {}).reduce((sum,count)=>sum+count,0)
        : job.state==='undo'?Object.values(data.rollback || {}).reduce((sum,count)=>sum+count,0)
        : job.state==='check'?data.checked:job.state==='upload'?data.received:data.count;
      panel.append(node('p',sprintf(t('%s records processed.'),number(value))));
      const progress=node('progress');
      progress.setAttribute('aria-label',t('Migration progress'));
      if (job.state==='apply' && data.count && value) {
        progress.max=data.count+1;
        progress.value=Math.min(value,progress.max);
      }
      panel.append(progress);
    }
    if (['preview','done','undone'].includes(job.state)) {
      const figures=node('dl', undefined,'ccsb-migration-figures');
      const stats=data.stats || [];
      summary(t('Folders'),data.folders,figures);
      summary(t('Verified placements'),stats.find(x=>Number(x.phase)===3 && x.status==='ready')?.total,figures);
      summary(t('Extra placements'),data.additionalPlacements,figures);
      summary(t('Attachments already organized'),data.existingPlacements,figures);
      summary(t('Excluded source folders'),data.excludedFolders,figures);
      if (data.excludedAssignments) summary(t('Excluded source assignments'),data.excludedAssignments,figures);
      if (data.invalidAssignments) summary(t('Invalid source assignments'),data.invalidAssignments,figures);
      if (data.dependencies) summary(t('Possible source-dependent pages found'),data.dependencies,figures);
      if (data.privateCount) summary(t('Optional Smart Folders'),data.privateCount,figures);
      if (job.state==='done') {
        summary(t('Changes added'),data.progress?.applied,figures);
        summary(t('Already present'),data.progress?.existing,figures);
        const skipped = stats.filter(x=>x.status==='skipped').reduce((sum,value)=>sum+Number(value.total),0);
        summary(t('Skipped'),skipped+(data.progress?.skipped||0)+(data.private?0:data.privateCount||0),figures);
      }
      if (job.state==='undone') {
        summary(t('Changes undone'),data.rollback?.undone,figures);
        summary(t('Edits preserved'),data.rollback?.protected,figures);
      }
      panel.append(figures);
    }

    if (job.state==='preview') {
      const warnings=node('ul',undefined,'ccsb-migration-warnings');
      const plan = data.same ? t('Existing folders and assignments take precedence. Missing organization can be restored in this workspace.')
        : t('A separate import folder keeps the source hierarchy distinct. Existing placements take precedence, followed by the first eligible source placement. Extra assignments appear in the completion report.');
      warnings.append(node('li',plan));
      for (const warning of data.warnings || []) warnings.append(node('li',warning));
      const storageWarnings = {
        2:t('Media tag definitions will be skipped because their WordPress tables cannot roll back changes.'),
        4:t('Media tag assignments will be skipped because their WordPress tables cannot roll back changes.'),
        5:t('Private Smart Folder definitions will be skipped because their WordPress tables cannot roll back changes.')
      };
      for (const phase of data.nativeWriteBlocked || []) warnings.append(node('li',storageWarnings[phase]));
      warnings.append(node('li',t('Review unmatched records below. They will be skipped. Attachments, original files and published content stay in place.')));
      panel.append(warnings);
      if (data.tree?.length) {
        const detail=node('details');
        detail.open=true;
        detail.append(node('summary',t('Folder hierarchy preview')));
        const tree=node('ul',undefined,'ccsb-migration-tree');
        for (const folder of data.tree) {
          const row=node('li',folder.name);
          row.style.setProperty('--depth', Math.min(folder.depth,7));
          row.style.setProperty('--folder-color',folder.color);
          tree.append(row);
        }
        detail.append(tree);
        if (data.folders>data.tree.length) detail.append(node('p',sprintf(t('Showing the first %s folders.'),number(data.tree.length))));
        panel.append(detail);
      }
    }
    if (job.issues.length) {
      const detail=node('details');
      detail.append(node('summary',t('Review skipped or protected records')));
      detail.open=job.state==='preview';
      const list=node('ul');
      appendIssues(job,list);
      detail.append(list);
      if (job.more) {
        const next=button(t('Show more records'),async () => {
          next.disabled=true;
          try {
            const page=await request('jobs/'+job.id,null,{after:next.dataset.after});
            appendIssues(page,list);
            next.dataset.after=page.more;
            if (!page.more) next.remove();
          } catch (reason) { failed(reason); }
          finally { next.disabled=false; }
        });
        next.dataset.after=job.more;
        detail.append(next);
      }
      panel.append(detail);
    }
    const actions=node('div',undefined,'ccsb-migration-actions');
    if (automatic.includes(job.state)) {
      actions.append(button(running?t('Pause after this batch'):t('Resume'),()=> {
        if (running) stop=true; else advance();
      },true));
    }
    if (job.state==='preview') {
      const label=node('label');
      const confirmed=node('input');
      confirmed.type='checkbox';
      label.append(confirmed,document.createTextNode(' '+t('I reviewed the mapping and want to import the supported organization.')));
      const privateLabel=node('label');
      const includePrivate=node('input');
      includePrivate.type='checkbox';
      privateLabel.append(includePrivate,document.createTextNode(' '+t('Restore private Smart Folders and layout to my account.')));
      actions.append(label);
      if (transfer && job.source==='ccsbrowser') actions.append(privateLabel);
      const apply=button(t('Import organization'),()=>perform('confirm',{confirmed:true,includePrivate:includePrivate.checked},true),true);
      apply.disabled=true;
      confirmed.addEventListener('change',()=>{apply.disabled=!confirmed.checked;});
      actions.append(apply);
    }
    if (['stage','check','preview','upload'].includes(job.state) && !running && !transfer?.busy()) {
      actions.append(button(t('Discard preview'),()=>{
        if (window.confirm(t('Discard the staged records for this preview?'))) perform('discard',{confirmed:true});
      }));
    }
    if (['done','apply'].includes(job.state) && !running) {
      actions.append(button(t('Undo imported changes'),()=>{
        if (window.confirm(t('Undo changes made by this migration? Existing organization and later edits will be preserved.'))) {
          perform('undo',{confirmed:true},true);
        }
      }));
    }
    transfer?.actions(job, actions);
    panel.append(actions);
    if (focus) title.focus();
  }

  async function advance() {
    if (running || !current || !automatic.includes(current.state)) return;
    running=true;
    stop=false;
    clearError();
    try {
      while (!stop && automatic.includes(current.state)) {
        const next=await jobRequest('step');
        render(next);
        status.textContent=states[next.state];
        await new Promise(resolve=>setTimeout(resolve,30));
      }
      if (current.state==='undone') transfer?.restorePreferences(current);
    } catch (reason) { failed(reason); }
    finally { running=false; render(current,!automatic.includes(current.state)); history(); }
  }
  async function perform(command, details, start = false) {
    if (working || running || transfer?.busy()) return;
    working=true;
    clearError();
    try {
      render(await jobRequest(command,details),true);
      if (start) await advance();
    } catch (reason) { failed(reason); }
    finally { working=false; history(); }
  }
  async function begin(source) {
    if (working || running || transfer?.busy()) return;
    working=true;
    clearError();
    try {
      render(await request('jobs',{source}),true);
      await advance();
    } catch (reason) { failed(reason); }
    finally { working=false; history(); }
  }

  async function sourceList() {
    const list=$('[data-sources]');
    try {
      const sources=await request('sources');
      list.replaceChildren();
      if (!sources.length) list.append(node('p',t('No supported organization was detected on this site.')));
      for (const source of sources) {
        const tile=node('article',undefined,'ccsb-migration-source');
        tile.append(node('h3',source.label));
        tile.append(node('p',[source.version||t('Stored data'),source.active?t('Active plugin'):t('Inactive or remaining data'),
          sprintf(t('%s folders'),number(source.folders)),sprintf(t('%s assignments'),number(source.assignments))].join(' · ')));
        const preview=button(t('Preview migration'),()=>begin(source.key));
        preview.disabled=!source.supported||(!source.folders&&!source.tags);
        if (!source.supported) tile.append(node('p',t('This version or stored schema is unsupported.')));
        else if (source.hidden) tile.append(node('p',t('Private or restricted source folders will remain in the source.')));
        tile.append(preview);
        list.append(tile);
      }
    } catch (reason) { failed(reason); }
  }
  async function history() {
    const target=$('[data-history]');
    try {
      const jobs=await request('jobs');
      target.replaceChildren();
      if (!jobs.length) target.append(node('p',t('Your migration history will appear here.')));
      for (const job of jobs) {
        const row=node('div',undefined,'ccsb-migration-history');
        const date=new Date(job.created*1000).toLocaleString();
        row.append(node('span','#'+job.id+' · '+job.source+' · '+date+' · '+(states[job.state]||job.state)),
          button(t('Open'),async()=>{
            if (running || working || transfer?.busy()) return;
            clearError();
            try { render(await request('jobs/'+job.id),true); }
            catch (reason) { failed(reason); }
          }));
        target.append(row);
      }
    } catch (reason) { failed(reason); }
  }

  $('[data-scan]').addEventListener('click',sourceList);
  const transfer = window.ccsbMigrationTransfer?.({
    config, $, status, t, sprintf, number, button, failed, clearError, request, jobRequest, render, advance, history,
    getCurrent:()=>current, busy:()=>running || working,
  });
  delete window.ccsbMigrationTransfer;
  sourceList();
  history();
})();
