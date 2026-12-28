'use strict';
(() => {
    const root=document.getElementById('switcher');
    if(!root)return;
    const el=id=>document.getElementById(id),
        scenes=el('sw-scene-buttons'), transition=el('sw-transition-select'),
        apply=el('sw-transition-apply'), take=el('sw-take'), cancel=el('sw-cancel'),
        requestText=el('sw-request');
    const operator=root.dataset.operator==='1';
    let data=null, sending=false, reading=false, stopped=false, watch='', signature='', lastSuccess=0, generation=0;
    function badge(id, text, tone){const node=el(id);node.className='badge '+tone;node.textContent=text;}
    function disable(){
        scenes.querySelectorAll('button').forEach(b=>b.disabled=true);
        transition.disabled=apply.disabled=take.disabled=cancel.disabled=true;
    }
    function image(kind, name, jpeg, placeholder){
        const img=el('sw-'+kind+'-image'), missing=el('sw-'+kind+'-placeholder');
        el('sw-'+kind+'-name').textContent=name||'—';
        if(typeof jpeg==='string'&&jpeg.length){
            const src='data:image/jpeg;base64,'+jpeg;
            if(img.getAttribute('src')!==src)img.src=src;
            img.hidden=false;missing.hidden=true;
        }else{
            img.hidden=true;img.removeAttribute('src');missing.hidden=false;missing.textContent=placeholder;
        }
    }
    function clear(message){
        data=null;signature='';lastSuccess=0;disable();scenes.replaceChildren();
        transition.replaceChildren(new Option('Non disponibile',''));
        image('program',null,null,message);image('preview',null,null,message);
        badge('sw-obs-status',message,'stale');badge('sw-control-status','Non disponibile','stale');
        badge('sw-mode','Studio Mode —','stale');
        el('sw-collection').textContent='Raccolta scene: —';el('sw-updated').textContent='—';
        el('sw-frames').textContent='Miniature non disponibili';
        el('sw-reason').textContent=message;
        cancel.hidden=true;
    }
    function available(){return operator&&!sending&&!stopped&&!!data?.allowed&&!document.hidden&&Date.now()-lastSuccess<8000;}
    function controls(){
        const sw=data?.switcher, c=sw?.context, yes=available()&&!!c;
        scenes.querySelectorAll('button').forEach(b=>{
            b.disabled=!yes||b.dataset.scene===(c?.studio?c?.preview:c?.program);
        });
        transition.disabled=!yes;
        apply.disabled=!yes||!transition.value||transition.value===c?.transition;
        take.disabled=!yes||!c?.studio||!c.preview||c.preview===c.program;
        cancel.hidden=!(operator&&data?.pending?.cancelable);cancel.disabled=sending||!operator||!data?.pending?.cancelable;
    }
    function render(d){
        data=d;lastSuccess=Date.now();
        const sw=d.switcher,c=sw?.context,f=d.frame;
        badge('sw-obs-status',d.status,d.state==='streaming'?'online':d.state==='ready'?'online':'stale');
        badge('sw-mode',c?(c.studio?'Studio Mode attiva':'Studio Mode disattivata'):'Studio Mode —',c?.studio?'online':'stale');
        el('sw-collection').textContent='Raccolta scene: '+(c?.collection||'—');
        el('sw-updated').textContent=d.updated?'Stato scene: '+d.updated:'Stato scene non disponibile';
        const pgm=c?.program||f?.program_name, pvw=c?(c.studio?c.preview:null):f?.preview_name;
        // An older image must never masquerade as the newly selected scene.
        const sameCollection=!c||f?.collection===c.collection;
        const pgmJpeg=sameCollection&&pgm&&f?.program_name===pgm?f.program_jpeg:null;
        const pvwJpeg=sameCollection&&pvw&&f?.preview_name===pvw?f.preview_jpeg:null;
        const miss=d.frame_enabled?'Miniatura in aggiornamento':'Condivisione miniature non abilitata';
        image('program',pgm,pgmJpeg,miss);
        image('preview',pvw,pvwJpeg,c&&!c.studio||(!c&&f?.preview_state==='off')?'Studio Mode disattivata':miss);
        el('sw-frames').textContent=d.frame_updated?'Ultime miniature: '+d.frame_updated:'Miniature non disponibili';
        badge('sw-control-status',d.allowed?'Disponibile':d.pending?'In attesa':'Non disponibile',d.allowed?'online':'stale');
        el('sw-reason').textContent=d.reason;
        el('sw-mode-hint').textContent=c?.studio?'Scegli una scena per la Preview; TAKE manda in Program la Preview confermata.':
            c?'Studio Mode disattivata: la selezione manda la scena in Program con la transizione corrente.':'Attendi uno stato recente delle scene.';
        // Keep focused controls intact across polls unless the catalog or observed state changes.
        const next=JSON.stringify(sw||null);
        if(next!==signature){
            signature=next;scenes.replaceChildren();
            for(const name of sw?.scenes||[]){
                const b=document.createElement('button');b.type='button';b.className='switch-scene';b.dataset.scene=name;
                const text=document.createElement('span');text.textContent=name;b.append(text);
                if(c.program===name||c.preview===name){
                    const tag=document.createElement('small');tag.textContent=c.program===name&&c.preview===name?'PGM / PVW':c.program===name?'PGM':'PVW';
                    b.append(tag);
                    if(c.program===name)b.classList.add('is-program');
                    if(c.preview===name)b.classList.add('is-preview');
                }
                b.addEventListener('click',()=>send(c.studio?'set_preview':'set_program',name,c));
                scenes.append(b);
            }
            const previous=transition.value;
            transition.replaceChildren();
            for(const name of sw?.transitions||[])transition.append(new Option(name,name));
            if(!sw)transition.append(new Option('Non disponibile',''));
            transition.value=c?.transition||'';
            if(previous&&previous!==c?.transition&&sw?.transitions?.includes(previous)&&document.activeElement===transition)transition.value=previous;
        }
        take.textContent=c?.studio&&c.preview?'TAKE · '+c.preview:'TAKE · Transizione';
        el('sw-last-action').textContent=d.last?d.last.action+(d.last.target?' · '+d.last.target:''):'—';
        el('sw-last-status').textContent=d.last?.status||'Nessun comando registrato';
        el('sw-last-result').textContent=d.last?.result||'';
        controls();
    }
    async function call(action,extra={},timeout=8000){
        const controller=new AbortController(), timer=setTimeout(()=>controller.abort(),timeout);
        try{
            const r=await fetch('switcher_api.php',{method:'POST',credentials:'same-origin',cache:'no-store',signal:controller.signal,
                body:new URLSearchParams({csrf:root.dataset.csrf,agent:root.dataset.agent,action,...extra})});
            if(r.redirected||r.status===401||r.status===403){stopped=true;clear('Sessione scaduta o accesso negato');throw Error('Accedi nuovamente.');}
            if(!r.headers.get('content-type')?.includes('application/json'))throw Error('Risposta server non valida.');
            const result=await r.json();
            if(!r.ok){const err=Error(result.error||'Comando rifiutato.');err.definitive=r.status>=400&&r.status<500;throw err;}
            return result;
        }finally{clearTimeout(timer);}
    }
    async function refresh(){
        if(reading||sending||stopped||document.hidden)return;
        reading=true;const epoch=generation;
        try{
            const d=await call('status',{watch});
            if(!document.hidden&&!sending&&epoch===generation)render(d);
        }catch(e){if(!stopped&&epoch===generation)clear('Connessione non disponibile');}
        finally{reading=false;if(epoch!==generation&&!sending&&!document.hidden)refresh();}
    }
    async function send(action,target,context){
        if(!available()||JSON.stringify(context)!==JSON.stringify(data?.switcher?.context))return;
        if(action==='set_program'||action==='take'){
            if(!window.confirm('Mandare in PROGRAM "'+target+'" sulla regia '+root.dataset.label+'?'))return;
        }else if(action==='set_transition'){
            if(!window.confirm('Impostare in OBS la transizione "'+target+'"? Rimarrà selezionata anche per gli altri comandi OBS.'))return;
        }
        if(!available())return;
        sending=true;generation++;disable();requestText.textContent='Richiesta in corso…';
        try{
            const result=await call(action,{target,context:JSON.stringify(context)});
            watch=result.id;requestText.textContent=result.message;
        }catch(e){requestText.textContent=e.definitive?e.message:'Esito della richiesta non confermato. Controlla Program e lo storico; nessun reinvio automatico.';}
        finally{sending=false;data=null;disable();refresh();}
    }
    transition.addEventListener('change',controls);
    apply.addEventListener('click',()=>{if(data?.switcher)send('set_transition',transition.value,data.switcher.context);});
    take.addEventListener('click',()=>{if(data?.switcher?.context.preview)send('take',data.switcher.context.preview,data.switcher.context);});
    cancel.addEventListener('click',async ()=>{
        if(sending||!operator||!data?.pending?.cancelable)return;
        const command_id=data.pending.id; sending=true;generation++;disable();
        try{const r=await call('cancel_command',{command_id});watch=r.id;requestText.textContent=r.message;}
        catch(e){requestText.textContent=e.definitive?e.message:'Esito annullamento non confermato. Verifica lo stato.';}
        finally{sending=false;data=null;disable();refresh();}
    });
    document.addEventListener('visibilitychange',()=>{if(document.hidden){generation++;clear('In pausa');}else refresh();});
    setInterval(()=>{if(!document.hidden){if(lastSuccess&&Date.now()-lastSuccess>8000)clear('Dati non aggiornati');refresh();}},3000);
    refresh();
})();
