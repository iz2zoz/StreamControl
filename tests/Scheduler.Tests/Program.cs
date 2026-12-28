using StreamControl.Agent;
static void Check(bool test,string message){if(!test)throw new Exception(message);Console.WriteLine("PASS: "+message);}
long t=1800000000;
var e=new ScheduledEvent(new string('a',32),1,"Messa","HD","Regia",t+600,t+4200,t,t+480,t+4260,t+4380,true,false);
Check(ScheduleRules.Valid(e),"event bounds");
var state=new ScheduleState(Revision:1,Day:(int)(t/86400),LastSync:t-60,LeaseUntil:t+3600,Enabled:true,Events:[e]);
Check(ScheduleRules.Next(state,t-1,true) is null,"no early execution");
Check(ScheduleRules.Next(state,t,true) is {Phase:"prepare",SkipCode:null},"prepare due offline within lease");
Check(ScheduleRules.Next(state with{Enabled=false},t,true)?.SkipCode=="disabled","local consent");
Check(ScheduleRules.Next(state with{LeaseUntil=t-1},t,true)?.SkipCode=="lease","expired lease");
Check(ScheduleRules.Next(state,t+121,true)?.SkipCode=="expired","no late prepare");
Check(ScheduleRules.Next(state,t,false) is null,"clock guard");
var proof=new ScheduleProof(new ProcessStamp(42,123456),true);
var prepared=state.Put(new(e.Id,e.Revision,"prepare","ok","verified",t,proof));
Check(ScheduleRules.Next(prepared,e.StreamAt,true) is {Phase:"start",SkipCode:null},"start depends on preparation");
var launched=prepared.Put(new(e.Id,e.Revision,"start","ok","verified",e.StreamAt,proof with{StreamStartedMs=e.StreamAt*1000}));
Check(ScheduleRules.SwitchAllowed(state,t-30,true,false),"manual switching before next prepare");
Check(!ScheduleRules.SwitchAllowed(state,t-10,true,false),"switching blocked near scheduled prepare");
Check(!ScheduleRules.SwitchAllowed(prepared,e.StreamAt-30,true,false),"no switching between scheduled preparation and start");
Check(ScheduleRules.SwitchAllowed(launched,e.StreamAt+60,true,true),"scene-only switching during a scheduler-owned live");
Check(!ScheduleRules.SwitchAllowed(launched,e.StopAt-15,true,true),"switching blocked before scheduled stop");
Check(!ScheduleRules.SwitchAllowed(launched,e.StreamAt+60,true,false),"reserved event requires actual live output");
Check(!ScheduleRules.SwitchAllowed(launched,e.StreamAt+60,false,true),"clock guard prevents switch");
Check(ScheduleRules.ManualOutputAllowed(state,t-61,true),"manual output well before scheduled preparation");
Check(!ScheduleRules.ManualOutputAllowed(state,t-30,true),"manual output blocked near scheduled preparation");
Check(!ScheduleRules.ManualOutputAllowed(launched,e.StreamAt+60,true),"scheduler ownership blocks manual output even during safe switching interval");
Check(!ScheduleRules.ManualOutputAllowed(state,t-61,false),"clock guard prevents manual output");
Check(ScheduleRules.Next(launched with{Enabled=false,LeaseUntil=t},e.StopAt,true) is {Phase:"stop",SkipCode:null},"owned stop survives pause and expired lease");
Check(ScheduleRules.Next(launched,e.StopAt+301,true)?.SkipCode=="expired","no late stop");
var stopped=launched.Put(new(e.Id,e.Revision,"stop","ok","verified",e.StopAt));
Check(ScheduleRules.Next(stopped,e.CloseAt,true) is {Phase:"close",SkipCode:null},"only verified stop permits close");
var crash=prepared.Put(new(e.Id,e.Revision,"start","running","verified",e.StreamAt)).Recover(e.StreamAt+2);
Check(crash.Result(e,"start")?.Outcome=="uncertain","crash does not repeat start");
Check(ScheduleRules.Next(crash,e.StopAt,true)?.SkipCode=="dependency","uncertain start never owns stop");
var revised=e with{Revision=2,Canceled=true};
var reply=new ScheduleReply("agent",2,(int)(t/86400),t,t+86400,[revised],[]);
var merged=ScheduleRules.Merge(launched,reply,t,true);
Check(merged.Plan.Single().Revision==1&&!merged.Plan.Single().Canceled,"issued start freezes existing stop chain");
var newer=e with{Revision=2};
var skipped=state.Put(new(e.Id,e.Revision,"prepare","skipped","manual",t));
var revisedSkip=ScheduleRules.Merge(skipped,reply with{Events=[newer]},t,true);
Check(ScheduleRules.Next(revisedSkip,t,true)?.SkipCode=="manual","local skip survives revision");
var pendingReply=new ScheduleReply("agent",3,(int)(t/86400),t,t+86400,[],[],[e]);
var displayOnly=ScheduleRules.Merge(new ScheduleState(Enabled:true),pendingReply,t,true);
Check(displayOnly.Plan.Length==0&&displayOnly.Waiting.Length==1&&ScheduleRules.Next(displayOnly,t,true) is null,"pending YouTube shown but never executable");
var authorized=ScheduleRules.Merge(displayOnly,pendingReply with{Revision=4,Events=[e],PendingEvents=[]},t,true);
Check(authorized.Waiting.Length==0&&ScheduleRules.Next(authorized,t,true) is {Phase:"prepare",SkipCode:null},"authorized YouTube moves into executable plan");
try{
    ScheduleRules.Merge(displayOnly,pendingReply with{Events=[e]},t,true);
    throw new Exception("duplicate pending/executable accepted");
}catch(InvalidDataException){}
var dir=Path.Combine(Path.GetTempPath(),"sc-schedule-test-"+Guid.NewGuid().ToString("N"));Directory.CreateDirectory(dir);
try{
 var path=Path.Combine(dir,"schedule.sqlite");
 using(var store=new ScheduleStore(path))store.Save(launched);
 using(var store=new ScheduleStore(path)){
  var loaded=store.Load();
  Check(loaded.Result(e,"start")?.Proof?.StreamStartedMs==e.StreamAt*1000&&loaded.Revision==1,"SQLite durable proof and revision");
  store.Save(loaded.Put(new(e.Id,e.Revision,"stop","running","verified",e.StopAt)));
 }
 using(var store=new ScheduleStore(path))Check(store.Load().Recover(e.StopAt+1).Result(e,"stop")?.Outcome=="uncertain","SQLite durable running journal");
}finally{Directory.Delete(dir,true);}
