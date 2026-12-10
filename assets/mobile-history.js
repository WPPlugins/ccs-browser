/* Standalone-only Back handling. Workspace supplies its own dialog coordinator. */
window.ccsbMobileHistory = (root,enabled) => {
  let active=null, serial=0, restoring=false;
  const token=()=>history.state?.ccsbDialog || 0;
  const set=(method,id)=>history[method]({...history.state,ccsbDialog:id},'');
  if(token()) set('replaceState',0);
  const observer=new MutationObserver(records=>{
    const changed=[...new Set(records.map(record=>record.target))].filter(node=>node.tagName==='DIALOG');
    const showing=changed.filter(node=>node.open && enabled(node)).at(-1);
    if(showing&&showing!==active?.node) {
      active={node:showing,id:++serial};
      set(token()?'replaceState':'pushState',active.id);
    } else if(active&&!active.node.open) {
      const closing=active.id;active=null;
      if(!restoring&&token()===closing) queueMicrotask(()=>{if(!active&&token()===closing)history.back();});
    }
  });
  observer.observe(root,{subtree:true,attributes:true,attributeFilter:['open']});
  window.addEventListener('popstate',()=>{
    if(!enabled(active?.node))return;
    if(active&&active.id!==token()) {
      const {node,id}=active;
      restoring=true;
      if(node.dispatchEvent(new Event('cancel',{cancelable:true})))node.close();
      if(!node.open)active=null;
      else set('pushState',id);
      restoring=false;
    } else if(!active&&token())set('replaceState',0);
  });
};
