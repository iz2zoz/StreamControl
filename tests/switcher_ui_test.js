// DOM/fetch fixture: tests client behavior without an OBS process or browser.
'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
class Element {
    constructor(tag='div'){this.tagName=tag.toUpperCase();this.dataset={};this.children=[];this.handlers={};this.attrs={};this.value='';this.textContent='';this.hidden=false;this.disabled=false;this.className='';
        this.classList={add:(value)=>{this.className+=' '+value;}};}
    addEventListener(type,fn){this.handlers[type]=fn;}
    append(...items){this.children.push(...items);}
    replaceChildren(...items){this.children=items;}
    querySelectorAll(tag){return this.children.filter(n=>n.tagName===tag.toUpperCase());}
    getAttribute(key){return this[key]??null;}
    removeAttribute(key){delete this[key];}
    click(){if(!this.disabled)this.handlers.click?.();}
}
class Option extends Element {constructor(text,value){super('option');this.textContent=text;this.value=value;}}
const els=new Map(),get=id=>{if(!els.has(id))els.set(id,new Element());return els.get(id);};
const root=get('switcher');root.dataset={agent:'a'.repeat(32),label:'Regia test',operator:'1',csrf:'b'.repeat(64)};
const ctx={collection:'Regia',studio:true,program:'Camera',preview:'RVM',transition:'Fade'};
const sw={context:ctx,stable:true,scenes:['Camera','RVM','Tappo <test>'],transitions:['Cut','Fade']};
let snapshot={status:'In streaming',state:'streaming',allowed:true,reason:'Pronto',switcher:sw,pending:null,last:null,
              frame:{collection:'Altra',program_name:'Camera',program_jpeg:'fixture',preview_name:'RVM',preview_jpeg:'fixture'},frame_enabled:true};
const posts=[];let interval=null;
const document={hidden:false,activeElement:null,getElementById:get,createElement:t=>new Element(t),addEventListener(){}};
const fakeFetch=async(_,options)=>{
    const params=Object.fromEntries(options.body.entries());posts.push(params);
    const json=params.action==='status'?snapshot:{id:'c'.repeat(32),message:'Comando in coda'};
    if(params.action!=='status')snapshot={...snapshot,allowed:false,pending:{id:'c'.repeat(32),cancelable:true}};
    return {ok:true,status:200,redirected:false,headers:{get:()=> 'application/json'},json:async()=>structuredClone(json)};
};
vm.runInNewContext(fs.readFileSync('webapp/public/assets/switcher.js','utf8'),{
    document,Option,window:{confirm:()=>true},fetch:fakeFetch,AbortController,URLSearchParams,
    setTimeout,clearTimeout,setInterval:fn=>{interval=fn;},Date,JSON,console,Error
});
const flush=()=>new Promise(resolve=>setImmediate(resolve));
(async()=>{
    await flush();await flush();
    assert.equal(get('sw-take').disabled,false);
    assert.equal(get('sw-program-image').hidden,true,'old collection thumbnail withheld');
    assert.equal(get('sw-scene-buttons').children.length,3);
    const target=get('sw-scene-buttons').children[2];
    target.click();await flush();await flush();
    const sent=posts.find(p=>p.action==='set_preview');
    assert.ok(sent);assert.equal(sent.target,'Tappo <test>');assert.deepEqual(JSON.parse(sent.context),ctx);
    assert.equal(get('sw-take').disabled,true,'pending command blocks additional switch');
    snapshot={...snapshot,allowed:true,pending:null,switcher:{...sw,context:{...ctx,preview:'Tappo <test>'}}};
    interval();await flush();await flush();get('sw-take').click();await flush();await flush();
    assert.equal(posts.filter(p=>p.action==='take').length,1);assert.equal(posts.find(p=>p.action==='take').target,'Tappo <test>');
    snapshot={...snapshot,allowed:true,pending:null,switcher:{...sw,context:{...ctx,studio:false,preview:null}}};
    interval();await flush();await flush();assert.equal(get('sw-take').disabled,true);
    get('sw-scene-buttons').children[1].click();await flush();await flush();
    assert.equal(posts.find(p=>p.action==='set_program').target,'RVM');
    const item={scene:'Camera',id:7,name:'Logo <test>',enabled:true};
    snapshot={...snapshot,allowed:true,pending:null,source_allowed:true,switcher:{...sw,items:[item]},
        outputs:{start_stream:false,stop_stream:false,start_record:false,stop_record:false},recording:false};
    interval();await flush();await flush();
    assert.equal(get('sw-start-record').disabled,true,'reserved output blocked');
    const sourceButton=get('sw-source-list').children.find(x=>x.tagName==='BUTTON');
    assert.ok(sourceButton);assert.equal(sourceButton.disabled,false);
    sourceButton.click();await flush();await flush();
    const hidden=posts.find(p=>p.action==='hide_source');assert.ok(hidden);
    assert.deepEqual(JSON.parse(hidden.source_item),item);
    snapshot={...snapshot,allowed:true,pending:null,output:true,source_allowed:false,
        outputs:{start_stream:false,stop_stream:true,start_record:true,stop_record:false},recording:false};
    interval();await flush();await flush();
    assert.equal(get('sw-start-record').disabled,false);assert.equal(get('sw-stop-record').disabled,true);
    assert.ok(get('sw-source-list').children.find(x=>x.tagName==='BUTTON').disabled);
    get('sw-start-record').click();await flush();await flush();
    const rec=posts.find(p=>p.action==='start_record');assert.ok(rec);assert.ok(!('target' in rec)&&!('context' in rec));
    console.log('PASS: switcher UI fixture, stale image, pending guard, Preview, TAKE, direct Program, scoped visibility and output commands');
})().catch(err=>{console.error(err);process.exitCode=1;});
