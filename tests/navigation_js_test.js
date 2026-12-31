// Test the shared navigation controller with a DOM/fetch fixture (no browser dependency).
'use strict';
const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const doc={hidden:false,activeElement:null,handlers:{},addEventListener(k,f){this.handlers[k]=f;}};
class ClassList {
    constructor(...items){this.items=new Set(items);}
    add(k){this.items.add(k);} remove(k){this.items.delete(k);}
    contains(k){return this.items.has(k);}
    toggle(k,force){if(force)this.add(k);else this.remove(k);}
}
class Element {
    constructor(selectors=[],parent=null){
        this.selectors=selectors;this.parent=parent;this.children=[];this.handlers={};this.attributes={};this.classList=new ClassList();
        this.open=false;this.hidden=false;this.textContent='';
        parent?.children.push(this);
    }
    matches(selector){return this.selectors.includes(selector)||(selector==='[data-nav-group][open]'&&this.open&&this.selectors.includes('[data-nav-group]'));}
    closest(selector){for(let e=this;e;e=e.parent)if(e.matches(selector))return e;return null;}
    contains(child){for(let e=child;e;e=e.parent)if(e===this)return true;return false;}
    querySelectorAll(selector){return this.children.flatMap(e=>[...(e.matches(selector)?[e]:[]),...e.querySelectorAll(selector)]);}
    querySelector(selector){return this.querySelectorAll(selector)[0]??null;}
    addEventListener(type,fn){this.handlers[type]=fn;}
    setAttribute(k,v){this.attributes[k]=v;}
    focus(){doc.activeElement=this;}
    fire(type,event={}){return this.handlers[type]?.({target:this,preventDefault(){},...event});}
}
const header=new Element(['.app-topbar']);
const toggle=new Element(['[data-nav-toggle]'],header);
const nav=new Element(['[data-primary-nav]'],header);
const first=new Element(['a','a[href]'],nav);
function group(id,parent,current=false){
    const g=new Element(['[data-nav-group]','[data-nav-group="'+id+'"]',...(current?['.nav-group.is-current']:[])],parent);
    g.summary=new Element(['summary'],g);g.link=new Element(['a','a[href]'],g);
    return g;
}
const current=group('programmazione',nav,true), live=group('live',nav),monitor=group('monitoraggio',nav),setup=group('setup',nav),account=group('account',header);
function badge(parent){
    const b=new Element(['[data-alert-count]'],parent);
    b.number=new Element(['[data-alert-number]'],b);b.number.textContent='2';
    b.description=new Element(['[data-alert-description]'],b);b.description.textContent='2 allarmi attivi';
    return b;
}
const badges=[badge(toggle),badge(monitor.summary)];
doc.querySelector=selector=>header.matches(selector)?header:null;
const mobile={matches:false,handlers:{},addEventListener(k,f){this.handlers[k]=f;}};
const timers=[],requests=[];
const fakeFetch=(url,options)=>new Promise(resolve=>requests.push({url,options,resolve}));
vm.runInNewContext(fs.readFileSync('webapp/public/assets/navigation.js','utf8'),{
    document:doc,window:{matchMedia:()=>mobile,setInterval:(f,ms)=>timers.push([f,ms])},fetch:fakeFetch,console
});
function clickGroup(g){
    g.summary.fire('click');g.open=!g.open;g.summary.focus(); // native summary default action
}
function mode(value){mobile.matches=value;mobile.handlers.change();}
function esc(target){header.fire('keydown',{target,key:'Escape'});}
(async()=>{
    assert.ok(header.classList.contains('nav-enhanced'));
    assert.equal(toggle.attributes['aria-label'],'Apri menu — 2 allarmi attivi');
    clickGroup(setup);assert.equal(setup.open,true);
    clickGroup(live);assert.equal(setup.open,false);assert.equal(live.open,true);
    esc(live.link);assert.equal(live.open,false);assert.equal(doc.activeElement,live.summary);
    clickGroup(account);assert.equal(account.open,true);
    doc.handlers.pointerdown({target:new Element()});assert.equal(account.open,false);
    mode(true);
    toggle.fire('click');assert.ok(header.classList.contains('nav-mobile-open'));assert.equal(toggle.attributes['aria-expanded'],'true');assert.equal(current.open,true);
    clickGroup(setup);assert.equal(current.open,false);assert.equal(setup.open,true);
    esc(setup.link);assert.equal(setup.open,false);
    esc(toggle);assert.equal(header.classList.contains('nav-mobile-open'),false);assert.equal(doc.activeElement,toggle);
    toggle.fire('click');clickGroup(account);assert.equal(account.open,true);assert.equal(header.classList.contains('nav-mobile-open'),false);
    toggle.fire('click');assert.equal(account.open,false);nav.fire('click',{target:current.link});assert.equal(header.classList.contains('nav-mobile-open'),false);
    toggle.fire('click');current.link.focus();mode(false);assert.equal(doc.activeElement,current.summary);assert.equal(current.open,false);
    assert.equal(timers.length,1);assert.equal(timers[0][1],30000);
    doc.hidden=true;await timers[0][0]();assert.equal(requests.length,0);
    doc.hidden=false;
    let pending=timers[0][0]();assert.equal(requests.length,1);assert.equal(requests[0].url,'navigation_status.php');assert.equal(requests[0].options.cache,'no-store');
    await timers[0][0]();assert.equal(requests.length,1,'no concurrent duplicate polling');
    requests[0].resolve({ok:true,status:200,json:async()=>({open:0})});await pending;
    assert.ok(badges.every(b=>b.hidden));assert.equal(toggle.attributes['aria-label'],'Apri menu');
    pending=timers[0][0]();requests[1].resolve({ok:true,status:200,json:async()=>({open:123})});await pending;
    assert.ok(badges.every(b=>!b.hidden&&b.number.textContent==='99+'&&b.title==='123 allarmi attivi'));
    pending=timers[0][0]();requests[2].resolve({ok:false,status:503});await pending;
    assert.ok(badges.every(b=>!b.hidden&&b.number.textContent==='?'&&b.classList.contains('is-unavailable')));
    pending=timers[0][0]();requests[3].resolve({ok:false,status:401});await pending;
    await timers[0][0]();assert.equal(requests.length,4,'polling stops on expired session');
    console.log('PASS: navigation controller, mutual disclosures, mobile, outside/Escape, current section, accessible counter, hidden/expired session polling');
})().catch(err=>{console.error(err);process.exitCode=1;});
