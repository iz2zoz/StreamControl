// DOM/fetch fixture: no Google API or browser needed.
'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
class Element {
    constructor(value=''){this.value=value;this.disabled=false;this.checked=false;this.children=[];this.handlers={};this.textContent='';}
    addEventListener(type,fn){this.handlers[type]=fn;}
    replaceChildren(...children){this.children=children;}
    fire(type,event={}){return this.handlers[type]?.(event);}
}
class Option {constructor(title,id){this.textContent=title;this.value=id;}}
const fields=Object.fromEntries(['channel','agent','stream','profile','playlist','confirm_mapping','catalog_token','csrf','label','default_title','description','thumbnail'].map(name=>[name,new Element()]));
Object.assign(fields.channel,{value:'UC_one'});Object.assign(fields.agent,{value:'a'.repeat(32)});
fields.label.value='Draft';fields.default_title.value='Title';fields.description.value='Text';fields.thumbnail.value='chosen.png';
fields.csrf.value='csrf';
const form=new Element(),submit=new Element(),reload=new Element(),status=new Element();
form.elements={namedItem:name=>fields[name]};form.dataset={catalogUrl:'youtube_catalogs.php'};
const elements={'yt-template-form':form,'yt-template-submit':submit,'yt-catalog-reload':reload,'yt-catalog-status':status};
const requests=[];
const fakeFetch=(url,options)=>new Promise(resolve=>requests.push({url,params:Object.fromEntries(options.body.entries()),signal:options.signal,resolve}));
const flush=()=>new Promise(resolve=>setImmediate(resolve));
const reply=(req,tag,extras={})=>req.resolve({ok:true,status:200,redirected:false,json:async()=>({
    channel:req.params.channel,agent:req.params.agent,streams:[{id:'key_'+tag,title:'Key '+tag}],
    playlists:[{id:'playlist_'+tag,title:'Playlist '+tag}],profiles:['Profile '+tag],ready:true,token:'a'.repeat(64),...extras
})});
const blocked=()=>{for(const key of ['stream','profile','playlist','confirm_mapping'])assert.equal(fields[key].disabled,true);assert.equal(submit.disabled,true);assert.equal(fields.catalog_token.value,'');assert.equal(fields.confirm_mapping.checked,false);assert.equal(fields.stream.children.length,1);assert.equal(fields.profile.children.length,1);assert.equal(fields.playlist.children.length,1);};
const available=tag=>{assert.equal(submit.disabled,false);assert.equal(fields.stream.children[1].value,'key_'+tag);assert.equal(fields.profile.children[1].value,'Profile '+tag);assert.equal(fields.playlist.children[1].value,'playlist_'+tag);};
vm.runInNewContext(fs.readFileSync('webapp/public/assets/youtube_catalogs.js','utf8'),{
    document:{getElementById:id=>elements[id]},window:{addEventListener(){}},Option,fetch:fakeFetch,AbortController,URLSearchParams,setTimeout,clearTimeout,console,Error
});
(async()=>{
    blocked();assert.equal(requests[0].params.channel,'UC_one');assert.equal(requests[0].params.csrf,'csrf');
    reply(requests[0],'one');await flush();available('one');
    fields.stream.value='key_one';fields.profile.value='Profile one';fields.confirm_mapping.checked=true;
    fields.channel.value='UC_two';fields.channel.fire('change');blocked();
    fields.agent.value='b'.repeat(32);fields.agent.fire('change');blocked();
    assert.equal(requests[1].signal.aborted,true);
    reply(requests[2],'two_b');await flush();available('two_b');
    reply(requests[1],'stale');await flush();available('two_b');
    assert.equal(fields.label.value,'Draft');assert.equal(fields.default_title.value,'Title');assert.equal(fields.description.value,'Text');assert.equal(fields.thumbnail.value,'chosen.png');
    fields.confirm_mapping.checked=true;fields.stream.fire('change');assert.equal(fields.confirm_mapping.checked,false);
    fields.channel.value='UC_three';let prevented=false;
    form.fire('submit',{preventDefault(){prevented=true;}});assert.equal(prevented,true);blocked();
    requests[3].resolve({ok:false,status:500});await flush();blocked();assert.match(status.textContent,/Impossibile/);
    reload.fire('click');reply(requests[4],'wrong',{channel:'UC_wrong'});await flush();blocked();
    reload.fire('click');reply(requests[5],'empty',{streams:[],ready:false});await flush();blocked();assert.match(status.textContent,/Sincronizza/);
    reload.fire('click');reply(requests[6],'three');await flush();available('three');
    console.log('PASS: YouTube model catalogs, synchronized selectors, stale responses, blocked submit, retry, preserved draft');
})().catch(err=>{console.error(err);process.exitCode=1;});
