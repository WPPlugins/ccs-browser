/* A focused touch preview shared by both editions. The collection retains its selection and scroll. */
window.ccsbMobilePreview = ({root,state,esc,safeUrl,kind,bytes,date,load,properties,close}) => {
  const dialog=document.createElement('dialog');
  dialog.className='ccsb-touch-preview';
  dialog.setAttribute('aria-labelledby','ccsb-touch-preview-name');
  root.append(dialog);
  let index=-1, origin, beforeClose=false, zoom=1, x=0, y=0, image, plane, pointers=new Map(), initial;
  let swiping=false, shifting=false;
  const clamp=(value,min,max)=>Math.max(min,Math.min(max,value));
  const point=e=>({x:e.clientX,y:e.clientY});
  function transform() {
    if (!image || !plane || !image.naturalWidth) return;
    const ratio=Math.min(plane.clientWidth/image.naturalWidth,plane.clientHeight/image.naturalHeight);
    const left=Math.max(0,(image.naturalWidth*ratio*zoom-plane.clientWidth)/2);
    const top=Math.max(0,(image.naturalHeight*ratio*zoom-plane.clientHeight)/2);
    x=clamp(x,-left,left);y=clamp(y,-top,top);
    image.style.transform=`translate(${x}px,${y}px) scale(${zoom})`;
    dialog.querySelector('[data-touch-scale]').textContent=Math.round(zoom*100)+'%';
    dialog.querySelector('[data-touch-zoom="out"]').disabled=zoom<=1;
    dialog.querySelector('[data-touch-zoom="in"]').disabled=zoom>=5;
  }
  function setZoom(value) {zoom=clamp(value,1,5); if(zoom===1) x=y=0;transform();}
  function media(item) {
    const file=safeUrl(item.url);
    const medium=kind(item);
    if (medium==='image') return `<img src="${file || safeUrl(item.preview)}" alt="${esc(item.alt || item.filename)}" draggable="false">`;
    if (medium==='video' || medium==='audio') return `<${medium} src="${file}" controls preload="metadata" aria-label="${esc(item.filename)}"></${medium}>`;
    if(item.mime==='application/pdf' && file) return `<object data="${file}" type="application/pdf" aria-label="${esc(item.filename)}"><p>Use Open original to read this document.</p></object>`;
    return '<p>Open the original file to view it.</p>';
  }
  function render(focused) {
    const item=state.items[index];
    if (!item) return;
    pointers.clear();initial=null;swiping=false;zoom=1;x=y=0;
    const hasImage=kind(item)==='image', original=safeUrl(item.url);
    dialog.innerHTML=`<header class="ccsb-touch-dialog-head"><div><h2 id="ccsb-touch-preview-name" title="${esc(item.filename)}">${esc(item.filename)}</h2>
      <small>${index+1} of ${state.total || state.items.length} · ${esc(bytes(item.size))}</small></div>
      <button type="button" data-touch-close aria-label="Close preview" autofocus>×</button></header>
      <div class="ccsb-touch-stage ${hasImage?'is-image':''}">${media(item)}</div>
      <div class="ccsb-touch-preview-bar">
        <button type="button" data-touch-step="-1" aria-label="Previous preview" ${index<=0?'disabled':''}>←</button>
        <button type="button" data-touch-step="1" aria-label="Next preview" ${index>=state.items.length-1 && state.page>=state.pages?'disabled':''}>→</button>
        ${hasImage?`<button type="button" data-touch-zoom="out" aria-label="Zoom out" disabled>−</button>
          <button type="button" data-touch-zoom="fit" aria-label="Fit image"><span data-touch-scale>100%</span></button>
          <button type="button" data-touch-zoom="in" aria-label="Zoom in">+</button>`:''}
        <button type="button" data-touch-properties>Properties</button>
        ${original?`<a href="${original}" target="_blank" rel="noopener noreferrer">Original</a>`:''}
      </div>`;
    plane=dialog.querySelector('.ccsb-touch-stage');
    image=plane.querySelector('img');
    if(image) {
      image.addEventListener('load',transform);
      image.addEventListener('error',()=>{
        image.hidden=true;
        plane.insertAdjacentHTML('beforeend','<p>Preview unavailable. Use Original to open the file.</p>');
      },{once:true});
      if(image.complete) transform();
    }
    const on=plane.querySelector('video,audio,object');
    on?.addEventListener('error',()=>{on.hidden=true;plane.insertAdjacentHTML('beforeend','<p>Preview unavailable. Use Original to open the file.</p>');},{once:true});
    if (focused) (dialog.querySelector(focused+':not([disabled])') || dialog.querySelector('[data-touch-close]')).focus({preventScroll:true});
  }
  function open(id,source) {
    const target=state.items.findIndex(item=>item.id===id);
    if (target<0 || root.querySelector('dialog[open]')) return false;
    index=target;origin=source || document.activeElement;render();dialog.showModal();return true;
  }
  async function step(direction,focus) {
    if (shifting) return;
    if (direction>0 && index===state.items.length-1 && state.page<state.pages) {
      shifting=true;
      try {await load(true,true);} finally {shifting=false;}
      if (!dialog.open) return;
    }
    if (!state.items[index+direction]) return;
    index+=direction;render(focus);
  }
  function begin(e) {
    if (e.button!==0 || !image || image.hidden || !e.target.closest('.ccsb-touch-stage')) return;
    pointers.set(e.pointerId,point(e));plane.setPointerCapture(e.pointerId);
    if (pointers.size===1) {initial={...point(e),panX:x,panY:y};swiping=zoom===1;}
    if (pointers.size===2) {
      const [a,b]=[...pointers.values()];
      initial={distance:Math.max(1,Math.hypot(a.x-b.x,a.y-b.y)),zoom,panX:x,panY:y};
      swiping=false;
    }
  }
  function move(e) {
    if(!pointers.has(e.pointerId) || !initial) return;
    pointers.set(e.pointerId,point(e));
    if(pointers.size>=2 && initial.distance) {
      const [a,b]=[...pointers.values()];
      setZoom(initial.zoom*Math.hypot(a.x-b.x,a.y-b.y)/initial.distance);
    } else if (zoom>1 && !initial.distance) {
      x=initial.panX+e.clientX-initial.x;y=initial.panY+e.clientY-initial.y;transform();
    }
  }
  function end(e) {
    if(!pointers.delete(e.pointerId)) return;
    if (!pointers.size && swiping && e.type==='pointerup') {
      const dx=e.clientX-initial.x,dy=e.clientY-initial.y;
      if (Math.abs(dx)>=45 && Math.abs(dx)>Math.abs(dy)*1.4) step(dx<0?1:-1);
    }
    swiping=false;
    const remaining=[...pointers.values()][0];
    initial=remaining?{...remaining,panX:x,panY:y}:null;
  }
  dialog.addEventListener('pointerdown',begin);
  dialog.addEventListener('pointermove',move);
  for(const type of ['pointerup','pointercancel','lostpointercapture']) dialog.addEventListener(type,end);
  dialog.addEventListener('click',event=>{
    const control=event.target.closest('button');
    if (!control) return;
    if(control.hasAttribute('data-touch-close')) dialog.close();
    if(control.dataset.touchStep) step(Number(control.dataset.touchStep),`[data-touch-step="${control.dataset.touchStep}"]`);
    if(control.dataset.touchZoom) setZoom(control.dataset.touchZoom==='fit'?1:zoom*(control.dataset.touchZoom==='in'?1.5:1/1.5));
    if(control.hasAttribute('data-touch-properties')) {
      const item=state.items[index];
      beforeClose=true;
      dialog.close();
      properties(item.id,origin);
    }
  });
  dialog.addEventListener('keydown',e=>{
    if (e.target.closest('audio,video,object') || !['ArrowLeft','ArrowRight'].includes(e.key)) return;
    e.preventDefault();
    step(e.key==='ArrowRight'?1:-1,e.target.matches('[data-touch-step]')?'[data-touch-step="'+e.target.dataset.touchStep+'"]':'[data-touch-close]');
  });
  dialog.addEventListener('close',()=>{
    dialog.replaceChildren();plane=image=null;pointers.clear();
    if (!beforeClose) close(origin);
    beforeClose=false;
  });
  window.visualViewport?.addEventListener('resize',()=>{if(dialog.open)transform();});
  return open;
};
