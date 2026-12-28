'use strict';
(() => {
    const root=document.getElementById('switcher');
    if(!root)return;
    const el=id=>document.getElementById(id),
        scenes=el('sw-scene-buttons'), transition=el('sw-transition-select'),
        apply=el('sw-transition-apply'), take=el('sw-take'), cancel=el('sw-cancel'),
        requestText=el('sw-request'), sources=el('sw-source-list');
    const outputButtons={
        start_stream:el('sw-start-stream'),stop_stream:el('sw-stop-stream'),
        start_record:el('sw-start-record'),stop_record:el('sw-stop-record')
    };
    const operator=root.dataset.operator==='1';
    const audioList=el('sw-audio-list'), audioRows=new Map();
    let audioContext='';
    const audioKey=input=>JSON.stringify([input.name,input.uuid,input.db,input.muted]);
    const audioAction=action=>['mute_input','unmute_input','set_input_volume'].includes(action);
    function audioAvailable(){
        return available()&&data?.audio_allowed===true&&Array.isArray(data?.audio);
    }
    function audioControl(row){
        const enabled=audioAvailable()&&data.audio.some(input=>audioKey(input)===row.key);
        row.mute.disabled=row.slider.disabled=!enabled;
        row.apply.disabled=!enabled||!Number.isFinite(Number(row.slider.value))||Math.abs(Number(row.slider.value)-row.input.db)<0.099;
    }
    function clearAudio(){
        audioRows.clear();audioContext='';audioList.replaceChildren();
    }
    function renderAudio(d){
        const inputList=Array.isArray(d.audio)?d.audio:[], ctx=d.switcher?.context;
        badge('sw-audio-status',d.audio_allowed?'Disponibile':Array.isArray(d.audio)?'Consultazione':'Non disponibile',d.audio_allowed?'online':'stale');
        el('sw-audio-reason').textContent=!Array.isArray(d.audio)?'Abilita il mixer remoto nell’agent aggiornato e attendi la sincronizzazione.':
            !inputList.length?'Nessuna sorgente audio rilevata.':d.audio_allowed?'Modifica il fader e premi Applica, oppure usa Mute.':'Comandi sospesi: verifica consenso, stato OBS e palinsesto.';
        const contextKey=JSON.stringify(ctx||null);
        const keys=inputList.map(audioKey);
        // Keep a draft fader while only the signal peaks change. Discard drafts when OBS
        // changes its source identity, actual fader/mute or scene context.
        if(contextKey!==audioContext||JSON.stringify(keys)!==JSON.stringify([...audioRows.values()].map(row=>row.key))){
            clearAudio();audioContext=contextKey;
            for(const input of inputList){
                const row=document.createElement('div');row.className='switch-audio-row';
                const head=document.createElement('div');head.className='switch-audio-head';
                const title=document.createElement('strong');title.textContent=input.name;
                const actual=document.createElement('span');actual.className='muted';actual.textContent='OBS: '+input.db.toFixed(1)+' dB';
                head.append(title,actual);
                const meter=document.createElement('meter');meter.min=-60;meter.max=0;meter.low=-18;meter.high=-6;meter.optimum=-12;
                meter.className='switch-audio-meter';meter.setAttribute('aria-label','Picco audio '+input.name);
                const level=document.createElement('small');level.className='switch-audio-level muted';
                const track=document.createElement('div');track.className='switch-audio-track';track.append(meter,level);
                const controls=document.createElement('div');controls.className='switch-audio-controls';
                const slider=document.createElement('input');slider.type='range';slider.min='-100';slider.max='26';slider.step='0.1';slider.value=String(input.db);
                slider.setAttribute('aria-label','Volume '+input.name);
                const draft=document.createElement('span');draft.className='switch-audio-value';draft.textContent=input.db.toFixed(1)+' dB';
                const apply=document.createElement('button');apply.type='button';apply.className='secondary';apply.textContent='Applica';
                const mute=document.createElement('button');mute.type='button';mute.className=input.muted?'danger':'secondary';mute.textContent=input.muted?'MUTED · Riattiva':'Mute';
                controls.append(slider,draft,apply,mute);row.append(head,track,controls);audioList.append(row);
                const entry={key:audioKey(input),input,slider,apply,mute,meter,level};
                audioRows.set(input.name,entry);
                slider.addEventListener('input',()=>{draft.textContent=Number(slider.value).toFixed(1)+' dB';audioControl(entry);});
                apply.addEventListener('click',()=>send('set_input_volume',input.name,ctx,null,{...input,value_db:Number(slider.value)}));
                mute.addEventListener('click',()=>send(input.muted?'unmute_input':'mute_input',input.name,ctx,null,{...input,value_db:null}));
            }
        }
        for(const input of inputList){
            const row=audioRows.get(input.name);if(!row)continue;
            const peak=typeof input.peak_db==='number'&&Number.isFinite(input.peak_db)?input.peak_db:null;
            row.meter.hidden=peak===null;row.meter.value=peak===null?-60:Math.max(-60,Math.min(0,peak));
            row.level.textContent=peak===null?'Picco —':peak<=-100?'Picco ≤ −100 dBFS':'Picco '+peak.toFixed(1)+' dBFS';
            audioControl(row);
        }
    }
    let data=null, sending=false, reading=false, stopped=false, watch='', signature='', sourceSignature='', lastSuccess=0, generation=0;
    function badge(id, text, tone){const node=el(id);node.className='badge '+tone;node.textContent=text;}
    function disable(){
        for(const row of audioRows.values())row.mute.disabled=row.slider.disabled=row.apply.disabled=true;
        scenes.querySelectorAll('button').forEach(b=>b.disabled=true);
        sources.querySelectorAll('button').forEach(b=>b.disabled=true);
        Object.values(outputButtons).forEach(b=>b.disabled=true);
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
        data=null;signature='';sourceSignature='';lastSuccess=0;disable();scenes.replaceChildren();sources.replaceChildren();
        transition.replaceChildren(new Option('Non disponibile',''));
        image('program',null,null,message);image('preview',null,null,message);
        badge('sw-obs-status',message,'stale');badge('sw-control-status','Non disponibile','stale');
        badge('sw-mode','Studio Mode —','stale');
        el('sw-collection').textContent='Raccolta scene: —';el('sw-updated').textContent='—';
        el('sw-frames').textContent='Miniature non disponibili';
        el('sw-reason').textContent=message;
        badge('sw-stream-state','—','stale');badge('sw-record-state','—','stale');
        badge('sw-source-status','Non disponibile','stale');
        el('sw-output-reason').textContent=message;el('sw-source-reason').textContent=message;
        clearAudio();badge('sw-audio-status','Non disponibile','stale');el('sw-audio-reason').textContent=message;
        cancel.hidden=true;
    }
    function recent(){return operator&&!sending&&!stopped&&!!data&&!document.hidden&&Date.now()-lastSuccess<8000;}
    function available(){return recent()&&!!data?.allowed;}
    function outputAvailable(action){return recent()&&data?.outputs?.[action]===true;}
    function sourceAvailable(item){return available()&&data?.source_allowed===true&&
        data?.switcher?.items?.some(value=>JSON.stringify(value)===JSON.stringify(item));}
    function controls(){
        const sw=data?.switcher, c=sw?.context, yes=available()&&!!c;
        scenes.querySelectorAll('button').forEach(b=>{
            b.disabled=!yes||b.dataset.scene===(c?.studio?c?.preview:c?.program);
        });
        Object.entries(outputButtons).forEach(([action,button])=>button.disabled=!outputAvailable(action));
        sources.querySelectorAll('button').forEach(b=>b.disabled=!yes||data?.source_allowed!==true);
        for(const row of audioRows.values())audioControl(row);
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
        const recording=d.recording;
        badge('sw-stream-state',d.state==='streaming'?'IN ONDA':d.state==='reconnecting'?'Riconnessione':d.state==='ready'||d.state==='closed'?'Fermo':'—',d.state==='streaming'?'online':'stale');
        badge('sw-record-state',recording===true?'REC':recording===false?'Ferma':'—',recording===true?'offline':'stale');
        el('sw-output-reason').textContent=Object.values(d.outputs||{}).some(Boolean)
            ?'Comandi manuali disponibili; le dirette riservate al palinsesto restano protette.':
             d.pending?'Comando in attesa di esito.':'Output non controllabili: verifica consenso locale, versione agent, stato OBS e palinsesto.';
        const items=sw?.items;
        badge('sw-source-status',d.source_allowed?'Disponibile':'Non disponibile',d.source_allowed?'online':'stale');
        el('sw-source-reason').textContent=!Array.isArray(items)?'Abilita il consenso sorgenti nell’agent aggiornato.':
            !items.length?'Nessun elemento nelle scene correnti.':d.source_allowed?'Usa i pulsanti per mostrare o nascondere le sorgenti.':'Consultazione: verifica il consenso o lo stato della regia.';
        const itemSignature=JSON.stringify([c,items]);
        if(itemSignature!==sourceSignature){
            sourceSignature=itemSignature;sources.replaceChildren();
            if(c&&Array.isArray(items)){
                for(const scene of [...new Set([c.program,c.studio?c.preview:null].filter(Boolean))]){
                    const heading=document.createElement('h3');
                    heading.className='switch-source-heading';heading.textContent=(scene===c.program&&scene===c.preview?'Program / Preview':scene===c.program?'Program':'Preview')+' · '+scene;
                    sources.append(heading);
                    for(const item of items.filter(x=>x.scene===scene)){
                        const b=document.createElement('button');b.type='button';
                        b.className='switch-source '+(item.enabled?'is-visible':'is-hidden');
                        const text=document.createElement('span');text.textContent=item.name;
                        const tag=document.createElement('small');tag.textContent=item.enabled?'Visibile · Nascondi':'Nascosta · Mostra';
                        b.append(text,tag);
                        b.addEventListener('click',()=>send(item.enabled?'hide_source':'show_source',item.name,c,item));
                        sources.append(b);
                    }
                }
            }
        }
        const next=JSON.stringify(sw?{context:c,scenes:sw.scenes,transitions:sw.transitions,stable:sw.stable}:null);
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
        renderAudio(d);controls();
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
    async function send(action,target,context,item=null,audio=null){
        const output=Object.prototype.hasOwnProperty.call(outputButtons,action);
        const mixer=audioAction(action);
        function permitted(){
            if(mixer)return audioAvailable()&&!!audio&&JSON.stringify(context)===JSON.stringify(data?.switcher?.context)&&
                data.audio.some(input=>audioKey(input)===audioKey(audio))&&
                (action==='set_input_volume'?Number.isFinite(audio.value_db)&&audio.value_db>=-100&&audio.value_db<=26&&Math.abs(audio.value_db-audio.db)>=0.099:
                    audio.value_db===null&&audio.muted===(action==='unmute_input'));
            return output?outputAvailable(action):available()&&
                JSON.stringify(context)===JSON.stringify(data?.switcher?.context)&&(!item||sourceAvailable(item));
        }
        if(!permitted())return;
        if(output){
            const label=outputButtons[action].textContent;
            if(!window.confirm(label+' sulla regia '+root.dataset.label+'?'))return;
        }else if(mixer){
            const what=action==='set_input_volume'?'Impostare '+audio.value_db.toFixed(1)+' dB per':action==='mute_input'?'Silenziare':'Riattivare';
            if(!window.confirm(what+' "'+target+'" sulla regia '+root.dataset.label+'? La modifica può avere effetto in onda.'))return;
        }else if(item){
            if(!window.confirm((action==='show_source'?'Mostrare':'Nascondere')+' "'+item.name+'" nella scena "'+item.scene+'"? La visibilità può cambiare il segnale in onda.'))return;
        }else if(action==='set_program'||action==='take'){
            if(!window.confirm('Mandare in PROGRAM "'+target+'" sulla regia '+root.dataset.label+'?'))return;
        }else if(action==='set_transition'){
            if(!window.confirm('Impostare in OBS la transizione "'+target+'"? Rimarrà selezionata anche per gli altri comandi OBS.'))return;
        }
        if(!permitted())return;
        sending=true;generation++;disable();requestText.textContent='Richiesta in corso…';
        try{
            const extra=output?{}:{target,context:JSON.stringify(context),...(item?{source_item:JSON.stringify(item)}:{}),...(mixer?{audio_command:JSON.stringify({name:audio.name,uuid:audio.uuid,db:audio.db,muted:audio.muted,value_db:audio.value_db})}:{})};
            const result=await call(action,extra);
            watch=result.id;requestText.textContent=result.message;
        }catch(e){requestText.textContent=e.definitive?e.message:'Esito della richiesta non confermato. Controlla Program e lo storico; nessun reinvio automatico.';}
        finally{sending=false;data=null;disable();refresh();}
    }
    Object.entries(outputButtons).forEach(([action,button])=>button.addEventListener('click',()=>send(action)));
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
