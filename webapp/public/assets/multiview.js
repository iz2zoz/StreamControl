'use strict';
(() => {
    const wall=document.getElementById('mv-wall'), status=document.getElementById('mv-status');
    if(!wall || !status) return;
    const cards=new Map();
    let running=false, stopped=false, lastSuccess=0;
    function element(tag, cls, content) {
        const node=document.createElement(tag);
        if(cls)node.className=cls;
        if(content)node.textContent=content;
        return node;
    }
    function screen(kind) {
        const box=element('div','mv-screen '+kind.toLowerCase()), heading=element('div','mv-screen-title',kind);
        const area=element('div','mv-image'), img=element('img'), placeholder=element('div','mv-placeholder','In attesa');
        img.alt=kind; img.hidden=true;
        const name=element('div','mv-scene','—');
        area.append(img,placeholder);box.append(heading,area,name);
        return {box,img,placeholder,name};
    }
    function create(regie) {
        const card=element('section','panel mv-regie'), head=element('div','mv-regie-header'),
            label=element('a','',regie.label), badge=element('span','badge stale','In attesa'), screens=element('div','mv-screens'),
            pgm=screen('Program'), pvw=screen('Preview'), time=element('div','muted mv-time','—');
        label.href='obs.php?agent='+encodeURIComponent(regie.id);
        const live=element('a','button secondary mv-live-link','Regia live');live.href='switcher.php?agent='+encodeURIComponent(regie.id);
        head.append(label,badge,live);screens.append(pgm.box,pvw.box);card.append(head,screens,time);wall.append(card);
        const result={card,label,badge,pgm,pvw,time};cards.set(regie.id,result);return result;
    }
    function updateScreen(s,name,jpeg,message) {
        s.name.textContent=name||'—';
        if(typeof jpeg==='string' && jpeg.length>0){
            const src='data:image/jpeg;base64,'+jpeg;
            if(s.img.getAttribute('src')!==src)s.img.src=src;
            s.placeholder.hidden=true;s.img.hidden=false;
        }else{
            s.img.hidden=true;s.img.removeAttribute('src');s.placeholder.hidden=false;s.placeholder.textContent=message;
        }
    }
    function clear(message) {
        for(const c of cards.values()){
            updateScreen(c.pgm,null,null,message);updateScreen(c.pvw,null,null,message);
            c.badge.textContent=message;c.badge.className='badge stale';c.time.textContent='—';
        }
    }
    function render(data) {
        const seen=new Set();
        for(const r of data.regies){
            seen.add(r.id);const c=cards.get(r.id)||create(r), f=r.frame;
            c.label.textContent=r.label;c.badge.textContent=r.streaming?'Streaming OBS · '+r.status:r.status;
            c.badge.className='badge '+(f?.state==='ok'?'online':'stale');
            updateScreen(c.pgm,f?.program_name,f?.program_jpeg,r.status);
            updateScreen(c.pvw,f?.preview_name,f?.preview_jpeg,f?.preview_state==='off'?'Studio Mode disattivata':f?'Preview non disponibile':r.status);
            c.time.textContent=r.updated?'Ultima miniatura: '+r.updated:'Nessuna miniatura recente';
        }
        for(const [id,c] of cards)if(!seen.has(id)){c.card.remove();cards.delete(id);}
        status.textContent=data.regies.length?'Aggiornato alle '+new Date().toLocaleTimeString('it-IT'):'Nessuna regia associata.';
    }
    async function refresh() {
        if(running||stopped||document.hidden)return;
        running=true;
        const controller=new AbortController(), timeout=setTimeout(()=>controller.abort(),8000);
        try{
            const response=await fetch('multiview_data.php',{method:'POST',credentials:'same-origin',cache:'no-store',
                body:new URLSearchParams({csrf:wall.dataset.csrf}),signal:controller.signal});
            if(response.redirected||response.status===401||response.status===403){
                stopped=true;clear('Sessione scaduta');status.textContent='Sessione scaduta. Ricarica la pagina per accedere.';return;
            }
            if(!response.ok||!response.headers.get('content-type')?.includes('application/json'))throw Error('response');
            const data=await response.json();if(!Array.isArray(data.regies))throw Error('data');
            if(!document.hidden){render(data);lastSuccess=Date.now();}
        }catch{
            clear('Connessione non disponibile');status.textContent='Aggiornamento non riuscito; nuovo tentativo tra pochi secondi.';
        }finally{clearTimeout(timeout);running=false;}
    }
    document.addEventListener('visibilitychange',()=>{
        if(document.hidden){clear('In pausa');status.textContent='In pausa: scheda non visibile.';}
        else refresh();
    });
    setInterval(()=>{if(!document.hidden){if(lastSuccess&&Date.now()-lastSuccess>12000)clear('Dati non aggiornati');refresh();}},4000);
    refresh();
})();
