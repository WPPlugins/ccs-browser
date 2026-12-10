/* Core Media REST uploads. Retry rejected files and known attachments without duplicate POSTs. */
window.ccsbStandardUpload = ({root,state,config,api,discard,feedback,reload}) => {
  const input=root.querySelector('#ccsb-file-input');
  const upload=root.querySelector('.ccsb-upload');
  const camera=document.createElement('input');
  camera.type='file';camera.accept='image/*';camera.setAttribute('capture','environment');camera.hidden=true;
  camera.setAttribute('aria-label','Take photo');
  input.after(camera);
  const dialog=document.createElement('dialog');
  dialog.className='ccsb-dialog ccsb-standard-queue';
  dialog.setAttribute('aria-labelledby','ccsb-standard-title');
  dialog.innerHTML='<header class="ccsb-touch-dialog-head"><h2 id="ccsb-standard-title">Upload media</h2><button type="button" data-standard-close aria-label="Close upload queue">×</button></header>'+
    '<div class="ccsb-standard-body"><p data-standard-destination></p><div class="ccsb-dialog-buttons">'+
    '<button type="button" data-standard-choose>Choose files</button><button type="button" class="ccsb-touch-camera" data-standard-camera>Take photo</button></div>'+
    '<p role="status" data-standard-summary></p><ul aria-label="Upload files" data-standard-entries></ul></div>';
  root.append(dialog);
  const queue=[];
  const isCompact=()=>root.hasAttribute('data-ccsb-mobile');
  const limit=Number(config.maxUpload)||0;
  let folder=0, active=false, sequence=0, refresh=false;
  const summary=dialog.querySelector('[data-standard-summary]');
  const entries=dialog.querySelector('[data-standard-entries]');
  const knownFailure=entry=>['failed','canceled','placement'].includes(entry.status)&&!entry.invalid;
  const message={queued:'Waiting',uploading:'Uploading',processing:'Creating attachment',uploaded:'Uploaded',failed:'Failed',
    placement:'Uploaded · folder assignment pending',canceled:'Canceled',unknown:'Upload status unknown'};
  function render(entry) {
    let row=entries.querySelector('[data-standard-id="'+entry.number+'"]');
    if(!row) {
      row=document.createElement('li');row.dataset.standardId=entry.number;entries.append(row);
    }
    row.replaceChildren();
    const name=document.createElement('strong');name.textContent=entry.file.name;row.append(name);
    const status=document.createElement('span'); status.className='ccsb-standard-state';
    status.textContent=message[entry.status]+(entry.message?' · '+entry.message:'');row.append(status);
    if(['uploading','processing'].includes(entry.status)) {
      const progress=document.createElement('progress');progress.max=entry.file.size;
      progress.value=entry.loaded;progress.setAttribute('aria-label','Progress for '+entry.file.name);
      row.append(progress);
    }
    if(entry.status==='queued' || knownFailure(entry)) {
      const control=document.createElement('button');control.type='button';
      control.dataset.standardAction=entry.status==='queued'?'cancel':'retry';
      control.textContent=entry.status==='queued'?'Cancel':'Retry';
      row.append(control);
    }
    if (entry.session && config.loginUrl) {
      const link=document.createElement('a');link.href=config.loginUrl;link.target='_blank';link.rel='noopener';
      link.textContent='Sign in in a new tab';row.append(link);
    }
    const complete=queue.filter(item=>item.status==='uploaded').length;
    const failed=queue.filter(item=>['failed','unknown','placement'].includes(item.status)).length;
    summary.textContent=`${complete} uploaded${failed?', '+failed+' need attention':''}`;
  }
  function title() {
    folder=state.folder;
    const location=root.querySelector('.ccsb-main h1')?.textContent;
    dialog.querySelector('[data-standard-destination]').textContent='Destination · '+(folder?location:'Unorganized');
  }
  function open() {
    if(dialog.open) return;
    title();dialog.showModal();dialog.querySelector('[data-standard-close]').focus();
  }
  function send(entry) {
    return new Promise(resolve=>{
      const request=new XMLHttpRequest();
      const finish=(status,note='',id=0)=>resolve({status,note,id});
      request.open('POST',config.mediaUrl);
      request.responseType='json';request.timeout=120000;
      request.setRequestHeader('X-WP-Nonce',config.nonce);
      request.upload.onprogress=e=>{
        if(!e.lengthComputable) return;
        entry.loaded=entry.file.size*e.loaded/e.total;
        const bar=entries.querySelector('[data-standard-id="'+entry.number+'"] progress');
        if(bar)bar.value=entry.loaded;
      };
      request.upload.onload=()=>{entry.status='processing';entry.loaded=entry.file.size;render(entry);};
      request.onload=()=>{
        const data=request.response;
        if(request.status>=200 && request.status<300 && Number(data?.id)>0) finish('uploaded','',Number(data.id));
        else if(request.status>=400&&request.status<500) {
          entry.session=request.status===401 || data?.code==='rest_cookie_invalid_nonce';
          finish('failed',data?.message||(request.status===413?'The server rejected the file size.':'WordPress rejected this file.'));
        } else finish('unknown','Check Recent Uploads before adding this file again.');
      };
      request.onerror=request.ontimeout=()=>finish('unknown','Connection interrupted. Check Recent Uploads before adding this file again.');
      const form=new FormData();form.append('file',entry.file,entry.file.name);
      request.send(form);
    });
  }
  async function pump() {
    if (active) return;
    const entry=queue.find(item=>item.status==='queued');
    if(!entry) {
      if(refresh){refresh=false;await reload();}
      upload.disabled=false;state.uploading=false;
      if(queue.length)feedback(summary.textContent,queue.some(item=>['failed','unknown','placement'].includes(item.status)));
      return;
    }
    active=true;state.uploading=true;upload.disabled=!isCompact();
    entry.status='uploading';entry.message='';entry.loaded=0;render(entry);
    try {
      if (!entry.id) {
        if(entry.session) {
          await config.renewMediaSession();entry.session=false;
        }
        const result=await send(entry);
        entry.status=result.status;entry.message=result.note;entry.id=result.id;
      } else entry.status='uploaded';
      if (entry.id) {
        refresh=true;
        if(entry.folder) {
          try {await api(config.organizationUrl,{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({ids:[entry.id],folder:entry.folder})});}
          catch (err) {entry.status='placement';entry.message=err.message;}
        }
      }
    } catch(error) {entry.status='failed';entry.message=error.message;}
    finally {render(entry);active=false;void pump();}
  }
  function handleFileChoice(control) {
    const files=[...control.files];control.value='';
    if(!files.length || !discard()) return;
    for(const file of files) {
      if(queue.length>=50) {
        const replace=queue.findIndex(item=>['uploaded','canceled'].includes(item.status));
        if(replace<0){feedback('Resolve waiting uploads before adding more files.',true);break;}
        entries.querySelector('[data-standard-id="'+queue[replace].number+'"]')?.remove();queue.splice(replace,1);
      }
      const invalid=!file.size || limit&&file.size>limit;
      const entry={file,folder,number:++sequence,status:invalid?'failed':'queued',
        message:invalid?(file.size?'This file exceeds the upload limit.':'This file is empty.'):'' ,invalid,loaded:0,id:0};
      queue.push(entry);render(entry);
    }
    void pump();
  }
  upload.addEventListener('click',()=>{
    if(!discard()) return;
    if(isCompact()) open();
    else {title();input.click();}
  });
  input.addEventListener('change',()=>handleFileChoice(input));
  camera.addEventListener('change',()=>handleFileChoice(camera));
  dialog.addEventListener('click',event=>{
    const control=event.target.closest('button');
    if(!control) return;
    if(control.hasAttribute('data-standard-close')) dialog.close();
    if(control.hasAttribute('data-standard-choose')) input.click();
    if(control.hasAttribute('data-standard-camera')) camera.click();
    const entry=queue.find(item=>item.number===Number(control.closest('[data-standard-id]')?.dataset.standardId));
    if(!entry) return;
    if(control.dataset.standardAction==='cancel'&&entry.status==='queued'){entry.status='canceled';render(entry);}
    if(control.dataset.standardAction==='retry'&&knownFailure(entry)){entry.status='queued';render(entry);void pump();}
  });
  dialog.addEventListener('close',()=>upload.focus({preventScroll:true}));
};
