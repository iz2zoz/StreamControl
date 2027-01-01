using StreamControl.Agent;
static void Check(bool test,string message){if(!test)throw new Exception(message);Console.WriteLine("PASS: "+message);}
// Validate the real loaded native SQLite version, not only the NuGet package label.
using(var connection=new Microsoft.Data.Sqlite.SqliteConnection("Data Source=:memory:")){
    connection.Open();
    using var versionCommand=connection.CreateCommand();
    versionCommand.CommandText="SELECT sqlite_version()";
    var sqliteVersion=Version.Parse((string)versionCommand.ExecuteScalar()!);
    Check(sqliteVersion>=new Version(3,53,4),"patched native SQLite loaded: "+sqliteVersion);
}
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

// 0.7: phase overlay is durable, not a bypass of output ownership.
var (hold,holdCode)=OverrideRules.Apply(state,e,"hold",0,t-60,true);
Check(holdCode=="accepted"&&hold.Override is {Mode:"hold"}&&hold.Reserved(e),"hold reserves a single occurrence before prepare");
Check(ScheduleRules.Next(hold,e.StreamAt+60,true) is null,"held event does not auto-start");
Check(!ScheduleRules.ManualOutputAllowed(hold,t-60,true),"normal output buttons cannot bypass hold");
var nextEvent=e with{Id=new string('b',32),PrepareAt=e.CloseAt+60,StreamAt=e.CloseAt+540,StartAt=e.CloseAt+660,EndAt=e.CloseAt+4260,StopAt=e.CloseAt+4320,CloseAt=e.CloseAt+4440};
// This next occurrence is later than the initial lease; simulate a renewed sync
// to isolate the reservation rule from the independently tested lease rule.
var overlapState=hold with{Events=[e,nextEvent],LastSync=nextEvent.PrepareAt-60,LeaseUntil=nextEvent.PrepareAt+3600};
Check(ScheduleRules.Next(overlapState,nextEvent.PrepareAt,true) is {SkipCode:"conflict"},"held reservation blocks conflicting occurrence");
Check(ScheduleRules.Next(hold with{Events=[e,nextEvent]},nextEvent.PrepareAt,true) is {SkipCode:"lease"},"expired lease independently blocks conflicting occurrence");
var (startEarly,startCode)=OverrideRules.Apply(state,e,"start_now",0,t-60,true);
Check(startCode=="accepted"&&ScheduleRules.Next(startEarly,t-60,true) is {Phase:"prepare",OverrideTiming:true,SkipCode:null},"early start prepares owned OBS");
var earlyPrepared=startEarly.Put(new(e.Id,e.Revision,"prepare","ok","verified",t-59,proof));
Check(ScheduleRules.Next(earlyPrepared,t-59,true) is {Phase:"start",OverrideTiming:true,SkipCode:null},"early start after verified prepare");
var (late,lateCode)=OverrideRules.Apply(hold,e,"start_now",0,e.StreamAt+60,true);
Check(lateCode=="accepted"&&late.Override?.Until==e.StopAt+60,"late start shifts stop");
Check(OverrideRules.Apply(hold,e,"start_now",0,e.StreamAt+60,false).Code!="accepted","clock guard on override");
Check(OverrideRules.Apply(hold with{LeaseUntil=t},e,"start_now",0,e.StreamAt+60,true).Code!="accepted","no expired lease start");
Check(OverrideRules.Apply(prepared,e,"stop_now",0,t+100,true).Code=="not_owned","cannot stop an unowned stream");
var (earlyStop,stopCode)=OverrideRules.Apply(launched,e,"stop_now",0,e.StreamAt+60,true);
Check(stopCode=="accepted"&&ScheduleRules.Next(earlyStop,e.StreamAt+60,true) is {Phase:"stop",OverrideTiming:true,SkipCode:null},"early stop with proof");
var doneEarly=earlyStop.Put(new(e.Id,e.Revision,"stop","ok","verified",e.StreamAt+61));
Check(ScheduleRules.Next(doneEarly,e.StreamAt+61,true) is null,"close delay measured from actual stop");
Check(ScheduleRules.Next(doneEarly,e.StreamAt+61+e.CloseAt-e.StopAt,true) is {Phase:"close",OverrideTiming:true},"close follows actual stop");
Check(OverrideRules.Complete(doneEarly,e,"close","ok","verified").Override is null,"completed override cleared");
var (extended,extendCode)=OverrideRules.Apply(launched,e,"extend",30,e.StopAt-60,true);
Check(extendCode=="accepted"&&extended.Override?.Until==e.StopAt+1800,"timed extension");
Check(ScheduleRules.Next(extended,e.StopAt,true) is null,"no stop at original scheduled time");
Check(ScheduleRules.SwitchAllowed(extended,e.StopAt+60,true,true),"switching remains available during extension");
Check(ScheduleRules.Next(extended,e.StopAt+1800,true) is {Phase:"stop",OverrideTiming:true,SkipCode:null},"stop at extended deadline");
var (indefinite,indefCode)=OverrideRules.Apply(launched,e,"extend",0,e.StopAt-60,true);
Check(indefCode=="accepted"&&ScheduleRules.Next(indefinite,e.CloseAt+600,true) is null,"indefinite extension holds stop and close");
var (resume,resumeCode)=OverrideRules.Apply(indefinite,e,"resume",0,e.StopAt+600,true);
Check(resumeCode=="accepted"&&ScheduleRules.Next(resume,e.StopAt+600,true) is {Phase:"stop",OverrideTiming:true,SkipCode:null},"resume after original stop ends live");
var interrupted=startEarly.Put(new(e.Id,e.Revision,"prepare","running","verified",t)).Recover(t+1);
Check(interrupted.Override is {Mode:"fault"}&&ScheduleRules.Next(interrupted,t+2,true) is null,"interrupted override never replays automatically");
var changedOverride=ScheduleRules.Merge(hold,reply,t,true);
Check(changedOverride.Override is null&&!changedOverride.Enabled,"pre-start override revision change pauses automation");
var keepOwned=ScheduleRules.Merge(extended,reply,t,true);
Check(keepOwned.Override is {Mode:"extend"}&&keepOwned.Plan.Single().Revision==1,"owned extension survives revised central plan");
var overrideDir=Path.Combine(Path.GetTempPath(),"sc-override-test-"+Guid.NewGuid().ToString("N"));Directory.CreateDirectory(overrideDir);
try{
 var path=Path.Combine(overrideDir,"schedule.sqlite");
 var receipt=new OverrideReceipt(new string('f',32),"accepted","accepted");
 using(var store=new ScheduleStore(path))store.Save(indefinite with{OverrideReceipt=receipt});
 using(var store=new ScheduleStore(path)){
  var loaded=store.Load();
  Check(loaded.Override==indefinite.Override&&loaded.OverrideToken==indefinite.OverrideToken&&loaded.OverrideReceipt==receipt,"durable override and command receipt in same SQLite document");
 }
}finally{Directory.Delete(overrideDir,true);}

// Distant start shifts the occurrence, not a days-long live. After a successful
// start the actual encoder duration is used. A consumed wire snapshot cannot
// cause a duplicate, even if a fresh local database has no journal.
var far=e with{Id=new string('d',32),PrepareAt=e.PrepareAt+172800,StreamAt=e.StreamAt+172800,StartAt=e.StartAt+172800,EndAt=e.EndAt+172800,StopAt=e.StopAt+172800,CloseAt=e.CloseAt+172800};
var farState=state with{Events=[far]};
var (farStart,farCode)=OverrideRules.Apply(farState,far,"start_now",0,t,true);
Check(farCode=="accepted"&&farStart.Override is {Shifted:true}&&farStart.Override.Until==t+(far.StopAt-far.StreamAt)+180,"distant start with bounded preparation allowance");
Check(OverrideRules.Apply(farState,far,"hold",0,t,true).Code=="too_early","distant hold does not lock the regia");
var farPrep=farStart.Put(new(far.Id,far.Revision,"prepare","ok","verified",t+5,proof));
var farLive=farPrep.Put(new(far.Id,far.Revision,"start","ok","verified",t+10,proof with{StreamStartedMs=(t+10)*1000}));
farLive=OverrideRules.Complete(farLive,far,"start","ok","verified");
long shiftedStop=t+10+far.StopAt-far.StreamAt;
Check(farLive.Override?.Until==shiftedStop,"distant execution stops after actual planned encoder duration");
var (farExtend,farExtendCode)=OverrideRules.Apply(farLive,far,"extend",15,t+60,true);
Check(farExtendCode=="accepted"&&farExtend.Override?.Until==shiftedStop+900,"extension extends shifted stop, not original date");
var (farResume,farResumeCode)=OverrideRules.Apply(farExtend,far,"resume",0,t+90,true);
Check(farResumeCode=="accepted"&&farResume.Override?.Until==shiftedStop,"resume restores shifted stop");
var spent=far with{Canceled=true,Consumed=true};
var spentReply=reply with{Events=[spent],PendingEvents=[],Revision=2};
var keepFar=ScheduleRules.Merge(farLive,spentReply,t+10,true);
Check(keepFar.Override is {Shifted:true}&&!keepFar.Plan.Single().Canceled,"central consumed flag preserves local owned stop");
var freshCache=ScheduleRules.Merge(new ScheduleState(Enabled:true),spentReply,t+10,true);
Check(ScheduleRules.Next(freshCache,far.PrepareAt,true)?.SkipCode=="canceled","fresh cache never repeats consumed start");

// 0.12.3: manually closing/reopening OBS changes the process stamp.
// Recovery is a fresh journal revision; an explicit grant is mandatory.
long recoverAt=e.StreamAt+60;
var failedStart=prepared.Put(new(e.Id,e.Revision,"start","failed","changed",e.StreamAt));
Check(OverrideRules.RetryReason(failedStart,e,recoverAt,true)=="accepted","recovery after verified prepare and changed OBS instance");
Check(OverrideRules.RetryReason(launched,e,recoverAt,true)=="not_owned","never recover a successful start");
Check(OverrideRules.RetryReason(crash,e,recoverAt,true)=="not_owned","never recover an uncertain start");
Check(OverrideRules.RetryReason(failedStart with{Enabled=false},e,recoverAt,true)=="disabled","recovery respects AUTO");
Check(OverrideRules.RetryReason(failedStart with{LeaseUntil=e.StopAt+60},e,e.StopAt-60,true)=="expired","late recovery guard");
var retryEvent=e with{Revision=2,RetryOnly=true};
var retryReply=new ScheduleReply("agent",2,(int)(recoverAt/86400),recoverAt,recoverAt+86400,[retryEvent],[]);
var received=ScheduleRules.Merge(failedStart,retryReply,recoverAt,true);
Check(received.Journal.Any(r=>r.Revision==1&&r.Phase=="start"&&r.Outcome=="failed"),"original failed receipt preserved");
Check(ScheduleRules.Next(received,recoverAt,true) is null,"lost grant or empty override never automatically retries");
Check(OverrideRules.Apply(received,retryEvent,"start_now",0,recoverAt,true).Code!="accepted","ordinary override cannot bypass recovery grant");
Check(OverrideRules.RetryReason(received,retryEvent,recoverAt,true)=="accepted","explicit retry possible after lost grant");
Check(OverrideRules.RetryReason(received with{Results=[]},retryEvent,recoverAt,true)!="accepted","lost local journal does not authorize replay");
var authorizedRetry=OverrideRules.ActivateRetry(received,retryEvent,recoverAt);
Check(ScheduleRules.Next(authorizedRetry,recoverAt,true) is {Phase:"prepare",OverrideTiming:true,SkipCode:null},"explicit recovery prepares new instance");
Check(OverrideRules.RetryReason(authorizedRetry,retryEvent,recoverAt,true)=="busy","no double recovery of a pending attempt");
var replacementProof=new ScheduleProof(new ProcessStamp(43,654321),false);
var retryPrepared=authorizedRetry.Put(new(e.Id,2,"prepare","ok","verified",recoverAt+5,replacementProof));
Check(ScheduleRules.Next(retryPrepared,recoverAt+5,true) is {Phase:"start",SkipCode:null},"fresh proof enables fresh start");
var retryLive=retryPrepared.Put(new(e.Id,2,"start","ok","verified",recoverAt+10,replacementProof with{StreamStartedMs=(recoverAt+10)*1000}));
retryLive=OverrideRules.Complete(retryLive,retryEvent,"start","ok","verified");
Check(retryLive.Override?.Until==e.StopAt,"recovery preserves original stop deadline");
var (resumeRetry,resumeRetryCode)=OverrideRules.Apply(retryLive,retryEvent,"resume",0,recoverAt+30,true);
Check(resumeRetryCode=="accepted"&&ScheduleRules.Next(resumeRetry,e.StopAt,true) is {Phase:"stop",OverrideTiming:true,SkipCode:null},"resume preserves scheduled stop on recovered stream");
var retryStopped=retryLive.Put(new(e.Id,2,"stop","ok","verified",e.StopAt));
Check(ScheduleRules.Next(retryStopped,e.CloseAt,true)?.SkipCode=="keep_open","manually opened OBS remains open");
