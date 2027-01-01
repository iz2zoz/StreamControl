using System.Text;
using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record ScheduledEvent(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("revision")] int Revision,
    [property:JsonPropertyName("title")] string Title,
    [property:JsonPropertyName("profile")] string Profile,
    [property:JsonPropertyName("collection")] string Collection,
    [property:JsonPropertyName("start_at")] long StartAt,
    [property:JsonPropertyName("end_at")] long EndAt,
    [property:JsonPropertyName("prepare_at")] long PrepareAt,
    [property:JsonPropertyName("stream_at")] long StreamAt,
    [property:JsonPropertyName("stop_at")] long StopAt,
    [property:JsonPropertyName("close_at")] long CloseAt,
    [property:JsonPropertyName("close_obs")] bool CloseObs,
    [property:JsonPropertyName("canceled")] bool Canceled,
    [property:JsonPropertyName("archived")] bool Archived=false,
    [property:JsonPropertyName("consumed")] bool Consumed=false,
    [property:JsonPropertyName("retry_only")] bool RetryOnly=false)
{
    internal long Due(string phase)=>phase switch{"prepare"=>PrepareAt,"start"=>StreamAt,"stop"=>StopAt,"close"=>CloseAt,_=>long.MaxValue};
}
internal sealed record ProcessStamp(int Pid,long StartedTicks);
internal sealed record ScheduleProof(ProcessStamp Process,bool Opened,long? StreamStartedMs=null);
internal sealed record PhaseResult(string EventId,int Revision,string Phase,string Outcome,string Code,long At,ScheduleProof? Proof=null,bool Sent=false)
{
    [JsonIgnore] public string Key=>EventId+":"+Revision+":"+Phase;
}
internal sealed record ScheduleState(
    int Revision=-1,int Day=0,long LastSync=0,long LeaseUntil=0,bool Enabled=false,
    ScheduledEvent[]? Events=null,PhaseResult[]? Results=null,ScheduledEvent[]? PendingEvents=null,
    EventOverride? Override=null,string OverrideToken=OverrideRules.InitialToken,OverrideReceipt? OverrideReceipt=null)
{
    [JsonIgnore] public ScheduledEvent[] Plan=>Events??[];
    [JsonIgnore] public PhaseResult[] Journal=>Results??[];
    [JsonIgnore] public ScheduledEvent[] Waiting=>PendingEvents??[];
    internal PhaseResult? Result(ScheduledEvent e,string phase)=>Journal.FirstOrDefault(r=>r.EventId==e.Id&&r.Revision==e.Revision&&r.Phase==phase);
    internal ScheduleState Put(PhaseResult result)
        =>this with{Results=Journal.Where(r=>r.Key!=result.Key).Append(result).ToArray()};
    internal bool Reserved(ScheduledEvent e)
        =>Override?.Matches(e)==true||Result(e,"prepare") is {Outcome:"ok" or "running"}&&Result(e,"close") is null;
    internal ScheduleState Recover(long now)
    {
        var next=this with{Results=Journal.Select(r=>r.Outcome=="running"?r with{Outcome="uncertain",Code="interrupted",At=now,Sent=false,Proof=null}:r).ToArray()};
        if(Override is {} o&&Journal.Any(r=>r.EventId==o.EventId&&r.Revision==o.Revision&&r.Outcome=="running"))
            next=OverrideRules.Change(next,o with{Mode="fault"});
        return next;
    }
}
internal sealed record ScheduleRetryRequest(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("event_id")] string EventId,
    [property:JsonPropertyName("revision")] int Revision);
internal sealed record ScheduleRetryGrant(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("event_id")] string EventId,
    [property:JsonPropertyName("revision")] int Revision);
internal sealed record ScheduleReply(
    [property:JsonPropertyName("agent_id")] string AgentId,
    [property:JsonPropertyName("revision")] int Revision,
    [property:JsonPropertyName("day")] int Day,
    [property:JsonPropertyName("server_at")] long ServerAt,
    [property:JsonPropertyName("lease_until")] long LeaseUntil,
    [property:JsonPropertyName("events")] ScheduledEvent[]? Events,
    [property:JsonPropertyName("accepted")] string[] Accepted,
    [property:JsonPropertyName("pending_events")] ScheduledEvent[]? PendingEvents=null,
    [property:JsonPropertyName("override_command")] OverrideRequest? OverrideCommand=null,
    [property:JsonPropertyName("retry_grant")] ScheduleRetryGrant? RetryGrant=null,
    [property:JsonPropertyName("retry_code")] string? RetryCode=null);
internal sealed record PhaseDecision(ScheduledEvent Event,string Phase,string? SkipCode=null,bool OverrideTiming=false);
internal static class ScheduleRules
{
    internal static readonly string[] Phases=["prepare","start","stop","close"];
    internal static bool Valid(ScheduledEvent? e)
        =>e is not null&&e.Id is {Length:32}&&e.Id.All(c=>c is >= '0' and <= '9' or >= 'a' and <= 'f')&&e.Revision>0&&
        !string.IsNullOrWhiteSpace(e.Title)&&Encoding.UTF8.GetByteCount(e.Title)<=200&&!e.Title.Any(char.IsControl)&&
        ObsCatalog.ValidName(e.Profile)&&ObsCatalog.ValidName(e.Collection)&&
        e.PrepareAt>=946684800&&e.CloseAt<=4102444800&&e.StreamAt-e.PrepareAt>=120&&e.StreamAt<=e.StartAt&&
        e.EndAt>e.StartAt&&e.EndAt-e.StartAt<=86400&&e.StopAt>=e.EndAt&&e.CloseAt-e.StopAt>=60&&
        e.StartAt-e.PrepareAt<=7200&&e.StartAt-e.StreamAt<=3600&&e.StopAt-e.EndAt<=7200&&e.CloseAt-e.StopAt<=7200;
    internal static bool LeaseValid(ScheduleState s,long now)
        =>s.LastSync>0&&now>=s.LastSync-5&&now<=s.LeaseUntil;
    // Manual output changes must not take ownership of a scheduled encoder or
    // occupy the command slot during a near-due automation phase (40 s operation).
    internal static bool ManualOutputAllowed(ScheduleState state,long now,bool clockOk)
    {
        if(!clockOk||state.Plan.Any(state.Reserved))return false;
        if(!state.Enabled)return true;
        return !state.Plan.Any(e=>!e.Canceled&&!e.RetryOnly&&Phases.FirstOrDefault(p=>state.Result(e,p) is null) is string phase&&e.Due(phase)<=now+60);
    }
    // Scene-only interventions are allowed in the stable live interval; never
    // relinquish scheduler ownership or delay a due phase to perform a switch.
    internal static bool SwitchAllowed(ScheduleState state,long now,bool clockOk,bool streaming)
    {
        if(!clockOk)return false;
        var reserved=state.Plan.Where(state.Reserved).ToArray();
        if(reserved.Length>0){
            if(reserved.Length!=1||!streaming)return false;
            var e=reserved[0];
            if(e.Canceled||state.Override?.Mode=="fault"||state.Result(e,"start") is not {Outcome:"ok",Proof:{StreamStartedMs:not null}}||
               state.Result(e,"stop") is not null||(state.Override?.Matches(e)!=true&&now<e.StreamAt)||OverrideRules.Due(state,e,"stop")-now<=20)return false;
        }else if(!state.Enabled)return true;
        foreach(var e in state.Plan){
            if(e.Canceled||e.RetryOnly&&state.Override?.Matches(e)!=true)continue;
            var next=Phases.FirstOrDefault(p=>state.Result(e,p) is null);
            if(next is not null&&OverrideRules.Due(state,e,next)<=now+20)return false;
        }
        return true;
    }
    internal static PhaseDecision? Next(ScheduleState state,long now,bool clockOk)
    {
        if(!clockOk)return null;
        // Explicit override phases take precedence, while other due occurrences
        // still follow the ordinary conflict/safety rules.
        if(state.Override is {} o&&state.Plan.FirstOrDefault(o.Matches) is {} selected&&OverrideRules.Next(state,selected,now) is {} forced)
            return forced;
        // Stop/close of an earlier event always precede new preparation at the same instant.
        foreach(var e in state.Plan.OrderBy(x=>x.PrepareAt)){
            if(state.Override?.Matches(e)==true||e.RetryOnly)continue;
            foreach(var phase in Phases){
                if(state.Result(e,phase) is not null)continue;
                if(now<e.Due(phase))break;
                string? skip=null;
                if(e.Canceled)skip="canceled";
                else if(state.Journal.Any(r=>r.EventId==e.Id&&r.Outcome=="skipped"&&r.Code=="manual"))skip="manual";
                else if(phase is "prepare" or "start"){
                    if(now>e.Due(phase)+(phase=="prepare"?120:60)||now>=e.StopAt)skip="expired";
                    else if(!state.Enabled)skip="disabled";
                    else if(!LeaseValid(state,now))skip="lease";
                    else if(state.Plan.Any(x=>x.Id!=e.Id&&state.Reserved(x)))skip="conflict";
                    else if(phase=="prepare"&&now>=e.StreamAt-20)skip="expired";
                    else if(phase=="start"&&state.Result(e,"prepare") is not {Outcome:"ok",Proof:not null})skip="dependency";
                }else if(phase=="stop"){
                    if(state.Result(e,"start") is not {Outcome:"ok",Proof:{StreamStartedMs:not null}})skip="dependency";
                    else if(now>e.StopAt+300)skip="expired";
                }else{
                    if(!e.CloseObs||state.Result(e,"prepare")?.Proof?.Opened!=true)skip="keep_open";
                    else if(state.Result(e,"stop") is not {Outcome:"ok"})skip="dependency";
                    else if(now>e.CloseAt+120)skip="expired";
                }
                return new(e,phase,skip);
            }
        }
        return null;
    }
    internal static ScheduleState Merge(ScheduleState state,ScheduleReply reply,long localNow,bool clockOk)
    {
        if(reply.Revision<0||reply.Revision<state.Revision||reply.ServerAt<946684800||reply.ServerAt>4102444800||reply.Events is null&&(reply.Revision!=state.Revision||reply.Day!=state.Day)||
            reply.Events is {Length:>1000}||reply.Events is not null&&(!reply.Events.All(Valid)||reply.Events.Select(e=>e.Id).Distinct().Count()!=reply.Events.Length)||
            reply.PendingEvents is {Length:>1000}||reply.PendingEvents is not null&&(reply.Events is null||!reply.PendingEvents.All(Valid)||reply.PendingEvents.Any(e=>e.Canceled)||
                reply.PendingEvents.Select(e=>e.Id).Distinct().Count()!=reply.PendingEvents.Length||reply.PendingEvents.Length+reply.Events.Length>1000||reply.PendingEvents.Any(e=>reply.Events.Any(x=>x.Id==e.Id)))||
            reply.LeaseUntil<reply.ServerAt||reply.LeaseUntil-reply.ServerAt>86400||reply.Day!=reply.ServerAt/86400||
            reply.Accepted is null||reply.Accepted.Length>96)throw new InvalidDataException("Palinsesto non valido.");
        var plan=reply.Events??state.Plan;
        // Freeze an event whose encoder start was already issued. A new snapshot
        // cannot remove or retime its owned stop/close locally.
        foreach(var old in state.Plan.Where(e=>state.Result(e,"start") is {Outcome:"ok" or "running" or "uncertain"}&&(state.Result(e,"close") is null||e.CloseAt>localNow&&plan.Any(x=>x.Id==e.Id&&x.Revision!=e.Revision)))){
            plan=plan.Where(e=>e.Id!=old.Id).Append(old).ToArray();
        }
        if(state.Override is {} active&&state.Plan.FirstOrDefault(active.Matches) is {} held&&
           !plan.Any(x=>x.Id==held.Id)&&!(reply.PendingEvents??[]).Any(x=>x.Id==held.Id))
            plan=plan.Append(held).ToArray();
        var waiting=(reply.Events is null?state.Waiting:reply.PendingEvents??[]).Where(e=>!plan.Any(x=>x.Id==e.Id)).ToArray();
        var ack=reply.Accepted.ToHashSet(StringComparer.Ordinal);
        var next=state with{Revision=reply.Revision,Day=reply.Day,LastSync=reply.ServerAt,LeaseUntil=clockOk?reply.LeaseUntil:0,
            Events=plan.OrderBy(e=>e.PrepareAt).ToArray(),PendingEvents=waiting,
            Results=state.Journal.Select(r=>ack.Contains(r.Key)&&r.Outcome!="running"?r with{Sent=true}:r)
                .Where(r=>!r.Sent||r.At>=localNow-35*86400||(r.Code=="manual"&&r.At>=localNow-366*86400)||plan.Any(e=>e.Id==r.EventId&&e.Revision==r.Revision)).ToArray()};
        // A pre-start edit/cancellation cannot silently authorize a different
        // revision. Freeze verified/possibly issued starts above; otherwise
        // drop the stale override and pause new automatic starts for review.
        if(next.Override is {} o&&!next.Plan.Any(x=>o.Matches(x)&&!x.Canceled))
            next=OverrideRules.Change(next with{Enabled=false},null);
        return next;
    }
}
