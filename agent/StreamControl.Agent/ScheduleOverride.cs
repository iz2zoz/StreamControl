using System.Text.Json.Serialization;

namespace StreamControl.Agent;
internal sealed record EventOverride(
    [property:JsonPropertyName("event_id")] string EventId,
    [property:JsonPropertyName("revision")] int Revision,
    [property:JsonPropertyName("mode")] string Mode,
    [property:JsonPropertyName("at")] long At,
    [property:JsonPropertyName("until")] long Until=0,
    [property:JsonPropertyName("shifted")] bool Shifted=false)
{
    internal bool Matches(ScheduledEvent e)=>EventId==e.Id&&Revision==e.Revision;
}
internal sealed record OverrideRequest(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("event_id")] string EventId,
    [property:JsonPropertyName("revision")] int Revision,
    [property:JsonPropertyName("action")] string Action,
    [property:JsonPropertyName("minutes")] int Minutes,
    [property:JsonPropertyName("expected")] string Expected,
    [property:JsonPropertyName("expires_at")] long ExpiresAt);
internal sealed record OverrideReceipt(
    [property:JsonPropertyName("id")] string Id,
    [property:JsonPropertyName("outcome")] string Outcome,
    [property:JsonPropertyName("code")] string Code);
internal static class OverrideRules
{
    internal const string InitialToken="00000000000000000000000000000000";
    internal static bool Hex(string? value)=>value is {Length:32}&&value.All(c=>c is >= '0' and <= '9' or >= 'a' and <= 'f');
    internal static bool Valid(EventOverride o)=>Hex(o.EventId)&&o.Revision>0&&o.Mode is ("hold" or "start" or "rearm" or "extend" or "stop" or "fault")&&
        o.At>=946684800&&o.At<=4102444800&&o.Until>=0&&o.Until<=4102444800;
    internal static bool ActionValid(string action,int minutes)=>action is ("hold" or "start_now" or "stop_now" or "resume")?minutes==0:
        action=="extend"&&minutes is >=0 and <=720;
    internal static ScheduleState Change(ScheduleState state,EventOverride? o)
        =>state with{Override=o,OverrideToken=Guid.NewGuid().ToString("N")};
    internal const long EarlyWindow=7200;
    internal static long StartDeadline(ScheduledEvent e,long started,long requested)
        =>requested<e.PrepareAt-EarlyWindow
            ?started+(e.StopAt-e.StreamAt)
            :Math.Max(e.StopAt+Math.Max(0,started-e.StreamAt),started+180+Math.Min(60,e.StopAt-e.StreamAt));
    // Recovery is never an ownership bypass. A previous actual or uncertain
    // StartStream cannot be replayed, even if OBS is now idle.
    internal static string RetryReason(ScheduleState state,ScheduledEvent e,long now,bool clockOk)
    {
        if(!clockOk||e.Archived||e.Canceled&&!e.Consumed||!state.Plan.Any(x=>x.Id==e.Id&&x.Revision==e.Revision))return "not_allowed";
        if(!state.Enabled)return "disabled";
        if(!ScheduleRules.LeaseValid(state,now))return "lease";
        if(now<e.PrepareAt||now+180>=e.StopAt)return "expired";
        if(state.Override is {} o&&!o.Matches(e)||state.Plan.Any(x=>x.Id!=e.Id&&state.Reserved(x)))return "conflict";
        var history=state.Journal.Where(r=>r.EventId==e.Id).ToArray();
        if(history.Any(r=>r.Outcome=="running"||r.Phase=="start"&&r.Outcome is ("ok" or "uncertain")||r.Outcome=="skipped"&&r.Code is ("manual" or "canceled")))return "not_owned";
        if(e.RetryOnly&&state.Override is {} current&&current.Matches(e)&&current.Mode!="fault")return "busy";
        bool Failed(PhaseResult r)=>r.Phase=="prepare"&&r.Outcome is ("failed" or "skipped" or "uncertain")||r.Phase=="start"&&r.Outcome is ("failed" or "skipped");
        if(!(e.RetryOnly?history.Any(Failed):history.Any(r=>r.Revision==e.Revision&&Failed(r))))return "not_allowed";
        return "accepted";
    }
    internal static ScheduleState ActivateRetry(ScheduleState state,ScheduledEvent e,long now)
    {
        // Called only after a matching server grant and fresh snapshot.
        if(!e.RetryOnly||e.Canceled||e.Archived||!ScheduleRules.LeaseValid(state,now)||!state.Enabled||now<e.PrepareAt||now+180>=e.StopAt||
            state.Journal.Any(r=>r.EventId==e.Id&&r.Revision==e.Revision)||
            state.Plan.Any(x=>x.Id!=e.Id&&state.Reserved(x)))throw new InvalidDataException("Recupero non autorizzato.");
        return Change(state,new(e.Id,e.Revision,"start",now,e.StopAt));
    }
    // Change the event's execution plan, not the timestamped original broadcast.
    // No command may claim an already-running but unverified OBS output.
    internal static (ScheduleState State,string Code) Apply(ScheduleState state,ScheduledEvent e,string action,int minutes,long now,bool clockOk)
    {
        if(!clockOk||!ActionValid(action,minutes)||e.Canceled||e.Archived||!state.Plan.Any(x=>x.Id==e.Id&&x.Revision==e.Revision))
            return (state,"not_allowed");
        var o=state.Override;
        if(e.RetryOnly&&o?.Matches(e)!=true)return (state,"not_allowed");
        if(o is not null&&!o.Matches(e)||state.Plan.Any(x=>x.Id!=e.Id&&state.Reserved(x)))return (state,"conflict");
        var prep=state.Result(e,"prepare");var start=state.Result(e,"start");var stop=state.Result(e,"stop");
        if(state.Result(e,"close") is not null||stop is not null||o?.Mode=="fault"||
           prep is not null&&prep is not {Outcome:"ok",Proof:not null}||
           start is not null&&start is not {Outcome:"ok",Proof:{StreamStartedMs:not null}})return (state,"not_owned");
        bool live=start is not null;
        if(!live&&now<e.PrepareAt-EarlyWindow&&action!="start_now")return (state,"too_early");
        if(!live&&o is null&&now>=e.StopAt)return (state,"expired");
        long? origin=start?.Proof?.StreamStartedMs/1000;
        bool shifted=live&&origin.HasValue&&(o?.Shifted==true||origin.Value<e.PrepareAt-EarlyWindow);
        var next=new EventOverride(e.Id,e.Revision,"hold",now,Shifted:shifted);
        switch(action){
            case "hold":
                if(live)return (state,"not_allowed");
                break;
            case "start_now":
                if(live)return (state,"not_allowed");
                if(!state.Enabled)return (state,"disabled");
                if(!ScheduleRules.LeaseValid(state,now))return (state,"lease");
                // Near start keeps the scheduled end; a distant early start shifts it
                // so the original encoder duration is preserved.
                if(e.RetryOnly){
                    if(now+180>=e.StopAt)return (state,"expired");
                    next=next with{Mode="start",Until=e.StopAt};
                }else next=next with{Mode="start",Shifted=now<e.PrepareAt-EarlyWindow,Until=now<e.PrepareAt-EarlyWindow?StartDeadline(e,now,now)+180:StartDeadline(e,now,now)};
                break;
            case "extend":
                if(!live)return (state,"not_owned");
                long normalStop=shifted?origin!.Value+(e.StopAt-e.StreamAt):e.StopAt;
                long baseStop=Math.Max(now,o is {Until:>0}?o.Until:normalStop);
                next=next with{Mode="extend",Until=minutes==0?0:baseStop+minutes*60L};
                break;
            case "stop_now":
                if(!live)return (state,"not_owned");
                next=next with{Mode="stop",Until=now};
                break;
            case "resume":
                if(o is null)return (state,"not_allowed");
                if(e.RetryOnly){
                    if(!live)return (state,"not_allowed");
                    next=now>=e.StopAt?next with{Mode="stop",Until=now}:next with{Mode="rearm",Until=e.StopAt};
                }else if(shifted){
                    long deadline=origin!.Value+(e.StopAt-e.StreamAt);
                    next=deadline<=now?next with{Mode="stop",Until=now}:next with{Mode="rearm",Until=deadline};
                }else if(live&&now>=e.StopAt)next=next with{Mode="stop",Until=now};
                else if(!live&&now>=e.PrepareAt){
                    if(!state.Enabled||!ScheduleRules.LeaseValid(state,now))return (state,"not_allowed");
                    if(prep is not null&&now<e.StreamAt)return (Change(state,null),"accepted");
                    if(prep is null&&now<e.StreamAt){
                        // Prepare now, but retain the planned start if still in the future.
                        next=next with{Mode="rearm",Until=e.StopAt};
                    }else next=next with{Mode="start",Until=StartDeadline(e,now,now)};
                }else return (Change(state,null),"accepted");
                break;
            default:return (state,"not_allowed");
        }
        if(!Valid(next))return(state,"expired");
        return (Change(state,next),"accepted");
    }
    // A held occurrence remains reserved even before preparation. The other
    // occurrences are not shifted, and their due prepares are rejected as conflicts.
    internal static long Due(ScheduleState s,ScheduledEvent e,string phase)
    {
        if(s.Override is not { } o||!o.Matches(e))return e.Due(phase);
        if(o.Mode is "hold" or "fault")return long.MaxValue;
        if(phase=="prepare"&&o.Mode is ("start" or "rearm"))return o.At;
        if(phase=="start"&&o.Mode is ("start" or "rearm"))return o.Mode=="rearm"?Math.Max(o.At,e.StreamAt):o.At;
        if(phase=="stop")return o.Until==0?long.MaxValue:o.Until;
        if(phase=="close")return s.Result(e,"stop") is {Outcome:"ok"} stopped?
            stopped.At+(e.CloseAt-e.StopAt):long.MaxValue;
        return e.Due(phase);
    }
    internal static PhaseDecision? Next(ScheduleState s,ScheduledEvent e,long now)
    {
        if(s.Override is not {} o||!o.Matches(e)||o.Mode is "hold" or "fault")return null;
        foreach(var phase in ScheduleRules.Phases){
            if(s.Result(e,phase) is not null)continue;
            long due=Due(s,e,phase);
            if(now<due)return null;
            string? skip=null;
            if(phase is "prepare" or "start"){
                if(o.Mode is not ("start" or "rearm")||now>due+180||now>=o.Until)skip="expired";
                else if(!s.Enabled)skip="disabled";
                else if(!ScheduleRules.LeaseValid(s,now))skip="lease";
                else if(phase=="start"&&s.Result(e,"prepare") is not {Outcome:"ok",Proof:not null})skip="dependency";
            }else if(phase=="stop"){
                if(s.Result(e,"start") is not {Outcome:"ok",Proof:{StreamStartedMs:not null}})skip="dependency";
                else if(now>due+(o.Mode=="stop"?60:300))skip="expired";
            }else{
                if(!e.CloseObs||s.Result(e,"prepare")?.Proof?.Opened!=true)skip="keep_open";
                else if(s.Result(e,"stop") is not {Outcome:"ok"})skip="dependency";
                else if(now>due+120)skip="expired";
            }
            return new(e,phase,skip,true);
        }
        return null;
    }
    internal static ScheduleState Complete(ScheduleState s,ScheduledEvent e,string phase,string outcome,string code)
    {
        if(s.Override is not {} o||!o.Matches(e))return s;
        if(phase=="close"&&(outcome=="ok"||code=="keep_open"))return Change(s,null);
        if(outcome!="ok")return Change(s,o with{Mode="fault"});
        if(phase=="start"&&o.Mode is ("start" or "rearm")&&s.Result(e,"start") is {} started)
            {
            long actual=started.Proof?.StreamStartedMs/1000??started.At;
            return Change(s,o with{Until=e.RetryOnly?e.StopAt:o.Shifted?actual+(e.StopAt-e.StreamAt):e.StopAt+Math.Max(0,actual-e.StreamAt)});
        }
        return s;
    }
}
