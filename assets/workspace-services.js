/* Shell branding, preferences and authorized requests are independent of view composition. */
window.ccsbWorkspaceServices = ({config, esc, safeUrl}) => {
  const key = 'ccs-browser:workspace:' + config.userId + (config.siteScope || '');
  let prefs = {};
  try {
    const saved = JSON.parse(localStorage.getItem(key) || '{}');
    if (saved && typeof saved === 'object' && !Array.isArray(saved)) prefs = saved;
    if (!prefs.view && !config.siteScope) prefs.view = localStorage.getItem('ccs-browser:view');
  } catch { /* The current session works without storage. */ }
  const navigation = ['view','category','folder'];
  const protectedNavigation = {};
  if (!config.pro) {
    if (prefs.view === 'gallery') protectedNavigation.view = prefs.view;
    if (prefs.category === 'favorites') {
      protectedNavigation.category = prefs.category;
      protectedNavigation.folder = prefs.folder;
    }
    for (const field of Object.keys(protectedNavigation)) {
      prefs[field] = prefs.freeNavigation?.[field];
    }
  }
  const savePrefs = () => {
    try {
      const next = {...prefs};
      if (Object.keys(protectedNavigation).length) {
        next.freeNavigation = {...prefs.freeNavigation};
        for (const field of navigation) {
          if (!Object.hasOwn(protectedNavigation, field)) continue;
          next.freeNavigation[field] = prefs[field];
          next[field] = protectedNavigation[field];
        }
      }
      localStorage.setItem(key, JSON.stringify(next));
    } catch {}
  };
  function routeItem(base, id) {
    const url = new URL(base);
    if (url.searchParams.has('rest_route')) url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/$/, '') + '/' + id);
    else url.pathname = url.pathname.replace(/\/$/, '') + '/' + id;
    return url;
  }
  let renewing;
  async function renew() {
    if (renewing) return renewing;
    renewing=(async()=>{
      if(!config.renewNonce) throw new Error('Sign in again to continue.');
      const response=await fetch(config.renewNonce,{credentials:'same-origin',cache:'no-store'});
      const reply=await response.json().catch(()=>null);
      if(!response.ok || !reply?.success || Number(reply.data?.user)!==Number(config.userId) || typeof reply.data.nonce!=='string') {
        throw new Error('Sign in again in another tab, then retry. Your open changes are retained.');
      }
      config.nonce=reply.data.nonce;
    })();
    try {return await renewing;} finally {renewing=null;}
  }
  config.renewMediaSession=renew;
  const rejected=(response,data)=>response.status===401 || data?.code==='rest_cookie_invalid_nonce';
  async function api(url, options = {}) {
    const send=async()=>{
      let response;
      try {response=await fetch(url,{...options,credentials:'same-origin',headers:{'X-WP-Nonce':config.nonce,...options.headers}});}
      catch(error){if(error.name==='AbortError')throw error;throw new Error('Connection interrupted. Try again when you’re online.');}
      const data=await response.json().catch(()=>null);
      return {response,data};
    };
    let {response,data}=await send();
    if(rejected(response,data)) {
      await renew();
      ({response,data}=await send());
    }
    if(!response.ok) throw Object.assign(new Error(data?.message || 'The request failed ('+response.status+').'),{status:response.status});
    if(!data) throw new Error('The server returned an unreadable response. Please retry.');
    return data;
  }
  const {__}=wp.i18n;
  const appearanceLabel=__('Appearance','ccs-browser');
  const masthead = config.embedded ? '' : `<header class="ccs-masthead">
    <img class="ccs-masthead-mark" src="${safeUrl(config.brandMark)}" width="179" height="90" alt="">
    <div class="ccs-masthead-identity"><span class="ccs-masthead-company">Cotton Creative Studio</span><strong class="ccs-masthead-product">CCSBrowser</strong></div>
    <div class="ccsb-masthead-tools">
      <button type="button" data-ccsb-appearance aria-label="${esc(appearanceLabel)}" title="${esc(appearanceLabel)}"
        aria-haspopup="dialog" aria-controls="ccsb-appearance-dialog" aria-expanded="false">
        <span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>
      </button>
      <span class="ccs-masthead-version">v${esc(config.version)}</span>
    </div>
  </header>`;
  function bindAppearance(root) {
    const trigger=root.querySelector('[data-ccsb-appearance]');
    if (!trigger) return;
    const system=matchMedia('(prefers-color-scheme: dark)');
    const compact=matchMedia('(max-width: 1100px), (max-width: 1366px) and (pointer: coarse)');
    const modes={light:__('Light','ccs-browser'),dark:__('Dark','ccs-browser'),system:__('Follow system','ccs-browser')};
    let preference=['light','dark'].includes(prefs.mobileAppearance)?prefs.mobileAppearance:'system';

    const dialog=document.createElement('dialog');
    dialog.id='ccsb-appearance-dialog';
    dialog.className='cw-dialog cw-dialog-appearance';
    dialog.setAttribute('aria-labelledby','ccsb-appearance-title');
    const closeLabel=esc(__('Close dialog','ccs-browser'));
    dialog.innerHTML=`<div class="cw-dialog-header">
      <h2 id="ccsb-appearance-title">${esc(appearanceLabel)}</h2>
      <button type="button" data-ccsb-appearance-close aria-label="${closeLabel}" title="${closeLabel}">
        <span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
      </button>
    </div><div class="cw-dialog-content">
      <p>${esc(__('Make yourself at home. Choose an appearance for this browser.','ccs-browser'))}</p>
      <div class="cw-segment" role="group" aria-label="${esc(appearanceLabel)}">
        ${Object.entries(modes).map(([mode,label])=>`<button type="button" data-appearance="${mode}" aria-pressed="${preference===mode}">${esc(label)}</button>`).join('')}
      </div>
    </div>`;
    root.append(dialog);
    const closeButton=dialog.querySelector('[data-ccsb-appearance-close]');
    const options=[...dialog.querySelectorAll('[data-appearance]')];
    const apply=()=>{
      root.dataset.ccsbTheme=preference==='system'?(system.matches?'dark':'light'):preference;
      for(const option of options)option.setAttribute('aria-pressed',String(option.dataset.appearance===preference));
    };
    const fit=()=>root.toggleAttribute('data-ccsb-appearance-compact',compact.matches);
    fit();
    apply();
    system.addEventListener('change',apply);
    compact.addEventListener('change',fit);
    trigger.addEventListener('click',()=>{
      if(dialog.open)return;
      dialog.showModal();
      trigger.setAttribute('aria-expanded','true');
      closeButton.focus({preventScroll:compact.matches});
    });
    closeButton.addEventListener('click',()=>dialog.close());
    dialog.addEventListener('close',()=>{
      trigger.setAttribute('aria-expanded','false');
      trigger.focus({preventScroll:true});
    });
    dialog.addEventListener('cancel',event=>{event.preventDefault();dialog.close();});
    dialog.addEventListener('click',event=>{
      const mode=event.target.closest('[data-appearance]')?.dataset.appearance;
      if(mode){
        preference=mode;
        prefs.mobileAppearance=preference;
        savePrefs();
        apply();
      } else if(event.target===dialog) {
        const bounds=dialog.getBoundingClientRect();
        if(event.clientX<bounds.left || event.clientX>bounds.right ||
          event.clientY<bounds.top || event.clientY>bounds.bottom)dialog.close();
      }
    });
    dialog.addEventListener('keydown',event=>{
      if(event.key!=='Tab')return;
      const last=options.at(-1),focused=document.activeElement;
      if(event.shiftKey?focused===closeButton:focused===last){
        event.preventDefault();
        (event.shiftKey?last:closeButton).focus();
      }
    });
  }
  return {masthead, prefs, savePrefs, routeItem, api, bindAppearance};
};

